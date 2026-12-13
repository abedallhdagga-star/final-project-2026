import request from 'supertest';
import { TestContext, createTestApp, resetData, makeMember, makePlan, subscribe, setToday, key } from './helpers';

describe('Lifecycle jobs', () => {
  let ctx: TestContext;
  beforeAll(async () => { ctx = await createTestApp(); });
  afterAll(async () => { await ctx.app.close(); });
  beforeEach(async () => {
    await resetData(ctx);
    await setToday(ctx, '2026-03-10');
  });

  it('expires subscriptions after end date + grace period, idempotently', async () => {
    const m = await makeMember(ctx, { email: 'exp@example.com' });
    const p = await makePlan(ctx, { price: '100.00', gracePeriodDays: 2 });
    const s = (await subscribe(ctx, m.id, p.id, '100.00')).body.subscription;
    await setToday(ctx, '2026-04-11'); // end 04-09 + 2 grace days → still active
    await ctx.api().post('/jobs/expire/run').expect(201);
    expect((await ctx.api().get(`/subscriptions/${s.id}`)).body.status).toBe('ACTIVE');
    await setToday(ctx, '2026-04-12');
    const first = await ctx.api().post('/jobs/expire/run');
    const second = await ctx.api().post('/jobs/expire/run');
    expect(first.body).toEqual({ expired: 1 });
    expect(second.body).toEqual({ expired: 0 });
    expect((await ctx.api().get(`/subscriptions/${s.id}`)).body.status).toBe('EXPIRED');
    expect(await ctx.prisma.notification.count({ where: { type: 'EXPIRED' } })).toBe(1);
    expect(await ctx.prisma.subscriptionStatusChange.count({ where: { subscriptionId: s.id, toStatus: 'EXPIRED' } })).toBe(1);
  });

  it('queues expiry reminders once per subscription and day', async () => {
    const m = await makeMember(ctx, { email: 'rem@example.com' });
    const p = await makePlan(ctx, { price: '100.00' });
    await subscribe(ctx, m.id, p.id, '100.00');
    await setToday(ctx, '2026-04-02'); // 7 days before 04-09
    await ctx.api().post('/jobs/reminders/run').expect(201);
    await ctx.api().post('/jobs/reminders/run').expect(201);
    expect(await ctx.prisma.notification.count({ where: { type: 'EXPIRY_REMINDER' } })).toBe(1);
    const dispatched = await ctx.api().post('/jobs/notifications/run');
    expect(dispatched.status).toBe(201);
    // SMTP is not configured in tests: the message is kept as SKIPPED, never lost or duplicated.
    expect(await ctx.prisma.notification.count({ where: { status: 'SKIPPED' } })).toBe(1);
  });
});

describe('Authentication and role permissions', () => {
  let ctx: TestContext;
  beforeAll(async () => { ctx = await createTestApp(); });
  afterAll(async () => { await ctx.app.close(); });
  beforeEach(async () => { await resetData(ctx); });

  it('requires authentication', async () => {
    const res = await request(ctx.app.getHttpServer()).get('/api/members');
    expect(res.status).toBe(401);
    expect(res.body.code).toBe('UNAUTHORIZED');
    const bad = await request(ctx.app.getHttpServer()).post('/api/auth/login').send({ email: 'admin@test.local', password: 'wrong-password' });
    expect(bad.status).toBe(401);
    expect(bad.body.code).toBe('INVALID_CREDENTIALS');
  });

  it('enforces role permissions on sensitive actions', async () => {
    const m = await makeMember(ctx);
    const p = await makePlan(ctx, { price: '100.00' });
    const s = await subscribe(ctx, m.id, p.id, '100.00');
    // Receptionist: can sell and take payments, but cannot refund, cancel, edit plans or read reports.
    expect((await ctx.api('reception').post('/payments', { memberId: m.id, amount: '5.00', method: 'CASH' }, key())).status).toBe(201);
    const refund = await ctx.api('reception').post(`/payments/${s.body.payment.id}/refund`, { amount: '1.00', reason: 'test' }, key());
    expect(refund.status).toBe(403);
    expect(refund.body.details.missing).toEqual(['payments.refund']);
    expect((await ctx.api('reception').post(`/subscriptions/${s.body.subscription.id}/cancel`, { reason: 'test' })).status).toBe(403);
    expect((await ctx.api('reception').post('/plans', { name: 'X', price: '1.00', durationUnit: 'DAY', durationValue: 1 })).status).toBe(403);
    expect((await ctx.api('reception').get('/reports/revenue')).status).toBe(403);
    // Accountant: refunds and reports, but no selling or member edits.
    expect((await ctx.api('accountant').post('/subscriptions', { memberId: m.id, planId: p.id }, key())).status).toBe(403);
    expect((await ctx.api('accountant').patch(`/members/${m.id}`, { address: 'x' })).status).toBe(403);
    expect((await ctx.api('accountant').get('/reports/revenue')).status).toBe(200);
    // Manager: everything operational, but not staff accounts or settings.
    expect((await ctx.api('manager').post('/users', { email: 'x@test.local', fullName: 'X', role: 'RECEPTIONIST', password: 'Password123' })).status).toBe(403);
    expect((await ctx.api('manager').patch('/settings', { values: { 'renewal.debtPolicy': 'OVERDUE_ONLY' } })).status).toBe(403);
    expect((await ctx.api('admin').patch('/settings', { values: { 'renewal.debtPolicy': 'OVERDUE_ONLY' } })).status).toBe(200);
  });

  it('rotates refresh tokens and revokes the family when an old token is reused', async () => {
    const http = ctx.app.getHttpServer();
    const login = await request(http).post('/api/auth/login').send({ email: 'manager@test.local', password: 'Staff@12345' });
    const cookie = login.headers['set-cookie'][0].split(';')[0];
    const r1 = await request(http).post('/api/auth/refresh').set('Cookie', cookie);
    expect(r1.status).toBe(200);
    const newCookie = r1.headers['set-cookie'][0].split(';')[0];
    const reuse = await request(http).post('/api/auth/refresh').set('Cookie', cookie);
    expect(reuse.status).toBe(401);
    const afterReuse = await request(http).post('/api/auth/refresh').set('Cookie', newCookie);
    expect(afterReuse.status).toBe(401);
  });

  it('never lets the last Super Admin be demoted or disabled', async () => {
    const admin = await ctx.prisma.user.findFirstOrThrow({ where: { email: 'admin@test.local' } });
    const res = await ctx.api('admin').patch(`/users/${admin.id}`, { isActive: false });
    expect(res.status).toBe(422);
    expect(res.body.code).toBe('LAST_SUPER_ADMIN');
  });
});
