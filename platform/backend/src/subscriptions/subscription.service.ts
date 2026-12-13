import { Injectable } from '@nestjs/common';
import { Invoice, Prisma, RenewalType, Subscription, SubscriptionPlan, SubscriptionStatus } from '@prisma/client';
import { PrismaService, Tx, lockMember } from '../prisma/prisma.service';
import { LedgerService, debtSummaryView, toOpenView } from '../billing/ledger.service';
import { SettingsService } from '../settings/settings.service';
import { Settings } from '../settings/settings.defaults';
import { AuditService } from '../audit/audit.service';
import { IdempotencyService } from '../common/idempotency.service';
import { ClockService } from '../common/clock.service';
import { AuthUser } from '../common/decorators';
import { Permissions } from '../common/permissions';
import {
  BusinessRuleException, ConflictAppException, ErrorCodes, ForbiddenAppException, NotFoundAppException,
} from '../common/errors';
import { Cents, centsToString, fromCents, toCents } from '../common/money';
import {
  DateOnly, addDays, daysInclusive, diffDays, fromDbDate, isDateOnly, maxDate, periodEnd, rangesOverlap, toDbDate, todayIn,
} from '../common/dates';
import { paginate, skipTake } from '../common/dto/pagination.dto';
import { CreateSubscriptionDto, FreezeDto, InlinePaymentDto, RenewSubscriptionDto, SubscriptionQueryDto } from './subscriptions.dto';

/** Statuses that hold (or will hold) a period of access. Used for overlap checks. */
const LIVE_STATUSES: SubscriptionStatus[] = ['PENDING', 'ACTIVE', 'FROZEN'];
/** Statuses whose period may be extended by a paid renewal invoice. */
const EXTENDABLE: SubscriptionStatus[] = ['PENDING', 'ACTIVE', 'FROZEN', 'EXPIRED'];

interface Ctx {
  tx: Tx;
  settings: Settings;
  today: DateOnly;
  actorId: string | null;
}

export interface RenewalAttempt {
  processed: boolean;
  reason?: 'DEBT' | 'INSUFFICIENT_FUNDS' | 'NOT_RENEWABLE' | 'PLAN_INACTIVE' | 'ALREADY_PENDING';
  message?: string;
  renewal?: unknown;
  invoiceId?: string;
}

/**
 * Central place for every subscription rule: creation, activation, renewal,
 * freezing, status changes and lifecycle processing. All writes run in one
 * transaction that first locks the member row, so payments, renewals and jobs
 * touching the same member are serialised.
 */
@Injectable()
export class SubscriptionService {
  constructor(
    private readonly prisma: PrismaService,
    private readonly ledger: LedgerService,
    private readonly settingsService: SettingsService,
    private readonly audit: AuditService,
    private readonly idempotency: IdempotencyService,
    private readonly clock: ClockService,
  ) {}

  // ───────────────────────────── Queries ─────────────────────────────

  async list(q: SubscriptionQueryDto) {
    const where: Prisma.SubscriptionWhereInput = {
      status: q.status,
      memberId: q.memberId,
      planId: q.planId,
      endDate: q.endingBefore || q.endingAfter
        ? { lte: q.endingBefore ? toDbDate(q.endingBefore) : undefined, gte: q.endingAfter ? toDbDate(q.endingAfter) : undefined }
        : undefined,
      member: q.q
        ? { OR: [{ fullName: { contains: q.q, mode: 'insensitive' } }, { memberCode: { contains: q.q, mode: 'insensitive' } }, { phone: { contains: q.q.replace(/\D/g, '') || q.q } }] }
        : undefined,
    };
    const sortField = q.sortBy && ['createdAt', 'endDate', 'startDate'].includes(q.sortBy) ? q.sortBy : 'createdAt';
    const [rows, total] = await Promise.all([
      this.prisma.subscription.findMany({
        where,
        include: { member: { select: { id: true, fullName: true, memberCode: true, phone: true } }, plan: { select: { id: true, name: true } } },
        orderBy: { [sortField]: q.sortOrder },
        ...skipTake(q),
      }),
      this.prisma.subscription.count({ where }),
    ]);
    const balances = await this.balances(rows.map((r) => r.id));
    return paginate(rows.map((r) => this.view(r, balances.get(r.id))), total, q);
  }

  async get(id: string) {
    const sub = await this.prisma.subscription.findUnique({
      where: { id },
      include: {
        member: { select: { id: true, fullName: true, memberCode: true, phone: true, email: true, status: true } },
        plan: true,
        freezes: { orderBy: { startDate: 'desc' } },
      },
    });
    if (!sub) throw new NotFoundAppException('Subscription', id);
    const balances = await this.balances([id]);
    const today = await this.settingsService.today();
    const reserved = sub.freezes.filter((f) => f.status === 'SCHEDULED' || f.status === 'ACTIVE').reduce((s, f) => s + daysInclusive(fromDbDate(f.startDate), fromDbDate(f.endDate)), 0);
    return {
      ...this.view(sub, balances.get(id)),
      freezes: sub.freezes,
      freezeAllowance: {
        maxDays: sub.maxFreezeDays,
        usedDays: sub.frozenDaysUsed,
        reservedDays: reserved,
        remainingDays: Math.max(0, sub.maxFreezeDays - sub.frozenDaysUsed - reserved),
        maxCount: sub.maxFreezeCount,
        usedCount: sub.freezeCount,
      },
      daysRemaining: sub.endDate && sub.status !== 'CANCELLED' ? Math.max(0, diffDays(today, fromDbDate(sub.endDate)) + 1) : 0,
    };
  }

  async history(id: string) {
    const sub = await this.prisma.subscription.findUnique({ where: { id }, select: { id: true } });
    if (!sub) throw new NotFoundAppException('Subscription', id);
    const [renewals, freezes, statusChanges, invoices] = await Promise.all([
      this.prisma.renewalHistory.findMany({ where: { subscriptionId: id }, orderBy: { createdAt: 'desc' }, include: { invoice: { select: { invoiceNumber: true } } } }),
      this.prisma.subscriptionFreeze.findMany({ where: { subscriptionId: id }, orderBy: { createdAt: 'desc' } }),
      this.prisma.subscriptionStatusChange.findMany({ where: { subscriptionId: id }, orderBy: { createdAt: 'desc' } }),
      this.prisma.invoice.findMany({ where: { subscriptionId: id }, orderBy: { createdAt: 'desc' } }),
    ]);
    return { renewals, freezes, statusChanges, invoices };
  }

  /** Paid / outstanding per subscription, from its invoices (never stored twice). */
  private async balances(ids: string[]) {
    const map = new Map<string, { billed: Cents; paid: Cents }>();
    if (!ids.length) return map;
    const rows = await this.prisma.invoice.groupBy({
      by: ['subscriptionId'],
      where: { subscriptionId: { in: ids }, status: { not: 'VOID' } },
      _sum: { total: true, amountPaid: true },
    });
    for (const r of rows) {
      if (r.subscriptionId) map.set(r.subscriptionId, { billed: toCents(r._sum.total ?? 0), paid: toCents(r._sum.amountPaid ?? 0) });
    }
    return map;
  }

  private view<T extends Subscription>(s: T, bal?: { billed: Cents; paid: Cents }) {
    const billed = bal?.billed ?? 0;
    const paid = bal?.paid ?? 0;
    return {
      ...s,
      plannedStartDate: fromDbDate(s.plannedStartDate),
      startDate: fromDbDate(s.startDate),
      endDate: fromDbDate(s.endDate),
      totalBilled: centsToString(billed),
      amountPaid: centsToString(paid),
      outstandingBalance: centsToString(billed - paid),
    };
  }

  // ───────────────────────────── Create ─────────────────────────────

  async create(dto: CreateSubscriptionDto, actor: AuthUser, idempotencyKey?: string) {
    this.assertOverrideAllowed(dto.override, actor);
    return this.idempotency.run(idempotencyKey, 'subscription.create', dto, actor.id, async (tx) => {
      const c = await this.ctx(tx, actor.id);
      const bypassed: string[] = [];
      const member = await lockMember(tx, dto.memberId);
      if (!member) throw new NotFoundAppException('Member', dto.memberId);
      if (member.deleted_at || member.status !== 'ACTIVE') {
        throw new BusinessRuleException(ErrorCodes.MEMBER_INACTIVE, 'Inactive members cannot get new subscriptions');
      }
      const plan = await tx.subscriptionPlan.findUnique({ where: { id: dto.planId } });
      if (!plan || plan.status !== 'ACTIVE') throw new BusinessRuleException(ErrorCodes.PLAN_INACTIVE, 'This plan is not available for sale');
      const priceC = toCents(plan.price);
      const discountC = dto.discount ? toCents(dto.discount) : 0;
      if (discountC > priceC) throw new BusinessRuleException(ErrorCodes.INVALID_DISCOUNT, 'Discount cannot exceed the plan price');

      const plannedStart = dto.startDate ?? c.today;
      if (!isDateOnly(plannedStart)) throw new BusinessRuleException(ErrorCodes.VALIDATION_FAILED, 'Invalid start date');
      if (plannedStart < c.today) {
        if (!dto.override) throw new BusinessRuleException(ErrorCodes.START_DATE_IN_PAST, 'The start date cannot be in the past');
        bypassed.push('BACKDATED_START');
      }
      const plannedEnd = periodEnd(plannedStart, plan.durationUnit, plan.durationValue);
      if (!c.settings['subscriptions.allowOverlap']) {
        const conflicts = await this.overlapping(tx, dto.memberId, plannedStart, plannedEnd);
        if (conflicts.length) {
          if (!dto.override) {
            const nextStart = addDays(conflicts.map((x) => x.end).reduce((a, b) => (a > b ? a : b)), 1);
            throw new ConflictAppException(ErrorCodes.SUBSCRIPTION_OVERLAP, 'The member already has a subscription covering these dates', {
              conflicts, nextAvailableStart: nextStart,
            });
          }
          bypassed.push('OVERLAP');
        }
      }

      const payment = dto.payment ? await this.createInlinePayment(tx, dto.memberId, dto.payment, actor.id) : null;
      await this.settleOpenInvoices(c, dto.memberId);
      const debt = await this.ledger.debtSummary(tx, dto.memberId, c.today, c.settings['renewal.debtPolicy']);
      if (debt.blockingInvoices.length) {
        if (!dto.override) throw this.debtBlocked(debt, priceC - discountC);
        bypassed.push('OUTSTANDING_DEBT');
      }

      const sub = await tx.subscription.create({
        data: {
          memberId: dto.memberId,
          planId: plan.id,
          status: 'PENDING',
          plannedStartDate: toDbDate(plannedStart),
          price: plan.price,
          discount: fromCents(discountC),
          durationUnit: plan.durationUnit,
          durationValue: plan.durationValue,
          maxFreezeDays: plan.maxFreezeDays,
          maxFreezeCount: plan.maxFreezeCount,
          gracePeriodDays: plan.gracePeriodDays,
          autoRenew: dto.autoRenew ?? false,
          createdById: actor.id,
        },
      });
      await this.logStatus(tx, sub.id, null, 'PENDING', 'Created', actor.id);

      let invoice = await this.ledger.createInvoice(tx, {
        memberId: dto.memberId,
        subscriptionId: sub.id,
        planId: plan.id,
        duration: { unit: plan.durationUnit, value: plan.durationValue, freezeDays: 0, freezeCount: 0 },
        type: 'SUBSCRIPTION',
        items: [{ description: `${plan.name} — ${plan.durationValue} ${plan.durationUnit}`, unitPriceCents: priceC, discountCents: discountC }],
        issueDate: c.today,
        dueDays: c.settings['billing.invoiceDueDays'],
        actorId: actor.id,
      });
      if (payment || c.settings['billing.applyCreditToNewInvoices']) {
        await this.ledger.applyCredit(tx, dto.memberId, [toOpenView(invoice)], actor.id);
        invoice = await tx.invoice.findUniqueOrThrow({ where: { id: invoice.id } });
      }

      const policy = c.settings['subscriptions.activationPolicy'];
      const paidC = toCents(invoice.amountPaid);
      let renewal = null;
      const meetsPolicy = invoice.status === 'PAID' || (policy === 'FIRST_PAYMENT' && paidC > 0) || policy === 'IMMEDIATE';
      if (meetsPolicy || (dto.activateImmediately && dto.override)) {
        if (!meetsPolicy) bypassed.push('ACTIVATION_POLICY');
        renewal = await this.applyPeriod(c, sub.id, invoice, 'INITIAL', dto.override?.reason ?? null, payment?.id ?? null);
      }

      await this.audit.log(tx, {
        actorId: actor.id,
        action: bypassed.length ? 'subscription.create_override' : 'subscription.create',
        entityType: 'Subscription',
        entityId: sub.id,
        after: { memberId: dto.memberId, planId: plan.id, plannedStart, invoiceId: invoice.id, paymentId: payment?.id, bypassed },
        reason: dto.override?.reason,
      });
      return {
        subscription: await this.reload(tx, sub.id),
        invoice: await tx.invoice.findUniqueOrThrow({ where: { id: invoice.id } }),
        payment,
        renewal,
        activated: Boolean(renewal),
        bypassed,
        balance: debtSummaryView(await this.ledger.debtSummary(tx, dto.memberId, c.today, c.settings['renewal.debtPolicy'])),
      };
    });
  }

  // ───────────────────────────── Renew ─────────────────────────────

  /**
   * Manual renewal. Workflow (all in one transaction):
   *  1. lock member, validate subscription & plan;
   *  2. record the optional payment;
   *  3. apply all available credit to previous open invoices (configured order);
   *  4. refuse if blocking debts remain (unless overridden);
   *  5. issue the renewal invoice and apply remaining credit to it;
   *  6. if fully paid → extend the subscription and record the renewal;
   *     if a payment was given but is not enough → refuse (everything rolls back);
   *     if no payment was given → the invoice stays open and the renewal is applied
   *     automatically when it is paid.
   */
  async renew(subscriptionId: string, dto: RenewSubscriptionDto, actor: AuthUser, idempotencyKey?: string) {
    this.assertOverrideAllowed(dto.override, actor);
    return this.idempotency.run(idempotencyKey, `subscription.renew:${subscriptionId}`, dto, actor.id, async (tx) => {
      const c = await this.ctx(tx, actor.id);
      const bypassed: string[] = [];
      const existing = await tx.subscription.findUnique({ where: { id: subscriptionId }, select: { memberId: true } });
      if (!existing) throw new NotFoundAppException('Subscription', subscriptionId);
      const member = await lockMember(tx, existing.memberId);
      const sub = await tx.subscription.findUniqueOrThrow({ where: { id: subscriptionId }, include: { plan: true } });
      if (!member || member.deleted_at || member.status !== 'ACTIVE') {
        throw new BusinessRuleException(ErrorCodes.MEMBER_INACTIVE, 'Inactive members cannot renew');
      }
      this.assertRenewable(sub);
      await this.assertNoPendingRenewal(tx, sub.id);
      const plan = await this.renewalPlan(tx, sub, dto.planId);
      const priceC = toCents(plan.price);
      const discountC = dto.discount ? toCents(dto.discount) : 0;
      if (discountC > priceC) throw new BusinessRuleException(ErrorCodes.INVALID_DISCOUNT, 'Discount cannot exceed the plan price');

      const payment = dto.payment ? await this.createInlinePayment(tx, sub.memberId, dto.payment, actor.id) : null;
      await this.settleOpenInvoices(c, sub.memberId);
      const debt = await this.ledger.debtSummary(tx, sub.memberId, c.today, c.settings['renewal.debtPolicy']);
      if (debt.blockingInvoices.length) {
        if (!dto.override) throw this.debtBlocked(debt, priceC - discountC);
        bypassed.push('OUTSTANDING_DEBT');
      }

      let invoice = await this.issueRenewalInvoice(c, sub, plan, discountC);
      if (payment || c.settings['billing.applyCreditToNewInvoices']) {
        await this.ledger.applyCredit(tx, sub.memberId, [toOpenView(invoice)], actor.id);
        invoice = await tx.invoice.findUniqueOrThrow({ where: { id: invoice.id } });
      }

      let renewal = null;
      if (invoice.status === 'PAID') {
        renewal = await this.applyPeriod(c, sub.id, invoice, 'MANUAL', dto.override?.reason ?? null, payment?.id ?? null);
      } else if (dto.override) {
        bypassed.push('INSUFFICIENT_PAYMENT');
        renewal = await this.applyPeriod(c, sub.id, invoice, 'MANUAL', dto.override.reason, payment?.id ?? null);
      } else if (payment) {
        const shortfall = toCents(invoice.total) - toCents(invoice.amountPaid);
        throw new BusinessRuleException(ErrorCodes.PAYMENT_INSUFFICIENT, 'The payment does not cover the renewal amount', {
          renewalAmount: centsToString(toCents(invoice.total)),
          shortfall: centsToString(shortfall),
        });
      }

      await this.audit.log(tx, {
        actorId: actor.id,
        action: bypassed.length ? 'subscription.renew_override' : renewal ? 'subscription.renew' : 'subscription.renewal_requested',
        entityType: 'Subscription',
        entityId: sub.id,
        before: { endDate: fromDbDate(sub.endDate), status: sub.status },
        after: { invoiceId: invoice.id, paymentId: payment?.id, applied: Boolean(renewal), bypassed },
        reason: dto.override?.reason,
      });
      return {
        status: renewal ? 'RENEWED' : 'AWAITING_PAYMENT',
        subscription: await this.reload(tx, sub.id),
        invoice: await tx.invoice.findUniqueOrThrow({ where: { id: invoice.id } }),
        payment,
        renewal,
        bypassed,
        balance: debtSummaryView(await this.ledger.debtSummary(tx, sub.memberId, c.today, c.settings['renewal.debtPolicy'])),
      };
    });
  }

  /**
   * Used by PaymentService when a payment names a subscription to renew. Never throws
   * for business reasons: the payment is kept and the reason is reported instead.
   */
  async tryRenewWithCredit(c: Ctx, subscriptionId: string, paymentId: string): Promise<RenewalAttempt> {
    const sub = await c.tx.subscription.findUnique({ where: { id: subscriptionId }, include: { plan: true } });
    if (!sub) throw new NotFoundAppException('Subscription', subscriptionId);
    const open = await c.tx.invoice.findFirst({
      where: { subscriptionId, type: 'RENEWAL', OR: [{ status: { in: ['ISSUED', 'PARTIALLY_PAID'] } }, { status: 'PAID', renewal: null }] },
    });
    if (open) {
      // Credit was already applied to it in the general settlement; reevaluate() applies it if paid.
      return { processed: false, reason: 'ALREADY_PENDING', invoiceId: open.id, message: 'A renewal invoice already exists; the payment was applied to it' };
    }
    try {
      this.assertRenewable(sub);
    } catch (e) {
      return { processed: false, reason: 'NOT_RENEWABLE', message: (e as Error).message };
    }
    let plan: SubscriptionPlan;
    try {
      plan = await this.renewalPlan(c.tx, sub, undefined);
    } catch (e) {
      return { processed: false, reason: 'PLAN_INACTIVE', message: (e as Error).message };
    }
    const debt = await this.ledger.debtSummary(c.tx, sub.memberId, c.today, c.settings['renewal.debtPolicy']);
    if (debt.blockingInvoices.length) {
      return { processed: false, reason: 'DEBT', message: 'Previous debts must be fully paid before renewal' };
    }
    const priceC = toCents(plan.price);
    if (debt.creditCents < priceC) {
      return {
        processed: false,
        reason: 'INSUFFICIENT_FUNDS',
        message: `Available credit ${centsToString(debt.creditCents)} is less than the renewal amount ${centsToString(priceC)}`,
      };
    }
    let invoice = await this.issueRenewalInvoice(c, sub, plan, 0);
    await this.ledger.applyCredit(c.tx, sub.memberId, [toOpenView(invoice)], c.actorId);
    invoice = await c.tx.invoice.findUniqueOrThrow({ where: { id: invoice.id } });
    const renewal = await this.applyPeriod(c, sub.id, invoice, 'MANUAL', null, paymentId);
    await this.audit.log(c.tx, { actorId: c.actorId, action: 'subscription.renew', entityType: 'Subscription', entityId: sub.id, after: { invoiceId: invoice.id, paymentId } });
    return { processed: true, renewal, invoiceId: invoice.id };
  }

  /**
   * Re-evaluates renewal eligibility for a member after money moved:
   *  - paid subscription/renewal invoices whose period was not granted yet are applied
   *    once no blocking debt remains (automatic renewal);
   *  - under FIRST_PAYMENT, pending subscriptions with any payment are activated;
   *  - auto-renew subscriptions close to their end are renewed from available credit.
   */
  async reevaluate(c: Ctx, memberId: string, paymentId: string | null) {
    const applied: unknown[] = [];
    const blocked: { invoiceId: string; reason: string }[] = [];
    const candidates = await c.tx.invoice.findMany({
      where: {
        memberId,
        type: { in: ['SUBSCRIPTION', 'RENEWAL'] },
        renewal: null,
        subscription: { status: { in: EXTENDABLE } },
        OR: [
          { status: 'PAID' },
          ...(c.settings['subscriptions.activationPolicy'] === 'FIRST_PAYMENT'
            ? [{ status: 'PARTIALLY_PAID' as const, type: 'SUBSCRIPTION' as const, subscription: { status: 'PENDING' as const } }]
            : []),
        ],
      },
      orderBy: { createdAt: 'asc' },
    });
    for (const inv of candidates) {
      const debt = await this.ledger.debtSummary(c.tx, memberId, c.today, c.settings['renewal.debtPolicy'], [inv.id]);
      if (debt.blockingInvoices.length) {
        blocked.push({ invoiceId: inv.id, reason: 'DEBT' });
        continue;
      }
      const type: RenewalType = inv.type === 'SUBSCRIPTION' ? 'INITIAL' : 'AUTOMATIC';
      const r = await this.applyPeriod(c, inv.subscriptionId!, inv, type, null, paymentId);
      if (r) {
        applied.push(r);
        await this.audit.log(c.tx, { actorId: c.actorId, action: type === 'INITIAL' ? 'subscription.activated' : 'subscription.auto_renewed', entityType: 'Subscription', entityId: inv.subscriptionId, after: { invoiceId: inv.id, paymentId } });
      }
    }

    // Auto-renew flagged subscriptions from available credit.
    const windowEnd = addDays(c.today, c.settings['renewal.autoRenewWindowDays']);
    const autoSubs = await c.tx.subscription.findMany({
      where: { memberId, autoRenew: true, status: { in: ['ACTIVE', 'FROZEN'] }, endDate: { lte: toDbDate(windowEnd) } },
      include: { plan: true },
    });
    for (const sub of autoSubs) {
      const pending = await c.tx.invoice.count({ where: { subscriptionId: sub.id, type: 'RENEWAL', OR: [{ status: { in: ['ISSUED', 'PARTIALLY_PAID'] } }, { status: 'PAID', renewal: null }] } });
      if (pending) continue;
      if (sub.plan.status !== 'ACTIVE') continue;
      const debt = await this.ledger.debtSummary(c.tx, memberId, c.today, c.settings['renewal.debtPolicy']);
      if (debt.blockingInvoices.length || debt.creditCents < toCents(sub.plan.price)) continue;
      let invoice = await this.issueRenewalInvoice(c, sub, sub.plan, 0);
      await this.ledger.applyCredit(c.tx, memberId, [toOpenView(invoice)], c.actorId);
      invoice = await c.tx.invoice.findUniqueOrThrow({ where: { id: invoice.id } });
      if (invoice.status !== 'PAID') throw new Error('Auto-renew invoice not fully paid despite sufficient credit');
      const r = await this.applyPeriod(c, sub.id, invoice, 'AUTOMATIC', null, paymentId);
      if (r) {
        applied.push(r);
        await this.audit.log(c.tx, { actorId: c.actorId, action: 'subscription.auto_renewed', entityType: 'Subscription', entityId: sub.id, after: { invoiceId: invoice.id, paymentId } });
      }
    }
    return { applied, blocked };
  }

  // ───────────────────────────── Freeze ─────────────────────────────

  async freeze(subscriptionId: string, dto: FreezeDto, actor: AuthUser) {
    this.assertOverrideAllowed(dto.override, actor);
    return this.prisma.tx(async (tx) => {
      const c = await this.ctx(tx, actor.id);
      const sub = await this.lockSubscription(tx, subscriptionId);
      const bypassed: string[] = [];
      if (sub.status !== 'ACTIVE' || !sub.endDate) {
        throw new BusinessRuleException(ErrorCodes.FREEZE_NOT_ALLOWED, `A ${sub.status.toLowerCase()} subscription cannot be frozen`);
      }
      const start = dto.startDate ?? c.today;
      const end = dto.endDate;
      if (!isDateOnly(start) || !isDateOnly(end) || end < start) {
        throw new BusinessRuleException(ErrorCodes.FREEZE_INVALID_DATES, 'The freeze end date must be on or after its start date');
      }
      if (start < c.today) {
        if (!dto.override) throw new BusinessRuleException(ErrorCodes.FREEZE_INVALID_DATES, 'A freeze cannot start in the past');
        bypassed.push('BACKDATED_FREEZE');
      }
      const subEnd = fromDbDate(sub.endDate);
      if (start > subEnd) throw new BusinessRuleException(ErrorCodes.FREEZE_INVALID_DATES, 'A freeze must start before the subscription ends', { endDate: subEnd });
      const days = daysInclusive(start, end);
      const openFreezes = await tx.subscriptionFreeze.findMany({ where: { subscriptionId, status: { in: ['SCHEDULED', 'ACTIVE'] } } });
      const reserved = openFreezes.reduce((s, f) => s + daysInclusive(fromDbDate(f.startDate), fromDbDate(f.endDate)), 0);
      const remainingDays = sub.maxFreezeDays - sub.frozenDaysUsed - reserved;
      if (days > remainingDays || sub.freezeCount >= sub.maxFreezeCount) {
        if (!dto.override) {
          throw new BusinessRuleException(ErrorCodes.FREEZE_LIMIT_EXCEEDED, 'The freeze exceeds the allowance of this subscription', {
            requestedDays: days, remainingDays: Math.max(0, remainingDays), usedCount: sub.freezeCount, maxCount: sub.maxFreezeCount,
          });
        }
        bypassed.push('FREEZE_LIMIT');
      }
      const all = await tx.subscriptionFreeze.findMany({ where: { subscriptionId, status: { not: 'CANCELLED' } } });
      const clash = all.find((f) => rangesOverlap(start, end, fromDbDate(f.startDate), fromDbDate(f.actualEndDate ?? f.endDate)));
      if (clash) throw new ConflictAppException(ErrorCodes.FREEZE_OVERLAP, 'This period overlaps another freeze', { freezeId: clash.id });

      const freeze = await tx.subscriptionFreeze.create({
        data: {
          subscriptionId, startDate: toDbDate(start), endDate: toDbDate(end), reason: dto.reason,
          overrideReason: bypassed.length ? dto.override!.reason : null, createdById: actor.id,
        },
      });
      await tx.subscription.update({ where: { id: subscriptionId }, data: { freezeCount: { increment: 1 } } });
      if (start <= c.today) await this.startFreeze(c, freeze.id);
      await this.audit.log(tx, {
        actorId: actor.id, action: bypassed.length ? 'subscription.freeze_override' : 'subscription.freeze',
        entityType: 'Subscription', entityId: subscriptionId, after: { freezeId: freeze.id, start, end, days, bypassed }, reason: dto.override?.reason ?? dto.reason,
      });
      return { freeze: await tx.subscriptionFreeze.findUniqueOrThrow({ where: { id: freeze.id } }), subscription: await this.reload(tx, subscriptionId) };
    }).catch((e) => this.mapExclusion(e));
  }

  /** Ends the active freeze today. Credits the days actually frozen (start..yesterday) to the end date. */
  async resume(subscriptionId: string, actor: AuthUser) {
    return this.prisma.tx(async (tx) => {
      const c = await this.ctx(tx, actor.id);
      const sub = await this.lockSubscription(tx, subscriptionId);
      if (sub.status !== 'FROZEN') throw new BusinessRuleException(ErrorCodes.NOT_FROZEN, 'This subscription is not frozen');
      const freeze = await tx.subscriptionFreeze.findFirst({ where: { subscriptionId, status: 'ACTIVE' } });
      if (!freeze) throw new BusinessRuleException(ErrorCodes.NOT_FROZEN, 'No active freeze found');
      const result = await this.finishFreeze(c, freeze.id, c.today, actor.id);
      await this.audit.log(tx, { actorId: actor.id, action: 'subscription.resume', entityType: 'Subscription', entityId: subscriptionId, after: result });
      return { ...result, subscription: await this.reload(tx, subscriptionId) };
    });
  }

  async cancelFreeze(subscriptionId: string, freezeId: string, actor: AuthUser) {
    return this.prisma.tx(async (tx) => {
      await this.lockSubscription(tx, subscriptionId);
      const freeze = await tx.subscriptionFreeze.findFirst({ where: { id: freezeId, subscriptionId } });
      if (!freeze) throw new NotFoundAppException('Freeze', freezeId);
      if (freeze.status !== 'SCHEDULED') throw new BusinessRuleException(ErrorCodes.FREEZE_NOT_ALLOWED, 'Only scheduled freezes can be cancelled; resume an active freeze instead');
      await tx.subscriptionFreeze.update({ where: { id: freezeId }, data: { status: 'CANCELLED' } });
      await tx.subscription.update({ where: { id: subscriptionId }, data: { freezeCount: { decrement: 1 } } });
      await this.audit.log(tx, { actorId: actor.id, action: 'subscription.freeze_cancelled', entityType: 'Subscription', entityId: subscriptionId, after: { freezeId } });
      return { subscription: await this.reload(tx, subscriptionId) };
    });
  }

  private async startFreeze(c: Ctx, freezeId: string) {
    const f = await c.tx.subscriptionFreeze.findUniqueOrThrow({ where: { id: freezeId }, include: { subscription: true } });
    if (f.status !== 'SCHEDULED') return false;
    if (f.subscription.status !== 'ACTIVE') {
      await c.tx.subscriptionFreeze.update({ where: { id: f.id }, data: { status: 'CANCELLED' } });
      await c.tx.subscription.update({ where: { id: f.subscriptionId }, data: { freezeCount: { decrement: 1 } } });
      return false;
    }
    await c.tx.subscriptionFreeze.update({ where: { id: f.id }, data: { status: 'ACTIVE' } });
    await c.tx.subscription.update({ where: { id: f.subscriptionId }, data: { status: 'FROZEN' } });
    await this.logStatus(c.tx, f.subscriptionId, 'ACTIVE', 'FROZEN', f.reason, c.actorId);
    return true;
  }

  /** Completes a freeze whose subscription becomes active again on `resumeOn`. */
  private async finishFreeze(c: Ctx, freezeId: string, resumeOn: DateOnly, actorId: string | null) {
    const f = await c.tx.subscriptionFreeze.findUniqueOrThrow({ where: { id: freezeId }, include: { subscription: true } });
    const start = fromDbDate(f.startDate);
    const plannedDays = daysInclusive(start, fromDbDate(f.endDate));
    const frozenDays = Math.min(plannedDays, Math.max(0, diffDays(start, resumeOn)));
    const sub = f.subscription;
    if (frozenDays === 0) {
      await c.tx.subscriptionFreeze.update({ where: { id: f.id }, data: { status: 'CANCELLED', resumedById: actorId } });
      await c.tx.subscription.update({ where: { id: sub.id }, data: { status: 'ACTIVE', freezeCount: { decrement: 1 } } });
    } else {
      await c.tx.subscriptionFreeze.update({
        where: { id: f.id },
        data: { status: 'COMPLETED', actualEndDate: toDbDate(addDays(start, frozenDays - 1)), creditedDays: frozenDays, resumedById: actorId },
      });
      await c.tx.subscription.update({
        where: { id: sub.id },
        data: {
          status: 'ACTIVE',
          endDate: toDbDate(addDays(fromDbDate(sub.endDate!), frozenDays)),
          frozenDaysUsed: { increment: frozenDays },
        },
      });
    }
    await this.logStatus(c.tx, sub.id, 'FROZEN', 'ACTIVE', `Freeze ended (${frozenDays} day(s) credited)`, actorId);
    return { freezeId: f.id, creditedDays: frozenDays, previousEndDate: fromDbDate(sub.endDate), newEndDate: addDays(fromDbDate(sub.endDate!), frozenDays) };
  }

  // ───────────────────────────── Status changes ─────────────────────────────

  async cancel(subscriptionId: string, reason: string, actor: AuthUser) {
    return this.prisma.tx(async (tx) => {
      const sub = await this.lockSubscription(tx, subscriptionId);
      if (!['PENDING', 'ACTIVE', 'FROZEN', 'SUSPENDED'].includes(sub.status)) {
        throw new BusinessRuleException(ErrorCodes.INVALID_STATUS_TRANSITION, `A ${sub.status.toLowerCase()} subscription cannot be cancelled`);
      }
      await tx.subscriptionFreeze.updateMany({ where: { subscriptionId, status: { in: ['SCHEDULED', 'ACTIVE'] } }, data: { status: 'CANCELLED' } });
      // Unpaid invoices of the subscription are voided; any partial payment on them returns to the member's credit.
      const open = await tx.invoice.findMany({ where: { subscriptionId, status: { in: ['ISSUED', 'PARTIALLY_PAID'] } } });
      for (const inv of open) await this.voidInvoiceInTx(tx, inv.id, `Subscription cancelled: ${reason}`, actor.id);
      await tx.subscription.update({ where: { id: subscriptionId }, data: { status: 'CANCELLED', cancelledAt: new Date(), statusReason: reason } });
      await this.logStatus(tx, subscriptionId, sub.status, 'CANCELLED', reason, actor.id);
      await this.audit.log(tx, { actorId: actor.id, action: 'subscription.cancel', entityType: 'Subscription', entityId: subscriptionId, before: { status: sub.status }, after: { status: 'CANCELLED', voidedInvoices: open.map((i) => i.id) }, reason });
      return this.reload(tx, subscriptionId);
    });
  }

  async suspend(subscriptionId: string, reason: string, actor: AuthUser) {
    return this.prisma.tx(async (tx) => {
      const sub = await this.lockSubscription(tx, subscriptionId);
      if (sub.status !== 'ACTIVE') throw new BusinessRuleException(ErrorCodes.INVALID_STATUS_TRANSITION, 'Only active subscriptions can be suspended');
      await tx.subscriptionFreeze.updateMany({ where: { subscriptionId, status: 'SCHEDULED' }, data: { status: 'CANCELLED' } });
      await tx.subscription.update({ where: { id: subscriptionId }, data: { status: 'SUSPENDED', suspendedAt: new Date(), statusReason: reason } });
      await this.logStatus(tx, subscriptionId, sub.status, 'SUSPENDED', reason, actor.id);
      await this.audit.log(tx, { actorId: actor.id, action: 'subscription.suspend', entityType: 'Subscription', entityId: subscriptionId, before: { status: sub.status }, after: { status: 'SUSPENDED' }, reason });
      return this.reload(tx, subscriptionId);
    });
  }

  /** Brings a cancelled or suspended subscription back (authorised administrators only). */
  async restore(subscriptionId: string, reason: string, actor: AuthUser) {
    return this.prisma.tx(async (tx) => {
      const c = await this.ctx(tx, actor.id);
      const sub = await this.lockSubscription(tx, subscriptionId);
      if (sub.status !== 'CANCELLED' && sub.status !== 'SUSPENDED') {
        throw new BusinessRuleException(ErrorCodes.INVALID_STATUS_TRANSITION, 'Only cancelled or suspended subscriptions can be restored');
      }
      let next: SubscriptionStatus;
      if (!sub.endDate) next = 'PENDING';
      else next = addDays(fromDbDate(sub.endDate), sub.gracePeriodDays) >= c.today ? 'ACTIVE' : 'EXPIRED';
      if (next !== 'EXPIRED' && !c.settings['subscriptions.allowOverlap']) {
        const start = sub.startDate ? maxDate(fromDbDate(sub.startDate), c.today) : fromDbDate(sub.plannedStartDate);
        const end = sub.endDate ? fromDbDate(sub.endDate) : periodEnd(start, sub.durationUnit, sub.durationValue);
        const conflicts = (await this.overlapping(tx, sub.memberId, start, end)).filter((x) => x.id !== sub.id);
        if (conflicts.length) throw new ConflictAppException(ErrorCodes.SUBSCRIPTION_OVERLAP, 'Restoring would overlap another subscription', { conflicts });
      }
      await tx.subscription.update({ where: { id: subscriptionId }, data: { status: next, statusReason: reason, cancelledAt: null, suspendedAt: null } });
      await this.logStatus(tx, subscriptionId, sub.status, next, reason, actor.id);
      await this.audit.log(tx, { actorId: actor.id, action: 'subscription.restore', entityType: 'Subscription', entityId: subscriptionId, before: { status: sub.status }, after: { status: next }, reason });
      return this.reload(tx, subscriptionId);
    });
  }

  async setAutoRenew(subscriptionId: string, autoRenew: boolean, actor: AuthUser) {
    return this.prisma.tx(async (tx) => {
      const sub = await this.lockSubscription(tx, subscriptionId);
      await tx.subscription.update({ where: { id: subscriptionId }, data: { autoRenew } });
      await this.audit.log(tx, { actorId: actor.id, action: 'subscription.auto_renew_changed', entityType: 'Subscription', entityId: subscriptionId, before: { autoRenew: sub.autoRenew }, after: { autoRenew } });
      return this.reload(tx, subscriptionId);
    });
  }

  /** Voids an unpaid/partially paid invoice. Money already applied returns to the member's credit. */
  async voidInvoiceInTx(tx: Tx, invoiceId: string, reason: string, actorId: string) {
    const inv = await tx.invoice.findUniqueOrThrow({ where: { id: invoiceId }, include: { renewal: true } });
    if (inv.status === 'VOID') return inv;
    if (inv.renewal) throw new BusinessRuleException(ErrorCodes.INVOICE_NOT_VOIDABLE, 'This invoice already granted a subscription period; refund the payment instead');
    if (inv.status === 'PAID' && toCents(inv.total) > 0) throw new BusinessRuleException(ErrorCodes.INVOICE_NOT_VOIDABLE, 'A fully paid invoice cannot be voided; refund the payment instead');
    const allocs = await tx.paymentAllocation.groupBy({ by: ['paymentId'], where: { invoiceId }, _sum: { amount: true } });
    for (const a of allocs) {
      const net = toCents(a._sum.amount ?? 0);
      if (net > 0) {
        await tx.paymentAllocation.create({ data: { paymentId: a.paymentId, invoiceId, amount: fromCents(-net), source: 'VOID', createdById: actorId } });
      }
    }
    await tx.invoice.update({ where: { id: invoiceId }, data: { status: 'VOID', amountPaid: fromCents(0), voidReason: reason, voidedAt: new Date(), voidedById: actorId } });
    return tx.invoice.findUniqueOrThrow({ where: { id: invoiceId } });
  }

  // ───────────────────────────── Lifecycle jobs ─────────────────────────────

  /** ACTIVE subscriptions past end date + grace become EXPIRED. One conditional UPDATE: idempotent. */
  async expireDue(): Promise<string[]> {
    return this.prisma.tx(async (tx) => {
      const today = await this.settingsService.today(tx);
      const rows = await tx.$queryRaw<{ id: string }[]>`
        UPDATE subscriptions
           SET status = 'EXPIRED', status_reason = 'Subscription period ended', updated_at = now()
         WHERE status = 'ACTIVE' AND end_date IS NOT NULL
           AND end_date + grace_period_days < ${toDbDate(today)}::date
        RETURNING id`;
      for (const r of rows) await this.logStatus(tx, r.id, 'ACTIVE', 'EXPIRED', 'Subscription period ended', null);
      return rows.map((r) => r.id);
    });
  }

  /** Starts scheduled freezes that are due and completes freezes whose end date passed. */
  async processFreezes(): Promise<{ started: string[]; completed: string[] }> {
    const today = await this.settingsService.today();
    const started: string[] = [];
    const completed: string[] = [];
    const due = await this.prisma.subscriptionFreeze.findMany({ where: { status: 'SCHEDULED', startDate: { lte: toDbDate(today) } }, select: { id: true, subscriptionId: true } });
    for (const f of due) {
      await this.prisma.tx(async (tx) => {
        const c = await this.ctx(tx, null);
        await this.lockSubscription(tx, f.subscriptionId);
        if (await this.startFreeze(c, f.id)) started.push(f.id);
      });
    }
    const ending = await this.prisma.subscriptionFreeze.findMany({ where: { status: 'ACTIVE', endDate: { lt: toDbDate(today) } }, select: { id: true, subscriptionId: true } });
    for (const f of ending) {
      await this.prisma.tx(async (tx) => {
        const c = await this.ctx(tx, null);
        await this.lockSubscription(tx, f.subscriptionId);
        const fresh = await tx.subscriptionFreeze.findUniqueOrThrow({ where: { id: f.id } });
        if (fresh.status !== 'ACTIVE') return;
        await this.finishFreeze(c, f.id, addDays(fromDbDate(fresh.endDate), 1), null);
        completed.push(f.id);
      });
    }
    return { started, completed };
  }

  /** Re-checks every member holding paid-but-unapplied invoices or due auto-renewals. */
  async reevaluateAll(): Promise<number> {
    const today = await this.settingsService.today();
    const settings = await this.settingsService.getAll();
    const windowEnd = addDays(today, settings['renewal.autoRenewWindowDays']);
    const members = await this.prisma.$queryRaw<{ member_id: string }[]>`
      SELECT DISTINCT i.member_id FROM invoices i
        JOIN subscriptions s ON s.id = i.subscription_id
       WHERE i.status = 'PAID' AND i.type IN ('SUBSCRIPTION','RENEWAL')
         AND s.status IN ('PENDING','ACTIVE','FROZEN','EXPIRED')
         AND NOT EXISTS (SELECT 1 FROM renewal_history r WHERE r.invoice_id = i.id)
      UNION
      SELECT DISTINCT s.member_id FROM subscriptions s
       WHERE s.auto_renew AND s.status IN ('ACTIVE','FROZEN') AND s.end_date <= ${toDbDate(windowEnd)}::date`;
    let count = 0;
    for (const m of members) {
      const r = await this.prisma.tx(async (tx) => {
        await lockMember(tx, m.member_id);
        return this.reevaluate(await this.ctx(tx, null), m.member_id, null);
      });
      count += r.applied.length;
    }
    return count;
  }

  // ───────────────────────────── Internals ─────────────────────────────

  async ctx(tx: Tx, actorId: string | null): Promise<Ctx> {
    const settings = await this.settingsService.getAll(tx);
    return { tx, settings, today: todayIn(settings['business.timezone'], this.clock.now()), actorId };
  }

  assertOverrideAllowed(override: { reason: string } | undefined, actor: AuthUser) {
    if (override && !actor.permissions.has(Permissions.SUBSCRIPTIONS_OVERRIDE)) {
      throw new ForbiddenAppException(ErrorCodes.OVERRIDE_NOT_PERMITTED, 'You are not allowed to override business restrictions');
    }
  }

  private assertRenewable(sub: Subscription) {
    if (sub.status === 'CANCELLED' || sub.status === 'SUSPENDED') {
      throw new BusinessRuleException(ErrorCodes.SUBSCRIPTION_NOT_RENEWABLE, `A ${sub.status.toLowerCase()} subscription cannot be renewed until an administrator restores it`);
    }
    if (sub.status === 'PENDING') {
      throw new BusinessRuleException(ErrorCodes.SUBSCRIPTION_NOT_RENEWABLE, 'This subscription is not active yet; pay its first invoice instead');
    }
  }

  private async assertNoPendingRenewal(tx: Tx, subscriptionId: string) {
    const pending = await tx.invoice.findFirst({
      where: { subscriptionId, type: 'RENEWAL', OR: [{ status: { in: ['ISSUED', 'PARTIALLY_PAID'] } }, { status: 'PAID', renewal: null }] },
      select: { id: true, invoiceNumber: true },
    });
    if (pending) {
      throw new ConflictAppException(ErrorCodes.RENEWAL_ALREADY_PENDING, 'A renewal for this subscription is already waiting for payment', { invoiceId: pending.id, invoiceNumber: pending.invoiceNumber });
    }
  }

  private async renewalPlan(tx: Tx, sub: Subscription & { plan: SubscriptionPlan }, planId: string | undefined) {
    const plan = planId ? await tx.subscriptionPlan.findUnique({ where: { id: planId } }) : sub.plan;
    if (!plan || plan.status !== 'ACTIVE') {
      throw new BusinessRuleException(ErrorCodes.PLAN_INACTIVE, 'This plan is not available for renewal; choose another plan');
    }
    return plan;
  }

  private issueRenewalInvoice(c: Ctx, sub: Subscription, plan: SubscriptionPlan, discountC: Cents) {
    return this.ledger.createInvoice(c.tx, {
      memberId: sub.memberId,
      subscriptionId: sub.id,
      planId: plan.id,
      duration: { unit: plan.durationUnit, value: plan.durationValue, freezeDays: plan.maxFreezeDays, freezeCount: plan.maxFreezeCount },
      type: 'RENEWAL',
      items: [{ description: `Renewal: ${plan.name} — ${plan.durationValue} ${plan.durationUnit}`, unitPriceCents: toCents(plan.price), discountCents: discountC }],
      issueDate: c.today,
      dueDays: c.settings['billing.invoiceDueDays'],
      actorId: c.actorId,
    }).catch((e) => {
      if (e instanceof Prisma.PrismaClientKnownRequestError && e.code === 'P2002') {
        throw new ConflictAppException(ErrorCodes.RENEWAL_ALREADY_PENDING, 'A renewal for this subscription is already waiting for payment');
      }
      throw e;
    });
  }

  /**
   * Grants the period paid by `invoice`. Never runs twice for the same invoice
   * (checked here and by the unique renewal_history.invoice_id).
   */
  private async applyPeriod(c: Ctx, subscriptionId: string, invoice: Invoice, type: RenewalType, overrideReason: string | null, paymentId: string | null) {
    if (await c.tx.renewalHistory.findUnique({ where: { invoiceId: invoice.id } })) return null;
    const sub = await c.tx.subscription.findUniqueOrThrow({ where: { id: subscriptionId } });
    if (!EXTENDABLE.includes(sub.status)) {
      throw new BusinessRuleException(ErrorCodes.SUBSCRIPTION_NOT_RENEWABLE, `A ${sub.status.toLowerCase()} subscription cannot be extended`);
    }
    const unit = invoice.durationUnit ?? sub.durationUnit;
    const value = invoice.durationValue ?? sub.durationValue;
    let start: DateOnly;
    if (sub.status === 'PENDING') start = maxDate(fromDbDate(sub.plannedStartDate), c.today);
    else if (sub.status === 'EXPIRED') start = c.today;
    else start = addDays(fromDbDate(sub.endDate!), 1);
    const end = periodEnd(start, unit, value);
    const nextStatus: SubscriptionStatus = sub.status === 'FROZEN' ? 'FROZEN' : 'ACTIVE';

    const planChanged = invoice.planId && invoice.planId !== sub.planId;
    const plan = planChanged ? await c.tx.subscriptionPlan.findUniqueOrThrow({ where: { id: invoice.planId! } }) : null;
    await c.tx.subscription.update({
      where: { id: subscriptionId },
      data: {
        status: nextStatus,
        startDate: sub.startDate ?? toDbDate(start),
        endDate: toDbDate(end),
        price: invoice.subtotal,
        discount: invoice.discount,
        durationUnit: unit,
        durationValue: value,
        // Each renewal adds the plan's freeze allowance for the new period.
        maxFreezeDays: { increment: invoice.freezeDays ?? 0 },
        maxFreezeCount: { increment: invoice.freezeCount ?? 0 },
        ...(plan ? { planId: plan.id, gracePeriodDays: plan.gracePeriodDays } : {}),
        statusReason: null,
      },
    });
    if (nextStatus !== sub.status) await this.logStatus(c.tx, subscriptionId, sub.status, nextStatus, type === 'INITIAL' ? 'Activated' : 'Renewed', c.actorId);
    return c.tx.renewalHistory.create({
      data: {
        subscriptionId,
        invoiceId: invoice.id,
        paymentId,
        type,
        previousEndDate: sub.endDate,
        periodStart: toDbDate(start),
        periodEnd: toDbDate(end),
        amount: invoice.total,
        overrideReason,
        performedById: c.actorId,
      },
    });
  }

  /** Applies all available credit to the member's open invoices in the configured order. */
  async settleOpenInvoices(c: Ctx, memberId: string) {
    const open = await this.ledger.openInvoices(c.tx, memberId);
    const ordered = this.ledger.ordered(open, c.settings['billing.allocationStrategy']);
    return this.ledger.applyCredit(c.tx, memberId, ordered, c.actorId);
  }

  private createInlinePayment(tx: Tx, memberId: string, p: InlinePaymentDto, actorId: string) {
    return this.ledger.createPayment(tx, {
      memberId,
      amountCents: toCents(p.amount),
      methodCode: p.method,
      paidAt: p.paidAt ? new Date(p.paidAt) : this.clock.now(),
      reference: p.reference,
      notes: p.notes,
      actorId,
    });
  }

  private debtBlocked(debt: Awaited<ReturnType<LedgerService['debtSummary']>>, renewalCents: Cents) {
    const blockingCents = debt.blockingInvoices.reduce((s, i) => s + i.outstandingCents, 0);
    return new BusinessRuleException(ErrorCodes.RENEWAL_BLOCKED_DEBT, 'Renewal is blocked: the member has unpaid previous invoices', {
      outstandingDebt: centsToString(blockingCents),
      renewalAmount: centsToString(renewalCents),
      amountRequired: centsToString(blockingCents + renewalCents),
      blockingInvoices: debt.blockingInvoices.map((i) => ({ id: i.id, invoiceNumber: i.invoiceNumber, dueDate: i.dueDate, outstanding: centsToString(i.outstandingCents) })),
    });
  }

  private async overlapping(tx: Tx, memberId: string, start: DateOnly, end: DateOnly) {
    const subs = await tx.subscription.findMany({ where: { memberId, status: { in: LIVE_STATUSES } } });
    return subs
      .map((s) => {
        const sStart = s.startDate ? fromDbDate(s.startDate) : fromDbDate(s.plannedStartDate);
        const sEnd = s.endDate ? fromDbDate(s.endDate) : periodEnd(sStart, s.durationUnit, s.durationValue);
        return { id: s.id, subscriptionNo: s.subscriptionNo, status: s.status, start: sStart, end: sEnd };
      })
      .filter((s) => rangesOverlap(start, end, s.start, s.end));
  }

  private async lockSubscription(tx: Tx, subscriptionId: string) {
    const s = await tx.subscription.findUnique({ where: { id: subscriptionId }, select: { memberId: true } });
    if (!s) throw new NotFoundAppException('Subscription', subscriptionId);
    await lockMember(tx, s.memberId);
    return tx.subscription.findUniqueOrThrow({ where: { id: subscriptionId } });
  }

  private logStatus(tx: Tx, subscriptionId: string, from: SubscriptionStatus | null, to: SubscriptionStatus, reason: string | null, actorId: string | null) {
    return tx.subscriptionStatusChange.create({ data: { subscriptionId, fromStatus: from, toStatus: to, reason, actorId } });
  }

  private async reload(tx: Tx, id: string) {
    const s = await tx.subscription.findUniqueOrThrow({ where: { id }, include: { plan: { select: { id: true, name: true } } } });
    const agg = await tx.invoice.aggregate({ where: { subscriptionId: id, status: { not: 'VOID' } }, _sum: { total: true, amountPaid: true } });
    return this.view(s, { billed: toCents(agg._sum.total ?? 0), paid: toCents(agg._sum.amountPaid ?? 0) });
  }

  private mapExclusion(e: unknown): never {
    const msg = e instanceof Error ? e.message : '';
    if (/subscription_freezes_no_overlap|23P01/.test(msg)) {
      throw new ConflictAppException(ErrorCodes.FREEZE_OVERLAP, 'This period overlaps another freeze');
    }
    throw e;
  }
}

export type { Ctx as SubscriptionCtx };
