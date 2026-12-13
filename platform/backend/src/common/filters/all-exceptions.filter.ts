import { ArgumentsHost, Catch, ExceptionFilter, HttpException, HttpStatus, Logger } from '@nestjs/common';
import { Prisma } from '@prisma/client';
import type { Request, Response } from 'express';
import { AppException, ErrorCodes } from '../errors';
import { RequestContext } from '../request-context';

interface ErrorBody {
  statusCode: number;
  code: string;
  message: string;
  details?: unknown;
  path: string;
  timestamp: string;
  requestId?: string;
}

/**
 * One error shape for every failure. Unexpected errors are logged with context but
 * their message never reaches the client (no stack traces, SQL or internals).
 */
@Catch()
export class AllExceptionsFilter implements ExceptionFilter {
  private readonly logger = new Logger('Exceptions');

  catch(exception: unknown, host: ArgumentsHost) {
    const ctx = host.switchToHttp();
    const req = ctx.getRequest<Request>();
    const res = ctx.getResponse<Response>();
    const { status, code, message, details } = this.describe(exception);
    const body: ErrorBody = {
      statusCode: status,
      code,
      message,
      details,
      path: req.originalUrl ?? req.url,
      timestamp: new Date().toISOString(),
      requestId: RequestContext.get()?.requestId,
    };
    if (status >= 500) {
      this.logger.error(
        `${req.method} ${body.path} failed [${body.requestId}] user=${RequestContext.get()?.userId ?? '-'}`,
        exception instanceof Error ? exception.stack : String(exception),
      );
    }
    res.status(status).json(body);
  }

  private describe(exception: unknown): { status: number; code: string; message: string; details?: unknown } {
    if (exception instanceof AppException) {
      return { status: exception.getStatus(), code: exception.code, message: exception.message, details: exception.details };
    }
    if (exception instanceof HttpException) {
      const status = exception.getStatus();
      const response = exception.getResponse() as string | { message?: string | string[] };
      if (status === HttpStatus.BAD_REQUEST && typeof response === 'object' && Array.isArray(response.message)) {
        return { status, code: ErrorCodes.VALIDATION_FAILED, message: 'Validation failed', details: { errors: response.message } };
      }
      const message = typeof response === 'string' ? response : Array.isArray(response.message) ? response.message.join('; ') : response.message ?? exception.message;
      const code =
        status === 401 ? ErrorCodes.UNAUTHORIZED
        : status === 403 ? ErrorCodes.FORBIDDEN
        : status === 404 ? ErrorCodes.NOT_FOUND
        : status === 409 ? ErrorCodes.CONFLICT
        : status === 429 ? ErrorCodes.RATE_LIMITED
        : status === 400 ? ErrorCodes.VALIDATION_FAILED
        : ErrorCodes.INTERNAL_ERROR;
      return { status, code, message: status >= 500 ? 'Internal server error' : message };
    }
    if (exception instanceof Prisma.PrismaClientKnownRequestError) {
      if (exception.code === 'P2002') {
        return { status: 409, code: ErrorCodes.CONFLICT, message: 'A record with the same unique value already exists', details: { target: exception.meta?.target } };
      }
      if (exception.code === 'P2025') {
        return { status: 404, code: ErrorCodes.NOT_FOUND, message: 'Record not found' };
      }
      if (exception.code === 'P2034') {
        return { status: 409, code: ErrorCodes.CONFLICT, message: 'The operation conflicted with a concurrent change, please retry' };
      }
    }
    return { status: 500, code: ErrorCodes.INTERNAL_ERROR, message: 'An unexpected error occurred. Please try again or contact support.' };
  }
}
