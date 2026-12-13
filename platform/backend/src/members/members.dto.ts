import { ApiProperty, ApiPropertyOptional } from '@nestjs/swagger';
import { Transform } from 'class-transformer';
import { IsBoolean, IsEmail, IsEnum, IsIn, IsOptional, IsString, MaxLength, MinLength } from 'class-validator';
import { MemberStatus } from '@prisma/client';
import { PaginationQueryDto } from '../common/dto/pagination.dto';

const trim = ({ value }: { value: unknown }) => (typeof value === 'string' ? value.trim() : value);

export class CreateMemberDto {
  @ApiProperty() @Transform(trim) @IsString() @MinLength(2) @MaxLength(120) fullName: string;
  @ApiProperty({ example: '+970599123456' }) @Transform(trim) @IsString() @MinLength(6) @MaxLength(25) phone: string;
  @ApiPropertyOptional() @Transform(({ value }) => (value === '' ? undefined : typeof value === 'string' ? value.trim().toLowerCase() : value)) @IsOptional() @IsEmail() @MaxLength(254) email?: string;
  @ApiPropertyOptional() @Transform(trim) @IsOptional() @IsString() @MaxLength(255) address?: string;
  @ApiPropertyOptional({ description: 'First internal note' }) @IsOptional() @IsString() @MaxLength(2000) note?: string;
}

export class UpdateMemberDto {
  @ApiPropertyOptional() @Transform(trim) @IsOptional() @IsString() @MinLength(2) @MaxLength(120) fullName?: string;
  @ApiPropertyOptional() @Transform(trim) @IsOptional() @IsString() @MinLength(6) @MaxLength(25) phone?: string;
  @ApiPropertyOptional({ nullable: true }) @Transform(({ value }) => (value === '' ? null : typeof value === 'string' ? value.trim().toLowerCase() : value)) @IsOptional() @IsEmail() @MaxLength(254) email?: string | null;
  @ApiPropertyOptional({ nullable: true }) @IsOptional() @IsString() @MaxLength(255) address?: string | null;
}

export class MemberStatusDto {
  @ApiProperty({ enum: MemberStatus }) @IsEnum(MemberStatus) status: MemberStatus;
  @ApiProperty() @IsString() @MinLength(3) @MaxLength(500) reason: string;
}

export class NoteDto {
  @ApiProperty() @IsString() @MinLength(1) @MaxLength(2000) body: string;
}

export class MemberQueryDto extends PaginationQueryDto {
  @ApiPropertyOptional({ description: 'Name, member code, phone or email' }) @IsOptional() @IsString() @MaxLength(100) q?: string;
  @ApiPropertyOptional({ enum: MemberStatus }) @IsOptional() @IsEnum(MemberStatus) status?: MemberStatus;
  @ApiPropertyOptional({ description: 'Only members with an outstanding balance' })
  @IsOptional() @Transform(({ value }) => value === 'true' || value === true) @IsBoolean() hasDebt?: boolean;
  @ApiPropertyOptional({ enum: ['ACTIVE', 'FROZEN', 'EXPIRED', 'NONE'], description: 'Filter by current subscription state' })
  @IsOptional() @IsIn(['ACTIVE', 'FROZEN', 'EXPIRED', 'NONE']) subscription?: string;
  @ApiPropertyOptional({ enum: ['registeredAt', 'fullName', 'memberCode'] }) @IsOptional() @IsIn(['registeredAt', 'fullName', 'memberCode']) declare sortBy?: string;
}
