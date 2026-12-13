import { centsToString, fromCents, toCents } from './money';

describe('money', () => {
  it('converts exact decimals to integer cents', () => {
    expect(toCents('0.10')).toBe(10);
    expect(toCents('120.5')).toBe(12050);
    expect(toCents('9999999999.99')).toBe(999999999999);
    // 0.1 + 0.2 never meets floating point here
    expect(toCents('0.1') + toCents('0.2')).toBe(toCents('0.3'));
  });

  it('refuses more than two decimals', () => {
    expect(() => toCents('1.005')).toThrow();
  });

  it('formats cents', () => {
    expect(centsToString(0)).toBe('0.00');
    expect(centsToString(5)).toBe('0.05');
    expect(centsToString(-1050)).toBe('-10.50');
    expect(fromCents(12345).toString()).toBe('123.45');
  });
});
