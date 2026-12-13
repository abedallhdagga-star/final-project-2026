import { Injectable } from '@nestjs/common';

/** Source of "now". Tests can pin it with `set()`. */
@Injectable()
export class ClockService {
  private fixed: Date | null = null;

  now(): Date {
    return this.fixed ? new Date(this.fixed) : new Date();
  }

  set(date: Date | string | null) {
    this.fixed = date === null ? null : new Date(date);
  }
}
