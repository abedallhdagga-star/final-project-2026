import { TestContext, createTestApp, resetData, makeMember, makePlan, subscribe, setToday, key, assertLedgerConsistent } from './helpers';

describe('Payments, idempotency, refunds and reversals', () => {
  let ctx: TestContext;
  beforeAll(async () => { ctx = await createTestApp(); });
  afterAll(async () => { await ctx.app.close(); });
  beforeEach(async () => {
    await resetData(ctx);
    await setToday(ctx, '2026-03-10');
  });
  afterEach(async () => { await assertLedgerConsistent(ctx); });

  it('allocates to the oldest due invoice first and keeps any surplus as credit', async () => {
    const m = await makeMember(ctx);
    const a = (await ctx.api().post('/invoices', { memberId: m.id, items: [{ description: 'Item A', unitPrice: '30.00' }] }, key())).body.invoice;
    await setToday(ctx, '2026-03-11');
    const b = (await ctx.api().post('/invoices', { memberId: m.id, items: [{ description: 'Item B', unitPrice: '50.00' }] }, key())).body.invoice;
    const pay = await ctx.api().post('/payments', { memberId: m.id, amount: '100.00', method: 'CASH' }, key());
    expect(pay.status).toBe(201);
    expect(pay.body.allocations.map((x: { invoiceId: string; amount: string }) => [x.invoiceId, x.amount])).toEqual([[a.id, '30'], [b.id, '50']]);
    expect(pay.body.unallocatedAmount).toBe('20.00');
    expect(pay.body.balance).toMatchObject({ outstanding: '0.00', credit: '20.00' });
    // Credit is applied to the next invoice automatically.
    const c = await ctx.api().post('/invoices', { memberId: m.id, items: [{ description: 'Item C', unitPrice: '25.00' }] }, key());
    expect(c.body.invoice).toMatchObject({ amountPaid: '20', status: 'PARTIALLY_PAID' });
  });

  it('supports explicit allocation and rejects invalid ones', async () => {
    const m = await makeMember(ctx);
    const a = (await ctx.api().post('/invoices', { memberId: m.id, items: [{ description: 'Item A', unitPrice: '30.00' }] }, key())).body.invoice;
    const b = (await ctx.api().post('/invoices', { memberId: m.id, items: [{ description: 'Item B', unitPrice: '50.00' }] }, key())).body.invoice;
    const ok = await ctx.api().post('/payments', { memberId: m.id, amount: '50.00', method: 'CARD', allocations: [{ invoiceId: b.id, amount: '50.00' }] }, key());
    expect(ok.body.allocations).toHaveLength(1);
    expect(ok.body.allocations[0].invoiceId).toBe(b.id);
    const tooMuch = await ctx.api().post('/payments', { memberId: m.id, amount: '50.00', method: 'CARD', allocations: [{ invoiceId: a.id, amount: '40.00' }] }, key());
    expect(tooMuch.status).toBe(422);
    expect(tooMuch.body.code).toBe('ALLOCATION_INVALID');
  });

  it('records a payment only once for repeated requests with the same idempotency key', async () => {
    const m = await makeMember(ctx);
    const k = key();
    const body = { memberId: m.id, amount: '75.00', method: 'CASH' };
    const first = await ctx.api().post('/payments', body, k);
    const second = await ctx.api().post('/payments', body, k);
    expect(first.status).toBe(201);
    expect(second.status).toBe(201);
    expect(second.body.payment.id).toBe(first.body.payment.id);
    expect(second.body.replayed).toBe(true);
    expect(await ctx.prisma.payment.count()).toBe(1);
    const reused = await ctx.api().post('/payments', { ...body, amount: '80.00' }, k);
    expect(reused.status).toBe(409);
    expect(reused.body.code).toBe('IDEMPOTENCY_KEY_REUSED');
  });

  it('records a payment only once for concurrent submissions with the same key', async () => {
    const m = await makeMember(ctx);
    const k = key();
    const body = { memberId: m.id, amount: '40.00', method: 'CASH' };
    const results = await Promise.all(Array.from({ length: 6 }, () => ctx.api().post('/payments', body, k)));
    expect(results.every((r) => r.status === 201)).toBe(true);
    expect(new Set(results.map((r) => r.body.payment.id)).size).toBe(1);
    expect(await ctx.prisma.payment.count()).toBe(1);
  });

  it('rejects invalid amounts and unknown methods', async () => {
    const m = await makeMember(ctx);
    expect((await ctx.api().post('/payments', { memberId: m.id, amount: '-5', method: 'CASH' }, key())).status).toBe(400);
    expect((await ctx.api().post('/payments', { memberId: m.id, amount: '10.123', method: 'CASH' }, key())).status).toBe(400);
    expect((await ctx.api().post('/payments', { memberId: m.id, amount: '0', method: 'CASH' }, key())).status).toBe(422);
    const r = await ctx.api().post('/payments', { memberId: m.id, amount: '10.00', method: 'BITCOIN' }, key());
    expect(r.status).toBe(422);
    expect(r.body.code).toBe('PAYMENT_METHOD_INVALID');
  });

  it('refunds unallocated money first, then reopens the newest allocation as debt', async () => {
    const m = await makeMember(ctx);
    const p = await makePlan(ctx, { price: '100.00' });
    const created = await subscribe(ctx, m.id, p.id, '130.00');
    const paymentId = created.body.payment.id;
    const r1 = await ctx.api('accountant').post(`/payments/${paymentId}/refund`, { amount: '20.00', reason: 'Overpaid' }, key());
    expect(r1.status).toBe(201);
    expect(r1.body).toMatchObject({ fromUnallocated: '20.00', reopenedInvoices: [] });
    expect(r1.body.balance).toMatchObject({ outstanding: '0.00', credit: '10.00' });
    const r2 = await ctx.api('accountant').post(`/payments/${paymentId}/refund`, { amount: '30.00', reason: 'Service issue' }, key());
    expect(r2.body.fromUnallocated).toBe('10.00');
    expect(r2.body.reopenedInvoices).toEqual([{ invoiceId: created.body.invoice.id, amount: '20.00' }]);
    expect(r2.body.balance).toMatchObject({ outstanding: '20.00', hasDebt: true });
    const tooMuch = await ctx.api('accountant').post(`/payments/${paymentId}/refund`, { amount: '81.00', reason: 'x'.repeat(5) }, key());
    expect(tooMuch.status).toBe(422);
    expect(tooMuch.body.code).toBe('REFUND_EXCEEDS_PAYMENT');
    expect(tooMuch.body.details.refundable).toBe('80.00');
    const details = await ctx.api().get(`/payments/${paymentId}`);
    expect(details.body).toMatchObject({ refundedAmount: '50.00', refundableAmount: '80.00' });
    // Refund rows are permanent.
    await expect(ctx.prisma.$executeRawUnsafe(`DELETE FROM refunds`)).rejects.toThrow(/permanent/);
  });

  it('corrects a payment with a reversal entry instead of deleting it', async () => {
    const m = await makeMember(ctx);
    const inv = (await ctx.api().post('/invoices', { memberId: m.id, items: [{ description: 'Item A', unitPrice: '60.00' }] }, key())).body.invoice;
    const pay = await ctx.api().post('/payments', { memberId: m.id, amount: '60.00', method: 'CASH' }, key());
    const rev = await ctx.api('accountant').post(`/payments/${pay.body.payment.id}/reverse`, { reason: 'Recorded on the wrong member' }, key());
    expect(rev.status).toBe(201);
    expect(rev.body.reversal).toMatchObject({ kind: 'REVERSAL', amount: '-60' });
    expect(rev.body.balance.outstanding).toBe('60.00');
    const original = await ctx.prisma.payment.findUniqueOrThrow({ where: { id: pay.body.payment.id } });
    expect(original.status).toBe('REVERSED');
    expect((await ctx.prisma.invoice.findUniqueOrThrow({ where: { id: inv.id } })).status).toBe('ISSUED');
    expect((await ctx.api('accountant').post(`/payments/${pay.body.payment.id}/reverse`, { reason: 'again!' }, key())).status).toBe(422);
    await expect(ctx.prisma.$executeRawUnsafe(`UPDATE payments SET amount = 1`)).rejects.toThrow(/immutable/);
    await expect(ctx.prisma.$executeRawUnsafe(`DELETE FROM payments`)).rejects.toThrow(/permanent/);
  });

  it('voids an open invoice and returns partial payments to credit', async () => {
    const m = await makeMember(ctx);
    const inv = (await ctx.api().post('/invoices', { memberId: m.id, items: [{ description: 'Item A', unitPrice: '60.00' }] }, key())).body.invoice;
    await ctx.api().post('/payments', { memberId: m.id, amount: '25.00', method: 'CASH' }, key());
    const v = await ctx.api('accountant').post(`/invoices/${inv.id}/void`, { reason: 'Billed by mistake' });
    expect(v.status).toBe(201);
    expect(v.body).toMatchObject({ status: 'VOID', amountPaid: '0' });
    const debts = await ctx.api().get(`/members/${m.id}/debts`);
    expect(debts.body).toMatchObject({ outstanding: '0.00', credit: '25.00' });
  });

  it('produces daily revenue and payment-method reports net of refunds', async () => {
    const m = await makeMember(ctx);
    const p = await makePlan(ctx, { price: '100.00' });
    const s = await subscribe(ctx, m.id, p.id, '100.00');
    await setToday(ctx, '2026-03-11');
    await ctx.api().post(`/payments/${s.body.payment.id}/refund`, { amount: '10.00', reason: 'Goodwill', method: 'CASH' }, key());
    const rev = await ctx.api().get('/reports/revenue?from=2026-03-10&to=2026-03-11&groupBy=day');
    expect(rev.body.rows).toEqual([
      { period: '2026-03-10', count: 1, payments: '100.00', reversals: '0.00', refunds: '0.00', net: '100.00' },
      { period: '2026-03-11', count: 0, payments: '0.00', reversals: '0.00', refunds: '10.00', net: '-10.00' },
    ]);
    const methods = await ctx.api().get('/reports/payment-methods?from=2026-03-01&to=2026-03-31');
    expect(methods.body.rows).toEqual([expect.objectContaining({ method: 'CASH', collected: '100.00', refunded: '10.00', net: '90.00' })]);
    const csv = await ctx.api().get('/reports/revenue/export?from=2026-03-10&to=2026-03-11&format=csv');
    expect(csv.status).toBe(200);
    expect(csv.headers['content-type']).toContain('text/csv');
    const xlsx = await ctx.api().get('/reports/revenue/export?from=2026-03-10&to=2026-03-11&format=xlsx').buffer(true);
    expect(xlsx.status).toBe(200);
    expect(xlsx.headers['content-type']).toContain('spreadsheetml');
  });
});
