import { Injectable } from '@nestjs/common';
import { Prisma } from '@prisma/client';
import { PrismaService, lockMember } from '../prisma/prisma.service';
import { LedgerService, debtSummaryView } from '../billing/ledger.service';
import { SettingsService } from '../settings/settings.service';
import { AuditService } from '../audit/audit.service';
import { BusinessRuleException, ConflictAppException, ErrorCodes, NotFoundAppException } from '../common/errors';
import { centsToString, toCents } from '../common/money';
import { fromDbDate, toDbDate, diffDays } from '../common/dates';
import { paginate, skipTake, PaginationQueryDto } from '../common/dto/pagination.dto';
import { CreateMemberDto, MemberQueryDto, UpdateMemberDto } from './members.dto';
import { normalizePhone } from './phone';

@Injectable()
export class MembersService {
  constructor(
    private readonly prisma: PrismaService,
    private readonly ledger: LedgerService,
    private readonly settings: SettingsService,
    private readonly audit: AuditService,
  ) {}

  async list(q: MemberQueryDto) {
    const where: Prisma.MemberWhereInput = { deletedAt: null, status: q.status };
    if (q.q) {
      const digits = q.q
        .replace(/[\u0660-\u0669]/g, (d) => String(d.charCodeAt(0) - 0x0660))
        .replace(/[\u06F0-\u06F9]/g, (d) => String(d.charCodeAt(0) - 0x06f0))
        .replace(/\D/g, '');
      where.OR = [
        { fullName: { contains: q.q, mode: 'insensitive' } },
        { memberCode: { contains: q.q, mode: 'insensitive' } },
        { email: { contains: q.q.toLowerCase() } },
        ...(digits.length >= 3 ? [{ phone: { contains: digits } }] : []),
      ];
    }
    if (q.hasDebt) where.invoices = { some: { status: { in: ['ISSUED', 'PARTIALLY_PAID'] } } };
    if (q.subscription === 'NONE') where.subscriptions = { none: { status: { in: ['ACTIVE', 'FROZEN', 'PENDING'] } } };
    else if (q.subscription) where.subscriptions = { some: { status: q.subscription as 'ACTIVE' | 'FROZEN' | 'EXPIRED' } };
    const sortField = q.sortBy && ['registeredAt', 'fullName', 'memberCode'].includes(q.sortBy) ? q.sortBy : 'registeredAt';
    const [rows, total] = await Promise.all([
      this.prisma.member.findMany({
        where,
        orderBy: { [sortField]: q.sortOrder },
        include: {
          subscriptions: {
            where: { status: { in: ['ACTIVE', 'FROZEN', 'PENDING'] } },
            orderBy: { endDate: 'desc' },
            take: 1,
            select: { id: true, status: true, endDate: true, plan: { select: { name: true } } },
          },
        },
        ...skipTake(q),
      }),
      this.prisma.member.count({ where }),
    ]);
    const balances = await this.outstandingByMember(rows.map((r) => r.id));
    return paginate(
      rows.map(({ subscriptions, ...m }) => ({
        ...m,
        currentSubscription: subscriptions[0] ? { ...subscriptions[0], endDate: fromDbDate(subscriptions[0].endDate) } : null,
        outstandingBalance: centsToString(balances.get(m.id) ?? 0),
      })),
      total,
      q,
    );
  }

  async create(dto: CreateMemberDto, actorId: string) {
    const phone = this.phoneOrThrow(dto.phone);
    return this.prisma.tx(async (tx) => {
      await this.assertUnique(tx, phone, dto.email ?? null);
      const member = await tx.member.create({
        data: { fullName: dto.fullName, phone, email: dto.email ?? null, address: dto.address ?? null, createdById: actorId },
      });
      if (dto.note) await tx.memberNote.create({ data: { memberId: member.id, authorId: actorId, body: dto.note } });
      await this.audit.log(tx, { actorId, action: 'member.create', entityType: 'Member', entityId: member.id, after: { fullName: member.fullName, memberCode: member.memberCode } });
      return member;
    }).catch((e) => this.mapUnique(e));
  }

  async get(id: string) {
    const member = await this.prisma.member.findFirst({ where: { id, deletedAt: null } });
    if (!member) throw new NotFoundAppException('Member', id);
    const settings = await this.settings.getAll();
    const today = await this.settings.today();
    const [debt, subs, totals, notesCount] = await Promise.all([
      this.ledger.debtSummary(this.prisma, id, today, settings['renewal.debtPolicy']),
      this.prisma.subscription.findMany({ where: { memberId: id }, orderBy: { createdAt: 'desc' }, include: { plan: { select: { id: true, name: true } } } }),
      this.prisma.payment.aggregate({ where: { memberId: id }, _sum: { amount: true } }),
      this.prisma.memberNote.count({ where: { memberId: id } }),
    ]);
    const current = subs.find((s) => s.status === 'ACTIVE' || s.status === 'FROZEN') ?? subs.find((s) => s.status === 'PENDING') ?? null;
    return {
      ...member,
      balance: debtSummaryView(debt),
      totalPaid: centsToString(toCents(totals._sum.amount ?? 0)),
      notesCount,
      currentSubscription: current
        ? {
            id: current.id, subscriptionNo: current.subscriptionNo, status: current.status, plan: current.plan,
            startDate: fromDbDate(current.startDate), endDate: fromDbDate(current.endDate),
            daysRemaining: current.endDate ? Math.max(0, diffDays(today, fromDbDate(current.endDate)) + 1) : null,
          }
        : null,
      subscriptionsCount: subs.length,
    };
  }

  async update(id: string, dto: UpdateMemberDto, actorId: string) {
    return this.prisma.tx(async (tx) => {
      const locked = await lockMember(tx, id);
      if (!locked || locked.deleted_at) throw new NotFoundAppException('Member', id);
      const before = await tx.member.findUniqueOrThrow({ where: { id } });
      const phone = dto.phone !== undefined ? this.phoneOrThrow(dto.phone) : undefined;
      if ((phone && phone !== before.phone) || (dto.email && dto.email !== before.email)) {
        await this.assertUnique(tx, phone && phone !== before.phone ? phone : null, dto.email && dto.email !== before.email ? dto.email : null, id);
      }
      const after = await tx.member.update({
        where: { id },
        data: { fullName: dto.fullName, phone, email: dto.email, address: dto.address },
      });
      await this.audit.log(tx, {
        actorId, action: 'member.update', entityType: 'Member', entityId: id,
        before: { fullName: before.fullName, phone: before.phone, email: before.email, address: before.address },
        after: { fullName: after.fullName, phone: after.phone, email: after.email, address: after.address },
      });
      return after;
    }).catch((e) => this.mapUnique(e));
  }

  async setStatus(id: string, status: 'ACTIVE' | 'INACTIVE', reason: string, actorId: string) {
    return this.prisma.tx(async (tx) => {
      const locked = await lockMember(tx, id);
      if (!locked || locked.deleted_at) throw new NotFoundAppException('Member', id);
      if (locked.status === status) return tx.member.findUniqueOrThrow({ where: { id } });
      const member = await tx.member.update({ where: { id }, data: { status } });
      await tx.memberNote.create({ data: { memberId: id, authorId: actorId, body: `[${status === 'ACTIVE' ? 'Activated' : 'Deactivated'}] ${reason}` } });
      await this.audit.log(tx, { actorId, action: status === 'ACTIVE' ? 'member.activate' : 'member.deactivate', entityType: 'Member', entityId: id, before: { status: locked.status }, after: { status }, reason });
      return member;
    });
  }

  async subscriptions(id: string) {
    await this.ensure(id);
    const subs = await this.prisma.subscription.findMany({
      where: { memberId: id },
      orderBy: { createdAt: 'desc' },
      include: { plan: { select: { id: true, name: true } }, renewals: { orderBy: { createdAt: 'desc' } }, freezes: { orderBy: { startDate: 'desc' } } },
    });
    return subs.map((s) => ({ ...s, startDate: fromDbDate(s.startDate), endDate: fromDbDate(s.endDate), plannedStartDate: fromDbDate(s.plannedStartDate) }));
  }

  async payments(id: string, q: PaginationQueryDto) {
    await this.ensure(id);
    const where = { memberId: id };
    const [rows, total] = await Promise.all([
      this.prisma.payment.findMany({ where, include: { method: true, refunds: true, allocations: { include: { invoice: { select: { invoiceNumber: true } } } } }, orderBy: { paidAt: 'desc' }, ...skipTake(q) }),
      this.prisma.payment.count({ where }),
    ]);
    return paginate(rows, total, q);
  }

  async invoices(id: string) {
    await this.ensure(id);
    return this.prisma.invoice.findMany({ where: { memberId: id }, orderBy: { createdAt: 'desc' }, include: { items: true } });
  }

  async debts(id: string) {
    await this.ensure(id);
    const settings = await this.settings.getAll();
    const today = await this.settings.today();
    const debt = await this.ledger.debtSummary(this.prisma, id, today, settings['renewal.debtPolicy']);
    const view = debtSummaryView(debt);
    return {
      ...view,
      debtPolicy: settings['renewal.debtPolicy'],
      renewalBlockedReason: view.renewalBlocked
        ? settings['renewal.debtPolicy'] === 'OVERDUE_ONLY'
          ? 'The member has overdue invoices that must be paid before any renewal'
          : 'The member has unpaid invoices that must be paid before any renewal'
        : null,
    };
  }

  async notes(id: string) {
    await this.ensure(id);
    const notes = await this.prisma.memberNote.findMany({ where: { memberId: id }, orderBy: { createdAt: 'desc' } });
    const authors = await this.prisma.user.findMany({ where: { id: { in: [...new Set(notes.map((n) => n.authorId))] } }, select: { id: true, fullName: true } });
    const names = new Map(authors.map((a) => [a.id, a.fullName]));
    return notes.map((n) => ({ ...n, authorName: names.get(n.authorId) ?? null }));
  }

  async addNote(id: string, body: string, actorId: string) {
    await this.ensure(id);
    const note = await this.prisma.memberNote.create({ data: { memberId: id, authorId: actorId, body } });
    await this.audit.log(this.prisma, { actorId, action: 'member.note', entityType: 'Member', entityId: id });
    return note;
  }

  /** Members with an outstanding balance, with ageing buckets. */
  async debtors(q: PaginationQueryDto & { q?: string; overdueOnly?: boolean }) {
    const today = toDbDate(await this.settings.today());
    const search = q.q ? `%${q.q.replace(/[%_\\]/g, (c) => `\\${c}`)}%` : null;
    const rows = await this.prisma.$queryRaw<
      { member_id: string; full_name: string; member_code: string; phone: string; outstanding: Prisma.Decimal; overdue: Prisma.Decimal; d30: Prisma.Decimal; d60: Prisma.Decimal; d90: Prisma.Decimal; oldest_due: Date; invoices: bigint }[]
    >`
      SELECT m.id AS member_id, m.full_name, m.member_code, m.phone,
             SUM(i.total - i.amount_paid) AS outstanding,
             SUM(CASE WHEN i.due_date < ${today}::date THEN i.total - i.amount_paid ELSE 0 END) AS overdue,
             SUM(CASE WHEN i.due_date < ${today}::date AND i.due_date >= ${today}::date - 30 THEN i.total - i.amount_paid ELSE 0 END) AS d30,
             SUM(CASE WHEN i.due_date < ${today}::date - 30 AND i.due_date >= ${today}::date - 60 THEN i.total - i.amount_paid ELSE 0 END) AS d60,
             SUM(CASE WHEN i.due_date < ${today}::date - 60 THEN i.total - i.amount_paid ELSE 0 END) AS d90,
             MIN(i.due_date) AS oldest_due, COUNT(*) AS invoices
        FROM invoices i JOIN members m ON m.id = i.member_id
       WHERE i.status IN ('ISSUED', 'PARTIALLY_PAID') AND m.deleted_at IS NULL
         AND (${search}::text IS NULL OR m.full_name ILIKE ${search} OR m.member_code ILIKE ${search} OR m.phone LIKE ${search})
       GROUP BY m.id
      HAVING (${q.overdueOnly ?? false} = false OR SUM(CASE WHEN i.due_date < ${today}::date THEN i.total - i.amount_paid ELSE 0 END) > 0)
       ORDER BY outstanding DESC, m.full_name
       LIMIT ${q.pageSize} OFFSET ${(q.page - 1) * q.pageSize}`;
    const totals = await this.prisma.$queryRaw<{ members: bigint; outstanding: Prisma.Decimal | null; overdue: Prisma.Decimal | null }[]>`
      SELECT COUNT(DISTINCT i.member_id) AS members, SUM(i.total - i.amount_paid) AS outstanding,
             SUM(CASE WHEN i.due_date < ${today}::date THEN i.total - i.amount_paid ELSE 0 END) AS overdue
        FROM invoices i JOIN members m ON m.id = i.member_id
       WHERE i.status IN ('ISSUED', 'PARTIALLY_PAID') AND m.deleted_at IS NULL`;
    const t = totals[0];
    return {
      ...paginate(
        rows.map((r) => ({
          memberId: r.member_id, fullName: r.full_name, memberCode: r.member_code, phone: r.phone,
          outstanding: centsToString(toCents(r.outstanding)), overdue: centsToString(toCents(r.overdue)),
          aging: { days0to30: centsToString(toCents(r.d30)), days31to60: centsToString(toCents(r.d60)), days61plus: centsToString(toCents(r.d90)) },
          oldestDueDate: fromDbDate(r.oldest_due), openInvoices: Number(r.invoices),
        })),
        Number(t?.members ?? 0),
        q,
      ),
      totals: { members: Number(t?.members ?? 0), outstanding: centsToString(toCents(t?.outstanding ?? 0)), overdue: centsToString(toCents(t?.overdue ?? 0)) },
    };
  }

  private async outstandingByMember(ids: string[]) {
    const map = new Map<string, number>();
    if (!ids.length) return map;
    const rows = await this.prisma.invoice.groupBy({ by: ['memberId'], where: { memberId: { in: ids }, status: { in: ['ISSUED', 'PARTIALLY_PAID'] } }, _sum: { total: true, amountPaid: true } });
    for (const r of rows) map.set(r.memberId, toCents(r._sum.total ?? 0) - toCents(r._sum.amountPaid ?? 0));
    return map;
  }

  private async ensure(id: string) {
    const m = await this.prisma.member.findFirst({ where: { id, deletedAt: null }, select: { id: true } });
    if (!m) throw new NotFoundAppException('Member', id);
  }

  private phoneOrThrow(phone: string) {
    const p = normalizePhone(phone);
    if (!p) throw new BusinessRuleException(ErrorCodes.VALIDATION_FAILED, 'Phone number must have 7 to 15 digits', { field: 'phone' });
    return p;
  }

  private async assertUnique(tx: Prisma.TransactionClient, phone: string | null, email: string | null, exceptId?: string) {
    const or: Prisma.MemberWhereInput[] = [];
    if (phone) or.push({ phone });
    if (email) or.push({ email: { equals: email, mode: 'insensitive' } });
    if (!or.length) return;
    const dup = await tx.member.findFirst({ where: { deletedAt: null, OR: or, NOT: exceptId ? { id: exceptId } : undefined }, select: { id: true, memberCode: true, fullName: true, phone: true, email: true } });
    if (dup) {
      throw new ConflictAppException(ErrorCodes.DUPLICATE_MEMBER, 'A member with this phone number or email already exists', {
        field: dup.phone === phone ? 'phone' : 'email', memberId: dup.id, memberCode: dup.memberCode, fullName: dup.fullName,
      });
    }
  }

  private mapUnique(e: unknown): never {
    if (e instanceof Prisma.PrismaClientKnownRequestError && e.code === 'P2002') {
      throw new ConflictAppException(ErrorCodes.DUPLICATE_MEMBER, 'A member with this phone number or email already exists');
    }
    const msg = e instanceof Error ? e.message : '';
    if (/members_(phone|email)_live_key/.test(msg)) {
      throw new ConflictAppException(ErrorCodes.DUPLICATE_MEMBER, 'A member with this phone number or email already exists');
    }
    throw e;
  }
}
