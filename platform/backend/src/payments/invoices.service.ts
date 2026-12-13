import { Injectable } from '@nestjs/common';
import { InvoiceStatus, InvoiceType, Prisma } from '@prisma/client';
import { PrismaService, lockMember } from '../prisma/prisma.service';
import { LedgerService, debtSummaryView, toOpenView } from '../billing/ledger.service';
import { SubscriptionService } from '../subscriptions/subscription.service';
import { SettingsService } from '../settings/settings.service';
import { AuditService } from '../audit/audit.service';
import { IdempotencyService } from '../common/idempotency.service';
import { AuthUser } from '../common/decorators';
import { BusinessRuleException, ErrorCodes, NotFoundAppException } from '../common/errors';
import { toCents } from '../common/money';
import { toDbDate } from '../common/dates';
import { paginate, skipTake, PaginationQueryDto } from '../common/dto/pagination.dto';

export interface InvoiceQuery extends PaginationQueryDto {
  memberId?: string;
  status?: InvoiceStatus;
  type?: InvoiceType;
  overdue?: boolean;
  q?: string;
}

@Injectable()
export class InvoicesService {
  constructor(
    private readonly prisma: PrismaService,
    private readonly ledger: LedgerService,
    private readonly subscriptions: SubscriptionService,
    private readonly settings: SettingsService,
    private readonly audit: AuditService,
    private readonly idempotency: IdempotencyService,
  ) {}

  async list(q: InvoiceQuery) {
    const today = await this.settings.today();
    const where: Prisma.InvoiceWhereInput = {
      memberId: q.memberId,
      status: q.overdue ? { in: ['ISSUED', 'PARTIALLY_PAID'] } : q.status,
      type: q.type,
      dueDate: q.overdue ? { lt: toDbDate(today) } : undefined,
      OR: q.q
        ? [
            { invoiceNumber: { contains: q.q, mode: 'insensitive' } },
            { member: { fullName: { contains: q.q, mode: 'insensitive' } } },
            { member: { memberCode: { contains: q.q, mode: 'insensitive' } } },
          ]
        : undefined,
    };
    const sortField = q.sortBy && ['issueDate', 'dueDate', 'total', 'createdAt'].includes(q.sortBy) ? q.sortBy : 'createdAt';
    const [rows, total] = await Promise.all([
      this.prisma.invoice.findMany({
        where,
        include: { member: { select: { id: true, fullName: true, memberCode: true } }, subscription: { select: { id: true, subscriptionNo: true } } },
        orderBy: { [sortField]: q.sortOrder },
        ...skipTake(q),
      }),
      this.prisma.invoice.count({ where }),
    ]);
    return paginate(rows.map((r) => ({ ...r, outstanding: (toCents(r.total) - toCents(r.amountPaid)) / 100 })), total, q);
  }

  async get(id: string) {
    const inv = await this.prisma.invoice.findUnique({
      where: { id },
      include: {
        member: { select: { id: true, fullName: true, memberCode: true, phone: true, email: true } },
        subscription: { select: { id: true, subscriptionNo: true, status: true } },
        items: true,
        allocations: { include: { payment: { select: { id: true, transactionId: true, paidAt: true } } }, orderBy: { createdAt: 'asc' } },
        renewal: true,
      },
    });
    if (!inv) throw new NotFoundAppException('Invoice', id);
    return inv;
  }

  /** A manual charge (e.g. meeting-room hours, damages). Becomes a debt until paid. */
  async createManual(
    dto: { memberId: string; items: { description: string; unitPrice: string; quantity?: number; discount?: string }[]; notes?: string; dueDate?: string },
    actor: AuthUser,
    key?: string,
  ) {
    return this.idempotency.run(key, 'invoice.create', dto, actor.id, async (tx) => {
      const c = await this.subscriptions.ctx(tx, actor.id);
      const member = await lockMember(tx, dto.memberId);
      if (!member) throw new NotFoundAppException('Member', dto.memberId);
      const items = dto.items.map((i) => {
        const unit = toCents(i.unitPrice);
        const qty = i.quantity ?? 1;
        const disc = i.discount ? toCents(i.discount) : 0;
        if (disc > unit * qty) throw new BusinessRuleException(ErrorCodes.INVALID_DISCOUNT, 'An item discount cannot exceed its amount');
        return { description: i.description, unitPriceCents: unit, quantity: qty, discountCents: disc };
      });
      const dueDays = dto.dueDate ? Math.max(0, Math.round((toDbDate(dto.dueDate).getTime() - toDbDate(c.today).getTime()) / 86_400_000)) : c.settings['billing.invoiceDueDays'];
      let invoice = await this.ledger.createInvoice(tx, { memberId: dto.memberId, type: 'MANUAL', items, issueDate: c.today, dueDays, notes: dto.notes, actorId: actor.id });
      if (c.settings['billing.applyCreditToNewInvoices']) {
        await this.ledger.applyCredit(tx, dto.memberId, [toOpenView(invoice)], actor.id);
        invoice = await tx.invoice.findUniqueOrThrow({ where: { id: invoice.id } });
      }
      await this.audit.log(tx, { actorId: actor.id, action: 'invoice.create', entityType: 'Invoice', entityId: invoice.id, after: { memberId: dto.memberId, total: invoice.total } });
      return { invoice, balance: debtSummaryView(await this.ledger.debtSummary(tx, dto.memberId, c.today, c.settings['renewal.debtPolicy'])) };
    });
  }

  async void(id: string, reason: string, actor: AuthUser) {
    return this.prisma.tx(async (tx) => {
      const head = await tx.invoice.findUnique({ where: { id }, select: { memberId: true, subscriptionId: true, type: true } });
      if (!head) throw new NotFoundAppException('Invoice', id);
      await lockMember(tx, head.memberId);
      const before = await tx.invoice.findUniqueOrThrow({ where: { id } });
      if (before.status === 'VOID') throw new BusinessRuleException(ErrorCodes.INVOICE_NOT_VOIDABLE, 'Invoice is already void');
      const invoice = await this.subscriptions.voidInvoiceInTx(tx, id, reason, actor.id);
      // Voiding the first invoice of a pending subscription cancels that subscription.
      if (head.type === 'SUBSCRIPTION' && head.subscriptionId) {
        const sub = await tx.subscription.findUniqueOrThrow({ where: { id: head.subscriptionId } });
        if (sub.status === 'PENDING') {
          await tx.subscription.update({ where: { id: sub.id }, data: { status: 'CANCELLED', cancelledAt: new Date(), statusReason: `Invoice voided: ${reason}` } });
          await tx.subscriptionStatusChange.create({ data: { subscriptionId: sub.id, fromStatus: 'PENDING', toStatus: 'CANCELLED', reason: `Invoice voided: ${reason}`, actorId: actor.id } });
        }
      }
      await this.audit.log(tx, { actorId: actor.id, action: 'invoice.void', entityType: 'Invoice', entityId: id, before: { status: before.status, amountPaid: before.amountPaid }, after: { status: 'VOID' }, reason });
      return invoice;
    });
  }
}
