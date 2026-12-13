import { addDays, daysInclusive, diffDays, isDateOnly, periodEnd, rangesOverlap, todayIn, zonedDayStart } from './dates';

describe('dates', () => {
  it('computes inclusive period ends for each unit', () => {
    expect(periodEnd('2026-03-10', 'DAY', 1)).toBe('2026-03-10');
    expect(periodEnd('2026-03-10', 'DAY', 10)).toBe('2026-03-19');
    expect(periodEnd('2026-03-10', 'WEEK', 2)).toBe('2026-03-23');
    expect(periodEnd('2026-03-10', 'MONTH', 1)).toBe('2026-04-09');
    expect(periodEnd('2026-03-10', 'MONTH', 3)).toBe('2026-06-09');
    expect(periodEnd('2026-03-10', 'YEAR', 1)).toBe('2027-03-09');
  });

  it('handles month ends and leap years', () => {
    expect(periodEnd('2026-01-31', 'MONTH', 1)).toBe('2026-02-28');
    expect(periodEnd('2028-01-31', 'MONTH', 1)).toBe('2028-02-29');
    expect(periodEnd('2026-01-30', 'MONTH', 1)).toBe('2026-02-28');
    expect(periodEnd('2026-01-28', 'MONTH', 1)).toBe('2026-02-27');
    expect(periodEnd('2028-02-29', 'YEAR', 1)).toBe('2029-02-28');
    expect(periodEnd('2026-11-15', 'MONTH', 2)).toBe('2027-01-14');
    expect(periodEnd('2026-12-31', 'MONTH', 1)).toBe('2027-01-30');
  });

  it('rejects invalid lengths', () => {
    expect(() => periodEnd('2026-01-01', 'DAY', 0)).toThrow();
    expect(() => periodEnd('2026-01-01', 'MONTH', 1.5)).toThrow();
  });

  it('does date arithmetic without time-zone drift', () => {
    expect(addDays('2026-03-28', 3)).toBe('2026-03-31');
    expect(addDays('2026-03-01', -1)).toBe('2026-02-28');
    expect(diffDays('2026-03-10', '2026-04-09')).toBe(30);
    expect(daysInclusive('2026-03-10', '2026-03-14')).toBe(5);
    expect(isDateOnly('2026-02-30')).toBe(false);
    expect(isDateOnly('2026-02-28')).toBe(true);
  });

  it('detects overlapping inclusive ranges', () => {
    expect(rangesOverlap('2026-03-01', '2026-03-10', '2026-03-10', '2026-03-20')).toBe(true);
    expect(rangesOverlap('2026-03-01', '2026-03-09', '2026-03-10', '2026-03-20')).toBe(false);
  });

  it('uses the business time zone for "today" and day boundaries (DST aware)', () => {
    // 23:30 UTC on Mar 9 is already Mar 10 in Asia/Hebron (UTC+2).
    expect(todayIn('Asia/Hebron', new Date('2026-03-09T23:30:00Z'))).toBe('2026-03-10');
    expect(todayIn('UTC', new Date('2026-03-09T23:30:00Z'))).toBe('2026-03-09');
    expect(zonedDayStart('2026-01-15', 'Asia/Hebron').toISOString()).toBe('2026-01-14T22:00:00.000Z');
    expect(zonedDayStart('2026-07-15', 'Asia/Hebron').toISOString()).toBe('2026-07-14T21:00:00.000Z');
  });
});
