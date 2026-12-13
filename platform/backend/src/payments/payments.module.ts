import { Module } from '@nestjs/common';
import { SubscriptionsModule } from '../subscriptions/subscriptions.module';
import { BillingModule } from '../billing/billing.module';
import { InvoicesController, PaymentMethodsController, PaymentsController } from './payments.controller';
import { PaymentService } from './payment.service';
import { InvoicesService } from './invoices.service';

@Module({
  imports: [BillingModule, SubscriptionsModule],
  controllers: [PaymentsController, InvoicesController, PaymentMethodsController],
  providers: [PaymentService, InvoicesService],
  exports: [PaymentService],
})
export class PaymentsModule {}
