import { safeText, toCsv } from './export';

describe('report export', () => {
  it('neutralises spreadsheet formulas', () => {
    expect(safeText('=HYPERLINK("x")')).toBe(`'=HYPERLINK("x")`);
    expect(safeText('@SUM(A1)')).toBe(`'@SUM(A1)`);
    expect(safeText('Normal')).toBe('Normal');
  });

  it('writes CSV with a BOM, quoting, and numeric money cells untouched', () => {
    const csv = toCsv([{ name: 'Ali, "A"', amount: '-10.50' }, { name: '=1+1', amount: '5.00' }], ['name', 'amount']).toString('utf8');
    expect(csv.charCodeAt(0)).toBe(0xfeff);
    expect(csv).toContain('"Ali, ""A""",-10.50');
    expect(csv).toContain("'=1+1,5.00");
  });
});
