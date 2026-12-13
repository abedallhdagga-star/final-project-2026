import { Cents } from '../common/money';
import { DateOnly } from '../common/dates';

/**
 * Pure allocation rules (no I/O), unit tested in allocation.spec.ts.
 */
export type AllocationStrategy = 'OLDEST_DUE_FIRST' | 'OLDEST_ISSUED_FIRST';
export type DebtPolicy = 'ANY_OUTSTANDING' | 'OVERDUE_ONLY';

export interface InvoiceForAllocation {
  id: string;
  issueDate: DateOnly;
  dueDate: DateOnly;
  createdAt: Date;
  outstandingCents: Cents;
}

export interface CreditSource {
  paymentId: string;
  availableCents: Cents;
}

export interface PlannedAllocation {
  paymentId: string;
  invoiceId: string;
  cents: Cents;
}

export function orderInvoices<T extends InvoiceForAllocation>(invoices: T[], strategy: AllocationStrategy): T[] {
  const key = (i: T) => (strategy === 'OLDEST_DUE_FIRST' ? i.dueDate : i.issueDate);
  return [...invoices].sort((a, b) => {
    const k = key(a).localeCompare(key(b));
    if (k !== 0) return k;
    const c = a.createdAt.getTime() - b.createdAt.getTime();
    return c !== 0 ? c : a.id.localeCompare(b.id);
  });
}

/**
 * Greedy allocation: walks credit sources in order (oldest payment first) and
 * fills invoices in the given order. Never allocates more than an invoice's
 * outstanding amount or more than a source's available amount.
 */
export function planAllocation(sources: CreditSource[], invoices: { id: string; outstandingCents: Cents }[]): PlannedAllocation[] {
  const remaining = sources.map((s) => ({ ...s }));
  const result: PlannedAllocation[] = [];
  let si = 0;
  for (const inv of invoices) {
    let due = inv.outstandingCents;
    while (due > 0 && si < remaining.length) {
      const src = remaining[si];
      if (src.availableCents <= 0) {
        si++;
        continue;
      }
      const take = Math.min(due, src.availableCents);
      result.push({ paymentId: src.paymentId, invoiceId: inv.id, cents: take });
      src.availableCents -= take;
      due -= take;
      if (src.availableCents === 0) si++;
    }
    if (si >= remaining.length) break;
  }
  return result;
}

export function isBlockingDebt(inv: { outstandingCents: Cents; dueDate: DateOnly }, policy: DebtPolicy, today: DateOnly): boolean {
  if (inv.outstandingCents <= 0) return false;
  return policy === 'ANY_OUTSTANDING' ? true : inv.dueDate < today;
}

export function invoiceStatusFor(totalCents: Cents, paidCents: Cents): 'ISSUED' | 'PARTIALLY_PAID' | 'PAID' {
  if (paidCents < 0 || paidCents > totalCents) throw new Error(`Invalid paid amount ${paidCents} for total ${totalCents}`);
  if (paidCents === 0) return totalCents === 0 ? 'PAID' : 'ISSUED';
  return paidCents === totalCents ? 'PAID' : 'PARTIALLY_PAID';
}

/**
 * Which allocations a refund takes back: unallocated money first, then the
 * payment's invoice allocations newest first.
 */
export function planRefundDeallocation(
  refundCents: Cents,
  unallocatedCents: Cents,
  allocationsNewestFirst: { invoiceId: string; netCents: Cents }[],
): { fromUnallocated: Cents; deallocations: { invoiceId: string; cents: Cents }[] } {
  let rest = refundCents;
  const fromUnallocated = Math.min(rest, Math.max(0, unallocatedCents));
  rest -= fromUnallocated;
  const deallocations: { invoiceId: string; cents: Cents }[] = [];
  for (const a of allocationsNewestFirst) {
    if (rest <= 0) break;
    if (a.netCents <= 0) continue;
    const take = Math.min(rest, a.netCents);
    deallocations.push({ invoiceId: a.invoiceId, cents: take });
    rest -= take;
  }
  if (rest > 0) throw new Error('Refund exceeds what the payment can return');
  return { fromUnallocated, deallocations };
}
