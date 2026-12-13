import { Body, Controller, Get, Param, ParseUUIDPipe, Patch, Post, Query } from '@nestjs/common';
import { ApiBearerAuth, ApiHeader, ApiOperation, ApiTags } from '@nestjs/swagger';
import { CurrentUser, IdempotencyKey, RequirePermissions, AuthUser } from '../common/decorators';
import { Permissions } from '../common/permissions';
import { SubscriptionService } from './subscription.service';
import { CreateSubscriptionDto, FreezeDto, RenewSubscriptionDto, StatusChangeDto, SubscriptionQueryDto, UpdateSubscriptionDto } from './subscriptions.dto';

const IDEMPOTENCY_HEADER = { name: 'Idempotency-Key', required: false, description: 'Retries with the same key return the original result instead of repeating the operation' };

@ApiTags('Subscriptions')
@ApiBearerAuth()
@Controller('subscriptions')
export class SubscriptionsController {
  constructor(private readonly subs: SubscriptionService) {}

  @Get()
  @RequirePermissions(Permissions.SUBSCRIPTIONS_READ)
  list(@Query() q: SubscriptionQueryDto) {
    return this.subs.list(q);
  }

  @Post()
  @RequirePermissions(Permissions.SUBSCRIPTIONS_WRITE)
  @ApiHeader(IDEMPOTENCY_HEADER)
  @ApiOperation({ summary: 'Sell a subscription (issues its invoice; activates according to the payment policy)' })
  create(@Body() dto: CreateSubscriptionDto, @CurrentUser() user: AuthUser, @IdempotencyKey() key?: string) {
    return this.subs.create(dto, user, key);
  }

  @Get(':id')
  @RequirePermissions(Permissions.SUBSCRIPTIONS_READ)
  get(@Param('id', ParseUUIDPipe) id: string) {
    return this.subs.get(id);
  }

  @Patch(':id')
  @RequirePermissions(Permissions.SUBSCRIPTIONS_WRITE)
  @ApiOperation({ summary: 'Toggle automatic renewal' })
  update(@Param('id', ParseUUIDPipe) id: string, @Body() dto: UpdateSubscriptionDto, @CurrentUser() user: AuthUser) {
    return this.subs.setAutoRenew(id, Boolean(dto.autoRenew), user);
  }

  @Get(':id/history')
  @RequirePermissions(Permissions.SUBSCRIPTIONS_READ)
  @ApiOperation({ summary: 'Renewals, freezes, status changes and invoices of a subscription' })
  history(@Param('id', ParseUUIDPipe) id: string) {
    return this.subs.history(id);
  }

  @Post(':id/renew')
  @RequirePermissions(Permissions.SUBSCRIPTIONS_WRITE)
  @ApiHeader(IDEMPOTENCY_HEADER)
  @ApiOperation({ summary: 'Renew: debts verified, payment allocated and period extended atomically' })
  renew(@Param('id', ParseUUIDPipe) id: string, @Body() dto: RenewSubscriptionDto, @CurrentUser() user: AuthUser, @IdempotencyKey() key?: string) {
    return this.subs.renew(id, dto, user, key);
  }

  @Post(':id/freeze')
  @RequirePermissions(Permissions.SUBSCRIPTIONS_FREEZE)
  @ApiOperation({ summary: 'Freeze now or schedule a freeze' })
  freeze(@Param('id', ParseUUIDPipe) id: string, @Body() dto: FreezeDto, @CurrentUser() user: AuthUser) {
    return this.subs.freeze(id, dto, user);
  }

  @Post(':id/resume')
  @RequirePermissions(Permissions.SUBSCRIPTIONS_FREEZE)
  @ApiOperation({ summary: 'End the active freeze today; frozen days are added to the end date' })
  resume(@Param('id', ParseUUIDPipe) id: string, @CurrentUser() user: AuthUser) {
    return this.subs.resume(id, user);
  }

  @Post(':id/freezes/:freezeId/cancel')
  @RequirePermissions(Permissions.SUBSCRIPTIONS_FREEZE)
  cancelFreeze(@Param('id', ParseUUIDPipe) id: string, @Param('freezeId', ParseUUIDPipe) freezeId: string, @CurrentUser() user: AuthUser) {
    return this.subs.cancelFreeze(id, freezeId, user);
  }

  @Post(':id/cancel')
  @RequirePermissions(Permissions.SUBSCRIPTIONS_CANCEL)
  cancel(@Param('id', ParseUUIDPipe) id: string, @Body() dto: StatusChangeDto, @CurrentUser() user: AuthUser) {
    return this.subs.cancel(id, dto.reason, user);
  }

  @Post(':id/suspend')
  @RequirePermissions(Permissions.SUBSCRIPTIONS_SUSPEND)
  suspend(@Param('id', ParseUUIDPipe) id: string, @Body() dto: StatusChangeDto, @CurrentUser() user: AuthUser) {
    return this.subs.suspend(id, dto.reason, user);
  }

  @Post(':id/restore')
  @RequirePermissions(Permissions.SUBSCRIPTIONS_RESTORE)
  @ApiOperation({ summary: 'Restore a cancelled or suspended subscription (audited)' })
  restore(@Param('id', ParseUUIDPipe) id: string, @Body() dto: StatusChangeDto, @CurrentUser() user: AuthUser) {
    return this.subs.restore(id, dto.reason, user);
  }
}
