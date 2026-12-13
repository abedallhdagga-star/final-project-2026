/**
 * Every configurable business setting with its default. Values live in the
 * `settings` table (JSON); missing keys fall back to these defaults.
 */
export const DEFAULT_SETTINGS = {
  'business.name': 'Cowork Hub',
  /** IANA zone used for every "today" and for report periods. */
  'business.timezone': 'Asia/Hebron',
  'business.currency': 'ILS',
  /** Days after issue an invoice becomes overdue (0 = due on issue). */
  'billing.invoiceDueDays': 0,
  /** Order in which a payment is applied to open invoices. */
  'billing.allocationStrategy': 'OLDEST_DUE_FIRST' as 'OLDEST_DUE_FIRST' | 'OLDEST_ISSUED_FIRST',
  /** Apply a member's unallocated credit to newly issued invoices automatically. */
  'billing.applyCreditToNewInvoices': true,
  /** FULL_PAYMENT: a new subscription activates only once its invoice is fully paid.
   *  FIRST_PAYMENT: any payment activates it (the rest stays as debt).
   *  IMMEDIATE: activates on creation (the whole amount is debt until paid). */
  'subscriptions.activationPolicy': 'FULL_PAYMENT' as 'FULL_PAYMENT' | 'FIRST_PAYMENT' | 'IMMEDIATE',
  /** Allow a member to hold overlapping active/pending subscriptions. */
  'subscriptions.allowOverlap': false,
  /** ANY_OUTSTANDING: any unpaid previous invoice blocks renewal. OVERDUE_ONLY: only past-due ones. */
  'renewal.debtPolicy': 'ANY_OUTSTANDING' as 'ANY_OUTSTANDING' | 'OVERDUE_ONLY',
  /** Auto-renew subscriptions (flag on the subscription) this many days before they end, if credit covers it. */
  'renewal.autoRenewWindowDays': 7,
  /** Days before the end date when reminder notifications are sent. */
  'notifications.expiryReminderDays': [7, 3, 1] as number[],
  'notifications.channels': ['EMAIL'] as ('EMAIL' | 'SMS' | 'WHATSAPP')[],
};

export type Settings = typeof DEFAULT_SETTINGS;
export type SettingKey = keyof Settings;

type Validator = (v: unknown) => boolean;
const isInt = (min: number, max: number): Validator => (v) => Number.isInteger(v) && (v as number) >= min && (v as number) <= max;
const oneOf = (...xs: unknown[]): Validator => (v) => xs.includes(v);

export const SETTING_VALIDATORS: Record<SettingKey, Validator> = {
  'business.name': (v) => typeof v === 'string' && v.trim().length > 0 && v.length <= 120,
  'business.timezone': (v) => {
    if (typeof v !== 'string') return false;
    try {
      new Intl.DateTimeFormat('en', { timeZone: v });
      return true;
    } catch {
      return false;
    }
  },
  'business.currency': (v) => typeof v === 'string' && /^[A-Z]{3}$/.test(v),
  'billing.invoiceDueDays': isInt(0, 365),
  'billing.allocationStrategy': oneOf('OLDEST_DUE_FIRST', 'OLDEST_ISSUED_FIRST'),
  'billing.applyCreditToNewInvoices': (v) => typeof v === 'boolean',
  'subscriptions.activationPolicy': oneOf('FULL_PAYMENT', 'FIRST_PAYMENT', 'IMMEDIATE'),
  'subscriptions.allowOverlap': (v) => typeof v === 'boolean',
  'renewal.debtPolicy': oneOf('ANY_OUTSTANDING', 'OVERDUE_ONLY'),
  'renewal.autoRenewWindowDays': isInt(0, 60),
  'notifications.expiryReminderDays': (v) => Array.isArray(v) && v.length <= 10 && v.every(isInt(0, 90)),
  'notifications.channels': (v) => Array.isArray(v) && v.every(oneOf('EMAIL', 'SMS', 'WHATSAPP')),
};
