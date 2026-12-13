import { Injectable } from '@nestjs/common';
import { Prisma } from '@prisma/client';
import { createHash } from 'node:crypto';
import { PrismaService, Tx } from '../prisma/prisma.service';
import { BusinessRuleException, ConflictAppException, ErrorCodes } from './errors';

const KEY_RE = /^[A-Za-z0-9_\-:.]{8,100}$/;

function stable(value: unknown): string {
  if (value === null || typeof value !== 'object') return JSON.stringify(value ?? null);
  if (Array.isArray(value)) return `[${value.map(stable).join(',')}]`;
  const obj = value as Record<string, unknown>;
  return `{${Object.keys(obj).filter((k) => obj[k] !== undefined).sort().map((k) => `${JSON.stringify(k)}:${stable(obj[k])}`).join(',')}}`;
}

/** Converts Decimals/Dates to their JSON form so a replay returns exactly the same body. */
export function toPlain<T>(value: T): T {
  return JSON.parse(JSON.stringify(value));
}

/**
 * Exactly-once execution of financial commands.
 *
 * The idempotency row is inserted first, inside the same transaction as the work.
 * A concurrent request with the same key blocks on the unique index until the first
 * commits, then fails with a unique violation and returns the stored response; if
 * the first rolled back, the second simply proceeds. Reusing a key with a different
 * payload is refused.
 */
@Injectable()
export class IdempotencyService {
  constructor(private readonly prisma: PrismaService) {}

  async run<T>(key: string | undefined, scope: string, payload: unknown, userId: string | null, work: (tx: Tx) => Promise<T>): Promise<T & { replayed?: boolean }> {
    if (!key) return toPlain(await this.prisma.tx(work)) as T & { replayed?: boolean };
    if (!KEY_RE.test(key)) {
      throw new BusinessRuleException(ErrorCodes.VALIDATION_FAILED, 'Idempotency-Key must be 8-100 characters (letters, digits, - _ : .)');
    }
    const requestHash = createHash('sha256').update(`${scope}|${stable(payload)}`).digest('hex');
    const existing = await this.find(key, scope, requestHash);
    if (existing) return existing as T & { replayed: boolean };
    try {
      return await this.prisma.tx(async (tx) => {
        await tx.idempotencyRecord.create({ data: { key, scope, requestHash, userId, response: {} } });
        const result = toPlain(await work(tx));
        await tx.idempotencyRecord.update({ where: { key }, data: { response: result as Prisma.InputJsonValue } });
        return result as T & { replayed?: boolean };
      });
    } catch (err) {
      if (err instanceof Prisma.PrismaClientKnownRequestError && err.code === 'P2002' && String(err.meta?.target ?? '').includes('key')) {
        const replay = await this.find(key, scope, requestHash);
        if (replay) return replay as T & { replayed: boolean };
      }
      throw err;
    }
  }

  private async find(key: string, scope: string, requestHash: string) {
    const rec = await this.prisma.idempotencyRecord.findUnique({ where: { key } });
    if (!rec) return null;
    if (rec.scope !== scope || rec.requestHash !== requestHash) {
      throw new ConflictAppException(ErrorCodes.IDEMPOTENCY_KEY_REUSED, 'This Idempotency-Key was already used for a different request');
    }
    return { ...(rec.response as object), replayed: true };
  }
}
