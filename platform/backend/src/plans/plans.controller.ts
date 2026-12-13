import { Body, Controller, Get, Param, ParseUUIDPipe, Patch, Post, Query } from '@nestjs/common';
import { ApiBearerAuth, ApiOperation, ApiTags } from '@nestjs/swagger';
import { CurrentUser, RequirePermissions, AuthUser } from '../common/decorators';
import { Permissions } from '../common/permissions';
import { PlansService } from './plans.service';
import { CreatePlanDto, PlanQueryDto, PlanStatusDto, UpdatePlanDto } from './plans.dto';

@ApiTags('Subscription plans')
@ApiBearerAuth()
@Controller('plans')
export class PlansController {
  constructor(private readonly plans: PlansService) {}

  @Get()
  @RequirePermissions(Permissions.PLANS_READ)
  list(@Query() q: PlanQueryDto) {
    return this.plans.list(q);
  }

  @Get(':id')
  @RequirePermissions(Permissions.PLANS_READ)
  get(@Param('id', ParseUUIDPipe) id: string) {
    return this.plans.get(id);
  }

  @Post()
  @RequirePermissions(Permissions.PLANS_WRITE)
  create(@Body() dto: CreatePlanDto, @CurrentUser() user: AuthUser) {
    return this.plans.create(dto, user.id);
  }

  @Patch(':id')
  @RequirePermissions(Permissions.PLANS_WRITE)
  @ApiOperation({ summary: 'Edit a plan (existing subscriptions keep their sold terms)' })
  update(@Param('id', ParseUUIDPipe) id: string, @Body() dto: UpdatePlanDto, @CurrentUser() user: AuthUser) {
    return this.plans.update(id, dto, user.id);
  }

  @Post(':id/status')
  @RequirePermissions(Permissions.PLANS_WRITE)
  @ApiOperation({ summary: 'Activate, deactivate or archive a plan' })
  status(@Param('id', ParseUUIDPipe) id: string, @Body() dto: PlanStatusDto, @CurrentUser() user: AuthUser) {
    return this.plans.setStatus(id, dto.status, user.id);
  }
}
