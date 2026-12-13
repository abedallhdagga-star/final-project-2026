import 'reflect-metadata';
import { Logger } from '@nestjs/common';
import { NestFactory } from '@nestjs/core';
import { NestExpressApplication } from '@nestjs/platform-express';
import { AppModule } from './app.module';
import { configureApp } from './bootstrap';

async function bootstrap() {
  const app = await NestFactory.create<NestExpressApplication>(AppModule, { bufferLogs: false });
  const config = configureApp(app);
  await app.listen(config.port, '0.0.0.0');
  Logger.log(`API listening on :${config.port} (docs at /api/docs)`, 'Bootstrap');
}
bootstrap();
