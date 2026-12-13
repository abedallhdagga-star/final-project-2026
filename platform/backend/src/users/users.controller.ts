import { Body, Controller, Get, HttpCode, Param, ParseUUIDPipe, Patch, Post } from '@nestjs/common';
import { ApiBearerAuth, ApiOperation, ApiTags } from '@nestjs/swagger';
import { CurrentUser, RequirePermissions, AuthUser } from '../common/decorators';
import { Permissions } from '../common/permissions';
import { CreateUserDto, ResetPasswordDto, UpdateLocaleDto, UpdateUserDto } from './users.dto';
import { UsersService } from './users.service';

@ApiTags('Users & roles')
@ApiBearerAuth()
@Controller()
export class UsersController {
  constructor(private readonly users: UsersService) {}

  @Get('users')
  @RequirePermissions(Permissions.USERS_READ)
  @ApiOperation({ summary: 'List staff accounts' })
  list() {
    return this.users.list();
  }

  @Post('users')
  @RequirePermissions(Permissions.USERS_WRITE)
  @ApiOperation({ summary: 'Create a staff account' })
  create(@Body() dto: CreateUserDto, @CurrentUser() actor: AuthUser) {
    return this.users.create(dto, actor.id);
  }

  @Patch('users/:id')
  @RequirePermissions(Permissions.USERS_WRITE)
  @ApiOperation({ summary: 'Update name, role, status or language of a staff account' })
  update(@Param('id', ParseUUIDPipe) id: string, @Body() dto: UpdateUserDto, @CurrentUser() actor: AuthUser) {
    return this.users.update(id, dto, actor.id);
  }

  @Post('users/:id/reset-password')
  @HttpCode(204)
  @RequirePermissions(Permissions.USERS_WRITE)
  @ApiOperation({ summary: 'Set a new password for a staff account (signs it out everywhere)' })
  async reset(@Param('id', ParseUUIDPipe) id: string, @Body() dto: ResetPasswordDto, @CurrentUser() actor: AuthUser) {
    await this.users.resetPassword(id, dto.password, actor.id);
  }

  @Patch('me/locale')
  @ApiOperation({ summary: 'Save the interface language of the signed-in user' })
  setLocale(@Body() dto: UpdateLocaleDto, @CurrentUser() actor: AuthUser) {
    return this.users.setLocale(actor.id, dto.locale);
  }

  @Get('roles')
  @RequirePermissions(Permissions.USERS_READ)
  @ApiOperation({ summary: 'Roles and their permissions' })
  roles() {
    return this.users.roles();
  }
}
