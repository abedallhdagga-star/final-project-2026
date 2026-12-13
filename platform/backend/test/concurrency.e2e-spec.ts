import { TestContext, createTestApp, resetData, makeMember, makePlan, subscribe, setToday, key, assertLedgerConsistent } from './helpers';

describe('Concurrency and duplicate renewal prevention', () => {
  let ctx: TestContext;
  beforeAll(async () => { ctx = await createTestApp(); });
  afterAll(async () => { await ctx.app.close(); });
  beforeEach(async () => {
    await resetData(ctx);
    await setToday(ctx, '2026-03-10');
  });
  afterEach(async () => { await assertLedgerConsistent(ctx); });

  it('a repeated renewal request (same key) renews exactly once even when sent concurrently', async () => {
    const m = await makeMember(ctx);
    const p = await makePlan(ctx, { price: '100.00' });
    const s = (await subscribe(ctx, m.id, p.id, '100.00')).body.subscription;
    const k = key();
    const results = await Promise.all(Array.from({ length: 5 }, () => ctx.api().post(`/subscriptions/${s.id}/renew`, { payment: { amount: '100.00', method: 'CASH' } }, k)));
    expect(results.map((r) => r.status)).toEqual([201, 201, 201, 201, 201]);
    expect(await ctx.prisma.renewalHistory.count({ where: { subscriptionId: s.id, type: 'MANUAL' } })).toBe(1);
    expect(await ctx.prisma.payment.count()).toBe(2);
    expect((await ctx.api().get(`/subscriptions/${s.id}`)).body.endDate).toBe('2026-05-09');
  });

  it('concurrent renewal requests with different keys create only one pending renewal', async () => {
    const m = await makeMember(ctx);
    const p = await makePlan(ctx, { price: '100.00' });
    const s = (await subscribe(ctx, m.id, p.id, '100.00')).body.subscription;
    const results = await Promise.all(Array.from({ length: 6 }, () => ctx.api().post(`/subscriptions/${s.id}/renew`, {}, key())));
    const ok = results.filter((r) => r.status === 201);
    const conflicts = results.filter((r) => r.status === 409);
    expect(ok).toHaveLength(1);
    expect(conflicts).toHaveLength(5);
    expect(conflicts.every((r) => r.body.code === 'RENEWAL_ALREADY_PENDING')).toBe(true);
    expect(await ctx.prisma.invoice.count({ where: { subscriptionId: s.id, type: 'RENEWAL' } })).toBe(1);
  });

  it('two concurrent payments for one pending renewal apply it once; the extra money stays as credit', async () => {
    const m = await makeMember(ctx);
    const p = await makePlan(ctx, { price: '100.00' });
    const s = (await subscribe(ctx, m.id, p.id, '100.00')).body.subscription;
    await ctx.api().post(`/subscriptions/${s.id}/renew`, {}, key()).expect(201);
    const results = await Promise.all([
      ctx.api().post('/payments', { memberId: m.id, amount: '100.00', method: 'CASH' }, key()),
      ctx.api().post('/payments', { memberId: m.id, amount: '100.00', method: 'CARD' }, key()),
    ]);
    expect(results.map((r) => r.status)).toEqual([201, 201]);
    expect(results.flatMap((r) => r.body.renewalsApplied)).toHaveLength(1);
    expect(await ctx.prisma.renewalHistory.count({ where: { subscriptionId: s.id } })).toBe(2);
    const debts = await ctx.api().get(`/members/${m.id}/debts`);
    expect(debts.body).toMatchObject({ outstanding: '0.00', credit: '100.00' });
    expect((await ctx.api().get(`/subscriptions/${s.id}`)).body.endDate).toBe('2026-05-09');
  });

  it('parallel payments and refunds on one member keep the ledger consistent', async () => {
    const m = await makeMember(ctx);
    for (let i = 0; i < 3; i++) await ctx.api().post('/invoices', { memberId: m.id, items: [{ description: `I${i}`, unitPrice: '33.33' }] }, key());
    const pays = await Promise.all(Array.from({ length: 8 }, (_, i) => ctx.api().post('/payments', { memberId: m.id, amount: `${10 + i}.01`, method: 'CASH' }, key())));
    expect(pays.every((r) => r.status === 201)).toBe(true);
    const refunds = await Promise.all(pays.slice(0, 4).map((p) => ctx.api('accountant').post(`/payments/${p.body.payment.id}/refund`, { amount: '5.00', reason: 'parallel' }, key())));
    expect(refunds.every((r) => r.status === 201)).toBe(true);
    const totalPaid = pays.reduce((s, r) => s + Math.round(Number(r.body.payment.amount) * 100), 0) - 4 * 500;
    const debts = await ctx.api().get(`/members/${m.id}/debts`);
    const outstanding = Math.round(Number(debts.body.outstanding) * 100);
    const credit = Math.round(Number(debts.body.credit) * 100);
    expect(9999 - outstanding + credit).toBe(totalPaid);
  });
});
