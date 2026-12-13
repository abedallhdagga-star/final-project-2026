import { Injectable } from '@nestjs/common';
import { Prisma } from '@prisma/client';
import { PrismaService, Tx, lockMember } from '../prisma/prisma.service';
import { LedgerService, debtSummaryView } from '../billing/ledger.service';
import { planRefundDeallocation } from '../billing/allocation';
import { SubscriptionService, RenewalAttempt } from '../subscriptions/subscription.service';
import { SettingsService } from '../settings/settings.service';
import { AuditService } from '../audit/audit.service';
import { IdempotencyService } from '../common/idempotency.service';
import { ClockService } from '../common/clock.service';
import { AuthUser } from '../common/decorators';
import { BusinessRuleException, ErrorCodes, NotFoundAppException } from '../common/errors';
import { centsToString, fromCents, toCents } from '../common/money';
import { zonedRange } from '../common/dates';
import { paginate, skipTake } from '../common/dto/pagination.dto';
import { PaymentQueryDto, RecordPaymentDto, RefundDto } from './payments.dto';

/**
 * Central payment workflow. Every command runs in one transaction holding the
 * member lock; it is idempotent when an Idempotency-Key is given.
 *
 * Record payment:
 *  1. receive & validate (amount > 0, active method, member exists);
 *  2. identify the member's open invoices;
 *  3. allocate (explicit allocations first, then the configured automatic order);
 *  4. if a subscription to renew was named, renew it from the remaining credit when
 *     no blocking debt remains and the credit covers the renewal amount;
 *  5. re-evaluate renewals (paid renewal invoices are applied, auto-renew);
 *  6. commit everything atomically and return a full transaction result.
 */
@Injectable()
export class PaymentService {
  constructor(
    private readonly prisma: PrismaService,
    private readonly ledger: LedgerService,
    private readonly subscriptions: SubscriptionService,
    private readonly settings: SettingsService,
    private readonly audit: AuditService,
    private readonly idempotency: IdempotencyService,
    private readonly clock: ClockService,
  ) {}

  async record(dto: RecordPaymentDto, actor: AuthUser, headerKey?: string) {
    const key = headerKey ?? dto.idempotencyKey;
    const { idempotencyKey: _ignored, ...payload } = dto;
    return this.idempotency.run(key, 'payment.record', payload, actor.id, async (tx) => {
      const c = await this.subscriptions.ctx(tx, actor.id);
      const member = await lockMember(tx, dto.memberId);
      if (!member) throw new NotFoundAppException('Member', dto.memberId);
      const amountCents = toCents(dto.amount);
      const payment = await this.ledger.createPayment(tx, {
        memberId: dto.memberId,
        amountCents,
        methodCode: dto.method,
        paidAt: dto.paidAt ? new Date(dto.paidAt) : this.clock.now(),
        reference: dto.reference,
        notes: dto.notes,
        idempotencyKey: key ?? null,
        actorId: actor.id,
      });

      if (dto.allocations?.length) await this.applyExplicitAllocations(tx, dto, payment.id, amountCents, actor.id);
      if (!dto.allocations?.length || dto.autoAllocateRemainder !== false) {
        await this.subscriptions.settleOpenInvoices(c, dto.memberId);
      }

      let renewal: RenewalAttempt | null = null;
      if (dto.renewSubscriptionId) {
        const sub = await tx.subscription.findUnique({ where: { id: dto.renewSubscriptionId }, select: { memberId: true } });
        if (!sub || sub.memberId !== dto.memberId) throw new NotFoundAppException('Subscription', dto.renewSubscriptionId);
        renewal = await this.subscriptions.tryRenewWithCredit(c, dto.renewSubscriptionId, payment.id);
      }
      const reevaluation = await this.subscriptions.reevaluate(c, dto.memberId, payment.id);
      if (renewal?.reason === 'ALREADY_PENDING' && reevaluation.applied.some((r) => (r as { invoiceId: string }).invoiceId === renewal!.invoiceId)) {
        renewal = { processed: true, invoiceId: renewal.invoiceId, renewal: reevaluation.applied.find((r) => (r as { invoiceId: string }).invoiceId === renewal!.invoiceId) };
      } else if (renewal?.reason === 'ALREADY_PENDING') {
        const blocked = reevaluation.blocked.find((b) => b.invoiceId === renewal!.invoiceId);
        renewal = { ...renewal, reason: blocked ? 'DEBT' : 'INSUFFICIENT_FUNDS', message: blocked ? 'Previous debts must be fully paid before renewal' : 'The renewal invoice is not fully paid yet' };
      }

      const allocations = await tx.paymentAllocation.findMany({
        where: { paymentId: payment.id },
        include: { invoice: { select: { invoiceNumber: true, type: true, status: true, subscriptionId: true } } },
        orderBy: { createdAt: 'asc' },
      });
      const unallocated = await this.ledger.paymentUnallocatedCents(tx, payment.id);
      await this.audit.log(tx, {
        actorId: actor.id, action: 'payment.record', entityType: 'Payment', entityId: payment.id,
        after: { memberId: dto.memberId, amount: dto.amount, method: dto.method, allocations: allocations.map((a) => ({ invoiceId: a.invoiceId, amount: a.amount })), renewal: renewal?.processed ?? null },
      });
      return {
        payment,
        allocations,
        unallocatedAmount: centsToString(unallocated),
        renewal,
        renewalsApplied: reevaluation.applied,
        balance: debtSummaryView(await this.ledger.debtSummary(tx, dto.memberId, c.today, c.settings['renewal.debtPolicy'])),
      };
    });
  }

  private async applyExplicitAllocations(tx: Tx, dto: RecordPaymentDto, paymentId: string, amountCents: number, actorId: string) {
    const seen = new Set<string>();
    let total = 0;
    const planned: { paymentId: string; invoiceId: string; cents: number }[] = [];
    for (const a of dto.allocations!) {
      if (seen.has(a.invoiceId)) throw new BusinessRuleException(ErrorCodes.ALLOCATION_INVALID, 'Each invoice may appear only once');
      seen.add(a.invoiceId);
      const inv = await tx.invoice.findUnique({ where: { id: a.invoiceId } });
      if (!inv || inv.memberId !== dto.memberId) throw new BusinessRuleException(ErrorCodes.ALLOCATION_INVALID, 'Invoice does not belong to this member', { invoiceId: a.invoiceId });
      if (inv.status !== 'ISSUED' && inv.status !== 'PARTIALLY_PAID') throw new BusinessRuleException(ErrorCodes.ALLOCATION_INVALID, 'Invoice is not open', { invoiceId: a.invoiceId });
      const cents = toCents(a.amount);
      const outstanding = toCents(inv.total) - toCents(inv.amountPaid);
      if (cents <= 0 || cents > outstanding) {
        throw new BusinessRuleException(ErrorCodes.ALLOCATION_INVALID, 'Allocation exceeds the invoice balance', { invoiceId: a.invoiceId, outstanding: centsToString(outstanding) });
      }
      total += cents;
      planned.push({ paymentId, invoiceId: a.invoiceId, cents });
    }
    if (total > amountCents) throw new BusinessRuleException(ErrorCodes.ALLOCATION_INVALID, 'Allocations exceed the payment amount');
    await this.ledger.insertAllocations(tx, planned, actorId);
  }

  /** Refund part or all of a payment. Unallocated money is returned first, then the newest allocations. */
  async refund(paymentId: string, dto: RefundDto, actor: AuthUser, key?: string) {
    return this.idempotency.run(key, `payment.refund:${paymentId}`, dto, actor.id, async (tx) => {
      const c = await this.subscriptions.ctx(tx, actor.id);
      const head = await tx.payment.findUnique({ where: { id: paymentId }, select: { memberId: true } });
      if (!head) throw new NotFoundAppException('Payment', paymentId);
      await lockMember(tx, head.memberId);
      const p = await tx.payment.findUniqueOrThrow({ where: { id: paymentId }, include: { method: true } });
      if (p.kind !== 'PAYMENT' || p.status !== 'COMPLETED') {
        throw new BusinessRuleException(ErrorCodes.PAYMENT_NOT_REFUNDABLE, 'Only completed payments can be refunded');
      }
      const refundedAgg = await tx.refund.aggregate({ where: { paymentId }, _sum: { amount: true } });
      const refundable = toCents(p.amount) - toCents(refundedAgg._sum.amount ?? 0);
      const cents = toCents(dto.amount);
      if (cents <= 0 || cents > refundable) {
        throw new BusinessRuleException(ErrorCodes.REFUND_EXCEEDS_PAYMENT, 'The refund exceeds the refundable amount of this payment', { refundable: centsToString(refundable) });
      }
      const methodCode = dto.method ?? p.method.code;
      const method = await tx.paymentMethod.findUnique({ where: { code: methodCode } });
      if (!method || !method.isActive) throw new BusinessRuleException(ErrorCodes.PAYMENT_METHOD_INVALID, `Payment method ${methodCode} is not available`);

      const unallocated = await this.ledger.paymentUnallocatedCents(tx, paymentId);
      const rows = await tx.$queryRaw<{ invoice_id: string; net: Prisma.Decimal; last_at: Date }[]>`
        SELECT invoice_id, SUM(amount) AS net, MAX(created_at) AS last_at
          FROM payment_allocations WHERE payment_id = ${paymentId}::uuid
         GROUP BY invoice_id HAVING SUM(amount) > 0 ORDER BY MAX(created_at) DESC, invoice_id`;
      const plan = planRefundDeallocation(cents, unallocated, rows.map((r) => ({ invoiceId: r.invoice_id, netCents: toCents(r.net) })));

      const refund = await tx.refund.create({
        data: { paymentId, memberId: p.memberId, amount: fromCents(cents), methodId: method.id, reason: dto.reason, refundedById: actor.id, refundedAt: this.clock.now(), idempotencyKey: key ?? null },
        include: { method: true },
      });
      await this.ledger.insertAllocations(tx, plan.deallocations.map((d) => ({ paymentId, invoiceId: d.invoiceId, cents: d.cents })), actor.id, 'REFUND', refund.id);
      await this.audit.log(tx, {
        actorId: actor.id, action: 'payment.refund', entityType: 'Payment', entityId: paymentId,
        after: { refundId: refund.id, amount: dto.amount, fromUnallocated: centsToString(plan.fromUnallocated), reopenedInvoices: plan.deallocations.map((d) => ({ invoiceId: d.invoiceId, amount: centsToString(d.cents) })) },
        reason: dto.reason,
      });
      return {
        refund,
        fromUnallocated: centsToString(plan.fromUnallocated),
        reopenedInvoices: plan.deallocations.map((d) => ({ invoiceId: d.invoiceId, amount: centsToString(d.cents) })),
        balance: debtSummaryView(await this.ledger.debtSummary(tx, p.memberId, c.today, c.settings['renewal.debtPolicy'])),
      };
    });
  }

  /** Corrects a wrongly recorded payment with a reversal entry; nothing is deleted. */
  async reverse(paymentId: string, reason: string, actor: AuthUser, key?: string) {
    return this.idempotency.run(key, `payment.reverse:${paymentId}`, { reason }, actor.id, async (tx) => {
      const c = await this.subscriptions.ctx(tx, actor.id);
      const head = await tx.payment.findUnique({ where: { id: paymentId }, select: { memberId: true } });
      if (!head) throw new NotFoundAppException('Payment', paymentId);
      await lockMember(tx, head.memberId);
      const p = await tx.payment.findUniqueOrThrow({ where: { id: paymentId } });
      if (p.kind !== 'PAYMENT' || p.status !== 'COMPLETED') throw new BusinessRuleException(ErrorCodes.PAYMENT_NOT_REVERSIBLE, 'This payment cannot be reversed');
      if (await tx.refund.count({ where: { paymentId } })) {
        throw new BusinessRuleException(ErrorCodes.PAYMENT_NOT_REVERSIBLE, 'A payment with refunds cannot be reversed; refund the remaining amount instead');
      }
      const reversal = await tx.payment.create({
        data: { kind: 'REVERSAL', memberId: p.memberId, amount: p.amount.negated(), methodId: p.methodId, paidAt: this.clock.now(), reversesPaymentId: p.id, notes: reason, recordedById: actor.id },
      });
      const nets = await tx.paymentAllocation.groupBy({ by: ['invoiceId'], where: { paymentId }, _sum: { amount: true } });
      await this.ledger.insertAllocations(
        tx,
        nets.filter((n) => toCents(n._sum.amount ?? 0) > 0).map((n) => ({ paymentId, invoiceId: n.invoiceId, cents: toCents(n._sum.amount!) })),
        actor.id,
        'REVERSAL',
      );
      await tx.payment.update({ where: { id: paymentId }, data: { status: 'REVERSED' } });
      await this.audit.log(tx, { actorId: actor.id, action: 'payment.reverse', entityType: 'Payment', entityId: paymentId, after: { reversalId: reversal.id, reopenedInvoices: nets.map((n) => n.invoiceId) }, reason });
      return {
        reversal,
        balance: debtSummaryView(await this.ledger.debtSummary(tx, p.memberId, c.today, c.settings['renewal.debtPolicy'])),
      };
    });
  }

  async list(q: PaymentQueryDto) {
    const tz = await this.settings.get('business.timezone');
    const where: Prisma.PaymentWhereInput = {
      memberId: q.memberId,
      kind: q.kind,
      method: q.method ? { code: q.method } : undefined,
      paidAt: q.from || q.to ? zonedRange(q.from ?? '2000-01-01', q.to ?? '2999-12-31', tz) : undefined,
      OR: q.q
        ? [
            { transactionId: { contains: q.q, mode: 'insensitive' } },
            { reference: { contains: q.q, mode: 'insensitive' } },
            { member: { fullName: { contains: q.q, mode: 'insensitive' } } },
            { member: { memberCode: { contains: q.q, mode: 'insensitive' } } },
          ]
        : undefined,
    };
    const sortField = q.sortBy && ['paidAt', 'amount', 'createdAt'].includes(q.sortBy) ? q.sortBy : 'paidAt';
    const [rows, total, sum] = await Promise.all([
      this.prisma.payment.findMany({
        where,
        include: { member: { select: { id: true, fullName: true, memberCode: true } }, method: true, refunds: { select: { amount: true } } },
        orderBy: { [sortField]: q.sortOrder },
        ...skipTake(q),
      }),
      this.prisma.payment.count({ where }),
      this.prisma.payment.aggregate({ where, _sum: { amount: true } }),
    ]);
    const users = await this.userNames(rows.map((r) => r.recordedById));
    return {
      ...paginate(
        rows.map(({ refunds, ...r }) => ({
          ...r,
          recordedByName: users.get(r.recordedById) ?? null,
          refundedAmount: centsToString(refunds.reduce((s, x) => s + toCents(x.amount), 0)),
        })),
        total,
        q,
      ),
      totals: { amount: centsToString(toCents(sum._sum.amount ?? 0)) },
    };
  }

  async get(id: string) {
    const p = await this.prisma.payment.findUnique({
      where: { id },
      include: {
        member: { select: { id: true, fullName: true, memberCode: true, phone: true, email: true } },
        method: true,
        allocations: { include: { invoice: { select: { id: true, invoiceNumber: true, type: true, status: true, total: true } } }, orderBy: { createdAt: 'asc' } },
        refunds: { include: { method: true }, orderBy: { refundedAt: 'asc' } },
        reversedBy: true,
        reversesPayment: { select: { id: true, transactionId: true } },
      },
    });
    if (!p) throw new NotFoundAppException('Payment', id);
    const unallocated = p.kind === 'PAYMENT' && p.status === 'COMPLETED' ? await this.ledger.paymentUnallocatedCents(this.prisma, id) : 0;
    const refunded = p.refunds.reduce((s, r) => s + toCents(r.amount), 0);
    const users = await this.userNames([p.recordedById, ...p.refunds.map((r) => r.refundedById)]);
    return {
      ...p,
      recordedByName: users.get(p.recordedById) ?? null,
      refunds: p.refunds.map((r) => ({ ...r, refundedByName: users.get(r.refundedById) ?? null })),
      refundedAmount: centsToString(refunded),
      refundableAmount: centsToString(p.kind === 'PAYMENT' && p.status === 'COMPLETED' ? toCents(p.amount) - refunded : 0),
      unallocatedAmount: centsToString(unallocated),
    };
  }

  async receipt(id: string) {
    const p = await this.get(id);
    const settings = await this.settings.getAll();
    return {
      business: { name: settings['business.name'], currency: settings['business.currency'], timezone: settings['business.timezone'] },
      receiptNumber: p.transactionId,
      payment: p,
      generatedAt: new Date().toISOString(),
    };
  }

  private async userNames(ids: string[]) {
    const unique = [...new Set(ids.filter(Boolean))];
    const users = await this.prisma.user.findMany({ where: { id: { in: unique } }, select: { id: true, fullName: true } });
    return new Map(users.map((u) => [u.id, u.fullName]));
  }
}
