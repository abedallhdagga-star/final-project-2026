import { Inject, Injectable, Logger } from '@nestjs/common';
import { NotificationChannel, Prisma } from '@prisma/client';
import { PrismaService, Tx } from '../prisma/prisma.service';
import { SettingsService } from '../settings/settings.service';
import { APP_CONFIG, AppConfig } from '../config/configuration';
import { EmailChannel, NotConfiguredChannel, NotificationChannelAdapter } from './channels';
import { render, TemplateKey } from './templates';
import { paginate, skipTake, PaginationQueryDto } from '../common/dto/pagination.dto';

const MAX_ATTEMPTS = 5;

@Injectable()
export class NotificationService {
  private readonly logger = new Logger(NotificationService.name);
  private readonly adapters: Record<NotificationChannel, NotificationChannelAdapter>;

  constructor(
    private readonly prisma: PrismaService,
    private readonly settings: SettingsService,
    @Inject(APP_CONFIG) config: AppConfig,
  ) {
    this.adapters = { EMAIL: new EmailChannel(config.mail), SMS: new NotConfiguredChannel('SMS'), WHATSAPP: new NotConfiguredChannel('WHATSAPP') };
  }

  /**
   * Queues a message on every enabled channel. The dedupe key makes this idempotent:
   * the same event never produces two notifications on the same channel.
   */
  async enqueue(db: Tx | PrismaService, input: { memberId: string; type: TemplateKey; dedupeKey: string; vars: Parameters<typeof render>[1] }) {
    const s = await this.settings.getAll();
    const member = await db.member.findUnique({ where: { id: input.memberId }, select: { email: true, phone: true } });
    if (!member) return 0;
    const msg = render(input.type, { ...input.vars, business: s['business.name'] });
    const rows: Prisma.NotificationCreateManyInput[] = s['notifications.channels'].map((channel) => {
      const recipient = channel === 'EMAIL' ? member.email : member.phone;
      return {
        memberId: input.memberId,
        channel,
        type: input.type,
        dedupeKey: `${input.dedupeKey}:${channel}`,
        recipient,
        subject: msg.subject,
        body: msg.body,
        status: recipient ? 'PENDING' : 'SKIPPED',
        lastError: recipient ? null : `Member has no ${channel === 'EMAIL' ? 'email' : 'phone'}`,
      };
    });
    const res = await db.notification.createMany({ data: rows, skipDuplicates: true });
    return res.count;
  }

  /** Sends pending messages. Rows are claimed with SKIP LOCKED so parallel workers never double-send. */
  async dispatchPending(limit = 50) {
    let sent = 0;
    for (let i = 0; i < limit; i++) {
      const done = await this.prisma.tx(async (tx) => {
        const rows = await tx.$queryRaw<{ id: string }[]>`
          SELECT id FROM notifications WHERE status = 'PENDING' AND attempts < ${MAX_ATTEMPTS}
          ORDER BY created_at LIMIT 1 FOR UPDATE SKIP LOCKED`;
        if (!rows.length) return null;
        const n = await tx.notification.findUniqueOrThrow({ where: { id: rows[0].id } });
        try {
          const r = await this.adapters[n.channel].send({ recipient: n.recipient!, subject: n.subject ?? '', body: n.body });
          await tx.notification.update({
            where: { id: n.id },
            data: r.status === 'SENT'
              ? { status: 'SENT', sentAt: new Date(), attempts: { increment: 1 }, lastError: null }
              : { status: 'SKIPPED', attempts: { increment: 1 }, lastError: r.reason },
          });
          return r.status === 'SENT';
        } catch (err) {
          const attempts = n.attempts + 1;
          await tx.notification.update({
            where: { id: n.id },
            data: { attempts, status: attempts >= MAX_ATTEMPTS ? 'FAILED' : 'PENDING', lastError: (err as Error).message.slice(0, 500) },
          });
          this.logger.warn(`Notification ${n.id} failed (attempt ${attempts})`);
          return false;
        }
      }, { timeoutMs: 60_000 });
      if (done === null) break;
      if (done) sent++;
    }
    return sent;
  }

  async list(q: PaginationQueryDto & { status?: string; memberId?: string }) {
    const where: Prisma.NotificationWhereInput = { status: q.status as Prisma.NotificationWhereInput['status'], memberId: q.memberId };
    const [rows, total] = await Promise.all([
      this.prisma.notification.findMany({ where, orderBy: { createdAt: 'desc' }, include: { member: { select: { fullName: true, memberCode: true } } }, ...skipTake(q) }),
      this.prisma.notification.count({ where }),
    ]);
    return paginate(rows, total, q);
  }

  channelStatus() {
    return Object.values(this.adapters).map((a) => ({ channel: a.channel, configured: a.isConfigured() }));
  }
}
