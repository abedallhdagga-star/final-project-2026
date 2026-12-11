# CLAUDE.md — final-project-2026

## Project identity
- Repository: `abedallhdagga-star/final-project-2026`
- The published repository currently appears to be a Laravel starter application.
- Do not assume the product's business purpose or invent features. Inspect the code and ask for requirements if the intended product is unclear.

## Verified stack
- PHP: `^8.3`
- Laravel: `^13.17`
- Frontend build: Vite `^8`
- CSS: Tailwind CSS `^4`
- JavaScript: ES modules
- Tests: PHPUnit `^12.5`
- Main directories: `app/`, `bootstrap/`, `config/`, `database/`, `public/`, `resources/`, `routes/`, `storage/`, `tests/`.

## Before making changes
1. Read `AGENTS.md`, `README.md`, `.env.example`, `composer.json`, `package.json`, and `vite.config.js`.
2. Inspect relevant routes, controllers, models, migrations, views, frontend assets, and tests.
3. Identify implemented features versus default Laravel scaffold code.
4. Confirm the application's actual purpose and requirements before adding domain-specific modules.
5. Check local tools:
   ```powershell
   php -v
   composer -V
   node -v
   npm -v
   ```

## Setup
- Follow the repository's `AGENTS.md` instructions first.
- Typical local setup (do not overwrite an existing `.env`):
  ```powershell
  composer install
  Copy-Item .env.example .env
  php artisan key:generate
  npm install
  php artisan migrate
  npm run build
  ```
- If `.env` already exists, preserve it. Never expose secrets or commit `.env`.
- Use Laravel Boost only as directed by `AGENTS.md`; after installation, reread the generated agent instructions.

## Development guidelines
- Keep the existing Laravel architecture and conventions. Do not replace the framework or upgrade dependencies without a clear need and approval.
- Make small, focused changes; inspect before editing.
- Reuse existing components, services, validation, authorization, and naming patterns.
- Keep controllers focused; place reusable business logic in suitable classes consistent with the codebase.
- Validate all user input on the server.
- Enforce authentication and authorization wherever required.
- For database changes, create migrations and update relevant tests.
- Keep the UI responsive and consistent with existing styles.
- Support Arabic and English, including correct RTL/LTR layout, when requested or when localization already exists.
- Do not add packages or features speculatively.

## Security and data safety
- Never commit credentials, API keys, tokens, private keys, or `.env` files.
- Do not log passwords, tokens, payment details, or sensitive personal information.
- Use CSRF protection, secure validation, authorization checks, and safe output escaping.
- Do not run destructive commands, reset databases, delete user data, or modify production systems without explicit approval.
- Do not invent external API contracts or claim an integration works without verifying its documentation and configuration.

## Verification
Run relevant checks after changes:
```powershell
php artisan test
npm run build
```
Also run focused tests and, where appropriate:
```powershell
vendor/bin/pint --test
```
If a check cannot run, state why. Never claim tests or builds passed unless they were actually run.

## Expected response after each task
- Summarize what changed and why.
- List files changed.
- Report tests/build commands and their actual results.
- Mention assumptions, unresolved questions, and risks.
- Ask before making broad architectural changes.

## Project specifics (from main)

### Project overview

A Laravel 13 (PHP ^8.3) app for managing gym/workspace memberships: members, plans, subscriptions, and payments. The UI is a single server-rendered, Arabic, RTL Blade dashboard. All user-facing strings (flash messages, exception messages) are in Arabic; keep new ones in Arabic too.

### Commands

```sh
composer setup                 # install deps, create .env, key:generate, migrate, npm install + build
composer dev                   # run the local dev stack (php artisan dev)
php artisan migrate --seed     # schema + demo data (WorkspaceSeeder)
php artisan migrate:fresh --seed

composer test                  # clears config cache, then php artisan test
php artisan test --filter=SomeTest            # single test class or method
php artisan test tests/Feature/ExampleTest.php
php artisan test --testsuite=Unit
CONCURRENCY_TESTS=1 DB_CONNECTION=pgsql DB_DATABASE=<throwaway db> ... php artisan test --group=concurrency   # parallel-process race tests; rebuilds that DB

vendor/bin/pint                # format (Laravel Pint)
vendor/bin/pint --dirty        # format only changed files

npm run dev / npm run build    # Vite + Tailwind 4 (only welcome.blade.php uses @vite)
```

The default database is SQLite (`DB_CONNECTION=sqlite`). Tests run against in-memory SQLite (see `phpunit.xml`), so feature tests that touch the DB need the `RefreshDatabase` trait. HTTP tests must log in with `actingAs(User::factory()->admin()|cashier()->create())`.

### Architecture

The request flow is **routes/web.php → thin controller → `App\Services\SubscriptionService` → Eloquent models**. There is no API. Staff log in (`Auth\LoginController`); every other route needs `auth` plus a Gate ability via `can:` middleware (Gates in `AppServiceProvider`, roles `admin | cashier` on `users.role`), and POST routes use the `staff-writes` rate limiter. New write routes must get an ability and the dashboard must hide what the user can't do (`@can`). Every route either renders the dashboard or redirects back to it with a `success` flash or an `error` validation bag. Admins create accounts on `/staff`; `php artisan staff:create <email> --role=admin|cashier` also works (e.g. for the first admin). Role split: admins can do everything; cashiers can view the dashboard, create subscriptions, request renewals, apply an available discount when issuing those invoices (`apply-discount`), record payments and cancel unpaid invoices, and deactivate/reactivate members (`change-member-status`), but cannot add, edit or delete members (`create-member`, `manage-members`), manage plans (`manage-plans`; cashiers only see active plans), freeze/unfreeze, cancel subscriptions, refund, see financial reports (`view-reports`, `export-reports`), or manage staff accounts (`manage-staff`). Everyone can change their own password (`change-own-password`) and close their own cash drawer (`close-own-cash`; `view-cash-closing` lets a cashier open only their own closings). Only admins see every drawer and closing (`view-cash-closings`), close for someone else (`close-cash-for-others`), and approve or correct closings (`approve-cash-closing`). Every ability requires an active account.

- **`SubscriptionService`** (`app/Services/SubscriptionService.php`) holds all the business rules. Controllers only validate input and call the service; they do not catch exceptions. Business-rule violations are thrown as `App\Exceptions\BusinessRuleException` with Arabic messages, which `bootstrap/app.php` shows to the user as-is (and does not log). Any other exception is handled by `App\Exceptions\UnexpectedErrorHandling`: it is logged with safe context (operation, user and record ids, never request bodies or tokens). The user sees only a fixed Arabic message: a redirect back for form submits, or the generic 500 page otherwise. So never put user-facing text in other exception types, and never `catch (Throwable)` in controllers to show `$e->getMessage()`. Create/renew forms send an `idempotency_key` (stored, unique, on `payments`) to stop double submits.
- **`DashboardController@index`** loads the members, subscriptions and payments tables paginated (`PER_PAGE` = 15, page params `members_page`, `subscriptions_page`, `payments_page`), computes each member's unpaid total with `withSum` (no N+1), computes the summary cards with SQL aggregates (`COUNT`/`SUM` grouped by status, no row loading), and loads all active plans plus a slim `id, name, phone` member list for the "create subscription" select (only when the user can create subscriptions). The page runs a fixed number of queries (at most 23, or 25 for admins, who also get the refunds total for the "صافي الإيراد" card and the active staff list for the refund form's drawer select; the `refunds.refundedFrom` eager load is the other +1 since phase 7, and the available discounts for the create/renew selects, with the plan name joined in, +1 since phase 11-2), and `DashboardTest` checks the count doesn't grow with rows, so keep new dashboard data in aggregates or eager loads. Everything goes to `resources/views/dashboard.blade.php`. That view holds all the forms (add member, plans, create subscription, renew/freeze/unfreeze/cancel, pay/cancel invoice/refund) and uses inline CSS, not Vite.

- **Staff accounts** (`StaffService`, `StaffController`, `AccountPasswordController`; routes `/staff*` with `manage-staff`, `/account/password` with `change-own-password`). Accounts are never deleted (no route, `User` refuses `delete()`, RESTRICT keys): they are deactivated (`is_active`, `deactivated_at`, `deactivated_by`). Signed-in routes run `auth`, `auth.session`, `active` (`EnsureAccountIsActive`) and `password.changed` (`EnsurePasswordIsChanged`); keep new signed-in routes inside that group. Deactivation, an admin-set password and a password change call `signOutEverywhere` (delete the account's `sessions` rows, replace `remember_token`). Role/status changes lock the actor, target and all active admins in id order and re-check on the locked rows: no self-deactivation/demotion, never zero active admins. Admin-set passwords and new accounts set `must_change_password`. Passwords: min 10 (`StaffService::MIN_PASSWORD_LENGTH`). `role`, `is_active`, `must_change_password`, `deactivated_*` are not fillable.
- **Operation actors.** `SubscriptionService::createSubscription(member, plan, by, ...)`, `requestRenewal(subscription, by, ...)` and `recordPayment(payment, by, ...)` take the acting `User` (controllers pass `$request->user()`, never request input) and set `subscriptions.created_by`, `payments.created_by` and `payments.paid_by` (RESTRICT keys to users, not fillable, unchangeable once set by model guards; NULL on rows from before migration `000011`, never guessed). A renewal adds an invoice to the same subscription, so its actors are that invoice's `created_by`/`paid_by`. Any new code that creates a subscription or invoice or marks one paid must set them.
- **Financial reports** (`FinancialReportService`, `ReportController`, `resources/views/reports.blade.php`, GET `/reports` and `/reports/export`, abilities `view-reports` / `export-reports`, admin only, read only). Revenue by `paid_at`; refunds by `refunded_at`, attributed to the original payment's plan and method; cancelled invoices apart by `cancelled_at`; unpaid now vs issued in the range; anomalies (legacy `refunded` status, `paid` without `paid_at`, refunds of those) excluded and counted, never modified. Periods are local business days (`App\Support\BusinessDay`, `config('app.business_timezone')`, `Asia/Hebron`, with DST) while storage and `app.timezone` stay UTC: local day starts are converted with Carbon (`localDayStart`; a DST day can start at 01:00), ranges are half-open, SQL groups by UTC hour and PHP folds hours into local periods. Money is summed in SQL as integer cents (`App\Support\Money::sumCentsSql`), never as floats; paid and refund sums are separate queries (no JOIN that repeats payment amounts); the report runs a fixed 9 queries. CSV is streamed with a BOM and text cells starting with `= + - @ Tab CR` get a `'` prefix (`ReportController::csvText`); keep money cells numeric. Limits: daily ≤ 1 year, monthly/yearly ≤ 10 years. Indexes `payments(status, paid_at)`, `payments(status, cancelled_at)`, `refunds(refunded_at)` (migration `000010`).

- **Member search and details** (phase 8; `MemberSearchService`, `MemberProfileService`, `App\Support\SearchText` and `MemberSearch`, `MemberController@index`/`show`, views `resources/views/members/`, GET `/members` and `/members/{member}`, ability `view-members` for staff; `view-deleted-members` and `view-member-email` for admins; read only, no migration). The membership number is `members.id` shown as `#000123` (`Member::membershipNumber()`). Search text: `#123`/`M-123` = exact id; 3+ digits (after removing spaces/dashes, Arabic/Persian digits → 0-9) = phone part or exact id; else name part (min 2 chars), max 100 chars; invalid input renders the page with a 422 and runs no query. Names are compared after the same folding in PHP and SQL (`LOWER` + nested `REPLACE`: أإآٱ→ا, ة→ه, ى→ي, ؤ→و, ئ→ي, harakat and tatweel removed) with `LIKE ? ESCAPE '!'` (never a backslash as escape: it differs between MySQL and PostgreSQL); stored data is never normalised. Deleted members: admins only (the details route binds trashed rows and the controller 404s for others; `deleted=1` on the search is 403 for others). Cashiers never see the email; the refunded total is admin only (`view-reports`). The details page has no action forms; its timeline is one paginated `UNION ALL` of the six recorded events (NULL actor → "غير مسجّل", typed NULL casts per driver so PostgreSQL accepts the union) and never invents deactivation/freeze/edit events. Money is summed in cents. Both pages run a fixed number of queries (tests check it).
- **Subscription alerts** (phase 9A; `SubscriptionAlertService`, `SubscriptionAlertController`, `resources/views/subscription-alerts/index.blade.php`, GET `/subscription-alerts`, ability `view-subscription-alerts` for staff; read only, no sending, no new table; migration `000014` adds only the index `subscriptions(status, ends_at)`). Ending within N days (3/7/14, default `SUBSCRIPTION_ALERT_DAYS`, other values → 7): `active`, member not deleted, `ends_at` in [today, today + N) local days, one row per subscription, flags for a later active/frozen subscription, a pending one, an unpaid invoice on it, an inactive member. Ended without renewal: `expired` or `active` with a past `ends_at`, `ends_at` in [today − 30, today), not covered by another `active` (ends today or later) or `frozen` subscription; pending and unpaid invoices are not renewals; one row per member (latest). Bounds are `Y-m-d` strings in half-open ranges (SQLite stores `Y-m-d 00:00:00`). Never show email or amounts there. The dashboard card's count is a `SUM(CASE ...)` inside the existing subscriptions aggregate (`endingSoonCountSql`), so it adds no query.
- **Business day** (phase 9-0; `App\Support\BusinessDay`, `config('app.business_timezone')`, env `APP_BUSINESS_TIMEZONE`, default `Asia/Hebron` = Palestine; the old `APP_REPORT_TIMEZONE` is still read when the new one is unset). Every "today" and local day goes through it: subscription start/end/extension/freeze dates, `subscriptions:expire`, `MemberProfileService::remainingDays`, report periods, cash closing days, displayed times. Never use `Carbon::today()`/`today()` for business dates. Storage and `app.timezone` stay UTC; date columns hold the local date. `BusinessDay::today()` is the local date at 00:00 UTC (how `date` casts store it), `dayStart($date)` the local day's first instant, `dateOf($utc)` a timestamp's local date. Invalid or fixed-offset zones are refused. Keep tzdata current (Palestine DST dates change at short notice).
- **Daily cash closing** (`CashClosingService`, `CashClosingController`, views in `resources/views/cash-closing/`, routes `/cash-closing` and `/cash-closings*`, migrations `000012`/`000013`, design: the approved Phase 7 doc). Each staff member closes their drawer per local business day (`BusinessDay`), blind count (the expected amount is never shown before closing). A drawer is payments by `paid_by` and refunds by `refunded_from_user_id` (old: `refunded_by`) with `COALESCE(refund_method, payment_method)`; rows with no actor are never counted. Counts only from `config('app.cash_closing_start_date')` (`CASH_CLOSING_START_DATE`; closing is refused while unset). Expected cash = cash paid − cash refunded (no opening float). Operations after a closing carry to the next one with `is_late`. Days close in order; a day older than the last closed one is refused; empty days may be closed or skipped. `cash_closing_items.payment_id` / `refund_id` are UNIQUE (no double counting at the DB level) and `(user_id, business_date)` is UNIQUE; a CHECK (`cash_closing_items_kind_link_check`) makes a `payment` item have only `payment_id` and a `refund` item only `refund_id` (on SQLite migration `000013` recreates the new empty table with it, since SQLite can't add a CHECK later). Status `submitted → approved` (admin) is the only allowed update; an admin's own closing is approved by another active admin, or by the owner only while they are the only active admin (`approve` decides after locking the closing, on share-locked rows of the approver and every active admin, id order; `CashClosingService::SELF_APPROVAL_REFUSED`); corrections are separate `cash_closing_adjustments` rows with a reason. All three tables refuse update/delete in the model, have RESTRICT keys and `prevent_delete_*` triggers. `close` locks: SQLite no-op write, then `sharedLock` on the owner and closer user rows in id order (staff changes lock users FOR UPDATE in id order); `approve`/`addAdjustment` lock the closing, then `sharedLock` the acting admin. Every one of these (and `RefundService::refund`) re-reads the acting account from its locked row and refuses if it was deactivated or lost the role since the request was authorised ("لم تعد تملك صلاحية ..."); the drawer owner's status is not checked when an admin closes for them. It never changes payments or refunds, and the financial reports don't use it (refunds stay attributed to the payment's method there).
- **Printable receipts** (phase 10; `ReceiptService`, `ReceiptController`, views `resources/views/receipts/`, GET `/receipts/payments/{payment}` with `view-payment-receipt` (staff) and `/receipts/refunds/{refund}` with `view-refund-receipt` (admins); read only, no migration). Numbers are ids with a prefix (`App\Support\ReceiptNumber`: `P-000123`, `R-000017`). Only `paid` invoices have a payment receipt; anything else, a missing id, or a deleted member for a non-admin is a 404. The description is `payments.notes` (saved when the invoice was issued, `-` when empty), never the plan's current name; times go through `BusinessDay::local`; missing actors, methods, drawers or `paid_at` show "غير مسجّل" (a paid invoice without `paid_at` also shows "سجل قديم ناقص"), and an old refund's method is never taken from the payment. A refund receipt totals refunds up to itself (`refunded_at`, then id, in cents in SQL) so a reprint never changes; a payment receipt lists its refund numbers, and the totals only for `view-reports`. Business name `RECEIPT_BUSINESS_NAME` (`app.receipt_business_name`), currency `APP_CURRENCY` (`App\Support\Currency`, ILS → "₪ شيكل"). `?format=a4` (default) or `thermal` (80mm); the toolbar is `no-print`, printing only from the button, no print count. Responses send `Cache-Control: no-store, private` and `X-Robots-Tag: noindex`. Receipts never write anything (tests check every write query).

- **Discount catalogue** (phase 11-1; `DiscountService`, `DiscountController`, `Discount`, view `resources/views/discounts/index.blade.php`, routes `/discounts*`, ability `manage-discounts`, admins only; migration `000016`). Discounts are defined here and applied when an invoice is issued (phase 11-2, below; 11-3/11-4 receipts and reports). Types `percent` (`percent_bp`, basis points 1..9999, parsed from text by `App\Support\Percent`, never a float) and `fixed` (`fixed_amount` decimal(10,2) > 0); CHECK `discounts_value_check` keeps only the column of the type, `discounts_dates_check` keeps `valid_from <= valid_until`. `plan_id` NULL = every plan, else RESTRICT (inactive plans allowed). Validity dates are local business dates (`BusinessDay`), both inclusive; an end date before today is refused on create and when changed. A fixed discount on one plan must be below that plan's current price. `is_active`, `created_by`, `updated_by` are not fillable (actors = signed-in admin). Service methods lock the discount (SQLite no-op write, then FOR UPDATE) and read the plan with `LocksPlans::lockPlan` (shared); `PlanService::deletePlan` locks the plan for update and refuses a plan that a discount points at ("مرتبطة بخصومات"; `Plan` deleting guard too). Used discounts: `Discount::isUsed()` (a snapshot exists; a locking read, FOR SHARE, so it sees the latest committed snapshot under MySQL's REPEATABLE READ too) gates every protection: no change of type, value or plan, no delete (service + model guard + the trigger `prevent_change_used_discounts` and the RESTRICT key from `payment_discounts`); name, dates, notes and status stay editable. The catalogue marks them «مستخدم» (`withExists`, no extra query), shows their value fields disabled (hidden inputs send the stored values) and hides their delete button. Unused discounts may be deleted (no delete trigger); `down()` refuses while discounts exist outside `testing`.
- **Applying discounts** (phase 11-2; `SubscriptionService::createSubscription`/`requestRenewal` take `discountId`/`discountNote`, `App\Support\DiscountCalculator`, `PaymentDiscount`, migration `000017`, ability `apply-discount` for staff). The dashboard's create form and each renew form offer the discounts available today (active, local dates inclusive; the renew select only those for the subscription's plan or every plan); the form sends only `discount_id` and an optional `discount_note` (max 500), any amount is ignored, and `discount_id` without `apply-discount` is a 403. After the plan's shared lock the service reads the discount with a shared lock and refuses: missing ("الخصم المحدد غير موجود."), disabled ("هذا الخصم معطّل."), not valid on `BusinessDay::todayString()` ("هذا الخصم غير ساري اليوم."), another plan ("هذا الخصم لا ينطبق على هذه الباقة."; a renewal compares the subscription's plan, which may be inactive). Amounts in cents: percent = `intdiv(list * bp + 5000, 10000)` (half up), fixed = its amount; refused when it rounds below one cent or is not below the price. The invoice's `payments.amount` is the **net** from the insert (never changed later), `notes` and `duration_days` as before, and the snapshot row (`payment_discounts`: discount id, `applied_by`, name, type, value, `list_amount` = `discount_amount` + `net_amount`, note, `created_at` only) is written in the same transaction and under the same idempotency key, so a refusal leaves no invoice, subscription or snapshot. The success flash shows the price, the discount and the net. Without `discountId` nothing changes. Paying, refunding (limited to the net), cancelling, cash closing and reports read `payments.amount` and are unchanged. `payment_discounts`: `payment_id` UNIQUE + RESTRICT, `discount_id` NOT NULL + RESTRICT + index, CHECKs `payment_discounts_value_check` and `payment_discounts_amounts_check` (in cents), triggers `prevent_delete_payment_discounts` (+ `prevent_truncate_` on PostgreSQL), `prevent_update_payment_discounts` (every UPDATE), `check_payment_discounts_net` (on insert, `net_amount` must equal its invoice's `payments.amount`) and `prevent_change_used_discounts` on `discounts`; the model refuses update/delete and has nothing fillable. **SQLite:** `check_payment_discounts_net` refers to `payments`, and SQLite refuses to rename a rebuilt table into `payments` while a trigger on another table refers to it, so a future migration that rebuilds `payments` on SQLite must drop that trigger first and recreate it afterwards; tests that roll back older migrations use `Tests\Feature\Database\Concerns\WithoutPaymentDiscounts`. `down()` refuses while snapshots exist outside `testing`.

#### Domain rules (in SubscriptionService)

- **Unpaid dues block new work.** `createSubscription` and `requestRenewal` refuse when `Member::hasUnpaidDues()` (any payment with `status = unpaid`).
- **Payments drive subscription state.** Creating a subscription always creates a `Payment`: either `paid` (if paid now, which makes the subscription `active`) or `unpaid` (the subscription stays `pending`). A renewal only creates an `unpaid` payment. `recordPayment` then activates or extends the subscription. A `pending` subscription restarts from today. An `active` one with a future `ends_at` extends from `ends_at`. An `expired` one restarts from today. The days granted come from the invoice's own `payments.duration_days`, copied from the plan when the invoice is created (create and renew read the plan with a shared lock) and never from the plan's current duration, so editing a plan never changes an unpaid invoice. `Payment` refuses to change `duration_days` once set, and `recordPayment` refuses (LogicException) to pay a subscription invoice without one instead of guessing. Any new code that creates a subscription invoice must set it.
- **Cancellation and refunds** (`CancellationService`, `RefundService`). Staff (admin and cashier, `cancel-invoice`) can cancel an `unpaid` invoice; admins (`cancel-subscription`) can cancel an `active`, `frozen` or `pending` subscription; admins (`refund-payment`) can refund a `paid` payment. A new refund must record `refunded_from_user_id` (whose cash drawer the money leaves, an active admin/cashier re-checked in the transaction under a shared lock on both user rows in id order) and `refund_method` (`cash|card|transfer`), apart from `refunded_by` (the signed-in admin). Old refunds keep both NULL and are never back-filled; cash closing reads them as `refunded_by`'s drawer with the payment's method. Each records `*_by` (the logged-in user, never request input), the time and a required reason. Cancelling never deletes: the row's status becomes `cancelled`, dates, amounts and `duration_days` stay. Cancelling a pending subscription's invoice cancels that subscription, and cancelling a subscription cancels all its unpaid invoices (owner's decisions); paid payments are never touched. Refunds are their own permanent rows in `refunds` (model refuses update/delete, RESTRICT keys, delete trigger); the payment stays `paid` and unchanged, and the total refunded can never exceed its amount (checked in cents after locking the payment). Only `unpaid` invoices can be paid. Lock order: member → unpaid payments → subscription for cancellations, payment for refunds; `Concerns\LocksPayments::lockPayment` does the SQLite no-op write like `lockMember`.
- **Freeze/unfreeze.** Only `active` subscriptions can be frozen, and only while `frozen_days_used < plan.max_freeze_days`. Unfreezing pushes `ends_at` forward by the frozen days, capped at the remaining freeze allowance, and adds those days to `frozen_days_used`.
- Mutations that change state run inside `DB::transaction` with `lockForUpdate()` on the member, payment or subscription row, and re-check rules on the locked row. Lock order: member → subscription, or member → payment → subscription (`recordPayment`, like cancellations; on MySQL a status change on `payments` takes a shared lock on the member row through the `(member_id, status)` index that backs its foreign key, so paying must hold the member first to avoid deadlocking with a cancel). Keep that pattern for new state changes. SQLite has no row locks, so `lockMember` first runs a no-op UPDATE to take SQLite's write lock (PHP 8.3 ignores `transaction_mode`); reuse that helper rather than a bare `lockForUpdate()` on the member row.

#### Data model

`Member` 1–* `Subscription` *–1 `Plan`. `Payment` belongs to `Member` and optionally to a `Subscription`. Statuses are DB enums defined in the migrations (`database/migrations/2026_12_09_*`):
- subscription: `pending | active | frozen | expired | cancelled`
- payment: `unpaid | paid | refunded | cancelled` (`refunded` is unused: refunds live in `refunds`), method: `cash | card | transfer`
- member: `active | inactive`

Members use `SoftDeletes` and are never hard-deleted. `MemberService` (edit, `setStatus`, `deleteMember`) locks the member with the shared `Concerns\LocksMembers::lockMember` (which returns trashed rows too). Delete is refused while the member has an active, frozen or pending subscription or an unpaid invoice; otherwise the member is soft deleted and their subscriptions and payments are kept as they are. Inactive or deleted members can't get new subscriptions or renewals, but their unpaid invoices can still be paid. Payment and subscription `member()` relations use `withTrashed()`.

Financial records are permanent: never add a hard delete. `Member` blocks `forceDelete()`, `Subscription` and `Payment` block `delete()` (`Models\Concerns\PreventsDeletion`), and every foreign key from subscriptions/payments to members and from payments to subscriptions is `ON DELETE RESTRICT` (migration `2026_12_10_000004_*`). Database triggers (`prevent_delete_<table>`, migration `2026_12_10_000005_*`) refuse every DELETE on `members`, `subscriptions`, `payments`, `refunds`, `cash_closings`, `cash_closing_items`, `cash_closing_adjustments` and (migration `000017`) `payment_discounts` on SQLite, PostgreSQL and MySQL, so never write code or tests that delete those rows (in tests, check refusals inside `DB::transaction` so PostgreSQL keeps the test transaction usable). An invoice's `payments.amount` is fixed when it is created (phase 11-0): `Payment` refuses to change it (LogicException) and the trigger `prevent_update_payments_amount` (migration `2026_12_11_000015_*`; writing back the same value passes) refuses it in the database, so never change an amount after insert (corrections are refunds or cancel-and-reissue). Don't add `cascadeOnDelete()`/`nullOnDelete()` to financial tables. On SQLite, changing a foreign key means rebuilding the table: follow that migration's approach (foreign keys off outside a transaction, keep the original CREATE TABLE text, recreate the table's indexes and triggers), because `Schema::table()` drops enum CHECK constraints and dropping a referenced table with foreign keys on fires its ON DELETE rules.

Plans are managed by admins through `PlanService` (create, update, `setActive`, `deletePlan`). An inactive plan isn't offered and `createSubscription` refuses it (it re-reads the plan with a shared lock). A plan with any subscription, of any status, is never deleted (service check on the locked row, `Plan` deleting guard, RESTRICT foreign key); only never-used plans can be deleted. Editing a plan never touches subscriptions or payments.

`subscriptions:expire` (`SubscriptionService::expireEndedSubscriptions`, scheduled hourly in `routes/console.php` with `withoutOverlapping()->onOneServer()`) moves `active` subscriptions to `expired` once `ends_at` has passed. The member keeps access for the whole `ends_at` day, so expiry happens on the day after `ends_at`. It is one conditional UPDATE, so it is idempotent; keep it that way. Production needs the scheduler running (`schedule:run` every minute, or `schedule:work` locally).

### Laravel Boost

`AGENTS.md` contains the stock Laravel Boost bootstrap text (`composer require laravel/boost --dev && php artisan boost:install`). Boost is not installed. If it gets installed, it will regenerate agent guideline files, and the project-specific sections above should be kept.

### Working rules

- Don't overwrite an existing `.env`, and don't change dependencies or framework versions unless asked.
- Never run `migrate:fresh`, `db:wipe`, or other destructive DB commands against a database that isn't a local/dev one without explicit approval.
- Payments are recorded manually (cash, card, or transfer entered by staff). There is no payment-provider integration. Don't invent provider endpoints, credentials, or webhook formats. Ask before adding one.
- Payment rows are the financial history. Change their status through `SubscriptionService::recordPayment` (which guards against paying twice). Don't edit or delete `paid` rows directly.
- There is no `lang/` directory, so strings are hard-coded Arabic. Keep the dashboard RTL (`<html lang="ar" dir="rtl">`).
