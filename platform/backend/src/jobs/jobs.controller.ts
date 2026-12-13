import { Controller, Get, Param, ParseEnumPipe, Post } from '@nestjs/common';
import { ApiBearerAuth, ApiOperation, ApiTags } from '@nestjs/swagger';
import { RequirePermissions } from '../common/decorators';
import { Permissions } from '../common/permissions';
import { LifecycleService, JOB_NAMES, JobName } from './lifecycle.service';

const JobEnum = Object.fromEntries(JOB_NAMES.map((j) => [j, j]));

@ApiTags('Jobs')
@ApiBearerAuth()
@Controller('jobs')
export class JobsController {
  constructor(private readonly lifecycle: LifecycleService) {}

  @Get('runs')
  @RequirePermissions(Permissions.SETTINGS_READ)
  runs() {
    return this.lifecycle.recentRuns();
  }

  @Post(':name/run')
  @RequirePermissions(Permissions.SETTINGS_WRITE)
  @ApiOperation({ summary: 'Run a lifecycle job now (idempotent): freezes | expire | renewals | reminders | notifications' })
  run(@Param('name', new ParseEnumPipe(JobEnum)) name: JobName) {
    return this.lifecycle.run(name);
  }
}
