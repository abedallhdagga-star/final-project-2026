import { Injectable } from '@nestjs/common';
import { Prisma } from '@prisma/client';
import { PrismaService } from '../prisma/prisma.service';
import { SettingsService } from '../settings/settings.service';
import { BusinessRuleException, ErrorCodes } from '../common/errors';
import { centsToString, toCents } from '../common/money';
import { DateOnly, addDays, diffDays, fromDbDate, isDateOnly, toDbDate, zonedRange } from '../common/dates';

export type Granularity = 'day' | 'month' | 'year';
export interface Range { from: DateOnly; to: DateOnly }

const MAX_DAYS: Record<Granularity, number> = { day: 400, month: 3700, year: 3700 };
const money = (v: Prisma.Decimal | number | string | null | undefined) => centsToString(toCents(v ?? 0));

/**
 * Read-only financial and operational reports. Money is summed in SQL as NUMERIC
 * and converted to cents (never floats). Periods use the business time zone.
 * Payments and refunds are aggregated in separate queries (no join that repeats amounts).
 */
@Injectable()
export class ReportsService {
  constructor(private readonly prisma: PrismaService, private readonly settings: SettingsService) {}

  async validate(r: Partial<Range>, g: Granularity = 'day'): Promise<Range> {
    const today = await this.settings.today();
    const to = r.to ?? today;
    const from = r.from ?? addDays(to, -29);
    if (!isDateOnly(from) || !isDateOnly(to) || from > to) throw new BusinessRuleException(ErrorCodes.REPORT_RANGE_INVALID, 'Invalid date range');
    if (diffDays(from, to) > MAX_DAYS[g]) throw new BusinessRuleException(ErrorCodes.REPORT_RANGE_INVALID, `Range too long for ${g} grouping`);
    return { from, to };
  }

  private async tz() {
    return this.settings.get('business.timezone');
  }

  private unit(g: Granularity) {
    return Prisma.raw(`'${g}'`); // whitelisted by the DTO
  }

  async revenue(range: Range, g: Granularity) {
    const tz = await this.tz();
    const { gte, lt } = zonedRange(range.from, range.to, tz);
    const pay = await this.prisma.$queryRaw<{ period: Date; payments: Prisma.Decimal; reversals: Prisma.Decimal; count: bigint }[]>`
      SELECT date_trunc(${this.unit(g)}, (paid_at AT TIME ZONE 'UTC') AT TIME ZONE ${tz})::date AS period,
             COALESCE(SUM(amount) FILTER (WHERE kind = 'PAYMENT'), 0) AS payments,
             COALESCE(SUM(amount) FILTER (WHERE kind = 'REVERSAL'), 0) AS reversals,
             COUNT(*) FILTER (WHERE kind = 'PAYMENT') AS count
        FROM payments WHERE paid_at >= ${gte} AND paid_at < ${lt}
       GROUP BY 1 ORDER BY 1`;
    const ref = await this.prisma.$queryRaw<{ period: Date; refunds: Prisma.Decimal }[]>`
      SELECT date_trunc(${this.unit(g)}, (refunded_at AT TIME ZONE 'UTC') AT TIME ZONE ${tz})::date AS period, SUM(amount) AS refunds
        FROM refunds WHERE refunded_at >= ${gte} AND refunded_at < ${lt} GROUP BY 1 ORDER BY 1`;
    const map = new Map<string, { payments: number; reversals: number; refunds: number; count: number }>();
    for (const p of pay) map.set(fromDbDate(p.period), { payments: toCents(p.payments), reversals: toCents(p.reversals), refunds: 0, count: Number(p.count) });
    for (const r of ref) {
      const k = fromDbDate(r.period);
      const e = map.get(k) ?? { payments: 0, reversals: 0, refunds: 0, count: 0 };
      e.refunds = toCents(r.refunds);
      map.set(k, e);
    }
    const rows = this.periods(range, g).map((period) => {
      const e = map.get(period) ?? { payments: 0, reversals: 0, refunds: 0, count: 0 };
      return { period, count: e.count, payments: centsToString(e.payments), reversals: centsToString(e.reversals), refunds: centsToString(e.refunds), net: centsToString(e.payments + e.reversals - e.refunds) };
    });
    const sum = (k: 'payments' | 'reversals' | 'refunds' | 'net') => centsToString(rows.reduce((s, r) => s + toCents(r[k]), 0));
    return { range, granularity: g, rows, totals: { count: rows.reduce((s, r) => s + r.count, 0), payments: sum('payments'), reversals: sum('reversals'), refunds: sum('refunds'), net: sum('net') } };
  }

  async byMethod(range: Range) {
    const tz = await this.tz();
    const { gte, lt } = zonedRange(range.from, range.to, tz);
    const pay = await this.prisma.$queryRaw<{ code: string; name_en: string; name_ar: string; amount: Prisma.Decimal; count: bigint }[]>`
      SELECT m.code, m.name_en, m.name_ar, SUM(p.amount) AS amount, COUNT(*) FILTER (WHERE p.kind = 'PAYMENT') AS count
        FROM payments p JOIN payment_methods m ON m.id = p.method_id
       WHERE p.paid_at >= ${gte} AND p.paid_at < ${lt}
       GROUP BY m.code, m.name_en, m.name_ar ORDER BY amount DESC`;
    const ref = await this.prisma.$queryRaw<{ code: string; amount: Prisma.Decimal }[]>`
      SELECT m.code, SUM(r.amount) AS amount FROM refunds r JOIN payment_methods m ON m.id = r.method_id
       WHERE r.refunded_at >= ${gte} AND r.refunded_at < ${lt} GROUP BY m.code`;
    const refunds = new Map(ref.map((r) => [r.code, toCents(r.amount)]));
    const codes = new Set([...pay.map((p) => p.code), ...refunds.keys()]);
    const methods = await this.prisma.paymentMethod.findMany({ where: { code: { in: [...codes] } } });
    const rows = [...codes].map((code) => {
      const p = pay.find((x) => x.code === code);
      const m = methods.find((x) => x.code === code)!;
      const collected = p ? toCents(p.amount) : 0;
      const refunded = refunds.get(code) ?? 0;
      return { method: code, nameEn: m.nameEn, nameAr: m.nameAr, count: p ? Number(p.count) : 0, collected: centsToString(collected), refunded: centsToString(refunded), net: centsToString(collected - refunded) };
    });
    return { range, rows };
  }

  async subscriptions(range: Range, g: Granularity) {
    const tz = await this.tz();
    const { gte, lt } = zonedRange(range.from, range.to, tz);
    const byStatus = await this.prisma.subscription.groupBy({ by: ['status'], _count: true });
    const created = await this.prisma.$queryRaw<{ period: Date; count: bigint }[]>`
      SELECT date_trunc(${this.unit(g)}, (created_at AT TIME ZONE 'UTC') AT TIME ZONE ${tz})::date AS period, COUNT(*) AS count
        FROM subscriptions WHERE created_at >= ${gte} AND created_at < ${lt} GROUP BY 1`;
    const expired = await this.prisma.$queryRaw<{ period: Date; count: bigint }[]>`
      SELECT date_trunc(${this.unit(g)}, (created_at AT TIME ZONE 'UTC') AT TIME ZONE ${tz})::date AS period, COUNT(*) AS count
        FROM subscription_status_changes WHERE to_status = 'EXPIRED' AND created_at >= ${gte} AND created_at < ${lt} GROUP BY 1`;
    const activated = await this.prisma.$queryRaw<{ period: Date; count: bigint }[]>`
      SELECT date_trunc(${this.unit(g)}, (created_at AT TIME ZONE 'UTC') AT TIME ZONE ${tz})::date AS period, COUNT(*) AS count
        FROM renewal_history WHERE type = 'INITIAL' AND created_at >= ${gte} AND created_at < ${lt} GROUP BY 1`;
    const idx = (rows: { period: Date; count: bigint }[]) => new Map(rows.map((r) => [fromDbDate(r.period), Number(r.count)]));
    const c = idx(created), e = idx(expired), a = idx(activated);
    return {
      range, granularity: g,
      current: Object.fromEntries(['PENDING', 'ACTIVE', 'FROZEN', 'EXPIRED', 'CANCELLED', 'SUSPENDED'].map((s) => [s, byStatus.find((b) => b.status === s)?._count ?? 0])),
      rows: this.periods(range, g).map((period) => ({ period, created: c.get(period) ?? 0, activated: a.get(period) ?? 0, expired: e.get(period) ?? 0 })),
    };
  }

  async renewals(range: Range, g: Granularity) {
    const tz = await this.tz();
    const { gte, lt } = zonedRange(range.from, range.to, tz);
    const rows = await this.prisma.$queryRaw<{ period: Date; type: string; count: bigint; amount: Prisma.Decimal }[]>`
      SELECT date_trunc(${this.unit(g)}, (created_at AT TIME ZONE 'UTC') AT TIME ZONE ${tz})::date AS period, type::text AS type, COUNT(*) AS count, SUM(amount) AS amount
        FROM renewal_history WHERE type <> 'INITIAL' AND created_at >= ${gte} AND created_at < ${lt} GROUP BY 1, 2`;
    return {
      range, granularity: g,
      rows: this.periods(range, g).map((period) => {
        const manual = rows.find((r) => fromDbDate(r.period) === period && r.type === 'MANUAL');
        const auto = rows.find((r) => fromDbDate(r.period) === period && r.type === 'AUTOMATIC');
        return {
          period,
          manual: Number(manual?.count ?? 0),
          automatic: Number(auto?.count ?? 0),
          total: Number(manual?.count ?? 0) + Number(auto?.count ?? 0),
          amount: centsToString(toCents(manual?.amount ?? 0) + toCents(auto?.amount ?? 0)),
        };
      }),
    };
  }

  async debts() {
    const today = toDbDate(await this.settings.today());
    const rows = await this.prisma.$queryRaw<{ member_id: string; full_name: string; member_code: string; phone: string; outstanding: Prisma.Decimal; overdue: Prisma.Decimal; oldest_due: Date; invoices: bigint }[]>`
      SELECT m.id AS member_id, m.full_name, m.member_code, m.phone,
             SUM(i.total - i.amount_paid) AS outstanding,
             SUM(CASE WHEN i.due_date < ${today}::date THEN i.total - i.amount_paid ELSE 0 END) AS overdue,
             MIN(i.due_date) AS oldest_due, COUNT(*) AS invoices
        FROM invoices i JOIN members m ON m.id = i.member_id
       WHERE i.status IN ('ISSUED','PARTIALLY_PAID') AND m.deleted_at IS NULL
       GROUP BY m.id ORDER BY outstanding DESC LIMIT 5000`;
    const data = rows.map((r) => ({ memberCode: r.member_code, fullName: r.full_name, phone: r.phone, outstanding: money(r.outstanding), overdue: money(r.overdue), oldestDueDate: fromDbDate(r.oldest_due), openInvoices: Number(r.invoices) }));
    return { rows: data, totals: { members: data.length, outstanding: centsToString(data.reduce((s, r) => s + toCents(r.outstanding), 0)), overdue: centsToString(data.reduce((s, r) => s + toCents(r.overdue), 0)) } };
  }

  async frozen() {
    const rows = await this.prisma.subscriptionFreeze.findMany({
      where: { status: { in: ['ACTIVE', 'SCHEDULED'] } },
      include: { subscription: { include: { member: { select: { fullName: true, memberCode: true } }, plan: { select: { name: true } } } } },
      orderBy: { startDate: 'asc' },
    });
    return {
      rows: rows.map((f) => ({
        memberCode: f.subscription.member.memberCode, fullName: f.subscription.member.fullName, plan: f.subscription.plan.name,
        subscriptionNo: f.subscription.subscriptionNo, status: f.status, startDate: fromDbDate(f.startDate), endDate: fromDbDate(f.endDate),
        days: diffDays(fromDbDate(f.startDate), fromDbDate(f.endDate)) + 1, reason: f.reason,
      })),
    };
  }

  async memberGrowth(range: Range, g: Granularity) {
    const tz = await this.tz();
    const { gte, lt } = zonedRange(range.from, range.to, tz);
    const before = await this.prisma.member.count({ where: { registeredAt: { lt: gte }, deletedAt: null } });
    const rows = await this.prisma.$queryRaw<{ period: Date; count: bigint }[]>`
      SELECT date_trunc(${this.unit(g)}, (registered_at AT TIME ZONE 'UTC') AT TIME ZONE ${tz})::date AS period, COUNT(*) AS count
        FROM members WHERE registered_at >= ${gte} AND registered_at < ${lt} AND deleted_at IS NULL GROUP BY 1`;
    const m = new Map(rows.map((r) => [fromDbDate(r.period), Number(r.count)]));
    let running = before;
    return {
      range, granularity: g,
      rows: this.periods(range, g).map((period) => {
        const added = m.get(period) ?? 0;
        running += added;
        return { period, newMembers: added, totalMembers: running };
      }),
    };
  }

  async planPopularity(range: Range) {
    const tz = await this.tz();
    const { gte, lt } = zonedRange(range.from, range.to, tz);
    const rows = await this.prisma.$queryRaw<{ plan_id: string; name: string; sales: bigint; initial: bigint; renewals: bigint; amount: Prisma.Decimal }[]>`
      SELECT p.id AS plan_id, p.name, COUNT(*) AS sales,
             COUNT(*) FILTER (WHERE r.type = 'INITIAL') AS initial,
             COUNT(*) FILTER (WHERE r.type <> 'INITIAL') AS renewals,
             SUM(r.amount) AS amount
        FROM renewal_history r
        JOIN invoices i ON i.id = r.invoice_id
        JOIN subscription_plans p ON p.id = COALESCE(i.plan_id, (SELECT plan_id FROM subscriptions s WHERE s.id = r.subscription_id))
       WHERE r.created_at >= ${gte} AND r.created_at < ${lt}
       GROUP BY p.id, p.name ORDER BY sales DESC`;
    const active = await this.prisma.subscription.groupBy({ by: ['planId'], where: { status: { in: ['ACTIVE', 'FROZEN'] } }, _count: true });
    const plans = await this.prisma.subscriptionPlan.findMany({ select: { id: true, name: true } });
    const activeMap = new Map(active.map((a) => [a.planId, a._count]));
    return {
      range,
      rows: plans
        .map((p) => {
          const r = rows.find((x) => x.plan_id === p.id);
          return { plan: p.name, sales: Number(r?.sales ?? 0), newSubscriptions: Number(r?.initial ?? 0), renewals: Number(r?.renewals ?? 0), revenue: money(r?.amount ?? 0), activeNow: activeMap.get(p.id) ?? 0 };
        })
        .sort((a, b) => b.sales - a.sales || b.activeNow - a.activeNow),
    };
  }

  /** Every period key (YYYY-MM-DD at the start of the period) in the range, so charts have no gaps. */
  periods(range: Range, g: Granularity): DateOnly[] {
    const out: DateOnly[] = [];
    if (g === 'day') {
      for (let d = range.from; d <= range.to; d = addDays(d, 1)) out.push(d);
      return out;
    }
    let [y, m] = range.from.split('-').map(Number);
    const [ty, tm] = range.to.split('-').map(Number);
    if (g === 'year') {
      for (; y <= ty; y++) out.push(`${y}-01-01`);
      return out;
    }
    while (y < ty || (y === ty && m <= tm)) {
      out.push(`${y}-${String(m).padStart(2, '0')}-01`);
      m++;
      if (m > 12) { m = 1; y++; }
    }
    return out;
  }
}
