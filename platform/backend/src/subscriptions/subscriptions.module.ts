import { Module } from '@nestjs/common';
import { BillingModule } from '../billing/billing.module';
import { SubscriptionsController } from './subscriptions.controller';
import { SubscriptionService } from './subscription.service';

@Module({ imports: [BillingModule], controllers: [SubscriptionsController], providers: [SubscriptionService], exports: [SubscriptionService] })
export class SubscriptionsModule {}
