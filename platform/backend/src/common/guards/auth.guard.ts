import { CanActivate, ExecutionContext, HttpStatus, Injectable } from '@nestjs/common';
import { Reflector } from '@nestjs/core';
import { AuthService } from '../../auth/auth.service';
import { IS_PUBLIC_KEY, PERMISSIONS_KEY } from '../decorators';
import { AppException, ErrorCodes, ForbiddenAppException } from '../errors';
import { RequestContext } from '../request-context';

/** Global guard: verifies the bearer token, loads the user, then checks @RequirePermissions. */
@Injectable()
export class AuthGuard implements CanActivate {
  constructor(private readonly reflector: Reflector, private readonly auth: AuthService) {}

  async canActivate(context: ExecutionContext): Promise<boolean> {
    const targets = [context.getHandler(), context.getClass()];
    if (this.reflector.getAllAndOverride<boolean>(IS_PUBLIC_KEY, targets)) return true;
    const req = context.switchToHttp().getRequest();
    const header: string | undefined = req.headers.authorization;
    const token = header?.startsWith('Bearer ') ? header.slice(7) : undefined;
    if (!token) throw new AppException(ErrorCodes.UNAUTHORIZED, 'Authentication required', HttpStatus.UNAUTHORIZED);
    let userId: string;
    try {
      userId = this.auth.verifyAccessToken(token).sub;
    } catch {
      throw new AppException(ErrorCodes.UNAUTHORIZED, 'Invalid or expired token', HttpStatus.UNAUTHORIZED);
    }
    const user = await this.auth.lookup(userId);
    if (!user) throw new AppException(ErrorCodes.UNAUTHORIZED, 'Invalid or expired token', HttpStatus.UNAUTHORIZED);
    if (!user.isActive) throw new AppException(ErrorCodes.ACCOUNT_DISABLED, 'This account is disabled', HttpStatus.UNAUTHORIZED);
    req.user = user;
    RequestContext.setUser(user.id);
    const required = this.reflector.getAllAndOverride<string[]>(PERMISSIONS_KEY, targets) ?? [];
    const missing = required.filter((p) => !user.permissions.has(p));
    if (missing.length) {
      throw new ForbiddenAppException(ErrorCodes.FORBIDDEN, 'You do not have permission to perform this action', { missing });
    }
    return true;
  }
}
