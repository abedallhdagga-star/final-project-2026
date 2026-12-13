import { Injectable } from '@nestjs/common';
import { PlanStatus, Prisma } from '@prisma/client';
import { PrismaService } from '../prisma/prisma.service';
import { AuditService } from '../audit/audit.service';
import { BusinessRuleException, ConflictAppException, ErrorCodes, NotFoundAppException } from '../common/errors';
import { paginate, skipTake } from '../common/dto/pagination.dto';
import { CreatePlanDto, PlanQueryDto, UpdatePlanDto } from './plans.dto';

@Injectable()
export class PlansService {
  constructor(private readonly prisma: PrismaService, private readonly audit: AuditService) {}

  async list(q: PlanQueryDto) {
    const where: Prisma.SubscriptionPlanWhereInput = {
      status: q.status,
      name: q.q ? { contains: q.q, mode: 'insensitive' } : undefined,
    };
    const [rows, total] = await Promise.all([
      this.prisma.subscriptionPlan.findMany({ where, orderBy: [{ status: 'asc' }, { price: 'asc' }], ...skipTake(q) }),
      this.prisma.subscriptionPlan.count({ where }),
    ]);
    const counts = await this.prisma.subscription.groupBy({ by: ['planId'], where: { planId: { in: rows.map((r) => r.id) }, status: { in: ['ACTIVE', 'FROZEN'] } }, _count: true });
    const map = new Map(counts.map((c) => [c.planId, c._count]));
    return paginate(rows.map((r) => ({ ...r, activeSubscriptions: map.get(r.id) ?? 0 })), total, q);
  }

  async get(id: string) {
    const plan = await this.prisma.subscriptionPlan.findUnique({ where: { id } });
    if (!plan) throw new NotFoundAppException('Plan', id);
    return plan;
  }

  async create(dto: CreatePlanDto, actorId: string) {
    return this.prisma.tx(async (tx) => {
      await this.assertNameFree(tx, dto.name);
      const plan = await tx.subscriptionPlan.create({ data: { ...dto, name: dto.name.trim(), price: new Prisma.Decimal(dto.price), features: dto.features ?? [] } });
      await this.audit.log(tx, { actorId, action: 'plan.create', entityType: 'SubscriptionPlan', entityId: plan.id, after: plan });
      return plan;
    });
  }

  /** Editing a plan never touches sold subscriptions or issued invoices (they keep their own snapshot). */
  async update(id: string, dto: UpdatePlanDto, actorId: string) {
    return this.prisma.tx(async (tx) => {
      const before = await tx.subscriptionPlan.findUnique({ where: { id } });
      if (!before) throw new NotFoundAppException('Plan', id);
      if (before.status === 'ARCHIVED') throw new BusinessRuleException(ErrorCodes.PLAN_INACTIVE, 'Archived plans cannot be edited');
      if (dto.name && dto.name.trim().toLowerCase() !== before.name.toLowerCase()) await this.assertNameFree(tx, dto.name, id);
      const plan = await tx.subscriptionPlan.update({
        where: { id },
        data: { ...dto, name: dto.name?.trim(), price: dto.price ? new Prisma.Decimal(dto.price) : undefined },
      });
      await this.audit.log(tx, { actorId, action: 'plan.update', entityType: 'SubscriptionPlan', entityId: id, before, after: plan });
      return plan;
    });
  }

  async setStatus(id: string, status: PlanStatus, actorId: string) {
    return this.prisma.tx(async (tx) => {
      const before = await tx.subscriptionPlan.findUnique({ where: { id } });
      if (!before) throw new NotFoundAppException('Plan', id);
      if (before.status === 'ARCHIVED' && status !== 'ARCHIVED') {
        throw new BusinessRuleException(ErrorCodes.PLAN_INACTIVE, 'Archived plans cannot be reactivated; create a new plan instead');
      }
      const plan = await tx.subscriptionPlan.update({ where: { id }, data: { status, archivedAt: status === 'ARCHIVED' ? new Date() : null } });
      await this.audit.log(tx, { actorId, action: `plan.${status.toLowerCase()}`, entityType: 'SubscriptionPlan', entityId: id, before: { status: before.status }, after: { status } });
      return plan;
    });
  }

  private async assertNameFree(tx: Prisma.TransactionClient, name: string, exceptId?: string) {
    const dup = await tx.subscriptionPlan.findFirst({ where: { name: { equals: name.trim(), mode: 'insensitive' }, status: { not: 'ARCHIVED' }, NOT: exceptId ? { id: exceptId } : undefined } });
    if (dup) throw new ConflictAppException(ErrorCodes.CONFLICT, 'A plan with this name already exists');
  }
}
