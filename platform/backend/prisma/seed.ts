/* eslint-disable no-console */
/**
 * Seed script.
 *  - Always: roles, permissions, payment methods (idempotent upserts) and the first
 *    Super Admin from ADMIN_EMAIL / ADMIN_PASSWORD when no user exists yet.
 *  - SEED_DEMO=true: demo staff, plans, members and realistic history created through
 *    the real services (so every invoice/payment/renewal obeys the business rules).
 */
import 'reflect-metadata';
import { PrismaClient } from '@prisma/client';
import { ALL_PERMISSIONS, ROLE_LABELS, ROLE_PERMISSIONS, RoleKey } from '../src/common/permissions';
import { hashPassword, isStrongPassword } from '../src/auth/password';

const prisma = new PrismaClient();

async function seedAccessControl() {
  for (const key of ALL_PERMISSIONS) {
    await prisma.permission.upsert({ where: { key }, update: {}, create: { key } });
  }
  const perms = await prisma.permission.findMany();
  const byKey = new Map(perms.map((p) => [p.key, p.id]));
  for (const [roleKey, keys] of Object.entries(ROLE_PERMISSIONS) as [RoleKey, string[]][]) {
    const role = await prisma.role.upsert({ where: { key: roleKey }, update: { name: ROLE_LABELS[roleKey] }, create: { key: roleKey, name: ROLE_LABELS[roleKey] } });
    await prisma.rolePermission.deleteMany({ where: { roleId: role.id } });
    await prisma.rolePermission.createMany({ data: keys.map((k) => ({ roleId: role.id, permissionId: byKey.get(k)! })) });
  }
  const methods = [
    { code: 'CASH', nameEn: 'Cash', nameAr: 'نقداً' },
    { code: 'BANK_TRANSFER', nameEn: 'Bank transfer', nameAr: 'حوالة بنكية' },
    { code: 'CARD', nameEn: 'Credit / debit card', nameAr: 'بطاقة ائتمان / خصم' },
    { code: 'OTHER', nameEn: 'Other', nameAr: 'أخرى' },
  ];
  for (const m of methods) await prisma.paymentMethod.upsert({ where: { code: m.code }, update: {}, create: m });
}

async function seedAdmin() {
  if ((await prisma.user.count()) > 0) return;
  const email = (process.env.ADMIN_EMAIL ?? 'admin@cowork.local').toLowerCase();
  const password = process.env.ADMIN_PASSWORD ?? (process.env.NODE_ENV === 'production' ? '' : 'Admin@12345');
  if (!isStrongPassword(password)) {
    throw new Error('Set ADMIN_PASSWORD (at least 10 characters with letters and digits) to create the first Super Admin');
  }
  const role = await prisma.role.findUniqueOrThrow({ where: { key: 'SUPER_ADMIN' } });
  await prisma.user.create({ data: { email, fullName: 'System Administrator', roleId: role.id, passwordHash: await hashPassword(password), locale: 'en' } });
  console.log(`Created Super Admin ${email}`);
}

async function seedDemo() {
  if ((await prisma.member.count()) > 0) {
    console.log('Demo data skipped: members already exist');
    return;
  }
  // Load the app lazily so the base seed does not need JWT/env configuration.
  process.env.JOBS_ENABLED = 'false';
  process.env.JWT_ACCESS_SECRET ??= 'seed-only-secret-not-used-for-tokens-000000';
  const { NestFactory } = await import('@nestjs/core');
  const { AppModule } = await import('../src/app.module');
  const { SubscriptionService } = await import('../src/subscriptions/subscription.service');
  const { PaymentService } = await import('../src/payments/payment.service');
  const { MembersService } = await import('../src/members/members.service');
  const { PlansService } = await import('../src/plans/plans.service');
  const { ClockService } = await import('../src/common/clock.service');
  const { AuthService } = await import('../src/auth/auth.service');
  const { todayIn, addDays } = await import('../src/common/dates');

  const app = await NestFactory.createApplicationContext(AppModule, { logger: ['error', 'warn'] });
  const subs = app.get(SubscriptionService);
  const payments = app.get(PaymentService);
  const members = app.get(MembersService);
  const plans = app.get(PlansService);
  const clock = app.get(ClockService);
  const auth = app.get(AuthService);

  const pwd = await hashPassword('Staff@12345');
  const staff: [string, string, RoleKey][] = [
    ['manager@cowork.local', 'Lina Haddad', 'MANAGER'],
    ['accountant@cowork.local', 'Omar Khalil', 'ACCOUNTANT'],
    ['reception@cowork.local', 'Sara Nasser', 'RECEPTIONIST'],
  ];
  for (const [email, fullName, roleKey] of staff) {
    const role = await prisma.role.findUniqueOrThrow({ where: { key: roleKey } });
    await prisma.user.upsert({ where: { email }, update: {}, create: { email, fullName, roleId: role.id, passwordHash: pwd } });
  }
  const admin = await prisma.user.findFirstOrThrow({ where: { role: { key: 'SUPER_ADMIN' } } });
  const actor = (await auth.lookup(admin.id))!;
  const reception = (await auth.lookup((await prisma.user.findUniqueOrThrow({ where: { email: 'reception@cowork.local' } })).id))!;

  const planDefs = [
    { name: 'Day Pass', description: 'One day of hot-desk access', price: '25.00', durationUnit: 'DAY' as const, durationValue: 1, features: ['Hot desk', 'Wi-Fi', 'Coffee'] },
    { name: 'Weekly Flex', description: 'Seven days of hot-desk access', price: '120.00', durationUnit: 'WEEK' as const, durationValue: 1, features: ['Hot desk', 'Wi-Fi', 'Coffee', 'Printing (50 pages)'] },
    { name: 'Monthly Hot Desk', description: 'Unlimited hot-desk access for a month', price: '350.00', durationUnit: 'MONTH' as const, durationValue: 1, features: ['Hot desk', 'Wi-Fi', 'Coffee', 'Meeting room (4h)'], maxFreezeDays: 7, maxFreezeCount: 1, gracePeriodDays: 3, hourLimit: 200 },
    { name: 'Monthly Dedicated Desk', description: 'Your own desk and locker', price: '600.00', durationUnit: 'MONTH' as const, durationValue: 1, features: ['Dedicated desk', 'Locker', 'Wi-Fi', 'Coffee', 'Meeting room (8h)'], maxFreezeDays: 14, maxFreezeCount: 2, gracePeriodDays: 5 },
    { name: 'Quarterly Flex', description: 'Three months of hot-desk access', price: '950.00', durationUnit: 'MONTH' as const, durationValue: 3, features: ['Hot desk', 'Wi-Fi', 'Coffee', 'Meeting room (12h)'], maxFreezeDays: 14, maxFreezeCount: 2, gracePeriodDays: 5 },
    { name: 'Annual Private Office', description: 'Private office for one year', price: '9000.00', durationUnit: 'YEAR' as const, durationValue: 1, features: ['Private office', 'Mail handling', '24/7 access', 'Meeting room (unlimited)'], maxFreezeDays: 30, maxFreezeCount: 3, gracePeriodDays: 7 },
  ];
  const planIds: string[] = [];
  for (const p of planDefs) planIds.push((await plans.create(p, admin.id)).id);
  const [dayPass, weekly, monthly, dedicated, quarterly, annual] = planIds;

  const names = [
    ['أحمد السعدي', '0599100001', 'ahmad@example.com'], ['Maya Thompson', '0599100002', 'maya@example.com'],
    ['ليلى حمدان', '0599100003', null], ['Karim Mansour', '0599100004', 'karim@example.com'],
    ['يوسف العلي', '0599100005', 'yousef@example.com'], ['Nour Saleh', '0599100006', 'nour@example.com'],
    ['رنا عودة', '0599100007', null], ['Daniel Brooks', '0599100008', 'daniel@example.com'],
    ['سامي جرار', '0599100009', 'sami@example.com'], ['Huda Qasem', '0599100010', 'huda@example.com'],
    ['محمود زيد', '0599100011', null], ['Elena Rossi', '0599100012', 'elena@example.com'],
    ['هبة شاهين', '0599100013', 'hiba@example.com'], ['Tariq Aziz', '0599100014', 'tariq@example.com'],
    ['دينا خوري', '0599100015', 'dina@example.com'], ['Fadi Barakat', '0599100016', null],
    ['ريم بدر', '0599100017', 'reem@example.com'], ['Adam Clarke', '0599100018', 'adam@example.com'],
  ];
  const tz = 'Asia/Hebron';
  const realToday = todayIn(tz);
  const at = (daysAgo: number) => clock.set(new Date(`${addDays(realToday, -daysAgo)}T09:30:00Z`));
  const ids: string[] = [];
  for (let i = 0; i < names.length; i++) {
    at(120 - i * 5);
    const [fullName, phone, email] = names[i];
    const m = await members.create({ fullName: fullName!, phone: phone!, email: email ?? undefined }, admin.id);
    await prisma.member.update({ where: { id: m.id }, data: { registeredAt: clock.now() } });
    ids.push(m.id);
  }
  let key = 0;
  const k = () => `seed-${Date.now()}-${key++}`;
  const pay = (amount: string, method = 'CASH') => ({ amount, method });

  // Long-standing monthly members with renewals (history for charts).
  for (const [idx, plan, price] of [[0, monthly, '350.00'], [1, dedicated, '600.00'], [3, monthly, '350.00'], [5, quarterly, '950.00']] as const) {
    at(100 - idx * 3);
    const r = await subs.create({ memberId: ids[idx], planId: plan, payment: pay(price, idx % 2 ? 'CARD' : 'CASH'), autoRenew: idx === 3 }, actor, k());
    const subId = (r as { subscription: { id: string } }).subscription.id;
    if (plan !== quarterly) {
      at(70 - idx * 3);
      await subs.renew(subId, { payment: pay(price, 'BANK_TRANSFER') }, actor, k());
      at(40 - idx * 3);
      await subs.renew(subId, { payment: pay(price) }, actor, k());
      at(10 - idx);
      await subs.renew(subId, { payment: pay(price, 'CARD') }, actor, k());
    }
  }
  // Annual office paid in two instalments.
  at(60);
  const annualSub = await subs.create({ memberId: ids[7], planId: annual, payment: pay('5000.00', 'BANK_TRANSFER') }, actor, k());
  at(30);
  await payments.record({ memberId: ids[7], amount: '4000.00', method: 'BANK_TRANSFER', reference: 'TRX-88231' }, actor, k());
  void annualSub;

  // Expired members (bought long ago, never renewed).
  for (const idx of [2, 4, 6]) {
    at(90 - idx);
    await subs.create({ memberId: ids[idx], planId: monthly, payment: pay('350.00') }, reception, k());
  }
  // Weekly and day passes.
  for (const idx of [8, 9]) {
    at(3);
    await subs.create({ memberId: ids[idx], planId: weekly, payment: pay('120.00') }, reception, k());
  }
  at(0);
  await subs.create({ memberId: ids[10], planId: dayPass, payment: pay('25.00') }, reception, k());

  // Partially paid (pending) and unpaid (debt) subscriptions.
  at(12);
  await subs.create({ memberId: ids[11], planId: dedicated, payment: pay('250.00', 'CARD') }, reception, k());
  at(20);
  await subs.create({ memberId: ids[12], planId: monthly, payment: pay('350.00') }, reception, k());
  at(5);
  const manualInvoice = await import('../src/payments/invoices.service');
  const invoices = app.get(manualInvoice.InvoicesService);
  await invoices.createManual({ memberId: ids[12], items: [{ description: 'Meeting room — 6 extra hours', unitPrice: '30.00', quantity: 6 }], dueDate: addDays(realToday, -2) }, actor, k());

  // Active member with a freeze in progress.
  at(15);
  const frozen = await subs.create({ memberId: ids[13], planId: dedicated, payment: pay('600.00', 'CARD') }, actor, k());
  at(2);
  await subs.freeze((frozen as { subscription: { id: string } }).subscription.id, { startDate: addDays(realToday, -2), endDate: addDays(realToday, 5), reason: 'Travel' }, actor);

  // Ending soon (shows in upcoming expirations).
  at(26);
  await subs.create({ memberId: ids[14], planId: monthly, payment: pay('350.00') }, actor, k());
  at(25);
  await subs.create({ memberId: ids[15], planId: monthly, payment: pay('350.00', 'CARD') }, actor, k());

  // A refund.
  at(8);
  const r16 = await subs.create({ memberId: ids[16], planId: weekly, payment: pay('150.00') }, actor, k());
  const p16 = (r16 as { payment: { id: string } }).payment.id;
  await payments.refund(p16, { amount: '30.00', reason: 'Overpaid at the counter' }, actor, k());

  clock.set(null);
  const { LifecycleService } = await import('../src/jobs/lifecycle.service');
  const lifecycle = app.get(LifecycleService);
  await lifecycle.run('freezes');
  await lifecycle.run('expire');
  await lifecycle.run('reminders');
  await app.close();
  console.log('Demo data created. Staff password for demo accounts: Staff@12345');
}

async function main() {
  await seedAccessControl();
  await seedAdmin();
  if (process.env.SEED_DEMO === 'true') await seedDemo();
}

main()
  .catch((e) => {
    console.error(e);
    process.exit(1);
  })
  .finally(() => prisma.$disconnect());
