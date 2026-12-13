import { Injectable, Logger, OnModuleDestroy, OnModuleInit } from '@nestjs/common';
import { Prisma, PrismaClient } from '@prisma/client';

export type Tx = Prisma.TransactionClient;

const RETRYABLE_PG = new Set(['40001', '40P01']); // serialization_failure, deadlock_detected

@Injectable()
export class PrismaService extends PrismaClient implements OnModuleInit, OnModuleDestroy {
  private readonly logger = new Logger(PrismaService.name);

  async onModuleInit() {
    await this.$connect();
  }

  async onModuleDestroy() {
    await this.$disconnect();
  }

  /**
   * Runs `fn` in one database transaction (READ COMMITTED + explicit row locks).
   * Retries a few times on deadlock / serialization failures; any other error
   * rolls the whole transaction back.
   */
  async tx<T>(fn: (tx: Tx) => Promise<T>, opts: { timeoutMs?: number; retries?: number } = {}): Promise<T> {
    const retries = opts.retries ?? 3;
    for (let attempt = 0; ; attempt++) {
      try {
        return await this.$transaction(fn, { timeout: opts.timeoutMs ?? 20_000, maxWait: 10_000 });
      } catch (err) {
        if (attempt < retries && isRetryable(err)) {
          this.logger.warn(`Retrying transaction after ${describe(err)} (attempt ${attempt + 1})`);
          await new Promise((r) => setTimeout(r, 25 * (attempt + 1) + Math.random() * 50));
          continue;
        }
        throw err;
      }
    }
  }
}

function describe(err: unknown) {
  return err instanceof Error ? err.message.split('\n')[0] : String(err);
}

export function pgCode(err: unknown): string | undefined {
  if (err instanceof Prisma.PrismaClientKnownRequestError) {
    if (err.code === 'P2034') return '40001';
    const meta = err.meta as { code?: string } | undefined;
    if (meta?.code) return meta.code;
  }
  const msg = err instanceof Error ? err.message : '';
  const m = /code: "?(\w{5})"?|SQLSTATE (\w{5})/.exec(msg);
  return m?.[1] ?? m?.[2];
}

function isRetryable(err: unknown): boolean {
  const code = pgCode(err);
  if (code && RETRYABLE_PG.has(code)) return true;
  const msg = err instanceof Error ? err.message : '';
  return /deadlock detected|could not serialize access/i.test(msg);
}

/** Takes a row lock on the member: every financial mutation for a member serialises on it. */
export async function lockMember(tx: Tx, memberId: string) {
  const rows = await tx.$queryRaw<{ id: string; status: string; deleted_at: Date | null }[]>`
    SELECT id, status::text AS status, deleted_at FROM members WHERE id = ${memberId}::uuid FOR UPDATE`;
  return rows[0] ?? null;
}
