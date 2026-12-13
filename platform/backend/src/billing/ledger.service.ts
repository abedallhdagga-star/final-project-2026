import { Injectable } from '@nestjs/common';
import { AllocationSource, DurationUnit, Invoice, InvoiceType, Prisma } from '@prisma/client';
import { PrismaService, Tx } from '../prisma/prisma.service';
import { BusinessRuleException, ErrorCodes } from '../common/errors';
import { Cents, centsToString, fromCents, toCents } from '../common/money';
import { addDays, DateOnly, fromDbDate, toDbDate } from '../common/dates';
import {
  AllocationStrategy, CreditSource, DebtPolicy, InvoiceForAllocation, PlannedAllocation,
  invoiceStatusFor, isBlockingDebt, orderInvoices, planAllocation,
} from './allocation';

export interface OpenInvoiceView extends InvoiceForAllocation {
  invoiceNumber: string;
  type: InvoiceType;
  subscriptionId: string | null;
  totalCents: Cents;
  paidCents: Cents;
}

export interface DebtSummary {
  outstandingCents: Cents;
  overdueCents: Cents;
  creditCents: Cents;
  openInvoices: OpenInvoiceView[];
  blockingInvoices: OpenInvoiceView[];
}

export interface NewInvoiceItem {
  description: string;
  unitPriceCents: Cents;
  quantity?: number;
  discountCents?: Cents;
}

/**
 * Low-level double-entry style ledger used by SubscriptionService and PaymentService.
 * Every method expects to run inside a transaction that already holds the member lock
 * (see lockMember), so balances read here cannot change underneath the caller.
 */
@Injectable()
export class LedgerService {
  constructor(private readonly prisma: PrismaService) {}

  /** Inserts a PAYMENT row after validating the method. Caller holds the member lock. */
  async createPayment(
    tx: Tx,
    input: { memberId: string; amountCents: Cents; methodCode: string; paidAt?: Date; reference?: string | null; notes?: string | null; idempotencyKey?: string | null; actorId: string },
  ) {
    if (!Number.isSafeInteger(input.amountCents) || input.amountCents <= 0) {
      throw new BusinessRuleException(ErrorCodes.VALIDATION_FAILED, 'Payment amount must be greater than zero');
    }
    const method = await tx.paymentMethod.findUnique({ where: { code: input.methodCode } });
    if (!method || !method.isActive) {
      throw new BusinessRuleException(ErrorCodes.PAYMENT_METHOD_INVALID, `Payment method ${input.methodCode} is not available`);
    }
    return tx.payment.create({
      data: {
        memberId: input.memberId,
        amount: fromCents(input.amountCents),
        methodId: method.id,
        paidAt: input.paidAt ?? new Date(),
        reference: input.reference ?? null,
        notes: input.notes ?? null,
        idempotencyKey: input.idempotencyKey ?? null,
        recordedById: input.actorId,
      },
      include: { method: true },
    });
  }

  async openInvoices(db: Tx | PrismaService, memberId: string): Promise<OpenInvoiceView[]> {
    const rows = await db.invoice.findMany({
      where: { memberId, status: { in: ['ISSUED', 'PARTIALLY_PAID'] } },
      orderBy: [{ dueDate: 'asc' }, { createdAt: 'asc' }],
    });
    return rows.map(toOpenView);
  }

  /** Payments of the member that still have unallocated, unrefunded money, oldest first. */
  async creditSources(db: Tx | PrismaService, memberId: string): Promise<(CreditSource & { paidAt: Date })[]> {
    const rows = await db.$queryRaw<{ id: string; paid_at: Date; available: Prisma.Decimal }[]>`
      SELECT p.id, p.paid_at,
             p.amount - COALESCE((SELECT SUM(a.amount) FROM payment_allocations a WHERE a.payment_id = p.id), 0)
                      - COALESCE((SELECT SUM(r.amount) FROM refunds r WHERE r.payment_id = p.id), 0) AS available
      FROM payments p
      WHERE p.member_id = ${memberId}::uuid AND p.kind = 'PAYMENT' AND p.status = 'COMPLETED'
      ORDER BY p.paid_at ASC, p.created_at ASC, p.id ASC`;
    return rows
      .map((r) => ({ paymentId: r.id, paidAt: r.paid_at, availableCents: toCents(r.available) }))
      .filter((r) => r.availableCents > 0);
  }

  async paymentUnallocatedCents(db: Tx | PrismaService, paymentId: string): Promise<Cents> {
    const rows = await db.$queryRaw<{ available: Prisma.Decimal }[]>`
      SELECT p.amount - COALESCE((SELECT SUM(a.amount) FROM payment_allocations a WHERE a.payment_id = p.id), 0)
                      - COALESCE((SELECT SUM(r.amount) FROM refunds r WHERE r.payment_id = p.id), 0) AS available
      FROM payments p WHERE p.id = ${paymentId}::uuid`;
    return rows.length ? toCents(rows[0].available) : 0;
  }

  async debtSummary(db: Tx | PrismaService, memberId: string, today: DateOnly, policy: DebtPolicy, excludeInvoiceIds: string[] = []): Promise<DebtSummary> {
    const [open, credit] = await Promise.all([this.openInvoices(db, memberId), this.creditSources(db, memberId)]);
    const considered = open.filter((i) => !excludeInvoiceIds.includes(i.id));
    return {
      outstandingCents: open.reduce((s, i) => s + i.outstandingCents, 0),
      overdueCents: open.filter((i) => i.dueDate < today).reduce((s, i) => s + i.outstandingCents, 0),
      creditCents: credit.reduce((s, c) => s + c.availableCents, 0),
      openInvoices: open,
      blockingInvoices: considered.filter((i) => isBlockingDebt(i, policy, today)),
    };
  }

  async createInvoice(
    tx: Tx,
    input: {
      memberId: string;
      subscriptionId?: string | null;
      planId?: string | null;
      duration?: { unit: DurationUnit; value: number; freezeDays: number; freezeCount: number } | null;
      type: InvoiceType;
      items: NewInvoiceItem[];
      issueDate: DateOnly;
      dueDays: number;
      notes?: string | null;
      actorId?: string | null;
    },
  ): Promise<Invoice> {
    if (!input.items.length) throw new Error('An invoice needs at least one item');
    let subtotal = 0;
    let discount = 0;
    for (const it of input.items) {
      const qty = it.quantity ?? 1;
      subtotal += it.unitPriceCents * qty;
      discount += it.discountCents ?? 0;
    }
    const total = subtotal - discount;
    if (total < 0) throw new Error('Invoice total cannot be negative');
    return tx.invoice.create({
      data: {
        memberId: input.memberId,
        subscriptionId: input.subscriptionId ?? null,
        planId: input.planId ?? null,
        durationUnit: input.duration?.unit ?? null,
        durationValue: input.duration?.value ?? null,
        freezeDays: input.duration?.freezeDays ?? null,
        freezeCount: input.duration?.freezeCount ?? null,
        type: input.type,
        status: total === 0 ? 'PAID' : 'ISSUED',
        issueDate: toDbDate(input.issueDate),
        dueDate: toDbDate(addDays(input.issueDate, input.dueDays)),
        subtotal: fromCents(subtotal),
        discount: fromCents(discount),
        total: fromCents(total),
        amountPaid: fromCents(0),
        notes: input.notes ?? null,
        createdById: input.actorId ?? null,
        items: {
          create: input.items.map((it) => {
            const qty = it.quantity ?? 1;
            const d = it.discountCents ?? 0;
            return {
              description: it.description.slice(0, 255),
              quantity: qty,
              unitPrice: fromCents(it.unitPriceCents),
              discount: fromCents(d),
              lineTotal: fromCents(it.unitPriceCents * qty - d),
            };
          }),
        },
      },
    });
  }

  /** Recomputes amount_paid and status from the allocation rows (the source of truth). */
  async recalcInvoice(tx: Tx, invoiceId: string): Promise<Invoice> {
    const inv = await tx.invoice.findUniqueOrThrow({ where: { id: invoiceId } });
    const agg = await tx.paymentAllocation.aggregate({ where: { invoiceId }, _sum: { amount: true } });
    const paid = toCents(agg._sum.amount ?? 0);
    if (inv.status === 'VOID') {
      return tx.invoice.update({ where: { id: invoiceId }, data: { amountPaid: fromCents(paid) } });
    }
    const status = invoiceStatusFor(toCents(inv.total), paid);
    return tx.invoice.update({ where: { id: invoiceId }, data: { amountPaid: fromCents(paid), status } });
  }

  async insertAllocations(tx: Tx, planned: PlannedAllocation[], actorId: string | null, source: AllocationSource = 'PAYMENT', refundId?: string) {
    const touched = new Set<string>();
    for (const a of planned) {
      if (a.cents === 0) continue;
      await tx.paymentAllocation.create({
        data: {
          paymentId: a.paymentId,
          invoiceId: a.invoiceId,
          amount: fromCents(source === 'PAYMENT' ? a.cents : -Math.abs(a.cents)),
          source,
          refundId: refundId ?? null,
          createdById: actorId,
        },
      });
      touched.add(a.invoiceId);
    }
    for (const id of touched) await this.recalcInvoice(tx, id);
    return planned.filter((a) => a.cents !== 0);
  }

  /**
   * Applies the member's available credit (optionally only from given payments) to
   * the given invoices, in the given order.
   */
  async applyCredit(
    tx: Tx,
    memberId: string,
    invoices: { id: string; outstandingCents: Cents }[],
    actorId: string | null,
    opts: { onlyPaymentIds?: string[] } = {},
  ): Promise<PlannedAllocation[]> {
    let sources = await this.creditSources(tx, memberId);
    if (opts.onlyPaymentIds) sources = sources.filter((s) => opts.onlyPaymentIds!.includes(s.paymentId));
    const planned = planAllocation(sources, invoices.filter((i) => i.outstandingCents > 0));
    return this.insertAllocations(tx, planned, actorId);
  }

  ordered(invoices: OpenInvoiceView[], strategy: AllocationStrategy) {
    return orderInvoices(invoices, strategy);
  }
}

export function toOpenView(inv: Invoice): OpenInvoiceView {
  const totalCents = toCents(inv.total);
  const paidCents = toCents(inv.amountPaid);
  return {
    id: inv.id,
    invoiceNumber: inv.invoiceNumber,
    type: inv.type,
    subscriptionId: inv.subscriptionId,
    issueDate: fromDbDate(inv.issueDate),
    dueDate: fromDbDate(inv.dueDate),
    createdAt: inv.createdAt,
    totalCents,
    paidCents,
    outstandingCents: totalCents - paidCents,
  };
}

export function debtSummaryView(s: DebtSummary) {
  const inv = (i: OpenInvoiceView) => ({
    id: i.id, invoiceNumber: i.invoiceNumber, type: i.type, subscriptionId: i.subscriptionId,
    issueDate: i.issueDate, dueDate: i.dueDate,
    total: centsToString(i.totalCents), paid: centsToString(i.paidCents), outstanding: centsToString(i.outstandingCents),
  });
  return {
    outstanding: centsToString(s.outstandingCents),
    overdue: centsToString(s.overdueCents),
    credit: centsToString(s.creditCents),
    netBalance: centsToString(s.outstandingCents - s.creditCents),
    hasDebt: s.outstandingCents > 0,
    renewalBlocked: s.blockingInvoices.length > 0,
    openInvoices: s.openInvoices.map(inv),
    blockingInvoices: s.blockingInvoices.map(inv),
  };
}
