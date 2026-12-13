import { Body, Controller, Get, HttpCode, Inject, Post, Req, Res } from '@nestjs/common';
import { ApiBearerAuth, ApiOperation, ApiTags } from '@nestjs/swagger';
import { Throttle } from '@nestjs/throttler';
import type { Request, Response } from 'express';
import { CurrentUser, Public, AuthUser } from '../common/decorators';
import { APP_CONFIG, AppConfig } from '../config/configuration';
import { AuthService, IssuedTokens } from './auth.service';
import { ChangePasswordDto, LoginDto, RefreshDto } from './auth.dto';

const COOKIE = 'rt';

@ApiTags('Auth')
@Controller('auth')
export class AuthController {
  constructor(
    private readonly auth: AuthService,
    @Inject(APP_CONFIG) private readonly config: AppConfig,
  ) {}

  @Public()
  @Post('login')
  @HttpCode(200)
  @Throttle({ default: { limit: Number(process.env.THROTTLE_LOGIN_LIMIT ?? 10), ttl: 60_000 } })
  @ApiOperation({ summary: 'Sign in. Returns an access token; the refresh token is set as an httpOnly cookie.' })
  async login(@Body() dto: LoginDto, @Res({ passthrough: true }) res: Response) {
    const { tokens, user } = await this.auth.login(dto.email, dto.password);
    this.setCookie(res, tokens);
    return { accessToken: tokens.accessToken, expiresIn: tokens.accessTokenExpiresIn, user };
  }

  @Public()
  @Post('refresh')
  @HttpCode(200)
  @Throttle({ default: { limit: 60, ttl: 60_000 } })
  @ApiOperation({ summary: 'Rotate the refresh token and get a new access token' })
  async refresh(@Body() dto: RefreshDto, @Req() req: Request, @Res({ passthrough: true }) res: Response) {
    const presented = (req.cookies?.[COOKIE] as string | undefined) ?? dto.refreshToken ?? '';
    try {
      const { tokens, user } = await this.auth.refresh(presented);
      this.setCookie(res, tokens);
      return { accessToken: tokens.accessToken, expiresIn: tokens.accessTokenExpiresIn, user };
    } catch (e) {
      res.clearCookie(COOKIE, { path: '/api/auth' });
      throw e;
    }
  }

  @Public()
  @Post('logout')
  @HttpCode(204)
  @ApiOperation({ summary: 'Sign out (revokes the refresh token family)' })
  async logout(@Body() dto: RefreshDto, @Req() req: Request, @Res({ passthrough: true }) res: Response) {
    const presented = (req.cookies?.[COOKIE] as string | undefined) ?? dto.refreshToken;
    await this.auth.logout(presented);
    res.clearCookie(COOKIE, { path: '/api/auth' });
  }

  @Get('me')
  @ApiBearerAuth()
  @ApiOperation({ summary: 'Current user profile and permissions' })
  me(@CurrentUser() user: AuthUser) {
    return this.auth.profile(user.id);
  }

  @Post('change-password')
  @HttpCode(204)
  @ApiBearerAuth()
  @Throttle({ default: { limit: 5, ttl: 60_000 } })
  @ApiOperation({ summary: 'Change own password (signs out all sessions)' })
  async changePassword(@Body() dto: ChangePasswordDto, @CurrentUser() user: AuthUser) {
    await this.auth.changePassword(user.id, dto.currentPassword, dto.newPassword);
  }

  private setCookie(res: Response, tokens: IssuedTokens) {
    res.cookie(COOKIE, tokens.refreshToken, {
      httpOnly: true,
      secure: this.config.cookieSecure,
      sameSite: 'strict',
      path: '/api/auth',
      expires: tokens.refreshTokenExpiresAt,
    });
  }
}
