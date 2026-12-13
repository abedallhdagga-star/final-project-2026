import { execSync } from 'node:child_process';
import { PrismaClient } from '@prisma/client';
import * as path from 'node:path';

/**
 * Rebuilds the throw-away test database from the migrations once per run and seeds
 * roles, permissions, payment methods and one user per role.
 * Refuses to run against a database whose name does not contain "test".
 */
export default async function globalSetup() {
  const url = process.env.TEST_DATABASE_URL ?? 'postgresql://postgres:postgres@localhost:5432/cowork_test?schema=public';
  if (!/test/i.test(new URL(url).pathname)) throw new Error(`Refusing to reset non-test database ${url}`);
  const root = path.resolve(__dirname, '..');
  const prisma = new PrismaClient({ datasources: { db: { url } } });
  await prisma.$executeRawUnsafe('DROP SCHEMA IF EXISTS public CASCADE');
  await prisma.$executeRawUnsafe('CREATE SCHEMA public');
  await prisma.$disconnect();
  const env = { ...process.env, DATABASE_URL: url, ADMIN_EMAIL: 'admin@test.local', ADMIN_PASSWORD: 'Admin@12345', BCRYPT_ROUNDS: '4', SEED_DEMO: 'false' };
  execSync('npx prisma migrate deploy', { cwd: root, env, stdio: 'pipe' });
  execSync('npx ts-node --transpile-only prisma/seed.ts', { cwd: root, env, stdio: 'pipe' });
  const p2 = new PrismaClient({ datasources: { db: { url } } });
  const bcrypt = await import('bcryptjs');
  const hash = await bcrypt.hash('Staff@12345', 4);
  for (const [email, role] of [['manager@test.local', 'MANAGER'], ['accountant@test.local', 'ACCOUNTANT'], ['reception@test.local', 'RECEPTIONIST']]) {
    const r = await p2.role.findUniqueOrThrow({ where: { key: role } });
    await p2.user.create({ data: { email, fullName: role, roleId: r.id, passwordHash: hash } });
  }
  await p2.$disconnect();
}
