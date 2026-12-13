import { Body, Controller, Get, Patch } from '@nestjs/common';
import { ApiBearerAuth, ApiBody, ApiOperation, ApiTags } from '@nestjs/swagger';
import { IsObject } from 'class-validator';
import { CurrentUser, RequirePermissions, AuthUser } from '../common/decorators';
import { Permissions } from '../common/permissions';
import { SettingsService } from './settings.service';
import { DEFAULT_SETTINGS } from './settings.defaults';

class UpdateSettingsDto {
  @IsObject()
  values: Record<string, unknown>;
}

@ApiTags('Settings')
@ApiBearerAuth()
@Controller('settings')
export class SettingsController {
  constructor(private readonly settings: SettingsService) {}

  @Get()
  @RequirePermissions(Permissions.SETTINGS_READ)
  @ApiOperation({ summary: 'Current business settings (merged with defaults)' })
  async get() {
    return { values: await this.settings.getAll(), defaults: DEFAULT_SETTINGS };
  }

  @Patch()
  @RequirePermissions(Permissions.SETTINGS_WRITE)
  @ApiOperation({ summary: 'Update one or more settings (validated, audited)' })
  @ApiBody({ schema: { example: { values: { 'renewal.debtPolicy': 'OVERDUE_ONLY' } } } })
  async update(@Body() dto: UpdateSettingsDto, @CurrentUser() user: AuthUser) {
    return { values: await this.settings.update(dto.values, user.id) };
  }
}
