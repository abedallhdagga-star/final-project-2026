import { Module } from '@nestjs/common';
import { BillingModule } from '../billing/billing.module';
import { MembersController } from './members.controller';
import { MembersService } from './members.service';

@Module({ imports: [BillingModule], controllers: [MembersController], providers: [MembersService] })
export class MembersModule {}
