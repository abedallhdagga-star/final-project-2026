import { INestApplication } from '@nestjs/common';
import { Test } from '@nestjs/testing';
import request from 'supertest';
import { randomUUID } from 'node:crypto';
import { AppModule } from '../src/app.module';
import { configureApp } from '../src/bootstrap';
import { PrismaService } from '../src/prisma/prisma.service';
import { ClockService } from '../src/common/clock.service';
import { SettingsService } from '../src/settings/settings.service';

export type Role = 'admin' | 'manager' | 'accountant' | 'reception';
const CREDENTIALS: Record<Role, [string, string]> = {
  admin: ['admin@test.local', 'Admin@12345'],
  manager: ['manager@test.local', 'Staff@12345'],
  accountant: ['accountant@test.local', 'Staff@12345'],
  reception: ['reception@test.local', 'Staff@12345'],
};

export interface TestContext {
  app: INestApplication;
  prisma: PrismaService;
  clock: ClockService;
  settings: SettingsService;
  tokens: Record<Role, string>;
  api: (role?: Role) => {
    get: (url: string) => request.Test;
    post: (url: string, body?: object, key?: string) => request.Test;
    patch: (url: string, body?: object) => request.Test;
  };
}

export async function createTestApp(): Promise<TestContext> {
  const moduleRef = await Test.createTestingModule({ imports: [AppModule] }).compile();
  const app = moduleRef.createNestApplication({ logger: ['error'] });
  configureApp(app);
  await app.init();
  const http = app.getHttpServer();
  const tokens = {} as Record<Role, string>;
  for (const role of Object.keys(CREDENTIALS) as Role[]) {
    const [email, password] = CREDENTIALS[role];
    const res = await request(http).post('/api/auth/login').send({ email, password });
    if (res.status !== 200) throw new Error(`Login failed for ${role}: ${JSON.stringify(res.body)}`);
    tokens[role] = res.body.accessToken;
  }
  const api = (role: Role = 'admin') => ({
    get: (url: string) => request(http).get(`/api${url}`).set('Authorization', `Bearer ${tokens[role]}`),
    post: (url: string, body: object = {}, key?: string) => {
      const r = request(http).post(`/api${url}`).set('Authorization', `Bearer ${tokens[role]}`);
      if (key) r.set('Idempotency-Key', key);
      return r.send(body);
    },
    patch: (url: string, body: object = {}) => request(http).patch(`/api${url}`).set('Authorization', `Bearer ${tokens[role]}`).send(body),
  });
  return {
    app,
    prisma: app.get(PrismaService),
    clock: app.get(ClockService),
    settings: app.get(SettingsService),
    tokens,
    api,
  };
}

/** Empties business tables (TRUNCATE bypasses the row-level no-delete triggers). */
export async function resetData(ctx: TestContext) {
  await ctx.prisma.$executeRawUnsafe(`
    TRUNCATE member_notes, payment_allocations, refunds, renewal_history, invoice_items, payments, invoices,
             subscription_freezes, subscription_status_changes, subscriptions, notifications, members,
             subscription_plans, idempotency_records, audit_logs, settings, job_runs, job_locks CASCADE`);
  ctx.settings.invalidate();
  ctx.clock.set(null);
}

export const key = () => `test-${randomUUID()}`;

export async function setToday(ctx: TestContext, date: string) {
  // 09:00 in Asia/Hebron (UTC+2 in winter) — safely inside the local day.
  ctx.clock.set(new Date(`${date}T07:00:00Z`));
}

let phoneSeq = 1000000;
export async function makeMember(ctx: TestContext, overrides: Record<string, unknown> = {}) {
  const res = await ctx.api().post('/members', { fullName: `Member ${phoneSeq}`, phone: `0599${phoneSeq++}`, ...overrides });
  if (res.status !== 201) throw new Error(`member: ${JSON.stringify(res.body)}`);
  return res.body as { id: string; memberCode: string };
}

export async function makePlan(ctx: TestContext, overrides: Record<string, unknown> = {}) {
  const res = await ctx.api().post('/plans', {
    name: `Plan ${randomUUID().slice(0, 6)}`, price: '100.00', durationUnit: 'MONTH', durationValue: 1,
    maxFreezeDays: 10, maxFreezeCount: 2, gracePeriodDays: 0, ...overrides,
  });
  if (res.status !== 201) throw new Error(`plan: ${JSON.stringify(res.body)}`);
  return res.body as { id: string };
}

export async function subscribe(ctx: TestContext, memberId: string, planId: string, payment?: string, extra: Record<string, unknown> = {}) {
  const res = await ctx.api().post('/subscriptions', { memberId, planId, ...(payment ? { payment: { amount: payment, method: 'CASH' } } : {}), ...extra }, key());
  return res;
}

/** Ledger invariants that must hold after every scenario. */
export async function assertLedgerConsistent(ctx: TestContext) {
  const bad = await ctx.prisma.$queryRaw<{ id: string }[]>`
    SELECT i.id FROM invoices i
     WHERE i.amount_paid <> COALESCE((SELECT SUM(a.amount) FROM payment_allocations a WHERE a.invoice_id = i.id), 0)
        OR i.amount_paid > i.total OR i.amount_paid < 0`;
  expect(bad).toEqual([]);
  const over = await ctx.prisma.$queryRaw<{ id: string }[]>`
    SELECT p.id FROM payments p WHERE p.kind = 'PAYMENT' AND
      COALESCE((SELECT SUM(a.amount) FROM payment_allocations a WHERE a.payment_id = p.id), 0)
      + COALESCE((SELECT SUM(r.amount) FROM refunds r WHERE r.payment_id = p.id), 0) > p.amount`;
  expect(over).toEqual([]);
  const dupRenewals = await ctx.prisma.$queryRaw<{ invoice_id: string }[]>`
    SELECT invoice_id FROM renewal_history WHERE invoice_id IS NOT NULL GROUP BY invoice_id HAVING COUNT(*) > 1`;
  expect(dupRenewals).toEqual([]);
}
