import { Injectable } from '@nestjs/common';
import { Prisma } from '@prisma/client';
import { BusinessRuleException, ErrorCodes } from '../common/errors';
import { todayIn, DateOnly } from '../common/dates';
import { ClockService } from '../common/clock.service';
import { PrismaService, Tx } from '../prisma/prisma.service';
import { AuditService } from '../audit/audit.service';
import { DEFAULT_SETTINGS, SETTING_VALIDATORS, SettingKey, Settings } from './settings.defaults';

@Injectable()
export class SettingsService {
  private cache: { value: Settings; at: number } | null = null;
  private static readonly TTL_MS = 10_000;

  constructor(
    private readonly prisma: PrismaService,
    private readonly clock: ClockService,
    private readonly audit: AuditService,
  ) {}

  async getAll(db: PrismaService | Tx = this.prisma): Promise<Settings> {
    if (this.cache && Date.now() - this.cache.at < SettingsService.TTL_MS && db === this.prisma) return this.cache.value;
    const rows = await db.setting.findMany();
    const merged = { ...DEFAULT_SETTINGS } as Record<string, unknown>;
    for (const row of rows) {
      if (row.key in DEFAULT_SETTINGS && SETTING_VALIDATORS[row.key as SettingKey](row.value)) merged[row.key] = row.value;
    }
    const value = merged as Settings;
    if (db === this.prisma) this.cache = { value, at: Date.now() };
    return value;
  }

  async get<K extends SettingKey>(key: K, db?: PrismaService | Tx): Promise<Settings[K]> {
    return (await this.getAll(db))[key];
  }

  async today(db?: PrismaService | Tx): Promise<DateOnly> {
    return todayIn(await this.get('business.timezone', db), this.clock.now());
  }

  async update(values: Partial<Record<string, unknown>>, actorId: string): Promise<Settings> {
    const invalid = Object.entries(values).filter(
      ([k, v]) => !(k in DEFAULT_SETTINGS) || !SETTING_VALIDATORS[k as SettingKey](v),
    );
    if (invalid.length) {
      throw new BusinessRuleException(ErrorCodes.VALIDATION_FAILED, 'Invalid settings', { keys: invalid.map(([k]) => k) });
    }
    await this.prisma.tx(async (tx) => {
      const before = await this.getAll(tx);
      for (const [key, value] of Object.entries(values)) {
        await tx.setting.upsert({
          where: { key },
          create: { key, value: value as Prisma.InputJsonValue, updatedById: actorId },
          update: { value: value as Prisma.InputJsonValue, updatedById: actorId },
        });
      }
      const changedBefore = Object.fromEntries(Object.keys(values).map((k) => [k, (before as Record<string, unknown>)[k]]));
      await this.audit.log(tx, { actorId, action: 'settings.update', entityType: 'Setting', before: changedBefore, after: values });
    });
    this.cache = null;
    return this.getAll();
  }

  invalidate() {
    this.cache = null;
  }
}
