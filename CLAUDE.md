# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Project overview

A Laravel 13 (PHP ^8.3) app for managing gym/workspace memberships: members, plans, subscriptions, and payments. The UI is a single server-rendered, Arabic, RTL Blade dashboard. All user-facing strings (flash messages, exception messages) are in Arabic; keep new ones in Arabic too.

## Commands

```sh
composer setup                 # install deps, create .env, key:generate, migrate, npm install + build
composer dev                   # run the local dev stack (php artisan dev)
php artisan migrate --seed     # schema + demo data (WorkspaceSeeder)
php artisan migrate:fresh --seed

composer test                  # clears config cache, then php artisan test
php artisan test --filter=SomeTest            # single test class or method
php artisan test tests/Feature/ExampleTest.php
php artisan test --testsuite=Unit

vendor/bin/pint                # format (Laravel Pint)
vendor/bin/pint --dirty        # format only changed files

npm run dev / npm run build    # Vite + Tailwind 4 (only welcome.blade.php uses @vite)
```

The default database is SQLite (`DB_CONNECTION=sqlite`). Tests run against in-memory SQLite (see `phpunit.xml`), so feature tests that touch the DB need the `RefreshDatabase` trait. The stock `tests/Feature/ExampleTest.php` hits `/`, which queries every table, and does not use it.

## Architecture

The request flow is **routes/web.php → thin controller → `App\Services\SubscriptionService` → Eloquent models**. There is no API, auth, or policies. Every route either renders the dashboard or redirects back to it with a `success` flash or an `error` validation bag.

- **`SubscriptionService`** (`app/Services/SubscriptionService.php`) holds all the business rules. Controllers only validate input, call the service, and catch `Throwable` so they can show `$e->getMessage()` to the user. Business-rule violations are therefore thrown as plain `Exception`s with Arabic messages, and those messages are shown to the user as-is.
- **`DashboardController@index`** eager-loads every member, active plan, subscription, and payment into `resources/views/dashboard.blade.php`. That view holds all the forms (add member, create subscription, renew/freeze/unfreeze, pay) and uses inline CSS, not Vite.

### Domain rules (in SubscriptionService)

- **Unpaid dues block new work.** `createSubscription` and `requestRenewal` refuse when `Member::hasUnpaidDues()` (any payment with `status = unpaid`).
- **Payments drive subscription state.** Creating a subscription always creates a `Payment`: either `paid` (if paid now, which makes the subscription `active`) or `unpaid` (the subscription stays `pending`). A renewal only creates an `unpaid` payment. `recordPayment` then activates or extends the subscription. A `pending` subscription restarts from today. An `active` one with a future `ends_at` extends from `ends_at`. An `expired` one restarts from today.
- **Freeze/unfreeze.** Only `active` subscriptions can be frozen, and only while `frozen_days_used < plan.max_freeze_days`. Unfreezing pushes `ends_at` forward by the frozen days, capped at the remaining freeze allowance, and adds those days to `frozen_days_used`.
- Mutations that change state run inside `DB::transaction` with `lockForUpdate()` on the payment or subscription row. Keep that pattern for new state changes.

### Data model

`Member` 1–* `Subscription` *–1 `Plan`. `Payment` belongs to `Member` and optionally to a `Subscription`. Statuses are DB enums defined in the migrations (`database/migrations/2026_12_09_*`):
- subscription: `pending | active | frozen | expired | cancelled`
- payment: `unpaid | paid | refunded`, method: `cash | card | transfer`
- member: `active | inactive`

Nothing currently moves subscriptions to `expired` automatically (there is no scheduled command). Only the seeder sets that status.

`database/factories/` does not exist, even though `User` references `UserFactory`. Create factories before writing tests that depend on them.

## Laravel Boost

`AGENTS.md` contains the stock Laravel Boost bootstrap text (`composer require laravel/boost --dev && php artisan boost:install`). Boost is not installed. If it gets installed, it will regenerate agent guideline files, and the project-specific sections above should be kept.

## Working rules

- Don't overwrite an existing `.env`, and don't change dependencies or framework versions unless asked.
- Never run `migrate:fresh`, `db:wipe`, or other destructive DB commands against a database that isn't a local/dev one without explicit approval.
- Payments are recorded manually (cash, card, or transfer entered by staff). There is no payment-provider integration. Don't invent provider endpoints, credentials, or webhook formats. Ask before adding one.
- Payment rows are the financial history. Change their status through `SubscriptionService::recordPayment` (which guards against paying twice). Don't edit or delete `paid` rows directly.
- There is no `lang/` directory, so strings are hard-coded Arabic. Keep the dashboard RTL (`<html lang="ar" dir="rtl">`).
