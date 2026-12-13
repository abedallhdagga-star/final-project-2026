import { Module } from '@nestjs/common';
import { SubscriptionsModule } from '../subscriptions/subscriptions.module';
import { JobsController } from './jobs.controller';
import { LifecycleService } from './lifecycle.service';

@Module({ imports: [SubscriptionsModule], controllers: [JobsController], providers: [LifecycleService], exports: [LifecycleService] })
export class JobsModule {}
