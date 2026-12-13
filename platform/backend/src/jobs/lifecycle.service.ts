import { Inject, Injectable, Logger } from '@nestjs/common';
import { Cron, CronExpression } from '@nestjs/schedule';
import { Prisma } from '@prisma/client';
import { hostname } from 'node:os';
import { randomUUID } from 'node:crypto';
import { PrismaService } from '../prisma/prisma.service';
import { SubscriptionService } from '../subscriptions/subscription.service';
import { NotificationService } from '../notifications/notification.service';
import { SettingsService } from '../settings/settings.service';
import { APP_CONFIG, AppConfig } from '../config/configuration';
import { addDays, fromDbDate, toDbDate } from '../common/dates';

export const JOB_NAMES = ['freezes', 'expire', 'renewals', 'reminders', 'notifications'] as const;
export type JobName = (typeof JOB_NAMES)[number];

/**
 * Scheduled subscription lifecycle. Every job is idempotent (conditional updates,
 * per-member locks, notification dedupe keys) and guarded by a lease lock so only
 * one instance runs it at a time. Each run is recorded in job_runs.
 */
@Injectable()
export class LifecycleService {
  private readonly logger = new Logger(LifecycleService.name);
  private readonly owner = `${hostname()}:${randomUUID().slice(0, 8)}`;

  constructor(
    private readonly prisma: PrismaService,
    private readonly subscriptions: SubscriptionService,
    private readonly notifications: NotificationService,
    private readonly settings: SettingsService,
    @Inject(APP_CONFIG) private readonly config: AppConfig,
  ) {}

  @Cron(CronExpression.EVERY_10_MINUTES)
  async scheduledLifecycle() {
    if (!this.config.jobsEnabled) return;
    await this.run('freezes');
    await this.run('expire');
    await this.run('renewals');
  }

  @Cron(CronExpression.EVERY_HOUR)
  async scheduledReminders() {
    if (this.config.jobsEnabled) await this.run('reminders');
  }

  @Cron(CronExpression.EVERY_MINUTE)
  async scheduledDispatch() {
    if (this.config.jobsEnabled) await this.run('notifications');
  }

  async run(job: JobName): Promise<unknown> {
    if (!(await this.acquire(job))) return { skipped: 'locked' };
    const runRow = await this.prisma.jobRun.create({ data: { job, status: 'RUNNING' } });
    try {
      const result = await this.execute(job);
      await this.prisma.jobRun.update({ where: { id: runRow.id }, data: { status: 'SUCCESS', finishedAt: new Date(), result: result as Prisma.InputJsonValue } });
      return result;
    } catch (err) {
      this.logger.error(`Job ${job} failed`, (err as Error).stack);
      await this.prisma.jobRun.update({ where: { id: runRow.id }, data: { status: 'FAILED', finishedAt: new Date(), error: (err as Error).message.slice(0, 1000) } });
      throw err;
    } finally {
      await this.release(job);
    }
  }

  private async execute(job: JobName) {
    switch (job) {
      case 'freezes': {
        const r = await this.subscriptions.processFreezes();
        await this.notifyFreezes(r.started, 'FREEZE_STARTED');
        await this.notifyFreezes(r.completed, 'FREEZE_ENDED');
        return { started: r.started.length, completed: r.completed.length };
      }
      case 'expire': {
        const ids = await this.subscriptions.expireDue();
        for (const id of ids) {
          const s = await this.prisma.subscription.findUniqueOrThrow({ where: { id }, include: { member: true, plan: true } });
          await this.notifications.enqueue(this.prisma, {
            memberId: s.memberId, type: 'EXPIRED', dedupeKey: `EXPIRED:${s.id}:${fromDbDate(s.endDate)}`,
            vars: { name: s.member.fullName, plan: s.plan.name, endDate: fromDbDate(s.endDate) ?? '', business: '' },
          });
        }
        return { expired: ids.length };
      }
      case 'renewals':
        return { applied: await this.subscriptions.reevaluateAll() };
      case 'reminders':
        return { queued: await this.queueReminders() };
      case 'notifications':
        return { sent: await this.notifications.dispatchPending() };
    }
  }

  /** Reminder N days before the end date; dedupe key includes the end date so a renewal resets it. */
  async queueReminders() {
    const today = await this.settings.today();
    const days = await this.settings.get('notifications.expiryReminderDays');
    let queued = 0;
    for (const d of days) {
      const target = addDays(today, d);
      const subs = await this.prisma.subscription.findMany({
        where: { status: 'ACTIVE', endDate: toDbDate(target), member: { deletedAt: null } },
        include: { member: true, plan: true },
      });
      for (const s of subs) {
        queued += await this.notifications.enqueue(this.prisma, {
          memberId: s.memberId, type: 'EXPIRY_REMINDER', dedupeKey: `EXPIRY_REMINDER:${s.id}:${target}:${d}`,
          vars: { name: s.member.fullName, plan: s.plan.name, endDate: target, days: d, business: '' },
        });
      }
    }
    return queued;
  }

  private async notifyFreezes(ids: string[], type: 'FREEZE_STARTED' | 'FREEZE_ENDED') {
    for (const id of ids) {
      const f = await this.prisma.subscriptionFreeze.findUniqueOrThrow({ where: { id }, include: { subscription: { include: { member: true, plan: true } } } });
      await this.notifications.enqueue(this.prisma, {
        memberId: f.subscription.memberId, type, dedupeKey: `${type}:${f.id}`,
        vars: { name: f.subscription.member.fullName, plan: f.subscription.plan.name, endDate: fromDbDate(f.subscription.endDate) ?? '', business: '' },
      });
    }
  }

  private async acquire(job: string): Promise<boolean> {
    const rows = await this.prisma.$queryRaw<{ name: string }[]>`
      INSERT INTO job_locks (name, owner, locked_until) VALUES (${job}, ${this.owner}, now() + interval '15 minutes')
      ON CONFLICT (name) DO UPDATE SET owner = EXCLUDED.owner, locked_until = EXCLUDED.locked_until
        WHERE job_locks.locked_until < now()
      RETURNING name`;
    return rows.length === 1;
  }

  private async release(job: string) {
    await this.prisma.$executeRaw`UPDATE job_locks SET locked_until = now() WHERE name = ${job} AND owner = ${this.owner}`;
  }

  recentRuns() {
    return this.prisma.jobRun.findMany({ orderBy: { startedAt: 'desc' }, take: 50 });
  }
}
