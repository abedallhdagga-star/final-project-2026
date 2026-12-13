import { Global, Module } from '@nestjs/common';
import { ClockService } from './clock.service';
import { IdempotencyService } from './idempotency.service';

@Global()
@Module({ providers: [ClockService, IdempotencyService], exports: [ClockService, IdempotencyService] })
export class CommonModule {}
