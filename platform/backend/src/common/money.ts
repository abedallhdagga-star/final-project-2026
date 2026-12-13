import { Prisma } from '@prisma/client';

/**
 * Money helpers. All arithmetic is done on integer cents (never floats).
 * Values cross the API as strings with at most two decimals, e.g. "120.50".
 */
export type Cents = number;

export const MONEY_PATTERN = /^\d{1,10}(\.\d{1,2})?$/;

export function toCents(value: Prisma.Decimal | string | number): Cents {
  const d = new Prisma.Decimal(value as Prisma.Decimal.Value);
  const scaled = d.mul(100);
  if (!scaled.isInteger()) {
    throw new Error(`Amount ${d.toString()} has more than two decimal places`);
  }
  const n = scaled.toNumber();
  if (!Number.isSafeInteger(n)) throw new Error(`Amount ${d.toString()} is out of range`);
  return n;
}

export function fromCents(cents: Cents): Prisma.Decimal {
  if (!Number.isSafeInteger(cents)) throw new Error(`Invalid cents value ${cents}`);
  return new Prisma.Decimal(cents).div(100);
}

/** "1234.50" style string (no thousands separators). */
export function centsToString(cents: Cents): string {
  const sign = cents < 0 ? '-' : '';
  const abs = Math.abs(cents);
  const units = Math.floor(abs / 100);
  const rest = abs % 100;
  return `${sign}${units}.${rest.toString().padStart(2, '0')}`;
}

export function decToString(value: Prisma.Decimal | string | number | null | undefined): string {
  if (value === null || value === undefined) return '0.00';
  return centsToString(toCents(value));
}

export function sumCents(values: Cents[]): Cents {
  return values.reduce((a, b) => a + b, 0);
}
