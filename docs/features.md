# Features

This document describes what the application does today, based on the code on `main`. It is a Laravel app for managing gym/workspace memberships: members, plans, subscriptions, and payments. All screens and messages are in Arabic, and the UI is right-to-left.

## Tech stack (shared by all features)

| Area | Technology |
| --- | --- |
| Backend | PHP ^8.3, Laravel ^13.17 |
| Database | SQLite by default (`DB_CONNECTION=sqlite`); tests use in-memory SQLite (`phpunit.xml`) |
| Views | Server-rendered Blade (`resources/views/dashboard.blade.php`) with inline CSS, `<html lang="ar" dir="rtl">` |
| Frontend build | Vite ^8 + Tailwind CSS ^4 (only used by the stock `welcome.blade.php`, not by the dashboard) |
| Tests | PHPUnit ^12.5 (`php artisan test`) |
| Formatting | Laravel Pint (`vendor/bin/pint`) |

There is no authentication, no authorization/policies, no API, no `lang/` directory (strings are hard-coded Arabic), and no payment-provider integration. Every write action is a POST form protected by Laravel's CSRF middleware, and it redirects back to the dashboard with a `success` flash message or an `error` validation message.

## Architecture

```
routes/web.php  ->  thin controller (validates input)  ->  App\Services\SubscriptionService (business rules)  ->  Eloquent models
```

- Controllers catch `Throwable` and show `$e->getMessage()` to the user, so business-rule errors are thrown as plain `Exception`s with Arabic messages.
- State-changing operations run inside `DB::transaction` and lock the affected row with `lockForUpdate()`.

## Routes overview

| Method | URI | Name | Controller action | Feature |
| --- | --- | --- | --- | --- |
| GET | `/` | `dashboard` | `DashboardController@index` | [Dashboard](#1-dashboard) |
| GET | `/members` | `members.index` | `MemberController@index` (redirects to `/`) | [Members](#2-member-management) |
| POST | `/members` | `members.store` | `MemberController@store` | [Members](#2-member-management) |
| POST | `/subscriptions` | `subscriptions.store` | `SubscriptionController@store` | [Create subscription](#4-create-a-subscription) |
| POST | `/subscriptions/{subscription}/renew` | `subscriptions.renew` | `SubscriptionController@renew` | [Renewal](#5-subscription-renewal) |
| POST | `/subscriptions/{subscription}/freeze` | `subscriptions.freeze` | `SubscriptionController@freeze` | [Freeze](#6-freeze-and-unfreeze) |
| POST | `/subscriptions/{subscription}/unfreeze` | `subscriptions.unfreeze` | `SubscriptionController@unfreeze` | [Freeze](#6-freeze-and-unfreeze) |
| POST | `/payments/{payment}/pay` | `payments.pay` | `PaymentController@pay` | [Payments](#7-record-a-payment) |

---

## 1. Dashboard

**Description.** A single page that shows everything: the "add member" and "create subscription" forms, a members table with unpaid dues, a subscriptions table with renew/freeze/unfreeze buttons, and a payments table with a "record payment" form for each unpaid row. Success and error messages are shown at the top.

**Route.** `GET /` (`dashboard`)

**Files.**
- `app/Http/Controllers/DashboardController.php` (`index`)
- `resources/views/dashboard.blade.php`
- `tests/Feature/DashboardTest.php`

**Notes.**
- `index` loads every member (with subscriptions, plans, payments), every active plan (ordered by price), every subscription and every payment. There is no pagination or filtering, so the page will get slower as data grows.
- The members table calls `$member->hasUnpaidDues()` / `unpaidAmount()` per row, which runs extra queries per member (N+1).
- Buttons are shown by status: "freeze" only for `active` subscriptions, "unfreeze" only for `frozen` ones, and the payment form only for `unpaid` payments.

## 2. Member management

**Description.** Staff add a member with a name, phone and optional email. Members are listed on the dashboard with their total unpaid dues. There is no edit, delete or deactivate action yet.

**Routes.** `POST /members` (`members.store`), `GET /members` (`members.index`, redirects to the dashboard)

**Files.**
- `app/Http/Controllers/MemberController.php`
- `app/Models/Member.php` (`subscriptions()`, `payments()`, `hasUnpaidDues()`, `unpaidAmount()`)
- `database/migrations/2026_12_09_163519_create_members_table.php`
- `database/factories/MemberFactory.php`

**Validation.** `name` required, max 255; `phone` required, max 30, unique; `email` optional, valid email, unique.

**Data.** `members`: `name`, `phone` (unique), `email` (nullable, unique), `status` enum `active | inactive` (default `active`; not changeable from the UI).

## 3. Plans

**Description.** Plans define the price, the duration in days, and how many freeze days a subscription may use. Only active plans (`is_active = true`) are offered in the "create subscription" form. There is no UI to create or edit plans; they come from the seeder.

**Routes.** None (read-only via the dashboard).

**Files.**
- `app/Models/Plan.php`
- `database/migrations/2026_12_09_163526_create_plans_table.php`
- `database/factories/PlanFactory.php`
- `database/seeders/WorkspaceSeeder.php` (daily 15.00 / 1 day / 0 freeze days, weekly 30.00 / 7 days / 2, monthly 45.00 / 30 days / 7)

**Data.** `plans`: `name`, `price` decimal(10,2), `duration_days`, `max_freeze_days` (default 7), `is_active` (default true). Deleting a plan that has subscriptions is blocked (`restrictOnDelete`).

## 4. Create a subscription

**Description.** Staff pick a member and a plan, and choose whether the member pays now. A subscription always starts today and ends after the plan's `duration_days`. An invoice (`Payment`) is always created with it:
- Pay now: payment `paid` with the chosen method, subscription `active`.
- Pay later: payment `unpaid`, subscription `pending` until the payment is recorded.

**Route.** `POST /subscriptions` (`subscriptions.store`)

**Files.**
- `app/Http/Controllers/SubscriptionController.php` (`store`)
- `app/Services/SubscriptionService.php` (`createSubscription`)
- `app/Models/Subscription.php`
- `database/migrations/2026_12_09_163533_create_subscriptions_table.php`
- `tests/Feature/Services/SubscriptionServiceTest.php`

**Validation and rules.**
- `member_id` and `plan_id` required and must exist; `pay_now` optional boolean; `payment_method` optional, one of `cash | card | transfer`.
- Refused if the member has any `unpaid` payment (the message shows the unpaid amount).
- Refused if "pay now" is chosen without a payment method.
- Runs in a DB transaction.

**Data.** `subscriptions`: `member_id`, `plan_id`, `starts_at`, `ends_at`, `status` enum `pending | active | frozen | expired | cancelled`, `frozen_at`, `frozen_days_used`. Indexed on `(member_id, status)`.

## 5. Subscription renewal

**Description.** "Renew" creates an `unpaid` renewal invoice for the plan's price. The subscription itself does not change until that invoice is paid (see [Record a payment](#7-record-a-payment)).

**Route.** `POST /subscriptions/{subscription}/renew` (`subscriptions.renew`)

**Files.**
- `app/Http/Controllers/SubscriptionController.php` (`renew`)
- `app/Services/SubscriptionService.php` (`requestRenewal`)

**Rules.**
- Refused if the member has any unpaid payment.
- Refused for `frozen` or `cancelled` subscriptions.

**Notes.** Unlike the other mutations, `requestRenewal` does not use a transaction or row lock; the unpaid-dues check is what stops a second renewal invoice from being created.

## 6. Freeze and unfreeze

**Description.** An active subscription can be paused. When it is unfrozen, its end date moves forward by the number of days it was frozen, capped by the freeze days the plan still allows.

**Routes.**
- `POST /subscriptions/{subscription}/freeze` (`subscriptions.freeze`)
- `POST /subscriptions/{subscription}/unfreeze` (`subscriptions.unfreeze`)

**Files.**
- `app/Http/Controllers/SubscriptionController.php` (`freeze`, `unfreeze`)
- `app/Services/SubscriptionService.php` (`freezeSubscription`, `unfreezeSubscription`)

**Rules.**
- Freeze: only `active` subscriptions, and only while `frozen_days_used < plan.max_freeze_days`. Sets `status = frozen` and `frozen_at = today`.
- Unfreeze: only `frozen` subscriptions with a `frozen_at`. Compensated days = `min(days frozen, max_freeze_days - frozen_days_used)`. Adds them to `ends_at` and `frozen_days_used`, sets `status = active`, clears `frozen_at`.
- Both run in a transaction with `lockForUpdate()` on the subscription.

**Notes.** A subscription can stay frozen longer than the allowance; extra days are simply not compensated.

## 7. Record a payment

**Description.** Staff mark an unpaid invoice as paid and choose the method (cash, card or transfer). Paying the invoice also updates its subscription:
- `pending` subscription: starts today, ends after the plan duration, becomes `active`.
- `active` subscription with a future `ends_at`: extended from the current `ends_at`.
- `active` with a past `ends_at`, or `expired`: restarts from today, becomes `active`.
- `frozen` or `cancelled`: payment is recorded, subscription is unchanged.

**Route.** `POST /payments/{payment}/pay` (`payments.pay`)

**Files.**
- `app/Http/Controllers/PaymentController.php` (`pay`)
- `app/Services/SubscriptionService.php` (`recordPayment`)
- `app/Models/Payment.php`
- `database/migrations/2026_12_09_163538_create_payments_table.php`
- `database/factories/PaymentFactory.php`

**Validation and rules.**
- `payment_method` required, one of `cash | card | transfer`.
- Runs in a transaction with `lockForUpdate()` on the payment and the subscription.
- Refused if the payment is already `paid`, so double-submits cannot pay twice.

**Data.** `payments`: `member_id`, `subscription_id` (nullable, set to null if the subscription is deleted), `amount` decimal(10,2), `status` enum `unpaid | paid | refunded`, `payment_method` enum `cash | card | transfer` (nullable), `paid_at`, `notes`. Indexed on `(member_id, status)`.

**Notes.** Payments are entered manually by staff; there is no online payment gateway. Payment rows are the financial history, so status changes should go through `recordPayment`. The `refunded` status exists in the schema but nothing in the code sets it.

## 8. Demo data (seeder)

**Description.** Seeds three plans and sample members: one with an active, paid monthly subscription, one with an expired subscription and an unpaid invoice (a debtor), and one with no subscription.

**Command.** `php artisan migrate --seed` (or `php artisan db:seed`)

**Files.**
- `database/seeders/DatabaseSeeder.php` (calls `WorkspaceSeeder`)
- `database/seeders/WorkspaceSeeder.php` (uses `updateOrCreate`, so it can be re-run)

---

## Not implemented yet

These are gaps found in the code, listed so nobody assumes they exist:

- No login, roles or access control: anyone who can reach the app can use every action.
- No automatic expiry: nothing moves subscriptions to `expired` when `ends_at` passes (no scheduled command in `routes/console.php`). Only the seeder sets `expired`.
- No cancel action, even though `cancelled` is a valid status.
- No refunds, even though `refunded` is a valid payment status.
- No edit/delete for members, and no UI to manage plans.
- No pagination, search or reports on the dashboard.
- No English translation files; all strings are hard-coded Arabic.

## Tests

| File | What it covers |
| --- | --- |
| `tests/Feature/Services/SubscriptionServiceTest.php` | All service rules: create (pending/paid, method required, blocked by dues), renewal (invoice only, blocked by dues, blocked for frozen/cancelled), payment (activate pending, extend active, restart expired, no double payment), freeze/unfreeze (allowance, compensation cap, status checks) |
| `tests/Feature/DashboardTest.php` | Dashboard renders seeded data |
| `tests/Feature/ExampleTest.php`, `tests/Unit/ExampleTest.php` | Stock Laravel examples |

Run with `php artisan test` (or `composer test`).
