/** Reads and validates environment variables once at boot. Secrets only come from env. */
export interface AppConfig {
  nodeEnv: string;
  port: number;
  corsOrigins: string[];
  jwtAccessSecret: string;
  jwtAccessTtlSeconds: number;
  refreshTtlDays: number;
  cookieSecure: boolean;
  jobsEnabled: boolean;
  swaggerEnabled: boolean;
  mail: { host?: string; port: number; user?: string; pass?: string; from: string; secure: boolean };
  throttle: { ttlMs: number; limit: number; loginLimit: number };
}

function required(name: string): string {
  const v = process.env[name];
  if (!v) throw new Error(`Missing required environment variable ${name}`);
  return v;
}

function int(name: string, fallback: number): number {
  const v = process.env[name];
  if (v === undefined || v === '') return fallback;
  const n = Number(v);
  if (!Number.isInteger(n)) throw new Error(`Environment variable ${name} must be an integer`);
  return n;
}

function bool(name: string, fallback: boolean): boolean {
  const v = process.env[name];
  if (v === undefined || v === '') return fallback;
  return ['1', 'true', 'yes'].includes(v.toLowerCase());
}

export function loadConfig(): AppConfig {
  const nodeEnv = process.env.NODE_ENV ?? 'development';
  const secret = required('JWT_ACCESS_SECRET');
  if (nodeEnv === 'production' && secret.length < 32) {
    throw new Error('JWT_ACCESS_SECRET must be at least 32 characters in production');
  }
  required('DATABASE_URL');
  return {
    nodeEnv,
    port: int('PORT', 4000),
    corsOrigins: (process.env.CORS_ORIGINS ?? 'http://localhost:3000').split(',').map((s) => s.trim()).filter(Boolean),
    jwtAccessSecret: secret,
    jwtAccessTtlSeconds: int('JWT_ACCESS_TTL_SECONDS', 900),
    refreshTtlDays: int('REFRESH_TOKEN_TTL_DAYS', 7),
    cookieSecure: bool('COOKIE_SECURE', nodeEnv === 'production'),
    jobsEnabled: bool('JOBS_ENABLED', nodeEnv !== 'test'),
    swaggerEnabled: bool('SWAGGER_ENABLED', true),
    mail: {
      host: process.env.SMTP_HOST || undefined,
      port: int('SMTP_PORT', 587),
      user: process.env.SMTP_USER || undefined,
      pass: process.env.SMTP_PASS || undefined,
      from: process.env.MAIL_FROM ?? 'Cowork Hub <no-reply@example.com>',
      secure: bool('SMTP_SECURE', false),
    },
    throttle: {
      ttlMs: int('THROTTLE_TTL_MS', 60_000),
      limit: int('THROTTLE_LIMIT', 300),
      loginLimit: int('THROTTLE_LOGIN_LIMIT', 10),
    },
  };
}

export const APP_CONFIG = Symbol('APP_CONFIG');
