import { Injectable } from '@nestjs/common';
import { Prisma } from '@prisma/client';
import { PrismaService, Tx } from '../prisma/prisma.service';
import { RequestContext } from '../common/request-context';
import { PaginationQueryDto, paginate, skipTake } from '../common/dto/pagination.dto';

export interface AuditEntry {
  actorId?: string | null;
  action: string;
  entityType: string;
  entityId?: string | null;
  before?: unknown;
  after?: unknown;
  reason?: string | null;
}

const SECRET_KEYS = /password|token|secret|hash/i;

function scrub(value: unknown): Prisma.InputJsonValue | undefined {
  if (value === undefined || value === null) return undefined;
  return JSON.parse(
    JSON.stringify(value, (k, v) => (k && SECRET_KEYS.test(k) ? '[redacted]' : typeof v === 'bigint' ? v.toString() : v)),
  );
}

@Injectable()
export class AuditService {
  constructor(private readonly prisma: PrismaService) {}

  /** Writes an audit row inside the caller's transaction so it commits or rolls back with the change. */
  async log(db: Tx | PrismaService, entry: AuditEntry) {
    const ctx = RequestContext.get();
    await db.auditLog.create({
      data: {
        actorId: entry.actorId ?? ctx?.userId ?? null,
        action: entry.action,
        entityType: entry.entityType,
        entityId: entry.entityId ?? null,
        before: scrub(entry.before),
        after: scrub(entry.after),
        reason: entry.reason ?? null,
        ip: ctx?.ip?.slice(0, 64) ?? null,
        userAgent: ctx?.userAgent ?? null,
      },
    });
  }

  async list(q: PaginationQueryDto & { entityType?: string; entityId?: string; action?: string; actorId?: string }) {
    const where: Prisma.AuditLogWhereInput = {
      entityType: q.entityType || undefined,
      entityId: q.entityId || undefined,
      action: q.action ? { startsWith: q.action } : undefined,
      actorId: q.actorId || undefined,
    };
    const [rows, total] = await Promise.all([
      this.prisma.auditLog.findMany({ where, orderBy: { createdAt: 'desc' }, ...skipTake(q) }),
      this.prisma.auditLog.count({ where }),
    ]);
    const actorIds = [...new Set(rows.map((r) => r.actorId).filter(Boolean))] as string[];
    const actors = await this.prisma.user.findMany({ where: { id: { in: actorIds } }, select: { id: true, fullName: true } });
    const names = new Map(actors.map((a) => [a.id, a.fullName]));
    return paginate(rows.map((r) => ({ ...r, actorName: r.actorId ? names.get(r.actorId) ?? null : null })), total, q);
  }
}
