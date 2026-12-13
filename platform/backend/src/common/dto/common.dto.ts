import { ApiProperty, ApiPropertyOptional } from '@nestjs/swagger';
import { IsNotEmpty, IsOptional, IsString, Matches, MaxLength, MinLength, ValidateNested } from 'class-validator';
import { Type } from 'class-transformer';
import { MONEY_PATTERN } from '../money';

export const IsMoney = () => Matches(MONEY_PATTERN, { message: '$property must be an amount with at most 2 decimals, e.g. 120.50' });
export const IsDateOnlyString = () => Matches(/^\d{4}-\d{2}-\d{2}$/, { message: '$property must be a date (YYYY-MM-DD)' });

export class ReasonDto {
  @ApiProperty({ minLength: 3, maxLength: 500 })
  @IsString() @MinLength(3) @MaxLength(500)
  reason: string;
}

/** Lets an authorised user bypass selected business restrictions. Always audited. */
export class OverrideDto {
  @ApiProperty({ description: 'Why the restriction is overridden (stored in the audit log)', minLength: 5, maxLength: 500 })
  @IsString() @IsNotEmpty() @MinLength(5) @MaxLength(500)
  reason: string;
}

export class WithOverrideDto {
  @ApiPropertyOptional({ type: OverrideDto })
  @IsOptional() @ValidateNested() @Type(() => OverrideDto)
  override?: OverrideDto;
}
