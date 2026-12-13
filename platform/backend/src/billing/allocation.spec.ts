import { invoiceStatusFor, isBlockingDebt, orderInvoices, planAllocation, planRefundDeallocation } from './allocation';

const inv = (id: string, issueDate: string, dueDate: string, outstandingCents: number, created = 0) => ({ id, issueDate, dueDate, outstandingCents, createdAt: new Date(created) });

describe('allocation rules', () => {
  it('orders invoices by due date or issue date with stable tie-breaks', () => {
    const list = [inv('b', '2026-01-05', '2026-01-20', 10), inv('a', '2026-01-10', '2026-01-10', 10), inv('c', '2026-01-05', '2026-01-20', 10, 1)];
    expect(orderInvoices(list, 'OLDEST_DUE_FIRST').map((i) => i.id)).toEqual(['a', 'b', 'c']);
    expect(orderInvoices(list, 'OLDEST_ISSUED_FIRST').map((i) => i.id)).toEqual(['b', 'c', 'a']);
  });

  it('fills invoices in order from the oldest payment and never over-allocates', () => {
    const plan = planAllocation(
      [{ paymentId: 'p1', availableCents: 3000 }, { paymentId: 'p2', availableCents: 5000 }],
      [{ id: 'i1', outstandingCents: 2000 }, { id: 'i2', outstandingCents: 4000 }, { id: 'i3', outstandingCents: 9000 }],
    );
    expect(plan).toEqual([
      { paymentId: 'p1', invoiceId: 'i1', cents: 2000 },
      { paymentId: 'p1', invoiceId: 'i2', cents: 1000 },
      { paymentId: 'p2', invoiceId: 'i2', cents: 3000 },
      { paymentId: 'p2', invoiceId: 'i3', cents: 2000 },
    ]);
    const total = plan.reduce((s, a) => s + a.cents, 0);
    expect(total).toBe(8000);
  });

  it('leaves surplus unallocated (member credit)', () => {
    expect(planAllocation([{ paymentId: 'p', availableCents: 10000 }], [{ id: 'i', outstandingCents: 2500 }])).toEqual([{ paymentId: 'p', invoiceId: 'i', cents: 2500 }]);
  });

  it('treats debts as blocking according to the policy', () => {
    const notDue = { outstandingCents: 100, dueDate: '2026-03-20' };
    expect(isBlockingDebt(notDue, 'ANY_OUTSTANDING', '2026-03-10')).toBe(true);
    expect(isBlockingDebt(notDue, 'OVERDUE_ONLY', '2026-03-10')).toBe(false);
    expect(isBlockingDebt(notDue, 'OVERDUE_ONLY', '2026-03-21')).toBe(true);
    expect(isBlockingDebt({ outstandingCents: 0, dueDate: '2020-01-01' }, 'ANY_OUTSTANDING', '2026-03-10')).toBe(false);
  });

  it('derives invoice status from paid amount and refuses impossible values', () => {
    expect(invoiceStatusFor(1000, 0)).toBe('ISSUED');
    expect(invoiceStatusFor(1000, 1)).toBe('PARTIALLY_PAID');
    expect(invoiceStatusFor(1000, 1000)).toBe('PAID');
    expect(invoiceStatusFor(0, 0)).toBe('PAID');
    expect(() => invoiceStatusFor(1000, 1001)).toThrow();
  });

  it('refunds from unallocated money first, then newest allocations', () => {
    expect(planRefundDeallocation(3000, 1000, [{ invoiceId: 'new', netCents: 1500 }, { invoiceId: 'old', netCents: 5000 }])).toEqual({
      fromUnallocated: 1000,
      deallocations: [{ invoiceId: 'new', cents: 1500 }, { invoiceId: 'old', cents: 500 }],
    });
    expect(() => planRefundDeallocation(10000, 0, [{ invoiceId: 'x', netCents: 100 }])).toThrow();
  });
});
