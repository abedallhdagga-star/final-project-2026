import { TestContext, createTestApp, resetData, makeMember, makePlan, subscribe, setToday, key, assertLedgerConsistent } from './helpers';

describe('Subscriptions, renewals and debts', () => {
  let ctx: TestContext;
  beforeAll(async () => { ctx = await createTestApp(); });
  afterAll(async () => { await ctx.app.close(); });
  beforeEach(async () => {
    await resetData(ctx);
    await setToday(ctx, '2026-03-10');
  });
  afterEach(async () => { await assertLedgerConsistent(ctx); });

  it('creates a fully paid subscription that is active with calculated dates', async () => {
    const m = await makeMember(ctx);
    const p = await makePlan(ctx, { price: '100.00' });
    const res = await subscribe(ctx, m.id, p.id, '100.00');
    expect(res.status).toBe(201);
    expect(res.body.activated).toBe(true);
    expect(res.body.subscription).toMatchObject({ status: 'ACTIVE', startDate: '2026-03-10', endDate: '2026-04-09', amountPaid: '100.00', outstandingBalance: '0.00' });
    expect(res.body.invoice.status).toBe('PAID');
    expect(res.body.renewal.type).toBe('INITIAL');
  });

  it('keeps an unpaid subscription pending and activates it automatically when paid', async () => {
    const m = await makeMember(ctx);
    const p = await makePlan(ctx, { price: '100.00' });
    const created = await subscribe(ctx, m.id, p.id);
    expect(created.status).toBe(201);
    expect(created.body.subscription.status).toBe('PENDING');
    expect(created.body.balance.outstanding).toBe('100.00');
    await setToday(ctx, '2026-03-12');
    const pay = await ctx.api().post('/payments', { memberId: m.id, amount: '100.00', method: 'CASH' }, key());
    expect(pay.status).toBe(201);
    expect(pay.body.renewalsApplied).toHaveLength(1);
    const sub = await ctx.api().get(`/subscriptions/${created.body.subscription.id}`);
    expect(sub.body).toMatchObject({ status: 'ACTIVE', startDate: '2026-03-12', endDate: '2026-04-11' });
  });

  it('applies a discount and refuses one larger than the price', async () => {
    const m = await makeMember(ctx);
    const p = await makePlan(ctx, { price: '100.00' });
    const ok = await ctx.api().post('/subscriptions', { memberId: m.id, planId: p.id, discount: '20.00', payment: { amount: '80.00', method: 'CARD' } }, key());
    expect(ok.body.invoice).toMatchObject({ subtotal: '100', discount: '20', total: '80', status: 'PAID' });
    const m2 = await makeMember(ctx);
    const bad = await ctx.api().post('/subscriptions', { memberId: m2.id, planId: p.id, discount: '120.00' }, key());
    expect(bad.status).toBe(422);
    expect(bad.body.code).toBe('INVALID_DISCOUNT');
  });

  it('prevents overlapping subscriptions unless an authorised override is given', async () => {
    const m = await makeMember(ctx);
    const p = await makePlan(ctx);
    await subscribe(ctx, m.id, p.id, '100.00');
    const overlap = await subscribe(ctx, m.id, p.id, '100.00');
    expect(overlap.status).toBe(409);
    expect(overlap.body.code).toBe('SUBSCRIPTION_OVERLAP');
    expect(overlap.body.details.nextAvailableStart).toBe('2026-04-10');
    // Nothing was saved: still one payment only.
    expect(await ctx.prisma.payment.count()).toBe(1);
    const queued = await subscribe(ctx, m.id, p.id, '100.00', { startDate: '2026-04-10' });
    expect(queued.status).toBe(201);
    expect(queued.body.subscription).toMatchObject({ startDate: '2026-04-10', endDate: '2026-05-09' });
    const denied = await ctx.api('reception').post('/subscriptions', { memberId: m.id, planId: p.id, override: { reason: 'Second desk for partner' } }, key());
    expect(denied.status).toBe(403);
    expect(denied.body.code).toBe('OVERRIDE_NOT_PERMITTED');
    const allowed = await ctx.api('manager').post('/subscriptions', { memberId: m.id, planId: p.id, override: { reason: 'Second desk for partner' }, payment: { amount: '100.00', method: 'CASH' } }, key());
    expect(allowed.status).toBe(201);
    expect(allowed.body.bypassed).toContain('OVERLAP');
    const audit = await ctx.prisma.auditLog.findFirst({ where: { action: 'subscription.create_override' } });
    expect(audit?.reason).toBe('Second desk for partner');
  });

  it('renews successfully: extends from the current end date and records history', async () => {
    const m = await makeMember(ctx);
    const p = await makePlan(ctx, { price: '100.00' });
    const s = (await subscribe(ctx, m.id, p.id, '100.00')).body.subscription;
    await setToday(ctx, '2026-04-05');
    const r = await ctx.api().post(`/subscriptions/${s.id}/renew`, { payment: { amount: '100.00', method: 'CASH' } }, key());
    expect(r.status).toBe(201);
    expect(r.body.status).toBe('RENEWED');
    expect(r.body.subscription).toMatchObject({ status: 'ACTIVE', startDate: '2026-03-10', endDate: '2026-05-09' });
    expect(r.body.renewal).toMatchObject({ type: 'MANUAL', previousEndDate: '2026-04-09T00:00:00.000Z', periodStart: '2026-04-10T00:00:00.000Z', periodEnd: '2026-05-09T00:00:00.000Z' });
    const hist = await ctx.api().get(`/subscriptions/${s.id}/history`);
    expect(hist.body.renewals).toHaveLength(2);
  });

  it('renewing an expired subscription starts a new period today', async () => {
    const m = await makeMember(ctx);
    const p = await makePlan(ctx, { price: '100.00' });
    const s = (await subscribe(ctx, m.id, p.id, '100.00')).body.subscription;
    await setToday(ctx, '2026-05-01');
    await ctx.api().post('/jobs/expire/run').expect(201);
    expect((await ctx.api().get(`/subscriptions/${s.id}`)).body.status).toBe('EXPIRED');
    const r = await ctx.api().post(`/subscriptions/${s.id}/renew`, { payment: { amount: '100.00', method: 'CASH' } }, key());
    expect(r.body.subscription).toMatchObject({ status: 'ACTIVE', endDate: '2026-05-31' });
  });

  it('blocks renewal while previous debts exist and saves nothing', async () => {
    const m = await makeMember(ctx);
    const p = await makePlan(ctx, { price: '100.00' });
    const s = (await subscribe(ctx, m.id, p.id, '100.00')).body.subscription;
    await ctx.api().post('/invoices', { memberId: m.id, items: [{ description: 'Meeting room', unitPrice: '40.00' }] }, key()).expect(201);
    const before = await ctx.prisma.payment.count();
    const r = await ctx.api().post(`/subscriptions/${s.id}/renew`, {}, key());
    expect(r.status).toBe(422);
    expect(r.body.code).toBe('RENEWAL_BLOCKED_DEBT');
    expect(r.body.details).toMatchObject({ outstandingDebt: '40.00', renewalAmount: '100.00', amountRequired: '140.00' });
    // A payment that clears the debt but not the renewal is refused atomically (rule 8).
    const short = await ctx.api().post(`/subscriptions/${s.id}/renew`, { payment: { amount: '120.00', method: 'CASH' } }, key());
    expect(short.status).toBe(422);
    expect(short.body.code).toBe('PAYMENT_INSUFFICIENT');
    expect(short.body.details.shortfall).toBe('20.00');
    expect(await ctx.prisma.payment.count()).toBe(before);
    expect(await ctx.prisma.invoice.count({ where: { type: 'RENEWAL' } })).toBe(0);
    const debts = await ctx.api().get(`/members/${m.id}/debts`);
    expect(debts.body).toMatchObject({ outstanding: '40.00', renewalBlocked: true });
    expect(debts.body.renewalBlockedReason).toBeTruthy();
  });

  it('renews when one payment clears previous debts and covers the renewal', async () => {
    const m = await makeMember(ctx);
    const p = await makePlan(ctx, { price: '100.00' });
    const s = (await subscribe(ctx, m.id, p.id, '100.00')).body.subscription;
    await ctx.api().post('/invoices', { memberId: m.id, items: [{ description: 'Locker', unitPrice: '40.00' }] }, key()).expect(201);
    const r = await ctx.api().post(`/subscriptions/${s.id}/renew`, { payment: { amount: '140.00', method: 'CASH' } }, key());
    expect(r.status).toBe(201);
    expect(r.body.status).toBe('RENEWED');
    expect(r.body.balance).toMatchObject({ outstanding: '0.00', credit: '0.00' });
    expect(r.body.subscription.endDate).toBe('2026-05-09');
  });

  it('handles partial payments without marking the member debt-free, then renews automatically on settlement', async () => {
    const m = await makeMember(ctx);
    const p = await makePlan(ctx, { price: '100.00' });
    const s = (await subscribe(ctx, m.id, p.id, '100.00')).body.subscription;
    await ctx.api().post('/invoices', { memberId: m.id, items: [{ description: 'Printing', unitPrice: '50.00' }] }, key()).expect(201);
    // Renewal requested while in debt is refused...
    expect((await ctx.api().post(`/subscriptions/${s.id}/renew`, {}, key())).status).toBe(422);
    // ...partial payment of the debt.
    const part = await ctx.api().post('/payments', { memberId: m.id, amount: '30.00', method: 'CASH', renewSubscriptionId: s.id }, key());
    expect(part.status).toBe(201);
    expect(part.body.balance).toMatchObject({ outstanding: '20.00', hasDebt: true, renewalBlocked: true });
    expect(part.body.renewal).toMatchObject({ processed: false, reason: 'DEBT' });
    // Settling the rest of the debt plus the renewal amount renews in the same transaction.
    const settle = await ctx.api().post('/payments', { memberId: m.id, amount: '120.00', method: 'BANK_TRANSFER', renewSubscriptionId: s.id }, key());
    expect(settle.status).toBe(201);
    expect(settle.body.renewal.processed).toBe(true);
    expect(settle.body.balance).toMatchObject({ outstanding: '0.00', hasDebt: false });
    const sub = await ctx.api().get(`/subscriptions/${s.id}`);
    expect(sub.body.endDate).toBe('2026-05-09');
    expect(await ctx.prisma.renewalHistory.count({ where: { subscriptionId: s.id } })).toBe(2);
  });

  it('a renewal waiting for payment is applied automatically once its invoice and older debts are paid', async () => {
    const m = await makeMember(ctx);
    const p = await makePlan(ctx, { price: '100.00' });
    const s = (await subscribe(ctx, m.id, p.id, '100.00')).body.subscription;
    const req = await ctx.api().post(`/subscriptions/${s.id}/renew`, {}, key());
    expect(req.status).toBe(201);
    expect(req.body.status).toBe('AWAITING_PAYMENT');
    expect(req.body.subscription.endDate).toBe('2026-04-09');
    const dup = await ctx.api().post(`/subscriptions/${s.id}/renew`, {}, key());
    expect(dup.status).toBe(409);
    expect(dup.body.code).toBe('RENEWAL_ALREADY_PENDING');
    const half = await ctx.api().post('/payments', { memberId: m.id, amount: '60.00', method: 'CASH' }, key());
    expect(half.body.renewalsApplied).toHaveLength(0);
    const rest = await ctx.api().post('/payments', { memberId: m.id, amount: '40.00', method: 'CASH' }, key());
    expect(rest.body.renewalsApplied).toHaveLength(1);
    expect((await ctx.api().get(`/subscriptions/${s.id}`)).body.endDate).toBe('2026-05-09');
  });

  it('does not renew cancelled or suspended subscriptions until restored', async () => {
    const m = await makeMember(ctx);
    const p = await makePlan(ctx, { price: '100.00' });
    const s = (await subscribe(ctx, m.id, p.id, '100.00')).body.subscription;
    await ctx.api('manager').post(`/subscriptions/${s.id}/suspend`, { reason: 'Policy violation' }).expect(201);
    const r = await ctx.api().post(`/subscriptions/${s.id}/renew`, { payment: { amount: '100.00', method: 'CASH' } }, key());
    expect(r.status).toBe(422);
    expect(r.body.code).toBe('SUBSCRIPTION_NOT_RENEWABLE');
    expect((await ctx.api('reception').post(`/subscriptions/${s.id}/restore`, { reason: 'Resolved' })).status).toBe(403);
    const restored = await ctx.api('manager').post(`/subscriptions/${s.id}/restore`, { reason: 'Resolved after review' });
    expect(restored.body.status).toBe('ACTIVE');
    expect((await ctx.api().post(`/subscriptions/${s.id}/renew`, { payment: { amount: '100.00', method: 'CASH' } }, key())).status).toBe(201);
  });

  it('cancelling a pending subscription voids its invoice and returns partial payments to credit', async () => {
    const m = await makeMember(ctx);
    const p = await makePlan(ctx, { price: '100.00' });
    const s = (await subscribe(ctx, m.id, p.id, '30.00')).body.subscription;
    expect(s.status).toBe('PENDING');
    const c = await ctx.api('manager').post(`/subscriptions/${s.id}/cancel`, { reason: 'Changed mind' });
    expect(c.status).toBe(201);
    expect(c.body.status).toBe('CANCELLED');
    const debts = await ctx.api().get(`/members/${m.id}/debts`);
    expect(debts.body).toMatchObject({ outstanding: '0.00', credit: '30.00' });
  });

  it('overrides a debt block with a reason (audited) for authorised users only', async () => {
    const m = await makeMember(ctx);
    const p = await makePlan(ctx, { price: '100.00' });
    const s = (await subscribe(ctx, m.id, p.id, '100.00')).body.subscription;
    await ctx.api().post('/invoices', { memberId: m.id, items: [{ description: 'Damage', unitPrice: '15.00' }] }, key());
    const r = await ctx.api('manager').post(`/subscriptions/${s.id}/renew`, { override: { reason: 'Loyal member, agreed to pay next week' } }, key());
    expect(r.status).toBe(201);
    expect(r.body.status).toBe('RENEWED');
    expect(r.body.bypassed).toEqual(expect.arrayContaining(['OUTSTANDING_DEBT', 'INSUFFICIENT_PAYMENT']));
    expect(r.body.balance.outstanding).toBe('115.00');
    const audit = await ctx.prisma.auditLog.findFirst({ where: { action: 'subscription.renew_override', entityId: s.id } });
    expect(audit?.reason).toBe('Loyal member, agreed to pay next week');
  });

  it('auto-renews a flagged subscription from credit inside the renewal window', async () => {
    const m = await makeMember(ctx);
    const p = await makePlan(ctx, { price: '100.00' });
    const s = (await subscribe(ctx, m.id, p.id, '100.00', { autoRenew: true })).body.subscription;
    await setToday(ctx, '2026-04-05');
    const pay = await ctx.api().post('/payments', { memberId: m.id, amount: '100.00', method: 'CASH' }, key());
    expect(pay.body.renewalsApplied).toHaveLength(1);
    const sub = await ctx.api().get(`/subscriptions/${s.id}`);
    expect(sub.body.endDate).toBe('2026-05-09');
    const r = await ctx.prisma.renewalHistory.findFirst({ where: { subscriptionId: s.id, type: 'AUTOMATIC' } });
    expect(r).not.toBeNull();
  });
});
