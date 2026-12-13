import ExcelJS from 'exceljs';

export type Row = Record<string, string | number | null | undefined>;

/** Neutralises spreadsheet formula injection for text cells (=, +, -, @, tab, CR). */
export function safeText(v: string): string {
  return /^[=+\-@\t\r]/.test(v) ? `'${v}` : v;
}

const NUMERIC = /^-?\d+(\.\d+)?$/;

export function toCsv(rows: Row[], columns: string[]): Buffer {
  const esc = (v: unknown) => {
    if (v === null || v === undefined) return '';
    const s = String(v);
    const text = NUMERIC.test(s) ? s : safeText(s);
    return /[",\n\r]/.test(text) ? `"${text.replace(/"/g, '""')}"` : text;
  };
  const lines = [columns.join(','), ...rows.map((r) => columns.map((c) => esc(r[c])).join(','))];
  return Buffer.concat([Buffer.from('﻿', 'utf8'), Buffer.from(lines.join('\r\n'), 'utf8')]);
}

export async function toXlsx(rows: Row[], columns: string[], sheetName: string): Promise<Buffer> {
  const wb = new ExcelJS.Workbook();
  wb.creator = 'Cowork Hub';
  const ws = wb.addWorksheet(sheetName.slice(0, 31));
  ws.columns = columns.map((c) => ({ header: c, key: c, width: Math.max(12, c.length + 2) }));
  for (const r of rows) {
    ws.addRow(Object.fromEntries(columns.map((c) => {
      const v = r[c];
      if (typeof v === 'string' && NUMERIC.test(v)) return [c, Number(v)];
      return [c, typeof v === 'string' ? safeText(v) : v ?? null];
    })));
  }
  ws.getRow(1).font = { bold: true };
  ws.views = [{ state: 'frozen', ySplit: 1 }];
  return Buffer.from(await wb.xlsx.writeBuffer());
}
