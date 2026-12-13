import { Body, Controller, Get, Param, ParseUUIDPipe, Patch, Post, Query } from '@nestjs/common';
import { ApiBearerAuth, ApiHeader, ApiOperation, ApiPropertyOptional, ApiTags, ApiProperty } from '@nestjs/swagger';
import { Type, Transform } from 'class-transformer';
import { ArrayMaxSize, ArrayMinSize, IsArray, IsBoolean, IsEnum, IsInt, IsOptional, IsString, IsUUID, Max, MaxLength, Min, MinLength, ValidateNested } from 'class-validator';
import { InvoiceStatus, InvoiceType } from '@prisma/client';
import { CurrentUser, IdempotencyKey, RequirePermissions, AuthUser } from '../common/decorators';
import { Permissions } from '../common/permissions';
import { PaginationQueryDto } from '../common/dto/pagination.dto';
import { IsDateOnlyString, IsMoney, ReasonDto } from '../common/dto/common.dto';
import { PrismaService } from '../prisma/prisma.service';
import { AuditService } from '../audit/audit.service';
import { PaymentService } from './payment.service';
import { InvoicesService } from './invoices.service';
import { CreatePaymentMethodDto, PaymentQueryDto, RecordPaymentDto, RefundDto, ReverseDto, UpdatePaymentMethodDto } from './payments.dto';

const IDEMPOTENCY_HEADER = { name: 'Idempotency-Key', required: false, description: 'Unique key per operation; retries with the same key return the original result' };

@ApiTags('Payments')
@ApiBearerAuth()
@Controller('payments')
export class PaymentsController {
  constructor(private readonly payments: PaymentService) {}

  @Post()
  @RequirePermissions(Permissions.PAYMENTS_WRITE)
  @ApiHeader(IDEMPOTENCY_HEADER)
  @ApiOperation({ summary: 'Record a payment (allocates to debts, re-evaluates and optionally processes renewal atomically)' })
  record(@Body() dto: RecordPaymentDto, @CurrentUser() user: AuthUser, @IdempotencyKey() key?: string) {
    return this.payments.record(dto, user, key);
  }

  @Get()
  @RequirePermissions(Permissions.PAYMENTS_READ)
  @ApiOperation({ summary: 'Payment history with filters' })
  list(@Query() q: PaymentQueryDto) {
    return this.payments.list(q);
  }

  @Get(':id')
  @RequirePermissions(Permissions.PAYMENTS_READ)
  get(@Param('id', ParseUUIDPipe) id: string) {
    return this.payments.get(id);
  }

  @Get(':id/receipt')
  @RequirePermissions(Permissions.PAYMENTS_READ)
  @ApiOperation({ summary: 'Receipt data for printing' })
  receipt(@Param('id', ParseUUIDPipe) id: string) {
    return this.payments.receipt(id);
  }

  @Post(':id/refund')
  @RequirePermissions(Permissions.PAYMENTS_REFUND)
  @ApiHeader(IDEMPOTENCY_HEADER)
  @ApiOperation({ summary: 'Refund part or all of a payment (permanent refund record; reopens invoices if needed)' })
  refund(@Param('id', ParseUUIDPipe) id: string, @Body() dto: RefundDto, @CurrentUser() user: AuthUser, @IdempotencyKey() key?: string) {
    return this.payments.refund(id, dto, user, key);
  }

  @Post(':id/reverse')
  @RequirePermissions(Permissions.PAYMENTS_REVERSE)
  @ApiHeader(IDEMPOTENCY_HEADER)
  @ApiOperation({ summary: 'Correct a wrongly recorded payment with a reversal entry' })
  reverse(@Param('id', ParseUUIDPipe) id: string, @Body() dto: ReverseDto, @CurrentUser() user: AuthUser, @IdempotencyKey() key?: string) {
    return this.payments.reverse(id, dto.reason, user, key);
  }
}

class InvoiceQueryDto extends PaginationQueryDto {
  @ApiPropertyOptional() @IsOptional() @IsUUID() memberId?: string;
  @ApiPropertyOptional({ enum: InvoiceStatus }) @IsOptional() @IsEnum(InvoiceStatus) status?: InvoiceStatus;
  @ApiPropertyOptional({ enum: InvoiceType }) @IsOptional() @IsEnum(InvoiceType) type?: InvoiceType;
  @ApiPropertyOptional() @IsOptional() @Transform(({ value }) => value === 'true' || value === true) @IsBoolean() overdue?: boolean;
  @ApiPropertyOptional() @IsOptional() @IsString() @MaxLength(100) q?: string;
}

class ManualItemDto {
  @ApiProperty() @IsString() @MinLength(2) @MaxLength(255) description: string;
  @ApiProperty({ example: '25.00' }) @IsMoney() unitPrice: string;
  @ApiPropertyOptional({ default: 1 }) @IsOptional() @Type(() => Number) @IsInt() @Min(1) @Max(1000) quantity?: number;
  @ApiPropertyOptional() @IsOptional() @IsMoney() discount?: string;
}

class CreateInvoiceDto {
  @ApiProperty() @IsUUID() memberId: string;
  @ApiProperty({ type: [ManualItemDto] }) @IsArray() @ArrayMinSize(1) @ArrayMaxSize(50) @ValidateNested({ each: true }) @Type(() => ManualItemDto) items: ManualItemDto[];
  @ApiPropertyOptional() @IsOptional() @IsString() @MaxLength(500) notes?: string;
  @ApiPropertyOptional() @IsOptional() @IsDateOnlyString() dueDate?: string;
}

@ApiTags('Invoices')
@ApiBearerAuth()
@Controller('invoices')
export class InvoicesController {
  constructor(private readonly invoices: InvoicesService) {}

  @Get()
  @RequirePermissions(Permissions.INVOICES_READ)
  list(@Query() q: InvoiceQueryDto) {
    return this.invoices.list(q);
  }

  @Get(':id')
  @RequirePermissions(Permissions.INVOICES_READ)
  get(@Param('id', ParseUUIDPipe) id: string) {
    return this.invoices.get(id);
  }

  @Post()
  @RequirePermissions(Permissions.INVOICES_WRITE)
  @ApiHeader(IDEMPOTENCY_HEADER)
  @ApiOperation({ summary: 'Create a manual charge for a member (an outstanding debt until paid)' })
  create(@Body() dto: CreateInvoiceDto, @CurrentUser() user: AuthUser, @IdempotencyKey() key?: string) {
    return this.invoices.createManual(dto, user, key);
  }

  @Post(':id/void')
  @RequirePermissions(Permissions.INVOICES_VOID)
  @ApiOperation({ summary: 'Void an open invoice; money already applied returns to member credit' })
  void(@Param('id', ParseUUIDPipe) id: string, @Body() dto: ReasonDto, @CurrentUser() user: AuthUser) {
    return this.invoices.void(id, dto.reason, user);
  }
}

@ApiTags('Payments')
@ApiBearerAuth()
@Controller('payment-methods')
export class PaymentMethodsController {
  constructor(private readonly prisma: PrismaService, private readonly audit: AuditService) {}

  @Get()
  @ApiOperation({ summary: 'Configured payment methods' })
  list() {
    return this.prisma.paymentMethod.findMany({ orderBy: { createdAt: 'asc' } });
  }

  @Post()
  @RequirePermissions(Permissions.SETTINGS_WRITE)
  async create(@Body() dto: CreatePaymentMethodDto, @CurrentUser() user: AuthUser) {
    const m = await this.prisma.paymentMethod.create({ data: dto });
    await this.audit.log(this.prisma, { actorId: user.id, action: 'payment_method.create', entityType: 'PaymentMethod', entityId: m.id, after: dto });
    return m;
  }

  @Patch(':id')
  @RequirePermissions(Permissions.SETTINGS_WRITE)
  async update(@Param('id', ParseUUIDPipe) id: string, @Body() dto: UpdatePaymentMethodDto, @CurrentUser() user: AuthUser) {
    const m = await this.prisma.paymentMethod.update({ where: { id }, data: dto });
    await this.audit.log(this.prisma, { actorId: user.id, action: 'payment_method.update', entityType: 'PaymentMethod', entityId: id, after: dto });
    return m;
  }
}
