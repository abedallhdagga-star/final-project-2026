/**
 * Calendar-date helpers. A subscription period is a range of calendar dates in the
 * business time zone, stored in DATE columns. In code a date is a 'YYYY-MM-DD'
 * string; Prisma reads/writes DATE columns as JS Dates at 00:00 UTC.
 */
export type DateOnly = string;
export type PeriodUnit = 'DAY' | 'WEEK' | 'MONTH' | 'YEAR';

const DATE_RE = /^\d{4}-\d{2}-\d{2}$/;
const MS_PER_DAY = 86_400_000;

export function isDateOnly(value: string): boolean {
  if (!DATE_RE.test(value)) return false;
  const d = new Date(`${value}T00:00:00.000Z`);
  return !Number.isNaN(d.getTime()) && d.toISOString().slice(0, 10) === value;
}

export function assertDateOnly(value: string): DateOnly {
  if (!isDateOnly(value)) throw new Error(`Invalid date ${value}`);
  return value;
}

/** Today's calendar date in an IANA time zone. */
export function todayIn(timeZone: string, now: Date = new Date()): DateOnly {
  const parts = new Intl.DateTimeFormat('en-CA', {
    timeZone,
    year: 'numeric',
    month: '2-digit',
    day: '2-digit',
  }).formatToParts(now);
  const get = (t: string) => parts.find((p) => p.type === t)!.value;
  return `${get('year')}-${get('month')}-${get('day')}`;
}

export function toDbDate(d: DateOnly): Date {
  return new Date(`${assertDateOnly(d)}T00:00:00.000Z`);
}

export function fromDbDate(d: Date): DateOnly;
export function fromDbDate(d: Date | null | undefined): DateOnly | null;
export function fromDbDate(d: Date | null | undefined): DateOnly | null {
  if (!d) return null;
  return d.toISOString().slice(0, 10);
}

export function addDays(d: DateOnly, days: number): DateOnly {
  return fromDbDate(new Date(toDbDate(d).getTime() + days * MS_PER_DAY));
}

/** Whole days from a to b (b - a). */
export function diffDays(a: DateOnly, b: DateOnly): number {
  return Math.round((toDbDate(b).getTime() - toDbDate(a).getTime()) / MS_PER_DAY);
}

/** Number of calendar days in the inclusive range [start, end]. */
export function daysInclusive(start: DateOnly, end: DateOnly): number {
  return diffDays(start, end) + 1;
}

export function compareDates(a: DateOnly, b: DateOnly): number {
  return a < b ? -1 : a > b ? 1 : 0;
}

export function maxDate(...ds: DateOnly[]): DateOnly {
  return ds.reduce((m, d) => (d > m ? d : m));
}

export function minDate(...ds: DateOnly[]): DateOnly {
  return ds.reduce((m, d) => (d < m ? d : m));
}

function daysInMonth(year: number, monthIndex0: number): number {
  return new Date(Date.UTC(year, monthIndex0 + 1, 0)).getUTCDate();
}

/**
 * Inclusive end date of a period that starts on `start`.
 * DAY/WEEK: start + n days - 1. MONTH/YEAR: same day-of-month n months later, minus
 * one day; when that day does not exist in the target month (e.g. Jan 31 + 1 month)
 * the period runs to the last day of the target month.
 */
export function periodEnd(start: DateOnly, unit: PeriodUnit, value: number): DateOnly {
  if (!Number.isInteger(value) || value <= 0) throw new Error('Period length must be a positive integer');
  if (unit === 'DAY') return addDays(start, value - 1);
  if (unit === 'WEEK') return addDays(start, value * 7 - 1);
  const months = unit === 'MONTH' ? value : value * 12;
  const [y, m, d] = start.split('-').map(Number);
  const targetIndex = m - 1 + months;
  const ty = y + Math.floor(targetIndex / 12);
  const tm = ((targetIndex % 12) + 12) % 12;
  const dim = daysInMonth(ty, tm);
  if (d > dim) {
    return fromDbDate(new Date(Date.UTC(ty, tm, dim)));
  }
  return addDays(fromDbDate(new Date(Date.UTC(ty, tm, d))), -1);
}

/** True when [aStart, aEnd] and [bStart, bEnd] share at least one day. */
export function rangesOverlap(aStart: DateOnly, aEnd: DateOnly, bStart: DateOnly, bEnd: DateOnly): boolean {
  return aStart <= bEnd && bStart <= aEnd;
}

function tzOffsetMs(timeZone: string, at: Date): number {
  const parts = new Intl.DateTimeFormat('en-US', {
    timeZone, hourCycle: 'h23', year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', second: '2-digit',
  }).formatToParts(at);
  const get = (t: string) => Number(parts.find((p) => p.type === t)!.value);
  const asUtc = Date.UTC(get('year'), get('month') - 1, get('day'), get('hour'), get('minute'), get('second'));
  return asUtc - Math.floor(at.getTime() / 1000) * 1000;
}

/** First instant (UTC) of a local calendar day in `timeZone` (DST aware). */
export function zonedDayStart(date: DateOnly, timeZone: string): Date {
  const midnightUtc = toDbDate(date).getTime();
  let ts = midnightUtc - tzOffsetMs(timeZone, new Date(midnightUtc));
  ts = midnightUtc - tzOffsetMs(timeZone, new Date(ts));
  return new Date(ts);
}

/** Half-open UTC range [start of `from`, start of the day after `to`). */
export function zonedRange(from: DateOnly, to: DateOnly, timeZone: string): { gte: Date; lt: Date } {
  return { gte: zonedDayStart(from, timeZone), lt: zonedDayStart(addDays(to, 1), timeZone) };
}
