import { HttpException, HttpStatus } from '@nestjs/common';

/**
 * Stable, machine-readable error codes. The dashboard translates them (ar/en),
 * so every business refusal carries one.
 */
export const ErrorCodes = {
  VALIDATION_FAILED: 'VALIDATION_FAILED',
  NOT_FOUND: 'NOT_FOUND',
  CONFLICT: 'CONFLICT',
  UNAUTHORIZED: 'UNAUTHORIZED',
  FORBIDDEN: 'FORBIDDEN',
  INVALID_CREDENTIALS: 'INVALID_CREDENTIALS',
  ACCOUNT_DISABLED: 'ACCOUNT_DISABLED',
  RATE_LIMITED: 'RATE_LIMITED',
  INTERNAL_ERROR: 'INTERNAL_ERROR',
  IDEMPOTENCY_KEY_REUSED: 'IDEMPOTENCY_KEY_REUSED',
  DUPLICATE_MEMBER: 'DUPLICATE_MEMBER',
  MEMBER_INACTIVE: 'MEMBER_INACTIVE',
  PLAN_INACTIVE: 'PLAN_INACTIVE',
  PLAN_IN_USE: 'PLAN_IN_USE',
  INVALID_DISCOUNT: 'INVALID_DISCOUNT',
  START_DATE_IN_PAST: 'START_DATE_IN_PAST',
  SUBSCRIPTION_OVERLAP: 'SUBSCRIPTION_OVERLAP',
  SUBSCRIPTION_NOT_RENEWABLE: 'SUBSCRIPTION_NOT_RENEWABLE',
  RENEWAL_ALREADY_PENDING: 'RENEWAL_ALREADY_PENDING',
  RENEWAL_BLOCKED_DEBT: 'RENEWAL_BLOCKED_DEBT',
  PAYMENT_INSUFFICIENT: 'PAYMENT_INSUFFICIENT',
  INVALID_STATUS_TRANSITION: 'INVALID_STATUS_TRANSITION',
  FREEZE_NOT_ALLOWED: 'FREEZE_NOT_ALLOWED',
  FREEZE_LIMIT_EXCEEDED: 'FREEZE_LIMIT_EXCEEDED',
  FREEZE_OVERLAP: 'FREEZE_OVERLAP',
  FREEZE_INVALID_DATES: 'FREEZE_INVALID_DATES',
  NOT_FROZEN: 'NOT_FROZEN',
  PAYMENT_METHOD_INVALID: 'PAYMENT_METHOD_INVALID',
  ALLOCATION_INVALID: 'ALLOCATION_INVALID',
  REFUND_EXCEEDS_PAYMENT: 'REFUND_EXCEEDS_PAYMENT',
  PAYMENT_NOT_REFUNDABLE: 'PAYMENT_NOT_REFUNDABLE',
  PAYMENT_NOT_REVERSIBLE: 'PAYMENT_NOT_REVERSIBLE',
  INVOICE_NOT_VOIDABLE: 'INVOICE_NOT_VOIDABLE',
  OVERRIDE_NOT_PERMITTED: 'OVERRIDE_NOT_PERMITTED',
  LAST_SUPER_ADMIN: 'LAST_SUPER_ADMIN',
  REPORT_RANGE_INVALID: 'REPORT_RANGE_INVALID',
} as const;

export type ErrorCode = (typeof ErrorCodes)[keyof typeof ErrorCodes];

export class AppException extends HttpException {
  constructor(
    public readonly code: ErrorCode,
    message: string,
    status: HttpStatus,
    public readonly details?: Record<string, unknown>,
  ) {
    super({ code, message, details }, status);
  }
}

/** A business rule refused the operation (HTTP 422). */
export class BusinessRuleException extends AppException {
  constructor(code: ErrorCode, message: string, details?: Record<string, unknown>) {
    super(code, message, HttpStatus.UNPROCESSABLE_ENTITY, details);
  }
}

export class NotFoundAppException extends AppException {
  constructor(entity: string, id?: string) {
    super(ErrorCodes.NOT_FOUND, `${entity} not found`, HttpStatus.NOT_FOUND, id ? { entity, id } : { entity });
  }
}

export class ConflictAppException extends AppException {
  constructor(code: ErrorCode, message: string, details?: Record<string, unknown>) {
    super(code, message, HttpStatus.CONFLICT, details);
  }
}

export class ForbiddenAppException extends AppException {
  constructor(code: ErrorCode, message: string, details?: Record<string, unknown>) {
    super(code, message, HttpStatus.FORBIDDEN, details);
  }
}
