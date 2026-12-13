# Cowork Hub — membership & subscription platform

A NestJS + Next.js application for running a coworking space: members, plans, subscriptions,
renewals, freezes, invoices, payments, refunds, debts, reports and staff accounts, in Arabic (RTL)
and English.

It lives in `platform/` next to the existing Laravel app, which it does not touch.

| Part | Stack |
|---|---|
| `backend/` | NestJS 11, TypeScript, Prisma 6, PostgreSQL 16, JWT + rotating refresh tokens, Swagger, class-validator, Jest |
| `frontend/` | Next.js 16 (App Router), React 19, Tailwind CSS 4, Radix/shadcn-style components, TanStack Query, Recharts |
| Ops | Dockerfiles for both apps, `docker-compose.yml` (PostgreSQL, API, web, Mailpit) |

## Quick start (Docker)

```sh
cd platform
cp .env.example .env        # set POSTGRES_PASSWORD, JWT_ACCESS_SECRET (openssl rand -base64 48) and ADMIN_PASSWORD
docker compose up -d --build
```

- Web: http://localhost:3000 (sign in with `ADMIN_EMAIL` / `ADMIN_PASSWORD`)
- API docs (Swagger): http://localhost:4000/api/docs
- Outgoing email (Mailpit): http://localhost:8025

The API container runs `prisma migrate deploy`, seeds roles, permissions and payment methods
(idempotent), creates the first Super Admin if no user exists, then starts. Set `SEED_DEMO=true`
to also load demo staff, plans, 18 members and a few weeks of history.

## Local development

Requirements: Node 22, PostgreSQL 16.

```sh
# API
cd platform/backend
cp .env.example .env            # adjust DATABASE_URL
npm ci
npx prisma migrate deploy
SEED_DEMO=true npm run seed     # roles, payment methods, admin (dev password Admin@12345) + demo data
npm run start:dev               # http://localhost:4000, docs at /api/docs

# Web
cd ../frontend
cp .env.example .env.local
npm ci
npm run dev                     # http://localhost:3000
```

Demo accounts (with `SEED_DEMO=true`): `admin@cowork.local` / `Admin@12345`, and
`manager@`, `accountant@`, `reception@cowork.local` / `Staff@12345`.

## Tests

```sh
cd platform/backend
npm test                        # unit tests (money, dates, allocation, export, phone)
npm run test:integration        # API + PostgreSQL integration tests
```

Integration tests need a PostgreSQL database whose name contains `test`
(default `postgresql://postgres:postgres@localhost:5432/cowork_test`, override with
`DATABASE_URL`). The global setup drops and recreates that database's `public` schema, runs the
migrations and the seed, and refuses any database name without `test`.

They cover renewal with and without debts, insufficient payment, full payment, partial and
overpayment, credit, refunds and reversals, double-renewal and double-payment races
(concurrent requests and idempotency keys), freeze limits and overlaps, expiry, auto-renewal,
permissions per role, and that the ledger always balances.

Frontend checks: `npm run lint` and `npm run build`.

## Architecture

```
browser ──► Next.js (same origin, /api/* rewritten) ──► NestJS /api ──► PostgreSQL
                                                         │
                                                         └─ scheduled jobs (expiry, freezes,
                                                            auto-renewal, reminders, email)
```

The browser only talks to its own origin, so the refresh-token cookie stays first-party
(`httpOnly`, `SameSite=Strict`, path `/api/auth`) and no CORS is needed in normal use.

### Backend modules (`backend/src`)

| Module | Responsibility |
|---|---|
| `auth`, `users` | Login, refresh-token rotation with reuse detection, logout, password change, staff accounts, roles |
| `members` | Members, search, status, notes, balances, debtors with ageing |
| `plans` | Plans: price, duration, features, visit/hour limits, freeze allowance, grace period, active/inactive/archived |
| `subscriptions` | Create, renew, freeze/resume, cancel, suspend, restore, auto-renew, history |
| `billing` | The ledger: invoices, allocations, credit, debt summary (pure allocation rules in `allocation.ts`) |
| `payments` | Payments, allocation, receipts, refunds, reversals, manual invoices, voiding, payment methods |
| `reports`, `dashboard` | KPIs, charts, 8 reports, CSV and Excel export |
| `jobs`, `notifications` | Idempotent scheduled jobs; email channel plus SMS/WhatsApp adapters ready to plug in |
| `audit`, `settings` | Append-only audit log; business settings with validation |

Controllers are thin. Every money or status change runs in a service inside one database
transaction that first locks the member row (`SELECT … FOR UPDATE`), so two clerks can never
act on the same member's money at once.

### Data model

Money is `DECIMAL(12,2)` in PostgreSQL and integer cents in code; floats are never used.
Dates of subscriptions, invoices and freezes are calendar dates in the business time zone
(`Asia/Hebron` by default).

- **Invoice** is every amount owed (subscription, renewal or manual charge). It copies the plan
  price, duration and freeze allowance at issue time, so editing a plan never changes an
  existing invoice.
- **Payment** is money received. It is never edited or deleted; a mistake is corrected with a
  reversal entry, and money returned is a **Refund** row.
- **PaymentAllocation** links payments to invoices. It is append-only: negative rows record
  refunds, reversals and voids. An invoice's paid amount is the sum of its allocations.
- **Member credit** = payments − allocations − refunds. It is computed, never stored.
- **RenewalHistory**, **SubscriptionStatusChange**, **SubscriptionFreeze** and **AuditLog** are
  permanent history.

The database enforces what the code relies on (migration `20261213000000_init`):

- deferred triggers check that an invoice's paid amount equals its allocations and that a
  payment never allocates or refunds more than its amount;
- allocations, refunds, renewal history, status changes, audit logs and invoice items cannot be
  updated or deleted; payments, invoices, subscriptions and members cannot be deleted;
- a payment can only change from COMPLETED to REVERSED, and an invoice's amounts are fixed;
- only one open renewal invoice per subscription; freezes of a subscription cannot overlap
  (exclusion constraint); live members have unique phone numbers and e-mails.

## Business rules

### Subscriptions

Statuses: `PENDING`, `ACTIVE`, `FROZEN`, `EXPIRED`, `CANCELLED`, `SUSPENDED`.

1. A new subscription issues an invoice. It activates according to the
   `subscriptions.activationPolicy` setting: after full payment (default), after any payment,
   or immediately (the amount stays as debt).
2. The end date is computed from the start date and the plan duration. Months are calendar
   months: a period ends the day before the same date in the target month, or on that month's
   last day when it is shorter (31 Jan + 1 month ends 28 Feb).
3. A member cannot hold overlapping active or pending subscriptions unless
   `subscriptions.allowOverlap` is on.

### Renewal (server-side only)

A renewal (manual, or automatic for subscriptions with auto-renew) runs in one transaction:

1. Lock the member. The subscription must be `ACTIVE`, `FROZEN` or `EXPIRED`. Cancelled and
   suspended subscriptions must be restored first, and a pending one is not renewable.
2. Refuse if a renewal invoice is already waiting for payment (no duplicate renewals).
3. If money was handed over, record it and apply it to the oldest open invoices first.
4. If unpaid previous invoices remain (any, or only overdue ones, per `renewal.debtPolicy`),
   refuse with `RENEWAL_BLOCKED_DEBT`. The response lists the invoices and the amount needed,
   and **nothing is saved**, including the payment.
5. Issue the renewal invoice and apply the member's credit to it.
6. Fully paid: extend the subscription. An active or frozen one continues the day after its
   current end date; an expired one restarts today.
7. A payment was given but does not cover the renewal: refuse with `PAYMENT_INSUFFICIENT`
   and roll everything back.
8. No payment given: the invoice stays open (`AWAITING_PAYMENT`). When it is later paid, the
   renewal is applied automatically.

Every renewal writes a permanent `RenewalHistory` row (one per invoice). A user with the
`subscriptions.override` permission can renew despite debts or without payment by giving a
reason; the override and reason are recorded in the audit log and on the renewal.

### Payments, debts and refunds

- Methods are configurable (cash, bank transfer, card, other by default). Partial payments and
  overpayments are allowed: the rest stays as debt or as member credit.
- Payments are applied automatically to the oldest due invoices (or explicitly per invoice).
- Every write that creates money accepts an `Idempotency-Key` header. A retried request returns
  the first response; the same key with a different body is refused with 409.
- Debts are open invoices. They are re-evaluated after every payment, refund, reversal or void:
  paid renewal invoices are applied and pending subscriptions are activated.
- A refund takes unallocated money first, then the newest allocations, reopening those invoices
  as debt. A reversal cancels a whole wrongly recorded payment (only if it has no refunds).
- Voiding an invoice returns any money already applied to member credit. Cancelling a
  subscription voids its open invoices.

### Freezes

- Only active subscriptions can be frozen, starting today or later (earlier needs an override).
- The number of days and the number of freezes are limited by the plan's allowance, which grows
  with each paid renewal. Freezes cannot overlap.
- A freeze starting today freezes the subscription at once; a later one is scheduled and
  started by the freeze job.
- Resuming early credits only the days actually frozen; the end date moves forward by those
  days. Payments and renewals stay possible while frozen, and frozen subscriptions never expire.

### Scheduled jobs

`freezes`, `expire` and `renewals` (every 10 minutes), `reminders` (hourly) and
`notifications` (every minute). Each takes a lease lock in the database, so only one instance
runs a job at a time, and each run is recorded (`Settings → Background jobs`). Every job is
idempotent: expiry is a conditional update, reminders are de-duplicated by a unique key
(subscription, end date, days before, channel).

Email is sent through SMTP when `SMTP_HOST` is set, otherwise the notification is recorded as
`SKIPPED`. SMS and WhatsApp have adapters that report "not configured" until a provider is
added in `notifications/channels.ts`.

### Roles

| Role | Can |
|---|---|
| Super Admin | Everything, including users and settings |
| Manager | Everything except managing users and changing settings; can override restrictions |
| Accountant | Finance: invoices, payments, refunds, reversals, reports and exports |
| Receptionist | Members, selling and renewing subscriptions, freezes, taking payments |

Permissions are checked on every endpoint by the server; the UI only hides what a user cannot do.
The last active Super Admin cannot be disabled or demoted.

## Security

- Passwords hashed with bcrypt (cost 12); login has its own rate limit; a global rate limit
  applies to every endpoint.
- Access tokens last 15 minutes and are kept in memory in the browser. Refresh tokens are
  random, stored as SHA-256 hashes, rotated on every use; reusing an old one revokes the whole
  session family. Disabling a user or changing their role revokes their sessions.
- Helmet security headers, CORS allow-list, `X-Frame-Options: DENY` on the web app.
- Input validated with class-validator (whitelist, unknown fields rejected); all SQL goes
  through Prisma or parameterised queries.
- Errors share one shape (`statusCode`, `code`, `message`, `details`, `requestId`); unexpected
  errors are logged with the request id and shown to the user as a generic message.
- CSV exports escape formula characters (`= + - @`).
- Secrets come only from environment variables; `.env` files are git-ignored.

## API

REST under `/api`, documented with Swagger at `/api/docs`. Lists accept `page`, `pageSize`
(max 100), `sortBy`, `sortOrder` and filters, and return `{ data, meta: { page, pageSize, total,
totalPages } }`. Main endpoints:

```
POST /api/auth/login | refresh | logout | change-password       GET /api/auth/me
GET|POST /api/members   GET|PATCH /api/members/:id   POST /api/members/:id/status
GET /api/members/:id/subscriptions | payments | invoices | debts | notes    GET /api/debts
GET|POST /api/plans     PATCH /api/plans/:id          POST /api/plans/:id/status
GET|POST /api/subscriptions   GET|PATCH /api/subscriptions/:id   GET /api/subscriptions/:id/history
POST /api/subscriptions/:id/renew | freeze | resume | cancel | suspend | restore
GET|POST /api/payments  GET /api/payments/:id[/receipt]   POST /api/payments/:id/refund | reverse
GET|POST /api/invoices  GET /api/invoices/:id   POST /api/invoices/:id/void
GET|POST /api/payment-methods  PATCH /api/payment-methods/:id
GET /api/dashboard?from&to    GET /api/reports/:name[?from&to&groupBy]   GET /api/reports/:name/export?format=csv|xlsx
GET|PATCH /api/settings   GET /api/jobs/runs   POST /api/jobs/:name/run   GET /api/notifications
GET|POST /api/users  PATCH /api/users/:id  POST /api/users/:id/reset-password  GET /api/roles  GET /api/audit-logs
GET /api/health
```

## Production deployment

1. Provision PostgreSQL 16 and set `DATABASE_URL`.
2. Set `NODE_ENV=production`, a random `JWT_ACCESS_SECRET` (32+ characters), `CORS_ORIGINS`,
   SMTP settings, and `ADMIN_EMAIL`/`ADMIN_PASSWORD` for the first start (remove the password
   afterwards).
3. Serve both apps behind HTTPS (a reverse proxy in front of port 3000 is enough; the web app
   forwards `/api`). Keep `COOKIE_SECURE=true` (the production default).
4. Build the web image with `API_INTERNAL_URL` pointing at the API as seen from the web
   container; it is compiled into the rewrite.
5. Run one API instance or several: jobs are protected by database leases. Back up the database
   regularly; financial rows are never deleted.
6. Keep `tzdata` up to date in the API image (Palestine's DST dates change at short notice).

## Assumptions

- Currency is one per installation (ILS by default, configurable); no multi-currency.
- Visit and hour limits are stored on plans and shown, but check-in tracking is out of scope.
- Auto-renewal uses the member's existing credit; there is no stored card or payment provider.
- Discounts are amounts in the currency, entered per subscription or renewal.
- Overdue means past the invoice due date; invoices are due on issue unless
  `billing.invoiceDueDays` is set.
- Printable receipts are generated in the browser (print to PDF).
