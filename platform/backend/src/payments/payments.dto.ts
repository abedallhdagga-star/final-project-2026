import { ApiProperty, ApiPropertyOptional } from '@nestjs/swagger';
import { Type } from 'class-transformer';
import { ArrayMaxSize, IsArray, IsBoolean, IsEnum, IsIn, IsISO8601, IsOptional, IsString, IsUUID, Matches, MaxLength, MinLength, ValidateNested } from 'class-validator';
import { PaymentKind } from '@prisma/client';
import { IsDateOnlyString, IsMoney } from '../common/dto/common.dto';
import { PaginationQueryDto } from '../common/dto/pagination.dto';

export class AllocationInputDto {
  @ApiProperty() @IsUUID() invoiceId: string;
  @ApiProperty({ example: '50.00' }) @IsMoney() amount: string;
}

export class RecordPaymentDto {
  @ApiProperty() @IsUUID() memberId: string;
  @ApiProperty({ example: '150.00' }) @IsMoney() amount: string;
  @ApiProperty({ example: 'CASH' }) @IsString() @MaxLength(40) method: string;
  @ApiPropertyOptional({ description: 'ISO timestamp, defaults to now' }) @IsOptional() @IsISO8601() paidAt?: string;
  @ApiPropertyOptional() @IsOptional() @IsString() @MaxLength(120) reference?: string;
  @ApiPropertyOptional() @IsOptional() @IsString() @MaxLength(500) notes?: string;
  @ApiPropertyOptional({ description: 'Alternative to the Idempotency-Key header' })
  @IsOptional() @Matches(/^[A-Za-z0-9_\-:.]{8,100}$/) idempotencyKey?: string;
  @ApiPropertyOptional({ type: [AllocationInputDto], description: 'Explicit allocation; otherwise money is applied automatically by the configured rule' })
  @IsOptional() @IsArray() @ArrayMaxSize(50) @ValidateNested({ each: true }) @Type(() => AllocationInputDto) allocations?: AllocationInputDto[];
  @ApiPropertyOptional({ default: true, description: 'After explicit allocations, apply the remainder automatically' })
  @IsOptional() @IsBoolean() autoAllocateRemainder?: boolean;
  @ApiPropertyOptional({ description: 'Also renew this subscription if the member becomes eligible' })
  @IsOptional() @IsUUID() renewSubscriptionId?: string;
}

export class RefundDto {
  @ApiProperty({ example: '20.00' }) @IsMoney() amount: string;
  @ApiProperty() @IsString() @MinLength(3) @MaxLength(500) reason: string;
  @ApiPropertyOptional({ description: 'How the money is returned (defaults to the payment method)' }) @IsOptional() @IsString() @MaxLength(40) method?: string;
}

export class ReverseDto {
  @ApiProperty() @IsString() @MinLength(3) @MaxLength(500) reason: string;
}

export class PaymentQueryDto extends PaginationQueryDto {
  @ApiPropertyOptional() @IsOptional() @IsUUID() memberId?: string;
  @ApiPropertyOptional() @IsOptional() @IsString() @MaxLength(40) method?: string;
  @ApiPropertyOptional({ enum: PaymentKind }) @IsOptional() @IsEnum(PaymentKind) kind?: PaymentKind;
  @ApiPropertyOptional({ description: 'Local date (inclusive)' }) @IsOptional() @IsDateOnlyString() from?: string;
  @ApiPropertyOptional({ description: 'Local date (inclusive)' }) @IsOptional() @IsDateOnlyString() to?: string;
  @ApiPropertyOptional({ description: 'Transaction id / reference / member' }) @IsOptional() @IsString() @MaxLength(100) q?: string;
  @ApiPropertyOptional({ enum: ['paidAt', 'amount', 'createdAt'] }) @IsOptional() @IsIn(['paidAt', 'amount', 'createdAt']) declare sortBy?: string;
}

export class CreatePaymentMethodDto {
  @ApiProperty({ example: 'WALLET' }) @Matches(/^[A-Z][A-Z0-9_]{1,39}$/) code: string;
  @ApiProperty() @IsString() @MinLength(2) @MaxLength(80) nameEn: string;
  @ApiProperty() @IsString() @MinLength(2) @MaxLength(80) nameAr: string;
}

export class UpdatePaymentMethodDto {
  @ApiPropertyOptional() @IsOptional() @IsString() @MinLength(2) @MaxLength(80) nameEn?: string;
  @ApiPropertyOptional() @IsOptional() @IsString() @MinLength(2) @MaxLength(80) nameAr?: string;
  @ApiPropertyOptional() @IsOptional() @IsBoolean() isActive?: boolean;
}
