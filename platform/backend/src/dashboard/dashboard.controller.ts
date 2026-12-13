import { Controller, Get, Query } from '@nestjs/common';
import { ApiBearerAuth, ApiOperation, ApiPropertyOptional, ApiTags } from '@nestjs/swagger';
import { IsOptional } from 'class-validator';
import { RequirePermissions } from '../common/decorators';
import { Permissions } from '../common/permissions';
import { IsDateOnlyString } from '../common/dto/common.dto';
import { DashboardService } from './dashboard.service';

class DashboardQueryDto {
  @ApiPropertyOptional() @IsOptional() @IsDateOnlyString() from?: string;
  @ApiPropertyOptional() @IsOptional() @IsDateOnlyString() to?: string;
}

@ApiTags('Dashboard')
@ApiBearerAuth()
@Controller('dashboard')
export class DashboardController {
  constructor(private readonly dashboard: DashboardService) {}

  @Get()
  @RequirePermissions(Permissions.DASHBOARD_READ)
  @ApiOperation({ summary: 'KPIs, upcoming expirations, recent activity and charts for a date range' })
  summary(@Query() q: DashboardQueryDto) {
    return this.dashboard.summary(q);
  }
}
