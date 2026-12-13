import { Inject, Injectable, HttpStatus } from '@nestjs/common';
import { JwtService } from '@nestjs/jwt';
import { createHash, randomBytes, randomUUID } from 'node:crypto';
import { PrismaService } from '../prisma/prisma.service';
import { AppException, BusinessRuleException, ErrorCodes } from '../common/errors';
import { APP_CONFIG, AppConfig } from '../config/configuration';
import { AuditService } from '../audit/audit.service';
import { hashPassword, isStrongPassword, verifyPassword } from './password';
import { RequestContext } from '../common/request-context';

export interface AccessPayload {
  sub: string;
  role: string;
  typ: 'access';
}

export interface IssuedTokens {
  id: string;
  accessToken: string;
  accessTokenExpiresIn: number;
  refreshToken: string;
  refreshTokenExpiresAt: Date;
}

const sha256 = (v: string) => createHash('sha256').update(v).digest('hex');

@Injectable()
export class AuthService {
  private permCache = new Map<string, { at: number; value: AuthLookup }>();

  constructor(
    private readonly prisma: PrismaService,
    private readonly jwt: JwtService,
    private readonly audit: AuditService,
    @Inject(APP_CONFIG) private readonly config: AppConfig,
  ) {}

  async login(email: string, password: string) {
    const user = await this.prisma.user.findUnique({
      where: { email: email.trim().toLowerCase() },
      include: { role: { include: { permissions: { include: { permission: true } } } } },
    });
    const ok = await verifyPassword(password, user?.passwordHash);
    if (!user || !ok) {
      await this.audit.log(this.prisma, { action: 'auth.login_failed', entityType: 'User', entityId: user?.id ?? null, after: { email: email.slice(0, 254) } });
      throw new AppException(ErrorCodes.INVALID_CREDENTIALS, 'Invalid email or password', HttpStatus.UNAUTHORIZED);
    }
    if (!user.isActive) {
      throw new AppException(ErrorCodes.ACCOUNT_DISABLED, 'This account is disabled', HttpStatus.UNAUTHORIZED);
    }
    await this.prisma.user.update({ where: { id: user.id }, data: { lastLoginAt: new Date() } });
    const tokens = await this.issueTokens(user.id, user.role.key, randomUUID());
    await this.audit.log(this.prisma, { actorId: user.id, action: 'auth.login', entityType: 'User', entityId: user.id });
    return { tokens, user: await this.profile(user.id) };
  }

  /** Rotates the refresh token. Reusing an already-rotated token revokes the whole family. */
  async refresh(presented: string) {
    const hash = sha256(presented);
    const record = await this.prisma.refreshToken.findUnique({ where: { tokenHash: hash }, include: { user: { include: { role: true } } } });
    const unauthorized = () => new AppException(ErrorCodes.UNAUTHORIZED, 'Session expired, please sign in again', HttpStatus.UNAUTHORIZED);
    if (!record) throw unauthorized();
    if (record.revokedAt) {
      await this.prisma.refreshToken.updateMany({ where: { familyId: record.familyId, revokedAt: null }, data: { revokedAt: new Date() } });
      await this.audit.log(this.prisma, { actorId: record.userId, action: 'auth.refresh_reuse_detected', entityType: 'User', entityId: record.userId });
      throw unauthorized();
    }
    if (record.expiresAt <= new Date() || !record.user.isActive) throw unauthorized();
    // Atomic claim: only one concurrent refresh with the same token wins.
    const claimed = await this.prisma.refreshToken.updateMany({ where: { id: record.id, revokedAt: null }, data: { revokedAt: new Date() } });
    if (claimed.count !== 1) throw unauthorized();
    const tokens = await this.issueTokens(record.userId, record.user.role.key, record.familyId);
    await this.prisma.refreshToken.update({ where: { id: record.id }, data: { replacedBy: tokens.id } });
    return { tokens, user: await this.profile(record.userId) };
  }

  async logout(presented: string | undefined, userId?: string) {
    if (presented) {
      const rec = await this.prisma.refreshToken.findUnique({ where: { tokenHash: sha256(presented) } });
      if (rec) await this.prisma.refreshToken.updateMany({ where: { familyId: rec.familyId, revokedAt: null }, data: { revokedAt: new Date() } });
    }
    if (userId) await this.audit.log(this.prisma, { actorId: userId, action: 'auth.logout', entityType: 'User', entityId: userId });
  }

  async revokeAllForUser(userId: string) {
    await this.prisma.refreshToken.updateMany({ where: { userId, revokedAt: null }, data: { revokedAt: new Date() } });
    this.permCache.delete(userId);
  }

  async changePassword(userId: string, current: string, next: string) {
    const user = await this.prisma.user.findUniqueOrThrow({ where: { id: userId } });
    if (!(await verifyPassword(current, user.passwordHash))) {
      throw new AppException(ErrorCodes.INVALID_CREDENTIALS, 'Current password is incorrect', HttpStatus.UNAUTHORIZED);
    }
    if (!isStrongPassword(next)) {
      throw new BusinessRuleException(ErrorCodes.VALIDATION_FAILED, 'Password must be at least 10 characters with letters and digits');
    }
    await this.prisma.user.update({ where: { id: userId }, data: { passwordHash: await hashPassword(next) } });
    await this.revokeAllForUser(userId);
    await this.audit.log(this.prisma, { actorId: userId, action: 'auth.password_changed', entityType: 'User', entityId: userId });
  }

  verifyAccessToken(token: string): AccessPayload {
    const payload = this.jwt.verify<AccessPayload>(token, { secret: this.config.jwtAccessSecret, algorithms: ['HS256'] });
    if (payload.typ !== 'access') throw new Error('Wrong token type');
    return payload;
  }

  /** Loads the user and permission set; cached briefly so deactivation applies within seconds. */
  async lookup(userId: string): Promise<AuthLookup | null> {
    const cached = this.permCache.get(userId);
    if (cached && Date.now() - cached.at < 5_000) return cached.value;
    const user = await this.prisma.user.findUnique({
      where: { id: userId },
      include: { role: { include: { permissions: { include: { permission: true } } } } },
    });
    if (!user) return null;
    const value: AuthLookup = {
      id: user.id,
      email: user.email,
      fullName: user.fullName,
      role: user.role.key,
      isActive: user.isActive,
      permissions: new Set(user.role.permissions.map((rp) => rp.permission.key)),
    };
    this.permCache.set(userId, { at: Date.now(), value });
    return value;
  }

  invalidate(userId: string) {
    this.permCache.delete(userId);
  }

  async profile(userId: string) {
    const u = await this.lookup(userId);
    if (!u) throw new AppException(ErrorCodes.UNAUTHORIZED, 'Unknown user', HttpStatus.UNAUTHORIZED);
    const row = await this.prisma.user.findUniqueOrThrow({ where: { id: userId }, select: { locale: true, role: { select: { name: true } } } });
    return { id: u.id, email: u.email, fullName: u.fullName, role: u.role, roleName: row.role.name, locale: row.locale, permissions: [...u.permissions].sort() };
  }

  private async issueTokens(userId: string, role: string, familyId: string): Promise<IssuedTokens> {
    const accessToken = await this.jwt.signAsync(
      { sub: userId, role, typ: 'access' } satisfies AccessPayload,
      { secret: this.config.jwtAccessSecret, expiresIn: this.config.jwtAccessTtlSeconds, algorithm: 'HS256' },
    );
    const refreshToken = randomBytes(48).toString('base64url');
    const refreshTokenExpiresAt = new Date(Date.now() + this.config.refreshTtlDays * 86_400_000);
    const ctx = RequestContext.get();
    const row = await this.prisma.refreshToken.create({
      data: { userId, tokenHash: sha256(refreshToken), familyId, expiresAt: refreshTokenExpiresAt, userAgent: ctx?.userAgent ?? null, ip: ctx?.ip?.slice(0, 64) ?? null },
    });
    return { id: row.id, accessToken, accessTokenExpiresIn: this.config.jwtAccessTtlSeconds, refreshToken, refreshTokenExpiresAt };
  }
}

export interface AuthLookup {
  id: string;
  email: string;
  fullName: string;
  role: string;
  isActive: boolean;
  permissions: Set<string>;
}
