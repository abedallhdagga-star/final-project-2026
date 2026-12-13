import { normalizePhone } from './phone';

describe('normalizePhone', () => {
  it('normalises separators and Arabic digits', () => {
    expect(normalizePhone('0599-123 456')).toBe('0599123456');
    expect(normalizePhone('٠٥٩٩١٢٣٤٥٦')).toBe('0599123456');
    expect(normalizePhone('+970 (59) 912-3456')).toBe('+970599123456');
    expect(normalizePhone('00970599123456')).toBe('+970599123456');
  });
  it('rejects too short or too long numbers', () => {
    expect(normalizePhone('12345')).toBeNull();
    expect(normalizePhone('1234567890123456')).toBeNull();
  });
});
