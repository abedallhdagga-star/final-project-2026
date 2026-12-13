import { Controller, Get, Query } from '@nestjs/common';
import { ApiBearerAuth, ApiPropertyOptional, ApiTags } from '@nestjs/swagger';
import { IsIn, IsOptional, IsUUID } from 'class-validator';
import { RequirePermissions } from '../common/decorators';
import { Permissions } from '../common/permissions';
import { PaginationQueryDto } from '../common/dto/pagination.dto';
import { NotificationService } from './notification.service';

class NotificationQueryDto extends PaginationQueryDto {
  @ApiPropertyOptional({ enum: ['PENDING', 'SENT', 'FAILED', 'SKIPPED'] }) @IsOptional() @IsIn(['PENDING', 'SENT', 'FAILED', 'SKIPPED']) status?: string;
  @ApiPropertyOptional() @IsOptional() @IsUUID() memberId?: string;
}

@ApiTags('Notifications')
@ApiBearerAuth()
@Controller('notifications')
export class NotificationsController {
  constructor(private readonly notifications: NotificationService) {}

  @Get()
  @RequirePermissions(Permissions.NOTIFICATIONS_READ)
  list(@Query() q: NotificationQueryDto) {
    return this.notifications.list(q);
  }

  @Get('channels')
  @RequirePermissions(Permissions.NOTIFICATIONS_READ)
  channels() {
    return this.notifications.channelStatus();
  }
}
