import { ApiProperty, ApiPropertyOptional } from '@nestjs/swagger';
import { Type } from 'class-transformer';
import { IsBoolean, IsEnum, IsIn, IsISO8601, IsOptional, IsString, IsUUID, MaxLength, MinLength, ValidateNested } from 'class-validator';
import { SubscriptionStatus } from '@prisma/client';
import { IsDateOnlyString, IsMoney, OverrideDto } from '../common/dto/common.dto';
import { PaginationQueryDto } from '../common/dto/pagination.dto';

/** Money received at the counter together with a subscription purchase / renewal. */
export class InlinePaymentDto {
  @ApiProperty({ example: '150.00' }) @IsMoney() amount: string;
  @ApiProperty({ example: 'CASH', description: 'Payment method code (see GET /payment-methods)' })
  @IsString() @MaxLength(40) method: string;
  @ApiPropertyOptional({ description: 'ISO timestamp, defaults to now' }) @IsOptional() @IsISO8601() paidAt?: string;
  @ApiPropertyOptional() @IsOptional() @IsString() @MaxLength(120) reference?: string;
  @ApiPropertyOptional() @IsOptional() @IsString() @MaxLength(500) notes?: string;
}

export class CreateSubscriptionDto {
  @ApiProperty() @IsUUID() memberId: string;
  @ApiProperty() @IsUUID() planId: string;
  @ApiPropertyOptional({ description: 'Requested start date (YYYY-MM-DD). Defaults to today; past dates need an override.' })
  @IsOptional() @IsDateOnlyString() startDate?: string;
  @ApiPropertyOptional({ example: '0.00' }) @IsOptional() @IsMoney() discount?: string;
  @ApiPropertyOptional({ default: false }) @IsOptional() @IsBoolean() autoRenew?: boolean;
  @ApiPropertyOptional({ type: InlinePaymentDto }) @IsOptional() @ValidateNested() @Type(() => InlinePaymentDto) payment?: InlinePaymentDto;
  @ApiPropertyOptional({ description: 'Activate even though payment policy is not met (requires override)' })
  @IsOptional() @IsBoolean() activateImmediately?: boolean;
  @ApiPropertyOptional({ type: OverrideDto }) @IsOptional() @ValidateNested() @Type(() => OverrideDto) override?: OverrideDto;
}

export class RenewSubscriptionDto {
  @ApiPropertyOptional({ description: 'Switch to another plan for the new period' }) @IsOptional() @IsUUID() planId?: string;
  @ApiPropertyOptional({ example: '0.00' }) @IsOptional() @IsMoney() discount?: string;
  @ApiPropertyOptional({ type: InlinePaymentDto, description: 'Pay now: applied to previous debts first, then to the renewal. If it is not enough, nothing is saved.' })
  @IsOptional() @ValidateNested() @Type(() => InlinePaymentDto) payment?: InlinePaymentDto;
  @ApiPropertyOptional({ type: OverrideDto, description: 'Renew despite debts / without full payment (audited)' })
  @IsOptional() @ValidateNested() @Type(() => OverrideDto) override?: OverrideDto;
}

export class FreezeDto {
  @ApiPropertyOptional({ description: 'First frozen day (defaults to today)' }) @IsOptional() @IsDateOnlyString() startDate?: string;
  @ApiProperty({ description: 'Last frozen day (inclusive)' }) @IsDateOnlyString() endDate: string;
  @ApiProperty() @IsString() @MinLength(3) @MaxLength(500) reason: string;
  @ApiPropertyOptional({ type: OverrideDto, description: 'Exceed freeze limits or backdate (audited)' })
  @IsOptional() @ValidateNested() @Type(() => OverrideDto) override?: OverrideDto;
}

export class ResumeDto {
  @ApiPropertyOptional() @IsOptional() @IsString() @MaxLength(500) note?: string;
}

export class StatusChangeDto {
  @ApiProperty() @IsString() @MinLength(3) @MaxLength(500) reason: string;
}

export class UpdateSubscriptionDto {
  @ApiPropertyOptional() @IsOptional() @IsBoolean() autoRenew?: boolean;
}

export class SubscriptionQueryDto extends PaginationQueryDto {
  @ApiPropertyOptional({ enum: SubscriptionStatus }) @IsOptional() @IsEnum(SubscriptionStatus) status?: SubscriptionStatus;
  @ApiPropertyOptional() @IsOptional() @IsUUID() memberId?: string;
  @ApiPropertyOptional() @IsOptional() @IsUUID() planId?: string;
  @ApiPropertyOptional({ description: 'Ending on or before this date' }) @IsOptional() @IsDateOnlyString() endingBefore?: string;
  @ApiPropertyOptional({ description: 'Ending on or after this date' }) @IsOptional() @IsDateOnlyString() endingAfter?: string;
  @ApiPropertyOptional({ description: 'Search member name / code / phone' }) @IsOptional() @IsString() @MaxLength(100) q?: string;
  @ApiPropertyOptional({ enum: ['createdAt', 'endDate', 'startDate'] }) @IsOptional() @IsIn(['createdAt', 'endDate', 'startDate']) declare sortBy?: string;
}
