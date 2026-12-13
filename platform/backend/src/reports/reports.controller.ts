import { Controller, Get, Param, ParseEnumPipe, Query, Res, StreamableFile } from '@nestjs/common';
import { ApiBearerAuth, ApiOperation, ApiPropertyOptional, ApiTags } from '@nestjs/swagger';
import { IsIn, IsOptional } from 'class-validator';
import type { Response } from 'express';
import { RequirePermissions } from '../common/decorators';
import { Permissions } from '../common/permissions';
import { IsDateOnlyString } from '../common/dto/common.dto';
import { Granularity, ReportsService } from './reports.service';
import { Row, toCsv, toXlsx } from './export';

class RangeQueryDto {
  @ApiPropertyOptional({ description: 'YYYY-MM-DD (default: 30 days before `to`)' }) @IsOptional() @IsDateOnlyString() from?: string;
  @ApiPropertyOptional({ description: 'YYYY-MM-DD (default: today)' }) @IsOptional() @IsDateOnlyString() to?: string;
  @ApiPropertyOptional({ enum: ['day', 'month', 'year'], default: 'day' }) @IsOptional() @IsIn(['day', 'month', 'year']) groupBy?: Granularity;
}

class ExportQueryDto extends RangeQueryDto {
  @ApiPropertyOptional({ enum: ['csv', 'xlsx'], default: 'csv' }) @IsOptional() @IsIn(['csv', 'xlsx']) format?: 'csv' | 'xlsx';
}

const REPORTS = ['revenue', 'payment-methods', 'subscriptions', 'renewals', 'debts', 'frozen', 'member-growth', 'plan-popularity'] as const;
type ReportName = (typeof REPORTS)[number];
const ReportEnum = Object.fromEntries(REPORTS.map((r) => [r, r]));

@ApiTags('Reports')
@ApiBearerAuth()
@Controller('reports')
export class ReportsController {
  constructor(private readonly reports: ReportsService) {}

  @Get(':name')
  @RequirePermissions(Permissions.REPORTS_READ)
  @ApiOperation({ summary: 'Reports: revenue | payment-methods | subscriptions | renewals | debts | frozen | member-growth | plan-popularity' })
  async get(@Param('name', new ParseEnumPipe(ReportEnum)) name: ReportName, @Query() q: RangeQueryDto) {
    return this.build(name, q);
  }

  @Get(':name/export')
  @RequirePermissions(Permissions.REPORTS_EXPORT)
  @ApiOperation({ summary: 'Export a report as CSV or Excel' })
  async export(@Param('name', new ParseEnumPipe(ReportEnum)) name: ReportName, @Query() q: ExportQueryDto, @Res({ passthrough: true }) res: Response) {
    const data = (await this.build(name, q)) as { rows: Row[] };
    const rows = data.rows.map((r) => flatten(r));
    const columns = rows.length ? Object.keys(rows[0]) : ['empty'];
    const stamp = `${q.from ?? ''}_${q.to ?? ''}`.replace(/^_$/, 'current');
    const format = q.format ?? 'csv';
    const buf = format === 'xlsx' ? await toXlsx(rows, columns, name) : toCsv(rows, columns);
    res.setHeader('Content-Type', format === 'xlsx' ? 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' : 'text/csv; charset=utf-8');
    res.setHeader('Content-Disposition', `attachment; filename="${name}_${stamp}.${format}"`);
    res.setHeader('Cache-Control', 'no-store');
    return new StreamableFile(buf);
  }

  private async build(name: ReportName, q: RangeQueryDto) {
    const g = q.groupBy ?? 'day';
    const range = () => this.reports.validate(q, g);
    switch (name) {
      case 'revenue': return this.reports.revenue(await range(), g);
      case 'payment-methods': return this.reports.byMethod(await range());
      case 'subscriptions': return this.reports.subscriptions(await range(), g);
      case 'renewals': return this.reports.renewals(await range(), g);
      case 'debts': return this.reports.debts();
      case 'frozen': return this.reports.frozen();
      case 'member-growth': return this.reports.memberGrowth(await range(), g);
      case 'plan-popularity': return this.reports.planPopularity(await range());
    }
  }
}

function flatten(row: Row | Record<string, unknown>, prefix = ''): Row {
  const out: Row = {};
  for (const [k, v] of Object.entries(row)) {
    const key = prefix ? `${prefix}.${k}` : k;
    if (v && typeof v === 'object' && !Array.isArray(v)) Object.assign(out, flatten(v as Record<string, unknown>, key));
    else out[key] = v as string | number | null;
  }
  return out;
}
