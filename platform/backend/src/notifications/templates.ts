/** Bilingual (Arabic + English) message templates. */
export type TemplateKey = 'EXPIRY_REMINDER' | 'EXPIRED' | 'FREEZE_STARTED' | 'FREEZE_ENDED' | 'RENEWED';

export function render(key: TemplateKey, v: { name: string; business: string; endDate?: string; days?: number; plan?: string }) {
  switch (key) {
    case 'EXPIRY_REMINDER':
      return {
        subject: `${v.business}: اشتراكك ينتهي قريباً / Your subscription ends soon`,
        body: `مرحباً ${v.name}،\nينتهي اشتراكك (${v.plan}) بتاريخ ${v.endDate} (بعد ${v.days} يوم). يرجى التجديد لتجنب انقطاع الخدمة.\n\nHello ${v.name},\nYour ${v.plan} subscription ends on ${v.endDate} (in ${v.days} day(s)). Please renew to keep your access.\n\n${v.business}`,
      };
    case 'EXPIRED':
      return {
        subject: `${v.business}: انتهى اشتراكك / Your subscription has expired`,
        body: `مرحباً ${v.name}،\nانتهى اشتراكك (${v.plan}) بتاريخ ${v.endDate}. نسعد بتجديده في أي وقت.\n\nHello ${v.name},\nYour ${v.plan} subscription ended on ${v.endDate}. We'd be glad to renew it any time.\n\n${v.business}`,
      };
    case 'FREEZE_STARTED':
      return {
        subject: `${v.business}: تم تجميد اشتراكك / Subscription frozen`,
        body: `مرحباً ${v.name}، تم تجميد اشتراكك (${v.plan}).\n\nHello ${v.name}, your ${v.plan} subscription is now frozen.\n\n${v.business}`,
      };
    case 'FREEZE_ENDED':
      return {
        subject: `${v.business}: تم استئناف اشتراكك / Subscription resumed`,
        body: `مرحباً ${v.name}، تم استئناف اشتراكك (${v.plan}) وينتهي الآن بتاريخ ${v.endDate}.\n\nHello ${v.name}, your ${v.plan} subscription has resumed and now ends on ${v.endDate}.\n\n${v.business}`,
      };
    case 'RENEWED':
      return {
        subject: `${v.business}: تم تجديد اشتراكك / Subscription renewed`,
        body: `مرحباً ${v.name}، تم تجديد اشتراكك (${v.plan}) حتى ${v.endDate}. شكراً لك!\n\nHello ${v.name}, your ${v.plan} subscription is renewed until ${v.endDate}. Thank you!\n\n${v.business}`,
      };
  }
}
