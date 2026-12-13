import { Logger } from '@nestjs/common';
import nodemailer, { Transporter } from 'nodemailer';
import type { AppConfig } from '../config/configuration';

export interface OutgoingMessage {
  recipient: string;
  subject: string;
  body: string;
}

export type SendResult = { status: 'SENT' } | { status: 'SKIPPED'; reason: string };

/** A delivery channel. New providers (SMS, WhatsApp) implement this interface. */
export interface NotificationChannelAdapter {
  readonly channel: 'EMAIL' | 'SMS' | 'WHATSAPP';
  isConfigured(): boolean;
  send(message: OutgoingMessage): Promise<SendResult>;
}

export class EmailChannel implements NotificationChannelAdapter {
  readonly channel = 'EMAIL' as const;
  private readonly logger = new Logger('EmailChannel');
  private transporter: Transporter | null = null;

  constructor(private readonly mail: AppConfig['mail']) {
    if (mail.host) {
      this.transporter = nodemailer.createTransport({
        host: mail.host,
        port: mail.port,
        secure: mail.secure,
        auth: mail.user ? { user: mail.user, pass: mail.pass } : undefined,
      });
    }
  }

  isConfigured() {
    return this.transporter !== null;
  }

  async send(message: OutgoingMessage): Promise<SendResult> {
    if (!this.transporter) return { status: 'SKIPPED', reason: 'SMTP is not configured (set SMTP_HOST)' };
    await this.transporter.sendMail({ from: this.mail.from, to: message.recipient, subject: message.subject, text: message.body });
    this.logger.log(`Email sent (${message.subject})`);
    return { status: 'SENT' };
  }
}

/**
 * Placeholder for providers that are not integrated yet. It keeps the message as
 * SKIPPED so nothing is lost; plug a real provider in by implementing the adapter.
 */
export class NotConfiguredChannel implements NotificationChannelAdapter {
  constructor(readonly channel: 'SMS' | 'WHATSAPP') {}
  isConfigured() {
    return false;
  }
  async send(): Promise<SendResult> {
    return { status: 'SKIPPED', reason: `${this.channel} provider is not configured` };
  }
}
