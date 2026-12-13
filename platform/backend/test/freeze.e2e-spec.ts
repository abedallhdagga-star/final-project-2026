import { TestContext, createTestApp, resetData, makeMember, makePlan, subscribe, setToday, assertLedgerConsistent } from './helpers';

describe('Subscription freeze', () => {
  let ctx: TestContext;
  let subId: string;
  beforeAll(async () => { ctx = await createTestApp(); });
  afterAll(async () => { await ctx.app.close(); });
  beforeEach(async () => {
    await resetData(ctx);
    await setToday(ctx, '2026-03-10');
    const m = await makeMember(ctx);
    const p = await makePlan(ctx, { price: '100.00', maxFreezeDays: 10, maxFreezeCount: 2 });
    subId = (await subscribe(ctx, m.id, p.id, '100.00')).body.subscription.id;
  });
  afterEach(async () => { await assertLedgerConsistent(ctx); });

  it('freezes today and resumes early, crediting only the frozen days', async () => {
    const f = await ctx.api('reception').post(`/subscriptions/${subId}/freeze`, { endDate: '2026-03-14', reason: 'Medical leave' });
    expect(f.status).toBe(201);
    expect(f.body.freeze.status).toBe('ACTIVE');
    expect(f.body.subscription.status).toBe('FROZEN');
    await setToday(ctx, '2026-03-13');
    const r = await ctx.api('reception').post(`/subscriptions/${subId}/resume`);
    expect(r.status).toBe(201);
    expect(r.body).toMatchObject({ creditedDays: 3, previousEndDate: '2026-04-09', newEndDate: '2026-04-12' });
    expect(r.body.subscription).toMatchObject({ status: 'ACTIVE', endDate: '2026-04-12', frozenDaysUsed: 3 });
    const freeze = await ctx.prisma.subscriptionFreeze.findFirstOrThrow({ where: { subscriptionId: subId } });
    expect(freeze.status).toBe('COMPLETED');
  });

  it('enforces the freeze allowance and the maximum number of freezes', async () => {
    const tooLong = await ctx.api().post(`/subscriptions/${subId}/freeze`, { startDate: '2026-03-11', endDate: '2026-03-21', reason: 'Trip' });
    expect(tooLong.status).toBe(422);
    expect(tooLong.body.code).toBe('FREEZE_LIMIT_EXCEEDED');
    expect(tooLong.body.details).toMatchObject({ requestedDays: 11, remainingDays: 10 });
    await ctx.api().post(`/subscriptions/${subId}/freeze`, { startDate: '2026-03-11', endDate: '2026-03-12', reason: 'Trip A' }).expect(201);
    await ctx.api().post(`/subscriptions/${subId}/freeze`, { startDate: '2026-03-20', endDate: '2026-03-21', reason: 'Trip B' }).expect(201);
    const third = await ctx.api().post(`/subscriptions/${subId}/freeze`, { startDate: '2026-03-25', endDate: '2026-03-25', reason: 'Trip C' });
    expect(third.status).toBe(422);
    expect(third.body.code).toBe('FREEZE_LIMIT_EXCEEDED');
    const overridden = await ctx.api('manager').post(`/subscriptions/${subId}/freeze`, { startDate: '2026-03-25', endDate: '2026-03-25', reason: 'Trip C', override: { reason: 'Family emergency' } });
    expect(overridden.status).toBe(201);
    expect(overridden.body.freeze.overrideReason).toBe('Family emergency');
  });

  it('prevents overlapping freeze periods and past start dates', async () => {
    await ctx.api().post(`/subscriptions/${subId}/freeze`, { startDate: '2026-03-20', endDate: '2026-03-22', reason: 'Trip A' }).expect(201);
    const overlap = await ctx.api().post(`/subscriptions/${subId}/freeze`, { startDate: '2026-03-22', endDate: '2026-03-23', reason: 'Trip B' });
    expect(overlap.status).toBe(409);
    expect(overlap.body.code).toBe('FREEZE_OVERLAP');
    const past = await ctx.api().post(`/subscriptions/${subId}/freeze`, { startDate: '2026-03-01', endDate: '2026-03-02', reason: 'Trip B' });
    expect(past.status).toBe(422);
    expect(past.body.code).toBe('FREEZE_INVALID_DATES');
  });

  it('starts and completes scheduled freezes in the background job, idempotently', async () => {
    await ctx.api().post(`/subscriptions/${subId}/freeze`, { startDate: '2026-03-20', endDate: '2026-03-22', reason: 'Conference' }).expect(201);
    await setToday(ctx, '2026-03-20');
    await ctx.api().post('/jobs/freezes/run').expect(201);
    await ctx.api().post('/jobs/freezes/run').expect(201);
    expect((await ctx.api().get(`/subscriptions/${subId}`)).body.status).toBe('FROZEN');
    // Expiry never touches frozen subscriptions.
    await ctx.api().post('/jobs/expire/run').expect(201);
    await setToday(ctx, '2026-03-23');
    await ctx.api().post('/jobs/freezes/run').expect(201);
    await ctx.api().post('/jobs/freezes/run').expect(201);
    const s = (await ctx.api().get(`/subscriptions/${subId}`)).body;
    expect(s).toMatchObject({ status: 'ACTIVE', endDate: '2026-04-12', frozenDaysUsed: 3 });
  });

  it('refuses to freeze expired or cancelled subscriptions', async () => {
    await ctx.api('manager').post(`/subscriptions/${subId}/cancel`, { reason: 'Left' }).expect(201);
    const r = await ctx.api('manager').post(`/subscriptions/${subId}/freeze`, { endDate: '2026-03-12', reason: 'Travel', override: { reason: 'try anyway' } });
    expect(r.status).toBe(422);
    expect(r.body.code).toBe('FREEZE_NOT_ALLOWED');
  });

  it('allows paying and renewing while frozen; the renewal stacks on the end date', async () => {
    await ctx.api().post(`/subscriptions/${subId}/freeze`, { endDate: '2026-03-14', reason: 'Leave' }).expect(201);
    const r = await ctx.api().post(`/subscriptions/${subId}/renew`, { payment: { amount: '100.00', method: 'CASH' } }, `k-${Date.now()}-frz`);
    expect(r.status).toBe(201);
    expect(r.body.subscription).toMatchObject({ status: 'FROZEN', endDate: '2026-05-09', maxFreezeDays: 20 });
    await setToday(ctx, '2026-03-15');
    await ctx.api().post('/jobs/freezes/run').expect(201);
    expect((await ctx.api().get(`/subscriptions/${subId}`)).body).toMatchObject({ status: 'ACTIVE', endDate: '2026-05-14' });
  });
});
