import { Body, Controller, Get, Param, ParseUUIDPipe, Patch, Post, Query } from '@nestjs/common';
import { ApiBearerAuth, ApiOperation, ApiPropertyOptional, ApiTags } from '@nestjs/swagger';
import { Transform } from 'class-transformer';
import { IsBoolean, IsOptional, IsString, MaxLength } from 'class-validator';
import { CurrentUser, RequirePermissions, AuthUser } from '../common/decorators';
import { Permissions } from '../common/permissions';
import { PaginationQueryDto } from '../common/dto/pagination.dto';
import { MembersService } from './members.service';
import { CreateMemberDto, MemberQueryDto, MemberStatusDto, NoteDto, UpdateMemberDto } from './members.dto';

class DebtorsQueryDto extends PaginationQueryDto {
  @ApiPropertyOptional() @IsOptional() @IsString() @MaxLength(100) q?: string;
  @ApiPropertyOptional() @IsOptional() @Transform(({ value }) => value === 'true' || value === true) @IsBoolean() overdueOnly?: boolean;
}

@ApiTags('Members')
@ApiBearerAuth()
@Controller()
export class MembersController {
  constructor(private readonly members: MembersService) {}

  @Get('members')
  @RequirePermissions(Permissions.MEMBERS_READ)
  @ApiOperation({ summary: 'Search and filter members' })
  list(@Query() q: MemberQueryDto) {
    return this.members.list(q);
  }

  @Post('members')
  @RequirePermissions(Permissions.MEMBERS_WRITE)
  @ApiOperation({ summary: 'Register a member (duplicate phone/email refused)' })
  create(@Body() dto: CreateMemberDto, @CurrentUser() user: AuthUser) {
    return this.members.create(dto, user.id);
  }

  @Get('members/:id')
  @RequirePermissions(Permissions.MEMBERS_READ)
  @ApiOperation({ summary: 'Member profile with balance and current subscription' })
  get(@Param('id', ParseUUIDPipe) id: string) {
    return this.members.get(id);
  }

  @Patch('members/:id')
  @RequirePermissions(Permissions.MEMBERS_WRITE)
  update(@Param('id', ParseUUIDPipe) id: string, @Body() dto: UpdateMemberDto, @CurrentUser() user: AuthUser) {
    return this.members.update(id, dto, user.id);
  }

  @Post('members/:id/status')
  @RequirePermissions(Permissions.MEMBERS_STATUS)
  @ApiOperation({ summary: 'Activate or deactivate a member' })
  status(@Param('id', ParseUUIDPipe) id: string, @Body() dto: MemberStatusDto, @CurrentUser() user: AuthUser) {
    return this.members.setStatus(id, dto.status, dto.reason, user.id);
  }

  @Get('members/:id/subscriptions')
  @RequirePermissions(Permissions.SUBSCRIPTIONS_READ)
  subscriptions(@Param('id', ParseUUIDPipe) id: string) {
    return this.members.subscriptions(id);
  }

  @Get('members/:id/payments')
  @RequirePermissions(Permissions.PAYMENTS_READ)
  payments(@Param('id', ParseUUIDPipe) id: string, @Query() q: PaginationQueryDto) {
    return this.members.payments(id, q);
  }

  @Get('members/:id/invoices')
  @RequirePermissions(Permissions.INVOICES_READ)
  invoices(@Param('id', ParseUUIDPipe) id: string) {
    return this.members.invoices(id);
  }

  @Get('members/:id/debts')
  @RequirePermissions(Permissions.MEMBERS_READ)
  @ApiOperation({ summary: 'Outstanding balance, overdue amount, credit and whether renewal is blocked (with reason)' })
  debts(@Param('id', ParseUUIDPipe) id: string) {
    return this.members.debts(id);
  }

  @Get('members/:id/notes')
  @RequirePermissions(Permissions.MEMBERS_READ)
  notes(@Param('id', ParseUUIDPipe) id: string) {
    return this.members.notes(id);
  }

  @Post('members/:id/notes')
  @RequirePermissions(Permissions.MEMBERS_NOTES)
  addNote(@Param('id', ParseUUIDPipe) id: string, @Body() dto: NoteDto, @CurrentUser() user: AuthUser) {
    return this.members.addNote(id, dto.body, user.id);
  }

  @Get('debts')
  @RequirePermissions(Permissions.INVOICES_READ)
  @ApiOperation({ summary: 'Members with outstanding debts and ageing' })
  debtors(@Query() q: DebtorsQueryDto) {
    return this.members.debtors(q);
  }
}
