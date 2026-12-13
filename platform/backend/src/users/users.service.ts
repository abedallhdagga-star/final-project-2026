import { Injectable } from '@nestjs/common';
import { PrismaService, Tx } from '../prisma/prisma.service';
import { AuditService } from '../audit/audit.service';
import { AuthService } from '../auth/auth.service';
import { hashPassword, isStrongPassword } from '../auth/password';
import { BusinessRuleException, ConflictAppException, ErrorCodes, NotFoundAppException } from '../common/errors';
import { RoleKeys } from '../common/permissions';
import { CreateUserDto, UpdateUserDto } from './users.dto';

const userSelect = {
  id: true, email: true, fullName: true, isActive: true, locale: true, lastLoginAt: true, createdAt: true,
  role: { select: { key: true, name: true } },
} as const;

@Injectable()
export class UsersService {
  constructor(private readonly prisma: PrismaService, private readonly audit: AuditService, private readonly auth: AuthService) {}

  list() {
    return this.prisma.user.findMany({ select: userSelect, orderBy: { createdAt: 'asc' } });
  }

  async roles() {
    const roles = await this.prisma.role.findMany({ include: { permissions: { include: { permission: true } } }, orderBy: { createdAt: 'asc' } });
    return roles.map((r) => ({ key: r.key, name: r.name, description: r.description, permissions: r.permissions.map((p) => p.permission.key).sort() }));
  }

  async create(dto: CreateUserDto, actorId: string) {
    if (!isStrongPassword(dto.password)) throw new BusinessRuleException(ErrorCodes.VALIDATION_FAILED, 'Password must be at least 10 characters with letters and digits');
    const email = dto.email.trim().toLowerCase();
    return this.prisma.tx(async (tx) => {
      if (await tx.user.findUnique({ where: { email } })) throw new ConflictAppException(ErrorCodes.CONFLICT, 'A user with this email already exists');
      const role = await tx.role.findUniqueOrThrow({ where: { key: dto.role } });
      const user = await tx.user.create({
        data: { email, fullName: dto.fullName.trim(), roleId: role.id, passwordHash: await hashPassword(dto.password), locale: dto.locale ?? 'ar' },
        select: userSelect,
      });
      await this.audit.log(tx, { actorId, action: 'user.create', entityType: 'User', entityId: user.id, after: { email, role: dto.role } });
      return user;
    });
  }

  async update(id: string, dto: UpdateUserDto, actorId: string) {
    const result = await this.prisma.tx(async (tx) => {
      // Lock all super admins so two concurrent demotions cannot remove the last one.
      await tx.$queryRaw`SELECT u.id FROM users u JOIN roles r ON r.id = u.role_id WHERE r.key = 'SUPER_ADMIN' ORDER BY u.id FOR UPDATE`;
      const before = await tx.user.findUnique({ where: { id }, include: { role: true } });
      if (!before) throw new NotFoundAppException('User', id);
      const losesSuperAdmin = before.role.key === RoleKeys.SUPER_ADMIN && before.isActive &&
        ((dto.role && dto.role !== RoleKeys.SUPER_ADMIN) || dto.isActive === false);
      if (losesSuperAdmin && (await this.activeSuperAdmins(tx)) <= 1) {
        throw new BusinessRuleException(ErrorCodes.LAST_SUPER_ADMIN, 'There must always be at least one active Super Admin');
      }
      const role = dto.role ? await tx.role.findUniqueOrThrow({ where: { key: dto.role } }) : null;
      const user = await tx.user.update({
        where: { id },
        data: { fullName: dto.fullName?.trim(), isActive: dto.isActive, locale: dto.locale, roleId: role?.id },
        select: userSelect,
      });
      await this.audit.log(tx, {
        actorId, action: 'user.update', entityType: 'User', entityId: id,
        before: { fullName: before.fullName, role: before.role.key, isActive: before.isActive },
        after: { fullName: user.fullName, role: user.role.key, isActive: user.isActive },
      });
      return { user, revoke: dto.isActive === false || Boolean(dto.role && dto.role !== before.role.key) };
    });
    if (result.revoke) await this.auth.revokeAllForUser(id);
    this.auth.invalidate(id);
    return result.user;
  }

  async resetPassword(id: string, password: string, actorId: string) {
    if (!isStrongPassword(password)) throw new BusinessRuleException(ErrorCodes.VALIDATION_FAILED, 'Password must be at least 10 characters with letters and digits');
    await this.prisma.user.update({ where: { id }, data: { passwordHash: await hashPassword(password) } }).catch(() => {
      throw new NotFoundAppException('User', id);
    });
    await this.auth.revokeAllForUser(id);
    await this.audit.log(this.prisma, { actorId, action: 'user.reset_password', entityType: 'User', entityId: id });
  }

  async setLocale(id: string, locale: string) {
    await this.prisma.user.update({ where: { id }, data: { locale } });
    return { locale };
  }

  private activeSuperAdmins(tx: Tx) {
    return tx.user.count({ where: { isActive: true, role: { key: RoleKeys.SUPER_ADMIN } } });
  }
}
