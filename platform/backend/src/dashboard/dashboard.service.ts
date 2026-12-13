import { Injectable } from '@nestjs/common';
import { Prisma } from '@prisma/client';
import { PrismaService } from '../prisma/prisma.service';
import { SettingsService } from '../settings/settings.service';
import { ReportsService, Range } from '../reports/reports.service';
import { centsToString, toCents } from '../common/money';
import { addDays, fromDbDate, toDbDate, zonedRange } from '../common/dates';

@Injectable()
export class DashboardService {
  constructor(private readonly prisma: PrismaService, private readonly settings: SettingsService, private readonly reports: ReportsService) {}

  async summary(input: Partial<Range>) {
    const range = await this.reports.validate(input, 'day');
    const tz = await this.settings.get('business.timezone');
    const today = await this.settings.today();
    const monthStart = `${today.slice(0, 7)}-01`;
    const net = async (from: string, to: string) => {
      const r = zonedRange(from, to, tz);
      const [p, rf] = await Promise.all([
        this.prisma.payment.aggregate({ where: { paidAt: r }, _sum: { amount: true } }),
        this.prisma.refund.aggregate({ where: { refundedAt: r }, _sum: { amount: true } }),
      ]);
      return centsToString(toCents(p._sum.amount ?? 0) - toCents(rf._sum.amount ?? 0));
    };

    const [members, activeMembers, statusCounts, debtors, revenueToday, revenueMonth, revenueRange, upcoming, recentPayments, recentRenewals, revenueChart, subsChart] = await Promise.all([
      this.prisma.member.count({ where: { deletedAt: null } }),
      this.prisma.member.count({ where: { deletedAt: null, status: 'ACTIVE' } }),
      this.prisma.subscription.groupBy({ by: ['status'], _count: true }),
      this.prisma.$queryRaw<{ n: bigint; total: Prisma.Decimal | null }[]>`
        SELECT COUNT(DISTINCT member_id) AS n, SUM(total - amount_paid) AS total FROM invoices WHERE status IN ('ISSUED','PARTIALLY_PAID')`,
      net(today, today),
      net(monthStart, today),
      net(range.from, range.to),
      this.prisma.subscription.findMany({
        where: { status: 'ACTIVE', endDate: { gte: toDbDate(today), lte: toDbDate(addDays(today, 7)) } },
        include: { member: { select: { id: true, fullName: true, memberCode: true, phone: true } }, plan: { select: { name: true } } },
        orderBy: { endDate: 'asc' },
        take: 15,
      }),
      this.prisma.payment.findMany({
        include: { member: { select: { id: true, fullName: true, memberCode: true } }, method: true },
        orderBy: { createdAt: 'desc' },
        take: 8,
      }),
      this.prisma.renewalHistory.findMany({
        where: { type: { not: 'INITIAL' } },
        include: { subscription: { include: { member: { select: { id: true, fullName: true, memberCode: true } }, plan: { select: { name: true } } } } },
        orderBy: { createdAt: 'desc' },
        take: 8,
      }),
      this.reports.revenue(range, 'day'),
      this.reports.subscriptions(range, 'day'),
    ]);
    const count = (s: string) => statusCounts.find((x) => x.status === s)?._count ?? 0;
    return {
      range,
      today,
      cards: {
        totalMembers: members,
        activeMembers,
        activeSubscriptions: count('ACTIVE'),
        frozenSubscriptions: count('FROZEN'),
        expiredSubscriptions: count('EXPIRED'),
        pendingSubscriptions: count('PENDING'),
        membersWithDebt: Number(debtors[0]?.n ?? 0),
        outstandingDebt: centsToString(toCents(debtors[0]?.total ?? 0)),
        revenueToday,
        revenueThisMonth: revenueMonth,
        revenueInRange: revenueRange,
      },
      upcomingExpirations: upcoming.map((s) => ({ id: s.id, member: s.member, plan: s.plan.name, endDate: fromDbDate(s.endDate), autoRenew: s.autoRenew })),
      recentPayments: recentPayments.map((p) => ({ id: p.id, transactionId: p.transactionId, member: p.member, amount: p.amount, kind: p.kind, method: p.method.code, paidAt: p.paidAt })),
      recentRenewals: recentRenewals.map((r) => ({ id: r.id, type: r.type, member: r.subscription.member, plan: r.subscription.plan.name, periodEnd: fromDbDate(r.periodEnd), amount: r.amount, createdAt: r.createdAt })),
      revenueChart: revenueChart.rows.map((r) => ({ date: r.period, net: r.net, payments: r.payments, refunds: r.refunds })),
      subscriptionTrend: subsChart.rows,
    };
  }
}
