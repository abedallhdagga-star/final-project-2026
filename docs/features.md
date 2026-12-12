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

Staff must log in (see [Staff login and roles](#0-staff-login-and-roles)). There is no API, no `lang/` directory (strings are hard-coded Arabic), and no payment-provider integration. Every write action is a POST form protected by CSRF, a role permission and a rate limit, and it redirects back to the dashboard with a `success` flash message or an `error` validation message.

## Architecture

```
routes/web.php (auth + can:<ability> + throttle)  ->  thin controller (validates input)  ->  App\Services\SubscriptionService (business rules)  ->  Eloquent models
```

- Business-rule violations are thrown as `App\Exceptions\BusinessRuleException` with an Arabic message. `bootstrap/app.php` turns them into a redirect back with that message, and does not log them.
- Controllers don't catch anything else, and none of them shows an exception message (a test checks this). Any other exception is unexpected and handled by `App\Exceptions\UnexpectedErrorHandling`, wired up in `bootstrap/app.php`:
  - **Form submits (POST):** the user is sent back to the page with a fixed Arabic message, "حدث خطأ غير متوقع أثناء تنفيذ العملية. يرجى المحاولة مرة أخرى، وإذا استمرت المشكلة تواصل مع المسؤول.". This happens even when `APP_DEBUG=true`.
  - **Pages (GET) and JSON requests:** with `APP_DEBUG=false`, the user gets the generic Arabic page `resources/views/errors/500.blade.php`. With `APP_DEBUG=true`, Laravel's developer error page is shown, so production must use `APP_DEBUG=false`.
  - **Logging:** Laravel logs the full exception (message, file, line, stack trace) at `error` level, with this context: `operation` (route name), `exception_class`, `user_id` (plus Laravel's `userId`), `records` (route model ids, such as `subscription` or `payment`), `input` (only `member_id`, `plan_id`, `payment_method`, `pay_now`), `method` and `path`. Request bodies, passwords, session or CSRF tokens and idempotency keys are never added. One caveat: a database exception's own message includes its SQL and bound values, so it can contain data such as a phone number.
  - **Unchanged:** validation errors, business-rule messages (`BusinessRuleException`), login redirects and the Arabic 403, 404, 419, 429 and 503 pages work as before, and none of them is logged as an error.
- State-changing operations run inside `DB::transaction` and lock the affected rows with `lockForUpdate()`. Lock order is member, then subscription (create/renew), or member, then payment, then subscription (record payment, the same order as cancelling an invoice; on MySQL changing a payment's status takes a shared lock on its member row through the foreign key's `(member_id, status)` index, so a different order could deadlock). See [Concurrency and database support](#concurrency-and-database-support) for what this guarantees on each database.

## Routes overview

| Method | URI | Name | Controller action | Access | Feature |
| --- | --- | --- | --- | --- | --- |
| GET | `/login` | `login` | `Auth\LoginController@create` | guests | [Login](#0-staff-login-and-roles) |
| POST | `/login` | `login.store` | `Auth\LoginController@store` | guests, 5 failed tries/min | [Login](#0-staff-login-and-roles) |
| POST | `/logout` | `logout` | `Auth\LoginController@destroy` | staff | [Login](#0-staff-login-and-roles) |
| GET | `/` | `dashboard` | `DashboardController@index` | admin, cashier | [Dashboard](#1-dashboard) |
| GET | `/members` | `members.index` | `MemberController@index` (search) | admin, cashier (deleted members: admin only) | [Member search](#13-member-search-and-details) |
| GET | `/members/{member}` | `members.show` | `MemberController@show` (details, read only) | admin, cashier (deleted members: admin only, 404 otherwise) | [Member details](#13-member-search-and-details) |
| POST | `/members` | `members.store` | `MemberController@store` | admin only | [Members](#2-member-management) |
| PUT | `/members/{member}` | `members.update` | `MemberController@update` | admin only | [Members](#2-member-management) |
| POST | `/members/{member}/status` | `members.status` | `MemberController@updateStatus` | admin, cashier | [Members](#2-member-management) |
| DELETE | `/members/{member}` | `members.destroy` | `MemberController@destroy` | admin only | [Members](#2-member-management) |
| POST | `/plans` | `plans.store` | `PlanController@store` | admin only | [Plans](#3-plans) |
| PUT | `/plans/{plan}` | `plans.update` | `PlanController@update` | admin only | [Plans](#3-plans) |
| POST | `/plans/{plan}/status` | `plans.status` | `PlanController@updateStatus` | admin only | [Plans](#3-plans) |
| DELETE | `/plans/{plan}` | `plans.destroy` | `PlanController@destroy` | admin only | [Plans](#3-plans) |
| POST | `/subscriptions` | `subscriptions.store` | `SubscriptionController@store` | admin, cashier | [Create subscription](#4-create-a-subscription) |
| POST | `/subscriptions/{subscription}/renew` | `subscriptions.renew` | `SubscriptionController@renew` | admin, cashier | [Renewal](#5-subscription-renewal) |
| POST | `/subscriptions/{subscription}/freeze` | `subscriptions.freeze` | `SubscriptionController@freeze` | admin only | [Freeze](#6-freeze-and-unfreeze) |
| POST | `/subscriptions/{subscription}/unfreeze` | `subscriptions.unfreeze` | `SubscriptionController@unfreeze` | admin only | [Freeze](#6-freeze-and-unfreeze) |
| POST | `/payments/{payment}/pay` | `payments.pay` | `PaymentController@pay` | admin, cashier | [Payments](#7-record-a-payment) |
| POST | `/payments/{payment}/cancel` | `payments.cancel` | `PaymentController@cancel` | admin, cashier | [Cancel an invoice](#7b-cancel-an-unpaid-invoice) |
| POST | `/subscriptions/{subscription}/cancel` | `subscriptions.cancel` | `SubscriptionController@cancel` | admin only | [Cancel a subscription](#7c-cancel-a-subscription) |
| POST | `/payments/{payment}/refunds` | `payments.refunds.store` | `RefundController@store` | admin only | [Refunds](#7d-refunds) |
| GET | `/subscription-alerts` | `subscription-alerts.index` | `SubscriptionAlertController@index` (read only) | admin, cashier | [Subscription alerts](#14-subscription-alerts-ending-soon-and-ended-without-renewal) |
| GET | `/reports` | `reports.index` | `ReportController@index` | admin only | [Financial reports](#9-financial-reports) |
| GET | `/reports/export` | `reports.export` | `ReportController@export` (CSV) | admin only | [Financial reports](#9-financial-reports) |
| GET | `/staff` | `staff.index` | `StaffController@index` | admin only | [Staff accounts](#10-staff-accounts-and-passwords) |
| POST | `/staff` | `staff.store` | `StaffController@store` | admin only | [Staff accounts](#10-staff-accounts-and-passwords) |
| PUT | `/staff/{user}` | `staff.update` | `StaffController@update` (name, role) | admin only | [Staff accounts](#10-staff-accounts-and-passwords) |
| POST | `/staff/{user}/status` | `staff.status` | `StaffController@updateStatus` | admin only | [Staff accounts](#10-staff-accounts-and-passwords) |
| POST | `/staff/{user}/password` | `staff.password` | `StaffController@resetPassword` | admin only | [Staff accounts](#10-staff-accounts-and-passwords) |
| GET | `/account/password` | `account.password.edit` | `AccountPasswordController@edit` | admin, cashier | [Passwords](#10-staff-accounts-and-passwords) |
| PUT | `/account/password` | `account.password.update` | `AccountPasswordController@update` | admin, cashier | [Passwords](#10-staff-accounts-and-passwords) |
| GET | `/cash-closing` | `cash-closing.own` | `CashClosingController@own` (own drawer, blind count) | admin, cashier | [Cash closing](#12-daily-cash-closing-per-staff-member) |
| POST | `/cash-closing` | `cash-closing.store` | `CashClosingController@storeOwn` | admin, cashier | [Cash closing](#12-daily-cash-closing-per-staff-member) |
| GET | `/cash-closings` | `cash-closings.index` | `CashClosingController@index` (all drawers and closings) | admin only | [Cash closing](#12-daily-cash-closing-per-staff-member) |
| GET | `/cash-closings/{closing}` | `cash-closings.show` | `CashClosingController@show` | admin, or the drawer's owner | [Cash closing](#12-daily-cash-closing-per-staff-member) |
| POST | `/cash-closings/users/{user}` | `cash-closings.store-for` | `CashClosingController@storeFor` (close another staff member's drawer) | admin only | [Cash closing](#12-daily-cash-closing-per-staff-member) |
| POST | `/cash-closings/{closing}/approve` | `cash-closings.approve` | `CashClosingController@approve` | admin only | [Cash closing](#12-daily-cash-closing-per-staff-member) |
| POST | `/cash-closings/{closing}/adjustments` | `cash-closings.adjustments.store` | `CashClosingController@storeAdjustment` | admin only | [Cash closing](#12-daily-cash-closing-per-staff-member) |

All write routes (POST, PUT, DELETE) except login/logout use the `staff-writes` rate limiter (60 requests per minute per user, defined in `AppServiceProvider`).

---

## 0. Staff login and roles

**Description.** Every page except `/login` needs a logged-in staff account. There is no public registration. Each account has a role:

| Ability (Gate) | admin | cashier |
| --- | --- | --- |
| `view-dashboard` | yes | yes |
| `create-member` | yes | no |
| `manage-members` (edit, delete) | yes | no |
| `change-member-status` (deactivate, reactivate) | yes | yes |
| `manage-plans` (add, edit, activate/deactivate, delete unused) | yes | no |
| `create-subscription` | yes | yes |
| `renew-subscription` | yes | yes |
| `record-payment` | yes | yes |
| `freeze-subscription` (freeze and unfreeze) | yes | no |
| `cancel-invoice` (unpaid invoices only) | yes | yes |
| `cancel-subscription` | yes | no |
| `refund-payment` | yes | no |
| `view-reports`, `export-reports` | yes | no |
| `manage-staff` (staff accounts) | yes | no |
| `change-own-password` | yes | yes |
| `close-own-cash` (see and close their own drawer, open their own closings) | yes | yes |
| `view-cash-closing` (one closing: admins, or the drawer's owner) | yes | own only |
| `view-cash-closings` (all drawers and closings) | yes | no |
| `close-cash-for-others` | yes | no |
| `approve-cash-closing` (approve, add a correction) | yes | no |

Every ability also requires an active account: a deactivated account has none.

Adding members is admin-only (owner's decision). Freeze/unfreeze is admin-only because it moves a subscription's end date outside the normal pay/renew flow. The dashboard hides buttons and forms the user may not use (`@can`), and the routes enforce the same abilities (`can:` middleware), returning an Arabic 403 page.

**Creating accounts.**
- Admins create accounts on the staff page (see [Staff accounts](#10-staff-accounts-and-passwords)).
- `php artisan staff:create <email> --role=admin|cashier [--name=...]` asks for the password twice (min 10 characters) and stores it hashed. The person running it chooses their own password, so no change is forced at first sign-in.
- **First admin in production:** `php artisan staff:create <email> --role=admin` is the recommended way (the password is typed, never stored in `.env`).
- `php artisan db:seed` runs `StaffSeeder`, which creates one admin from `ADMIN_EMAIL` / `ADMIN_PASSWORD` / `ADMIN_NAME` in `.env` if they are set (read through `config('auth.initial_admin')`). No default password is ever created. An invalid email or a password shorter than `StaffService::MIN_PASSWORD_LENGTH` (10) is refused with the reason and no account is created; an existing account with that email is left as it is. The admin it creates must change the password at first sign-in (`must_change_password`), because it was kept in a plain file: remove `ADMIN_PASSWORD` from `.env` once the account exists.

**Login rules.** Email and password, optional "remember me". Wrong email and wrong password give the same Arabic message. A deactivated account is refused; only someone who typed its correct password sees "تم تعطيل هذا الحساب. تواصل مع المدير." After 5 failed attempts for the same email and IP, login is locked for 60 seconds. The session ID is regenerated on login, and the session is invalidated on logout. Every signed-in route runs `auth`, `auth.session` (Laravel's `AuthenticateSession`: the session ends when the account's password changes), `active` (signs out a deactivated account on its next request) and `password.changed` (see section 10).

**Files.**
- `routes/web.php`, `bootstrap/app.php` (guest/auth redirects, exception rendering)
- `app/Http/Controllers/Auth/LoginController.php`, `resources/views/auth/login.blade.php`
- `app/Providers/AppServiceProvider.php` (Gates and the `staff-writes` rate limiter)
- `app/Models/User.php` (`ROLE_ADMIN`, `ROLE_CASHIER`, `isAdmin()`, `roleLabel()`)
- `app/Console/Commands/CreateStaffUser.php`, `database/seeders/StaffSeeder.php`
- `database/migrations/2026_12_10_000001_add_role_to_users_table.php`
- `tests/Feature/Auth/*`, `tests/Feature/Http/AccessControlTest.php`

**Data.** `users.role` enum `admin | cashier` (default `cashier`). `role` is not mass-assignable.

## 1. Dashboard

**Description.** A single page with the logged-in user's name, role and a logout button; the "add member" and "create subscription" forms; a members table with unpaid dues; a subscriptions table with renew/freeze/unfreeze buttons; and a payments table with a "record payment" form for each unpaid row. Success and error messages are shown at the top. Each table is paginated (15 rows per page, newest first), with its own page parameter (`members_page`, `subscriptions_page`, `payments_page`) so paging one table keeps the others where they are.

**Route.** `GET /` (`dashboard`)

**Files.**
- `app/Http/Controllers/DashboardController.php` (`index`)
- `resources/views/dashboard.blade.php`, `resources/views/partials/pagination.blade.php`
- `tests/Feature/DashboardTest.php`

**Notes.**
- **Summary cards** (not paginated): member count, active subscriptions (with frozen and pending counts out of the total), unpaid invoices (count and amount) and paid payments (count and amount, labelled "إجمالي الدفعات المسددة قبل الاستردادات": the same calculation as before, refunds are not subtracted). Admins also see "صافي الإيراد" = that paid total − the total of all refunds, computed in whole cents (it can be negative), with a link to the financial reports; cashiers don't see it, and the refunds query only runs for admins. They come from SQL aggregates: `COUNT(*)` grouped by subscription status, and `COUNT(*), SUM(amount)` grouped by payment status. The member count reuses the members paginator's count. `refunded` payments aren't counted in either amount. Both roles see the cards. Amounts are shown with 2 decimals; on SQLite, `SUM` of a decimal column is calculated in floating point and rounded to 2 decimals.
- **Pagination** happens in the database (`LIMIT 15 OFFSET …` plus one `COUNT` per table). Links show Previous/Next, numbered pages around the current one, and the first and last page. Each link keeps the other tables' page numbers (`withQueryString`). The dashboard has no search or filter itself: member search is its own page, `/members` (section 13), linked from the top bar and above the members table; each member's name links to their details page.
- **No N+1 queries:** the unpaid total per member is computed in the members query (`withSum(... as unpaid_amount)`, which follows the same rule as `Member::unpaidAmount()`). Subscriptions eager-load `member:id,name`, `plan:id,name,max_freeze_days` and `cancelledBy:id,name`, and payments eager-load `member:id,name`, `subscription:id,status`, `cancelledBy:id,name` `refunds.refundedBy:id,name` and `refunds.refundedFrom:id,name`. `@can` checks in the rows don't run queries.
- **Query count:** the dashboard runs at most 22 queries for cashiers and 24 for admins (the refunds total and the list of active staff for the refund form's "from whose drawer" field; the refund drawer eager load adds 1 for both roles when the page shows refunds; before phase 7 it was 21 and 22) whatever the number of rows; the 3 eager loads of who created a subscription, issued an invoice and recorded its payment only run when the page shows records that have them (13 before cancellations and refunds added 5 eager loads) (measured with 10, 50 and 200 members, each with 1 subscription and 2 payments). Before #6 it loaded every row and ran 2 extra queries per member: 32, 112 and 412 queries for 10, 50 and 200 members. `DashboardTest::test_query_count_does_not_grow_with_the_number_of_rows` checks the count stays the same (and ≤ 24) when going from 3 to 43 members, each with refunds and a cancelled subscription and invoice.
- The "create subscription" member list still loads every member (only `id`, `name` and `phone`, in one query), and only for users who can see that form. It was left as it is in phase 8 (owner's decision); the member search page doesn't replace it.
- Buttons are shown by permission and by status: "freeze" only for `active` subscriptions, "unfreeze" only for `frozen` ones, and the payment form only for `unpaid` payments.

## 2. Member management

**Description.** Admins add, edit and delete members. Admins and cashiers can deactivate and reactivate them. Members are listed on the dashboard with their status and total unpaid dues. In each member row, admins get an "تعديل" toggle that opens an inline edit form and a "حذف" button; both roles get "تعطيل"/"تفعيل". Deactivating and deleting ask for a browser confirmation first. Buttons a user may not use are not rendered, and the routes enforce the same rules (403).

**Why edit is admin-only.** Adding members was made admin-only by the owner's decision. Editing a member's name or phone is the same kind of change, so it follows the same rule. Deactivate/reactivate is open to cashiers, as the owner asked.

**Routes.** `POST /members` (`members.store`), `PUT /members/{member}` (`members.update`), `POST /members/{member}/status` (`members.status`), `DELETE /members/{member}` (`members.destroy`), `GET /members` (`members.index`, redirects to the dashboard)

**Files.**
- `app/Http/Controllers/MemberController.php`
- `app/Services/MemberService.php` (`updateMember`, `setStatus`, `deleteMember`)
- `app/Services/Concerns/LocksMembers.php` (`lockMember`, shared with `SubscriptionService`)
- `app/Models/Member.php` (`SoftDeletes`, `isActive()`, `statusLabel()`, `subscriptions()`, `payments()`, `hasUnpaidDues()`, `unpaidAmount()`)
- `database/migrations/2026_12_09_163519_create_members_table.php`, `database/migrations/2026_12_10_000003_add_soft_deletes_to_members_table.php`
- `database/factories/MemberFactory.php`
- `tests/Feature/Http/MemberManagementTest.php`, `tests/Unit/MemberStatusTest.php`

**Validation.** `name` required, max 255; `phone` required, max 30, unique; `email` optional, valid email, unique. On edit, the member's own phone and email are allowed. The unique checks also count soft-deleted members, the same as the database's unique indexes, so a deleted member's phone can't be reused. Editing never changes `status`, subscriptions or payments.

**Activate / deactivate.**
- `status` is `active` or `inactive`. Setting the status it already has is refused with a message.
- Deactivating changes only `members.status`. Subscriptions, invoices and payments are not touched.
- A deactivated member can't get a new subscription or a renewal (`SubscriptionService` refuses, and the "create subscription" list only shows active members). Their running subscriptions continue until they end, their record stays visible, and their existing invoices can still be paid.

**Delete.**
- Members are soft deleted (`deleted_at`). The UI never calls `forceDelete`. A deleted member disappears from the members list, the member count and the "create subscription" list, their routes return 404, and they can't get a new subscription or renewal.
- Refused while the member has an `active`, `frozen` or `pending` subscription, or any `unpaid` invoice. The check is in `MemberService`, not only in the UI.
- A member with only completed history (expired or cancelled subscriptions, paid or refunded payments) can be deleted. Their subscriptions and payments stay as they are and still appear in the subscriptions and payments tables, with the member's name and a "محذوف" badge (`member()` on `Payment` and `Subscription` uses `withTrashed()`).

**Concurrency.** Edit, status change and delete run in a transaction that first locks the member row with the same `lockMember` helper as create/renew (including the SQLite no-op write). The delete checks run on the locked row, so a subscription or invoice created at the same moment can't slip in between the check and the delete, and a create that runs after a deactivation sees the new status.

**Data.** `members`: `name`, `phone` (unique), `email` (nullable, unique), `status` enum `active | inactive` (default `active`), `deleted_at` (nullable).

**Data protection policy.**
- Deleting a member in the app is always a soft delete. There is no route, button, command or code path that permanently deletes a member, subscription, invoice or payment. The only `DELETE` route is `members.destroy`.
- `Member` stops `forceDelete()` (`forceDeleting` event), and `Subscription` and `Payment` stop `delete()` (`App\Models\Concerns\PreventsDeletion`). These throw a `LogicException`, which the user sees as the generic error message. They cover Eloquent model calls, not raw query-builder deletes; the foreign keys below cover those.
- In the database, every foreign key from financial records is `ON DELETE RESTRICT` (migration `2026_12_10_000004_restrict_deletes_on_financial_foreign_keys.php`):

  | Foreign key | Before | Now |
  | --- | --- | --- |
  | `subscriptions.member_id` → `members` | CASCADE | RESTRICT |
  | `payments.member_id` → `members` | CASCADE | RESTRICT |
  | `payments.subscription_id` → `subscriptions` | SET NULL | RESTRICT |
  | `subscriptions.plan_id` → `plans` | RESTRICT | RESTRICT (unchanged) |

  So no delete of a member or subscription can remove or unlink a financial row. (With the triggers below, these deletes are refused even earlier; the foreign keys remain as a second guard.)
- Deleted members' history stays visible: their subscriptions and payments remain in the dashboard tables with a "محذوف" badge. A deleted member's phone and email stay reserved.
- Database triggers refuse every `DELETE` on `members`, `subscriptions` and `payments`, even from SQL run outside Laravel (migration `2026_12_10_000005_prevent_deletes_on_permanent_tables.php`). Soft deleting a member is an `UPDATE` of `deleted_at`, so it still works, and so do all inserts and updates (create, renew, pay, freeze, edit, deactivate, expire). The error says, for example, "Rows in payments are kept permanently and cannot be deleted (use soft delete for members)." In the app, a refused delete would show the generic error message.

  | Database | Triggers | Error |
  | --- | --- | --- |
  | SQLite | `prevent_delete_<table>`: `BEFORE DELETE ... SELECT RAISE(ABORT, ...)` | constraint error (code 19) with the message |
  | PostgreSQL | `prevent_delete_<table>` (`BEFORE DELETE`, per statement) and `prevent_truncate_<table>` (`BEFORE TRUNCATE`), both calling the function `prevent_permanent_delete()` | `restrict_violation` (SQLSTATE 23001) with the message |
  | MySQL | `prevent_delete_<table>`: `BEFORE DELETE ... FOR EACH ROW SIGNAL SQLSTATE '45000'` | SQLSTATE 45000 with the message |

  On PostgreSQL the trigger runs per statement, so even a `DELETE` that matches no row is refused.
- MySQL setup: with binary logging on (MySQL's default), only a user with `SUPER` can create triggers unless `log_bin_trust_function_creators = 1`. So before running `php artisan migrate` on MySQL, either set that variable (`SET GLOBAL log_bin_trust_function_creators = 1;` as an admin, or in the server config), or run the migrations as a privileged user. Without it the migration stops with error 1419 before creating any trigger, and nothing else changes; it can be run again after fixing. CI sets the variable for its MySQL service. PostgreSQL and SQLite need nothing extra (on PostgreSQL the migrating user must own the tables, as usual).
- Limits: MySQL has no `TRUNCATE` trigger. `TRUNCATE members` and `TRUNCATE subscriptions` are still refused there because other tables' foreign keys point at them, but `TRUNCATE payments` is not blocked on MySQL. `DROP TABLE` isn't a delete and isn't blocked on any database (that needs database permissions: give the app's database user no `DROP`/`TRUNCATE` rights in production). A database administrator can also drop the triggers. Running `php artisan migrate:rollback` past this migration removes the triggers (it doesn't touch data).
- `migrate:fresh` and the test suite's `RefreshDatabase` still work: they drop and recreate tables, and test transactions are rolled back, which isn't a `DELETE`.

**How the migration keeps data safe.** It changes constraints only; no row is inserted, updated or deleted, and `down()` restores the previous rules the same way.
- PostgreSQL / MySQL: each foreign key is dropped and re-added under the same name.
- SQLite can't alter a foreign key, so the two tables are rebuilt with SQLite's documented procedure: the original `CREATE TABLE` text is copied with only the `on delete` words replaced (each must match exactly once, or nothing changes), rows are copied, the old table is dropped and the copy renamed, the same indexes and triggers are recreated from their saved SQL, and the AUTOINCREMENT counter is kept. Laravel's own `Schema::table()` rebuild was not used because it drops the enum `CHECK` constraints. Foreign keys are switched off first, outside any transaction (`$withinTransaction = false`), because SQLite ignores that switch inside a transaction and, with foreign keys on, dropping `subscriptions` would run the old `SET NULL` rule and clear every `payments.subscription_id` (checked: 32 of 32 links were lost in that case). The rebuild then runs in one transaction and is rolled back unless row counts match and `PRAGMA foreign_key_check` is empty.
- Checked with real data (34 members, 32 subscriptions, 62 payments, including a soft-deleted member) on a SQLite file and on PostgreSQL 16: after `up()`, after `down()` and after `up()` again, every row, column, index and CHECK constraint was identical, and only the delete rules changed. `RestrictDeletesMigrationTest` repeats this on every database CI runs (SQLite, PostgreSQL 16, MySQL 8.4).

## 3. Plans

**Description.** Plans define the name, optional description, price, duration in days, and how many freeze days a subscription may use, plus whether the plan is active. The dashboard has a "الباقات" table. Admins see every plan, with inactive ones greyed out and marked "معطّلة", and get an "إضافة باقة جديدة" form plus "تعديل" (inline form), "تعطيل"/"تفعيل" and "حذف" in each row. Cashiers see only active plans and no management controls; they use active plans in the "create subscription" form. Deactivating and deleting ask for confirmation.

**Routes.** `POST /plans` (`plans.store`), `PUT /plans/{plan}` (`plans.update`), `POST /plans/{plan}/status` (`plans.status`), `DELETE /plans/{plan}` (`plans.destroy`). All need the admin-only `manage-plans` ability (403 for cashiers, login redirect for guests), CSRF and the `staff-writes` rate limit.

**Files.**
- `app/Http/Controllers/PlanController.php` (validation with Arabic messages)
- `app/Services/PlanService.php` (`createPlan`, `updatePlan`, `setActive`, `deletePlan`)
- `app/Models/Plan.php` (`statusLabel()`, delete guard)
- `app/Services/SubscriptionService.php` (`createSubscription` refuses inactive plans)
- `database/migrations/2026_12_09_163526_create_plans_table.php`, `database/migrations/2026_12_10_000006_add_description_to_plans_table.php`
- `database/factories/PlanFactory.php`, `database/seeders/WorkspaceSeeder.php`
- `tests/Feature/Http/PlanManagementTest.php`

**Validation (add and edit).** `name` required, max 255; `description` optional, max 1000; `price` required, number, greater than 0, at most 2 decimals, at most 99,999,999.99 (the `decimal(10,2)` column); `duration_days` required whole number 1 to 3650; `max_freeze_days` required whole number 0 to 365 and not more than `duration_days`. Every message is in Arabic. Editing never changes `is_active`.

**Editing.** Changes only the plan row (locked in a transaction). Existing subscriptions keep their dates and status, and every payment keeps the amount it was created with. New subscriptions and new invoices use the plan's current price and duration. Each invoice keeps the duration it was created with (`payments.duration_days`, see [Record a payment](#7-record-a-payment)), so changing a plan's duration never changes what an unpaid invoice grants: an invoice created at 30 days still grants 30 days when it is paid after the plan was changed to 60, and invoices created after the change grant 60. The freeze allowance is still read from the plan when a subscription is frozen or unfrozen.

**Activate / deactivate.** An inactive plan is not offered in the "create subscription" form, and `createSubscription` re-reads the plan inside its transaction (shared lock) and refuses an inactive one with "هذه الباقة معطّلة ولا يمكن الاشتراك فيها.", so a stale or forged form doesn't work. Deactivating changes no subscription or payment. Subscriptions already on the plan keep working under the existing rules: their invoices can be paid, and they can be renewed, frozen, unfrozen and expire as before.

**Delete.**
- A plan that any subscription points at, whatever its status (including expired and cancelled), can't be deleted. The admin gets "لا يمكن حذف هذه الباقة لأنها مرتبطة باشتراكات (حتى المنتهية أو الملغاة). يمكنك تعطيلها بدلاً من حذفها." and should deactivate it instead.
- A plan that was never used by any subscription can be deleted. It has no history, so this loses nothing. Payments don't reference plans.
- Protection layers: `PlanService::deletePlan` locks the plan row and checks for subscriptions on the locked row (and `createSubscription` takes a shared lock on the plan, so a subscription can't be added between the check and the delete); `Plan`'s `deleting` event refuses any plan that has subscriptions; and the database foreign key `subscriptions.plan_id` is `ON DELETE RESTRICT`. Nothing cascades.
- Plans have no delete trigger, because deleting unused plans is allowed. The `members`, `subscriptions` and `payments` triggers are unchanged.

**Data.** `plans`: `name`, `description` (text, nullable), `price` decimal(10,2), `duration_days`, `max_freeze_days` (default 7), `is_active` (default true).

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
- `member_id` and `plan_id` required and must exist; `pay_now` optional boolean; `payment_method` optional, one of `cash | card | transfer`; `idempotency_key` optional string (the form sends a fresh UUID each time it is shown).
- Refused if the member has any `unpaid` payment (the message shows the unpaid amount).
- Refused if "pay now" is chosen without a payment method.
- Runs in one DB transaction: lock the member row, then check unpaid dues on the locked state, then create the subscription and its invoice. Two simultaneous requests for the same member are handled one after the other, so the second one sees the first one's invoice and is refused (verified with parallel processes on SQLite, PostgreSQL and MySQL/MariaDB; see [Concurrency and database support](#concurrency-and-database-support)).
- Refused with "تمت معالجة هذا الطلب مسبقاً." if a payment with the same `idempotency_key` already exists (double click or browser resubmit). The key is stored on the created payment, and `payments.idempotency_key` has a unique index, so even two requests that race past the check cannot both be saved. A failed attempt is rolled back and does not use up the key.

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
- Runs in a DB transaction that locks the member row and then the subscription row, and checks the status of the locked row (not the possibly stale one from the page). The unpaid-dues check then stops a second renewal invoice, and the same `idempotency_key` rule as creation applies.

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
- `pending` subscription: starts today, ends after the invoice's duration, becomes `active`.
- `active` subscription with a future `ends_at`: extended from the current `ends_at`.
- `active` with a past `ends_at`, or `expired`: restarts from today, becomes `active`.
- `frozen`: the payment is refused with "لا يمكن تسديد هذه الفاتورة لأن الاشتراك مجمّد. يجب فك تجميد الاشتراك أولاً ثم تسجيل الدفع." (English: "This invoice can't be paid while its subscription is frozen. Unfreeze the subscription first, then record the payment."). Nothing is written: the invoice stays `unpaid` and the subscription keeps its status and dates. Once the subscription is unfrozen the invoice can be paid as usual. The dashboard shows "الاشتراك مجمّد: لا يمكن تسديد هذه الفاتورة قبل فك التجميد." instead of the pay form (the invoice can still be cancelled).
- Only `unpaid` invoices can be paid: a `paid` one is refused with "هذه الدفعة مسددة بالفعل.", a `cancelled` one with "هذه الفاتورة ملغاة ولا يمكن تسديدها.". Cancelling a subscription cancels its unpaid invoices, so a cancelled subscription can't be paid for.

**Route.** `POST /payments/{payment}/pay` (`payments.pay`)

**Files.**
- `app/Http/Controllers/PaymentController.php` (`pay`)
- `app/Services/SubscriptionService.php` (`recordPayment`)
- `app/Models/Payment.php`
- `database/migrations/2026_12_09_163538_create_payments_table.php`
- `database/factories/PaymentFactory.php`

**Validation and rules.**
- `payment_method` required, one of `cash | card | transfer`.
- Runs in a transaction that locks the member, the payment (`LocksPayments::lockPayment`, with the same SQLite no-op write as `lockMember`) and then the subscription, before the payment is written; a `frozen` subscription is refused at that point.
- Refused if the payment is already `paid`, so double-submits cannot pay twice.
- The number of days granted is the invoice's own `duration_days`, never the plan's current duration. It is copied from the plan when the invoice is created (by `createSubscription` and `requestRenewal`, which read the plan inside their transaction with a shared lock), it is not a form field, and the `Payment` model refuses to change it once set. An invoice for a subscription without a duration is refused with the generic error message and nothing is written, rather than guessing a duration.

**Invoices created before this column existed.** Migration `2026_12_10_000007_add_duration_days_to_payments_table.php` gives each existing *unpaid* invoice of a subscription its plan's current duration (owner's decision). Plans could not be edited before that release, so that is the duration the invoice was created with. Paid and refunded invoices, invoices with no subscription, subscriptions, plans and timestamps are not changed. Before changing anything the migration checks the evidence in the data: a pending subscription's dates were set from the plan's duration when its unpaid invoice was created, so if any of them no longer matches its plan's duration (a plan changed directly in the database), the migration stops before adding the column, names the invoice ids, and changes nothing. Their duration then has to be decided by hand. `down()` only drops the column.

**Data.** `payments`: `member_id`, `subscription_id` (nullable; subscriptions are never deleted), `amount` decimal(10,2), `status` enum `unpaid | paid | refunded | cancelled`, `payment_method` enum `cash | card | transfer` (nullable), `paid_at`, `notes`, `idempotency_key` (nullable, unique), `duration_days` (days the invoice grants when paid; fixed at creation, null for invoices with no subscription and for paid invoices older than the column), `cancelled_at`, `cancelled_by` (users, RESTRICT), `cancellation_reason`. Indexed on `(member_id, status)`.

**Notes.** Payments are entered manually by staff (admin or cashier); there is no online payment gateway. Payment rows are the financial history, so status changes should go through `recordPayment` or `CancellationService`. The `refunded` status exists in the schema but nothing in the code sets it: refunds are separate rows (see [Refunds](#7d-refunds)), and a refunded payment stays `paid`.

## 7b. Cancel an unpaid invoice

**Description.** Admins and cashiers can cancel an invoice that is still `unpaid`, for example a renewal the member changed their mind about. In the payments table, unpaid rows have an "إلغاء الفاتورة" form that asks for a reason and a confirmation. A cancelled invoice shows "ملغاة في <date and time> بواسطة <user>" and the reason.

**Route.** `POST /payments/{payment}/cancel` (`payments.cancel`), ability `cancel-invoice`.

**Files.** `app/Services/CancellationService.php` (`cancelInvoice`), `app/Http/Controllers/PaymentController.php` (`cancel`), `app/Http/Requests/CancellationReason.php`, migration `2026_12_10_000008_add_cancellation_to_payments_and_subscriptions.php`, `tests/Feature/Http/InvoiceCancellationTest.php`.

**Rules.**
- `reason` required, text, at most 500 characters (Arabic messages). Who cancelled is always the logged-in user and the time is the server's; other request fields are ignored.
- Only `unpaid` invoices: a paid invoice is refused with "لا يمكن إلغاء فاتورة مدفوعة.", an already cancelled one with "هذه الفاتورة ملغاة بالفعل.".
- Nothing is deleted. The invoice keeps its amount, notes and `duration_days`; only `status` becomes `cancelled` and `cancelled_at`, `cancelled_by`, `cancellation_reason` are filled.
- A cancelled invoice is not an unpaid due (`hasUnpaidDues` and the dashboard totals count `unpaid` only), so the member can subscribe and renew again, and can be deleted if nothing else blocks it. It can't be paid afterwards.
- If the invoice belongs to a `pending` subscription, that subscription can no longer start, so it is cancelled with it, with the same user, time and reason (owner's decision, also when a cashier cancels). An invoice of an active, frozen or expired subscription leaves the subscription as it is.
- Runs in one transaction that locks the member (same `lockMember` as create/renew), then the invoice, then its subscription, and checks the status on the locked rows. Paying and cancelling the same invoice at the same moment can't both succeed: whichever gets the lock second sees the other's result (verified with parallel processes).

## 7c. Cancel a subscription

**Description.** Admins can cancel an `active`, `frozen` or `pending` subscription with a reason ("إلغاء الاشتراك" in the subscriptions table, with a confirmation). It takes effect at once. A cancelled subscription shows who cancelled it, when and why, and has no renew or cancel button.

**Route.** `POST /subscriptions/{subscription}/cancel` (`subscriptions.cancel`), ability `cancel-subscription` (admin only; cashiers get 403 and don't see the form).

**Files.** `app/Services/CancellationService.php` (`cancelSubscription`), `app/Http/Controllers/SubscriptionController.php` (`cancel`), `tests/Feature/Http/SubscriptionCancellationTest.php`.

**Rules.**
- `reason` required, at most 500 characters; who and when come from the logged-in user and the server.
- The status becomes `cancelled` right away and `cancelled_at`, `cancelled_by`, `cancellation_reason` are filled. `starts_at`, `ends_at`, `frozen_at`, `frozen_days_used`, the plan and `created_at` are not changed: they stay the record of the period that was sold, and reports can use `cancelled_at` for when it actually stopped.
- A cancelled subscription is not counted as active, can't be renewed ("لا يمكن طلب تجديد لاشتراك مجمد أو ملغى."), frozen or unfrozen, and the expiry command leaves it alone.
- Every `unpaid` invoice of the subscription (the first invoice of a pending one, or an unpaid renewal) is cancelled with it, with the same user, time and reason (owner's decision). Paid payments are never changed and no refund is created; refunds are a separate admin action.
- Refused for a subscription that is already cancelled ("هذا الاشتراك ملغى بالفعل.") or expired ("لا يمكن إلغاء اشتراك منتهٍ.").
- One transaction: lock the member, then the subscription's unpaid invoices, then the subscription. A payment recorded at the same moment either finishes first (then it stays paid and is not cancelled) or waits and is refused.

**Data.** `subscriptions`: `cancelled_at`, `cancelled_by` (users, RESTRICT), `cancellation_reason` (all nullable). The `cancelled` status already existed.

## 7d. Refunds

**Description.** Admins can refund all or part of a `paid` payment ("استرداد" in the payments table: amount, reason, the staff member whose cash drawer the money leaves, the refund method, confirmation). Each refund is its own permanent row in `refunds`; the payment itself is never changed and stays `paid`. The payments table shows the total refunded and each refund with its amount, time, user, drawer, method and reason (old refunds without a drawer or method show "الصندوق والوسيلة: غير مسجّلين (استرداد قديم)").

**Route.** `POST /payments/{payment}/refunds` (`payments.refunds.store`), ability `refund-payment` (admin only).

**Files.** `app/Services/RefundService.php`, `app/Http/Controllers/RefundController.php`, `app/Models/Refund.php`, `database/factories/RefundFactory.php`, migration `2026_12_10_000009_create_refunds_table.php`, `tests/Feature/Http/RefundTest.php`.

**Rules.**
- `amount` required, number, more than 0, at most 2 decimals; `reason` required, at most 500 characters; Arabic messages. The admin enters the amount by hand. Who refunded is the logged-in user and the time is the server's.
- Only `paid` payments ("لا يمكن استرداد دفعة غير مسددة." for unpaid or cancelled invoices).
- Several partial refunds are allowed, but the total of a payment's refunds can never exceed its amount. A refund above what's left is refused and the message shows the remaining amount. Amounts are compared in whole cents.
- A refund doesn't cancel the subscription or change the payment.
- The form sends an `idempotency_key` (unique on `refunds`), so a double submit records one refund.
- **Drawer and method (phase 7).** `refunded_by` is always the signed-in admin who carries out the refund (never request input). `refunded_from_user_id` is the staff member whose cash drawer the money leaves (owner's decision 3), and `refund_method` (`cash | card | transfer`) is how it was paid back (decision 4). Both are required for every new refund: the form asks for them (defaults: the payment's `paid_by` if that account is active, else the signed-in admin; the payment's own method), the controller validates them (Arabic messages "يجب اختيار الموظف الذي خرج المبلغ من صندوقه." and "يجب اختيار وسيلة الاسترداد."), and `RefundService::refund` checks again inside the transaction, after locking the payment, that the drawer owner exists, is active and is admin or cashier, holding a shared lock on both user rows (in id order) so a deactivation can't slip in between ("الموظف المحدد كمصدر للمبلغ غير موجود أو حسابه معطّل."). The refunding admin is re-read on the same locked rows: if the account was deactivated or demoted after the request was authorised, the refund is refused ("لم تعد تملك صلاحية استرداد الدفعات."). Old refunds keep `NULL` in both columns and are never modified.
- One transaction: lock the payment (with the SQLite no-op write), then sum its refunds and check the limit. 8 parallel refunds of 30.00 on a 100.00 payment record exactly 3 (tested on SQLite, PostgreSQL and MySQL).
- Refunds are permanent: the model refuses update and delete, both foreign keys are RESTRICT, and a `prevent_delete_refunds` trigger (plus `prevent_truncate_refunds` on PostgreSQL) refuses `DELETE` from any SQL.

**Data.** `refunds`: `payment_id` (payments, RESTRICT), `amount` decimal(10,2), `reason`, `refunded_by` (users, RESTRICT), `refunded_at`, `idempotency_key` (nullable, unique), `refunded_from_user_id` (users, RESTRICT, nullable) and `refund_method` (nullable enum `cash | card | transfer`), the last two from migration `000012`, timestamps. Indexed on `(payment_id, refunded_at)`.

**Migrations.** `000008` adds the cancellation columns and the `cancelled` payment status, and `000009` creates `refunds`. Both only add: no existing row is changed. On SQLite, `000008` adds the columns with `ALTER TABLE ADD COLUMN` and rebuilds `payments` with SQLite's documented procedure to widen the status CHECK (keeping the original CREATE TABLE text, indexes, triggers and AUTOINCREMENT counter), like `000004`. Rolling them back is refused, and changes nothing, once any invoice or subscription has been cancelled or any refund recorded, because that would erase financial history (in the `testing` environment the throwaway databases are still rolled back).

## 7a. Automatic subscription expiry

**Description.** The `subscriptions:expire` command moves `active` subscriptions whose end date has passed to `expired`. The member keeps access for the whole `ends_at` day (owner's decision), so a subscription becomes `expired` on the day after `ends_at`, never on or before it.

**Command.** `php artisan subscriptions:expire` (prints `Expired subscriptions: N`). It also accepts Laravel's `--isolated` option.

**Schedule.** `routes/console.php` runs it every hour with `withoutOverlapping()` and `onOneServer()`. Hourly, not daily, so a run missed while the server was down is caught up within the hour. The scheduler itself must be started:
- Production (Linux cron): `* * * * * cd /path/to/app && php artisan schedule:run >> /dev/null 2>&1`
- Windows: a Task Scheduler task that runs `php artisan schedule:run` every minute.
- Local development: `php artisan schedule:work`.

**Files.**
- `app/Services/SubscriptionService.php` (`expireEndedSubscriptions`)
- `app/Console/Commands/ExpireSubscriptions.php`
- `routes/console.php`
- `tests/Feature/Console/ExpireSubscriptionsTest.php`

**Rules.**
- Only `active` subscriptions with `ends_at` before today are changed. `pending`, `frozen`, `cancelled` and already `expired` ones are left alone. Frozen subscriptions are skipped because unfreezing moves their end date.
- Only `status` (and `updated_at`) changes. Dates, payments and invoices are untouched.
- It is a single conditional `UPDATE ... WHERE status = 'active' AND ends_at < today`, so it is atomic and idempotent: running it twice, or two runs at once, changes nothing more. The condition is checked again as each row is written, so a subscription that `recordPayment` is extending at the same moment (it holds that row's lock) is not expired by mistake. On SQLite the `UPDATE` takes the database write lock like every other write.
- `withoutOverlapping()` and `onOneServer()` use cache locks (`CACHE_STORE=database` by default).
- Paying a renewal invoice for an expired subscription restarts it from today (unchanged rule in `recordPayment`).
- When something expires, one `info` log line records the count only (no member data).
- "Today" is the local business day in Palestine (`App\Support\BusinessDay`, `config('app.business_timezone')`, `Asia/Hebron`; see [Business day and time zone](#business-day-and-time-zone)). A subscription expires from local midnight after `ends_at` (the first hourly run at or after it), on daylight saving days too. Storage stays UTC.

## 8. Demo data (seeder)

**Description.** Creates the first admin if `ADMIN_EMAIL` / `ADMIN_PASSWORD` are set (`StaffSeeder`), then, **in the `local` and `testing` environments only**, seeds three plans and sample members: one with an active, paid monthly subscription, one with an expired subscription and an unpaid invoice (a debtor), and one with no subscription.

**Command.** `php artisan migrate --seed` (or `php artisan db:seed`)

**Environments.** Demo members, subscriptions and invoices are permanent financial records (they can never be deleted), and the demo plans are matched by duration, so they would overwrite real plans. In any other environment (`production`, `staging`, ...) `DatabaseSeeder` creates only the admin and prints "Demo data (WorkspaceSeeder) skipped", and `WorkspaceSeeder` run directly (`db:seed --class=WorkspaceSeeder`, also with `--force` or through `migrate --seed --seeder=...`) fails with an error before writing anything. `db:seed` is not a way to add demo data in production.

**Files.**
- `database/seeders/DatabaseSeeder.php` (calls `StaffSeeder`, then `WorkspaceSeeder` in `local`/`testing` only)
- `database/seeders/StaffSeeder.php`
- `database/seeders/WorkspaceSeeder.php` (uses `updateOrCreate`, so it can be re-run; `ENVIRONMENTS` / `allowedIn()`)

## 9. Financial reports

**Description.** A separate Arabic RTL page for admins (`/reports`, linked from the dashboard's top bar and net revenue card) with daily, monthly or yearly reports over an optional from/to date range, and a CSV download of the same report. Read only: there is no route that changes data.

**Routes.** `GET /reports` (`reports.index`, ability `view-reports`) and `GET /reports/export` (`reports.export`, ability `export-reports`). Both abilities are admin only and are checked by the routes, so a cashier gets 403 even with a direct link; guests are sent to login. Other HTTP methods get 405.

**Files.** `app/Services/FinancialReportService.php`, `app/Http/Controllers/ReportController.php`, `app/Support/Money.php`, `resources/views/reports.blade.php`, migration `2026_12_10_000010_add_report_indexes.php`, `config/app.php` (`report_timezone`), tests in `tests/Feature/Reports/`.

**What the page shows.** For the range: paid total, refunds total, net (paid − refunds, may be negative), unpaid now (every unpaid invoice, whatever its date), unpaid issued in the range (invoices created in the range that are still unpaid), cancelled invoices (count and amount by cancellation date); one row per day, month or year (empty periods included) with a total row; and paid/refunded/net by plan and by payment method. No member names or phone numbers are shown or exported.

**Rules (owner's decisions).**
- Revenue counts on the payment's `paid_at` (cash basis).
- A refund counts on its own `refunded_at`, so a refund of an earlier payment lowers the net of the period it was made in. It is attributed to the original payment's plan (through its subscription) and payment method.
- Cancelled invoices are listed apart by `cancelled_at`; they are never revenue and never unpaid.
- Plan names are the plans' current names. Renaming a plan changes the name shown in old reports, not the amounts (noted on the page and in the CSV). Payments without a subscription are grouped as "بدون باقة".
- Anomalies are left out of every figure, counted, and shown in a warning with their reasons: payments with the legacy status `refunded`, `paid` payments with no `paid_at`, and refunds of such payments. These rows are never modified.

**Time zone and periods.** Data stays stored in UTC (`app.timezone` is unchanged). Report days, months and years are local business days (`App\Support\BusinessDay`, `config('app.business_timezone')`, `Asia/Hebron` by default, env `APP_BUSINESS_TIMEZONE`), including Palestine's daylight saving time. Each local date's start is converted to UTC with Carbon (no fixed offset), and the range is half-open: `[start of the first local day, start of the local day after the last)`. In SQL the rows are grouped by UTC hour (`strftime` / `to_char` / `DATE_FORMAT`) and PHP adds each hour to its local day, month or year. Palestine's offsets are whole hours (so are Cairo's), so each UTC hour lies in exactly one local day. In Palestine in 2026, 28 March has 23 hours (UTC 03-27 22:00 to 03-28 21:00) and 24 October has 25 hours (UTC 10-23 21:00 to 10-24 22:00). Both are tested, as are Cairo's DST days (24 April, which starts at 01:00 local, and 29 October), and a whole-year test per zone compares every day with converting each row in PHP. The page names the zone ("بتوقيت فلسطين (Asia/Hebron)").

**Money.** Amounts are `decimal(10,2)`. SQLite stores those as floating point, so every sum is taken in SQL as whole cents: `SUM(CAST(ROUND(amount * 100) AS INTEGER|BIGINT|SIGNED))` (`Money::sumCentsSql`), and PHP only adds integers. Output uses `Money::format` (e.g. `-49.90`).

**No double counting, fixed query count.** Paid payments and refunds are summed in separate queries; refunds join their one payment only to check it is valid and to read its plan and method, so a payment with several refunds is counted once. The report runs 9 queries whatever the number of rows, plans or methods, and never loads rows to sum them in PHP.

**Range limits and validation.** `from`/`to` are `Y-m-d` (2000 to 2100), `type` is `day|month|year`. Defaults: daily = this month so far, monthly = this year so far, yearly = the last five calendar years. A daily report covers at most one year and a monthly or yearly report at most ten years; an end date before the start is refused. Errors are shown in Arabic on the reports page. When a month or year is cut by the range, only its days inside the range count (noted on the page).

**CSV.** Streamed (`StreamedResponse`), UTF-8 with a BOM, `text/csv; charset=UTF-8`, file name `financial-report-<type>-<from>-<to>.csv`. Sections: report header, periods with totals, unpaid, by plan, by method, excluded records. Formula injection: every text cell (plan names, labels) that starts with `=`, `+`, `-`, `@`, Tab or CR gets a leading `'` (`ReportController::csvText`). Money cells are plain decimal numbers and counts are integers, so they stay numeric (a negative net stays `-49.90`).

**Indexes (migration `000010`).** `payments(status, paid_at)`, `payments(status, cancelled_at)` and `refunds(refunded_at)`. Only `CREATE INDEX`/`DROP INDEX`: no row, column, constraint or trigger changes (checked on SQLite by comparing `sqlite_master`). SQLite and PostgreSQL use them for the report range filters (checked with EXPLAIN).

**Limits.** The anomaly counts cover all records, not only the range. On MySQL, `TIMESTAMP` values are read in the connection's time zone; the app writes UTC strings and reads them back in the same session time zone, so keep the MySQL session time zone fixed (UTC recommended). The dashboard's net revenue card is all-time and keeps the old paid-total rule (every `paid` row), so it can differ from a report's net when anomalies exist.

## 10. Staff accounts and passwords

**Description.** Admins manage staff accounts on `/staff` (linked as "الموظفون" in the top bar, admins only): a list with name, email, role and status (and, for a deactivated account, when and by whom), a form to add an account, and per row: edit name and role, set a new password, deactivate or reactivate. Every staff member can change their own password on `/account/password` ("كلمة المرور" in the top bar). Accounts are never deleted: there is no delete route, the `User` model refuses `delete()`, and every foreign key to `users` is `ON DELETE RESTRICT`.

**Files.** `app/Services/StaffService.php`, `app/Http/Controllers/StaffController.php`, `app/Http/Controllers/AccountPasswordController.php`, `app/Http/Middleware/EnsureAccountIsActive.php`, `app/Http/Middleware/EnsurePasswordIsChanged.php`, `resources/views/staff.blade.php`, `resources/views/account/password.blade.php`, `bootstrap/app.php` (middleware aliases), migration `2026_12_10_000011_add_staff_accounts_and_operation_actors.php`, tests in `tests/Feature/Staff/` and `tests/Feature/Database/StaffAccountsMigrationTest.php`.

**Permissions.** Every `/staff` route needs `manage-staff` (admin). Cashiers get 403 and guests are sent to login, and nothing changes. Who acts is always the signed-in admin; `role`, `is_active`, `must_change_password` and `deactivated_*` are not mass assignable, and request fields with those names are ignored. Email is set at creation and can't be edited from the page.

**Deactivating an account.**
- Sets `is_active = false`, `deactivated_at` (now) and `deactivated_by` (the admin).
- Signs the account out everywhere at once: its rows in the `sessions` table are deleted and its `remember_token` is replaced, so remember-me cookies stop working.
- A deactivated account can't sign in, and every signed-in route checks `is_active` on each request (the user is read from the database on every request), so a session or cookie that survived (another session driver, or a change made outside the app) is signed out on its next request. Every Gate ability also requires an active account.
- Reactivating sets `is_active = true` again. Old sessions are not restored; the staff member signs in again. `deactivated_at`/`deactivated_by` keep the last deactivation for the record.

**Protecting admins (in `StaffService`, inside a transaction).**
- An admin can't deactivate themselves or change their own role to cashier.
- The last active admin can't be deactivated or demoted.
- Before checking, the service locks, in id order, the acting admin, the target and every active admin (`SELECT ... FOR UPDATE` on PostgreSQL/MySQL; on SQLite a no-op `UPDATE` first takes the database write lock, like `lockMember`). It then re-checks on those locked rows that the actor is still an active admin. So when two admins deactivate or demote each other at the same moment, the second request waits, sees that its own admin has just lost the right, and is refused ("لم تعد تملك صلاحية إدارة الموظفين."). There is therefore always at least one active admin. The parallel tests check this on SQLite, PostgreSQL and MySQL, and fail on PostgreSQL if the row lock is removed.

**Passwords.**
- Minimum 10 characters, confirmed, and different from the current one, for a staff member's own change, for an admin-set password and for `staff:create`.
- Own change: requires the current password. Afterwards every session of the account is ended (sessions table rows deleted, `remember_token` replaced, and `auth.session` ends sessions kept elsewhere because the password hash changed). The current device is signed in again with a new session id.
- Admin sets a new password (no old password needed, nothing shown or stored in plain text): the account is signed out everywhere and `must_change_password` is set. A new account created by an admin also has `must_change_password` set.
- While `must_change_password` is set, every page except the password page and logout redirects to `/account/password`. Changing the password clears it.
- No password recovery by email in this phase (owner's decision).

## 11. Who performed each financial operation

**Columns** (migration `000011`, all nullable, foreign keys to `users` with `ON DELETE RESTRICT`):
- `subscriptions.created_by`: who created the subscription.
- `payments.created_by`: who issued the invoice (a new subscription's invoice, or a renewal invoice).
- `payments.paid_by`: who recorded the payment (at creation with "pay now", or later through "record payment").

Cancellations and refunds already record `cancelled_by` and `refunded_by` (phase 4).

**How they are set.** `SubscriptionService::createSubscription`, `requestRenewal` and `recordPayment` take the acting `User` as a required argument, and the controllers pass `$request->user()`, the account of the authenticated session. Nothing in the request is used: the columns are not mass assignable, and request fields such as `created_by` or `paid_by` are ignored. They are written in the same transaction as the operation. A renewal does not create a new subscription: it adds an invoice (with `created_by`) to the same subscription, and paying it extends that subscription; so the renewal's actors are the renewal invoice's `created_by` and `paid_by`, and the subscription's `created_by` stays the original creator. These are the only places that create subscriptions or invoices or mark invoices paid.

**Permanent.** Once set, `Subscription` and `Payment` refuse to change these columns (model guard). The ids stay on the records if the account is deactivated later, and the dashboard keeps showing the name.

**Old records.** Rows created before this release keep `NULL` (who did them was never recorded, and it isn't guessed). Paying an old unpaid invoice records `paid_by` only.

**Dashboard.** The subscriptions table shows "أنشأه" and the payments table "أصدرها" and "سجّل السداد", when known.

**Migration `000011`.** Additive: adds `is_active` (default true), `must_change_password` (default false), `deactivated_at` and `deactivated_by` to `users`, `created_by` to `subscriptions`, and `created_by` and `paid_by` to `payments`. Every existing account stays active with no forced change, existing rows keep `NULL` actors, and no existing column, CHECK constraint, foreign key, index, trigger or row value changes. On SQLite the columns are added with `ALTER TABLE ADD COLUMN ... REFERENCES` (no table rebuild). `down()` removes exactly those columns (on SQLite by rebuilding the three tables from their own CREATE text, like `000008`), and refuses, changing nothing, once any account was deactivated or must change its password, or any operation has a recorded actor (except in the `testing` environment).

## 12. Daily cash closing per staff member

**Description.** At the end of a working day each staff member closes their own cash drawer: they count the cash and enter it without seeing the expected amount (blind count), and the closing records, per payment method, what they collected and what was refunded from their drawer, the expected cash, the counted cash and the difference. Admins see every drawer, close a drawer on a staff member's behalf, approve closings and add corrections. Pages: "إغلاق الصندوق" (`/cash-closing`, everyone) and "إغلاقات الصندوق" (`/cash-closings`, admins), linked from the dashboard and reports top bars, plus one page per closing. The approved design is the Phase 7 design document; its 11 decisions are implemented as approved.

**Files.** `app/Services/CashClosingService.php`, `app/Http/Controllers/CashClosingController.php`, `app/Models/CashClosing.php`, `CashClosingItem.php`, `CashClosingAdjustment.php`, views in `resources/views/cash-closing/`, migrations `2026_12_10_000012_add_refund_source_and_method.php` and `2026_12_10_000013_create_cash_closing_tables.php`, `config/app.php` (`cash_closing_start_date`), tests in `tests/Feature/CashClosing/`, `tests/Feature/Http/RefundSourceTest.php` and `tests/Feature/Database/CashClosingMigrationTest.php`.

**What belongs to whose drawer.**
- A payment belongs to its `paid_by` (who recorded it), with its own `payment_method`. Only `paid` payments with a `paid_at` count.
- A refund belongs to `refunded_from_user_id`, with its `refund_method`. An old refund without these columns belongs to its `refunded_by` and uses the original payment's method (`COALESCE`, read only: old rows are never changed).
- Operations with no actor (old rows with `paid_by = NULL`) belong to no drawer and are never counted.
- Only operations from `CASH_CLOSING_START_DATE` on are counted (decision 8). While it is not set, the pages say so and closing is refused ("لم يُحدَّد تاريخ بدء نظام إغلاق الصندوق بعد ...").

**Closing a day (`CashClosingService::close`).**
- The business day is a local day in Palestine (`App\Support\BusinessDay`, `Asia/Hebron`, with DST), converted to UTC with the same helpers as the reports. A closing takes every open (not yet closed) operation of the drawer from the start date up to its cutoff: the end of the business day, or now if the day is today (rounded up to the next whole second, so an operation recorded this second is included). Both bounds are half-open.
- An operation recorded after its day was closed is carried into the drawer's next closing and flagged late (`is_late`, `late_count`) (decision 1).
- Days are closed in order (decision 9): if an earlier day that was never closed still has open operations, the closing is refused ("يجب إغلاق يوم ... أولاً ..."). A day older than the drawer's last closed day can't be closed either ("لا يمكن إغلاق يوم أقدم من آخر يوم أُغلق لهذا الصندوق ..."), because its operations were already counted. A day with no operations can be closed but doesn't have to be (decision 10). Future days and days before the start date are refused. Each drawer has at most one closing per day ("تم إغلاق صندوق هذا اليوم بالفعل ...").
- No opening float (decision 6): expected cash = cash payments − cash refunds of the closing. The difference = counted − expected (may be negative). Card and transfer totals are shown for reconciliation but are not in the drawer. A refund's method may be outside `cash | card | transfer` only for legacy data; such amounts go to an "unspecified" bucket and are not in expected cash.
- Who closes: the owner, or an admin for another staff member (`close-cash-for-others`). The closer is recorded in `closed_by`, the owner in `user_id`. Inside the transaction, after the locks, the closer is re-read on the locked row: it must still be active ("لم تعد تملك صلاحية إغلاق الصندوق، فحسابك معطّل."), and a closer who isn't the owner must still be an admin ("لم تعد تملك صلاحية إغلاق صندوق موظف آخر."). The owner's own status is not checked when an admin closes for them, so a deactivated staff member's drawer can still be closed.
- The form sends an `idempotency_key` (unique), so a double submit records one closing.
- One transaction: on SQLite a no-op write first takes the write lock; then a shared lock on the owner's and closer's user rows (id order); then the checks above on fresh data; then the header row, then one `cash_closing_items` row per operation. Money is summed in whole cents in PHP from the rows (no float sums).

**No double counting (database level).** Each operation is linked to at most one closing: `cash_closing_items.payment_id` and `refund_id` are each `UNIQUE`. A `CHECK` constraint, `cash_closing_items_kind_link_check`, makes the database refuse any item whose links don't match its kind (a `payment` item must have `payment_id` and no `refund_id`, a `refund` item the reverse), whether written by the app or by plain SQL; the item model checks the same. On SQLite, where a CHECK can only be declared in `CREATE TABLE`, migration `000013` recreates the new, still empty table from its own CREATE text with the constraint added; PostgreSQL and MySQL (8.0.16+ enforces CHECK) use `ALTER TABLE ... ADD CONSTRAINT`. A closing that tries to take an operation another closing has just taken fails on that key and saves nothing ("تغيّرت عمليات الصندوق أثناء الإغلاق، ولم يُحفظ شيء. أعد المحاولة."). `(user_id, business_date)` is `UNIQUE` too.

**Approval and corrections.**
- Two steps (decision 2): a closing is `submitted`, then an admin approves it (`approved_by`, `approved_at`). Approving twice is refused.
- Who approves (owner's rule): a cashier's closing is approved by any active admin. An admin's own closing must be approved by another active admin; the owner may approve it themselves only while they are the only active admin, so it never stays pending. Otherwise: "لا يمكنك اعتماد إغلاق صندوقك بنفسك ما دام هناك مدير فعّال آخر. يجب أن يعتمده مدير آخر." The closing page shows that note instead of the approve button, but the server decides: inside the transaction, after locking the closing, `approve` takes a shared lock (id order) on the approver's row and every active admin's row and reads them from the locked rows. A concurrent deactivation, demotion or reactivation of an admin either commits first and is seen, or waits until the approval commits; a change that is rolled back never counts.
- Approving and adding a correction lock the closing, then take a shared lock on the acting admin's row (for approving, also every active admin's row) and re-read it: an account deactivated or demoted since the request was authorised is refused ("لم تعد تملك صلاحية اعتماد الإغلاق." / "لم تعد تملك صلاحية إضافة قيد تصحيح.").
- Nothing in a closing is ever edited. A correction is a separate row in `cash_closing_adjustments` (decision 7): a non-zero amount (+ or −), a required reason (max 500) and `created_by`, by an admin, before or after approval. The closing page shows the difference after corrections.
- The models allow only the `submitted → approved` update (status, `approved_by`, `approved_at`); items and adjustments refuse any update; all three refuse delete; every foreign key is `ON DELETE RESTRICT`; and `prevent_delete_<table>` triggers (plus `prevent_truncate_*` on PostgreSQL) refuse `DELETE` from any SQL.

**Pages and permissions.** Cashiers see only their own drawer page (open operation counts per method, no amounts, and the next day to close) and their own closings. Admins also see the list of staff drawers (open operations, last closed day, next day to close), every closing, and the approve and correction forms. Every route checks its ability on the server (403 otherwise), and the closing page also checks that a cashier owns it.

**Reports unchanged.** The financial reports and the dashboard totals are not changed by this feature: they still attribute refunds to the original payment's method (decision 11).

**Data.**
- `cash_closings`: `user_id`, `closed_by`, `approved_by` (users, RESTRICT), `business_date`, `cutoff_at`, `status` (`submitted | approved`), `closed_at`, `approved_at`, `{cash,card,transfer,unspecified}_{paid,refunded}` decimal(12,2), `payments_count`, `refunds_count`, `late_count`, `expected_cash`, `counted_cash`, `cash_difference`, `notes`, `idempotency_key` (unique). Unique `(user_id, business_date)`, index `(status, business_date)`.
- `cash_closing_items`: `cash_closing_id`, `kind` (`payment | refund`), `payment_id` (unique), `refund_id` (unique), `method`, `amount`, `occurred_at`, `is_late`.
- `cash_closing_adjustments`: `cash_closing_id`, `amount`, `reason`, `created_by`.

**Migrations.** `000012` only adds the two nullable columns to `refunds` (on SQLite with `ALTER TABLE ADD COLUMN ... REFERENCES`, no rebuild); no existing row changes. `000013` creates the three tables and their triggers. Both roll back only when no data uses them (outside the `testing` environment the rollback is refused, changing nothing).

## 13. Member search and details

**Description.** `/members` searches members by name, phone or membership number, with a status filter; `/members/{member}` shows one member's details, read only: personal data, current subscription, dues, every subscription, invoice, payment, cancellation and refund, and a timeline of the recorded operations. Both pages are Arabic, RTL, and use the same styles and top bar as the cash closing pages.

**Routes.** `GET /members` (`members.index`, `can:view-members`), `GET /members/{member}` (`members.show`, `can:view-members`, numeric ids only, binds soft-deleted members so the controller can decide). Both run inside the `auth`, `auth.session`, `active`, `password.changed` group.

**Files.**
- `app/Support/SearchText.php` (normalisation in PHP and the matching SQL), `app/Support/MemberSearch.php` (how a search text is read)
- `app/Services/MemberSearchService.php`, `app/Services/MemberProfileService.php` (read only)
- `app/Http/Controllers/MemberController.php` (`index`, `show`)
- `resources/views/members/index.blade.php`, `resources/views/members/show.blade.php`
- Gates `view-members` (staff), `view-deleted-members` and `view-member-email` (admins) in `AppServiceProvider`; `Subscription::STATUS_LABELS`, `Payment::STATUS_LABELS`, `Member::membershipNumber()`
- `tests/Unit/SearchTextTest.php`, `tests/Feature/Http/MemberSearchTest.php`, `tests/Feature/Http/MemberDetailsTest.php`

**Membership number.** It is `members.id`, shown as `#000123` (6 digits, zero padded). There is no separate column.

**How the search text is read** (`MemberSearch::fromInput`, after `trim`, Arabic-Indic `٠-٩` and Persian `۰-۹` digits turned into `0-9`):
- empty: no text filter (filters only);
- `#123`, `#000123`, `M-123`, `m-123`: exactly that membership number and nothing else;
- digits only once spaces and dashes are removed, 3 or more: part of the phone number (the stored phone is compared with its spaces and dashes removed and its Arabic/Persian digits turned into 0-9) **or** exactly that membership number; 1 or 2 digits are refused with an Arabic message;
- anything else: part of the name after normalisation, at least 2 characters after it;
- more than 100 characters: refused. Invalid input (also a bad `status` or `deleted` value, or an array) shows the page with the Arabic error, status 422, and runs no member query (a GET has nowhere to redirect back to).

**Name normalisation** is applied the same way to the search text (PHP) and to `members.name` (SQL, `LOWER` then nested `REPLACE`, standard on all three databases): `أ إ آ ٱ → ا`, `ة → ه`, `ى → ي`, `ؤ → و`, `ئ → ي`, harakat (U+064B–U+0652), superscript alef (U+0670) and tatweel (U+0640) removed, Latin letters lower-cased. Stored names are never changed and there is no extra column (owner's decision), so a name search is a full scan of `members` (no index can serve `LIKE '%…%'` on an expression). That is fine for a single gym's member list; a normalised indexed column would be the next step for very large lists.

Per database:
- **SQLite**: `LOWER` changes ASCII letters only, so `john` finds `John`, but a non-ASCII Latin letter (`É`) matches only in the same case. Arabic has no case. `LIKE` is case-insensitive for ASCII anyway.
- **PostgreSQL**: `LIKE` is case-sensitive, so both sides are lower-cased; `LOWER` handles all Unicode letters.
- **MySQL** (`utf8mb4_unicode_ci`): `LIKE` follows the collation, which already ignores case (and treats some Arabic forms as equal). The explicit folding gives the same results as the other two databases for the cases above; the collation can only add matches, never remove them.
- `LIKE` wildcards in the text are escaped with `!` as the escape character (`LIKE ? ESCAPE '!'`): `%`, `_` and `!` are matched literally, and a backslash is an ordinary character. `!` is used instead of `\` because a backslash means different things in MySQL and PostgreSQL string literals. Every value is a binding; the SQL expressions contain only constants and trusted column names.
- The tests run on all three (SQLite in memory locally and in CI; PostgreSQL 16 and MySQL in CI's `databases` job).

**Filters.** Status: all, active, inactive, has dues (an `unpaid` invoice). "Show deleted" (`deleted=1`) is offered to admins only and checked on the server: a cashier who sends it gets 403. Deleted members are never in a cashier's results, whatever the text, including `#id`.

**Results.** Membership number, name (with a "محذوف" badge for deleted members, admins only), phone, status, unpaid dues in cents (`SUM` of `ROUND(amount*100)` as an integer, `Money::sumCentsSql`), the latest subscription's status in Arabic, and a details link. No email. Order: for a digit search, an exact membership number or exact phone (separators ignored) first; then by name, then by id, so the order is total and pages never repeat or skip a member. 15 per page (`page`), links keep `q`, `status` and `deleted`, and the form (GET, no page field) starts a new search on page 1. No results: an Arabic message with the text (escaped) and a "مسح البحث" link.

**Query count.** Session and user, one `COUNT` and one `SELECT` (the dues and latest subscription are correlated subqueries), whatever the number of members.

**Details page, by role.**
- Header: name, membership number, phone, status, date added. Email: admins only (`view-member-email`; a cashier sees it nowhere on the page). Deleted members: admins see a "محذوف" badge, the deletion date and a read-only note; for anyone else the page is a 404, as if the member did not exist. A missing id is a 404.
- Summary: the current subscription (newest `active`, `frozen` or `pending`) with its plan, dates and days left (active only: today and the `ends_at` day both count, matching expiry), unpaid total and count with the note that dues block new subscriptions and renewals, the paid total. Refunded total: admins only (`view-reports`, like the dashboard's net revenue card; the query isn't run for cashiers). Every total is in whole cents.
- Subscriptions (10 per page, `subscriptions_page`): current ones first, then newest first; plan, Arabic status, dates, frozen days used out of the plan's allowance, creator, cancellation time, actor and reason.
- Invoices (15 per page, `payments_page`): number, plan, amount, the duration stored on the invoice (`payments.duration_days`, never the plan's current duration), Arabic status, method, issue time and issuer, payment time and who recorded it, cancellation, and each refund with amount, time, who refunded, whose drawer and which method. Old refunds with no drawer or method show "غير مسجّل" (never the payment's method). Cashiers see these, as they already do on the dashboard.
- Timeline (20 per page, `events_page`, newest first): only events the database proves: subscription created (`subscriptions.created_at`/`created_by`), invoice issued (`payments.created_at`/`created_by`), invoice paid (`paid_at`/`paid_by`), invoice cancelled, subscription cancelled, refund. One `UNION ALL` paginated in SQL with the actor's name joined in; ties are broken by event kind and record id. A NULL actor is shown as "غير مسجّل". Deactivation, edits, freezes and deletions have no stored history and are not shown.
- No action buttons: the page has no form except sign-out. Deleted members can't be changed anyway: the write routes don't bind soft-deleted members (404).
- Times are shown in the business time zone (Palestine, `Asia/Hebron`), like the cash closing pages.
- Query count: fixed, 22 for admins and 21 for cashiers in the tests (including session and user; the refunded total is the admin's extra query), at most one less when a page has no record for one of the eager loads; it never grows with the member's history (`MemberDetailsTest`).
- The page never writes (a test compares every table before and after).

## Production settings

These are deployment settings in the server's `.env`. They are not forced on local development (which usually runs over plain HTTP), and the app's code doesn't change them.

- `SESSION_SECURE_COOKIE=true` when the site is served over HTTPS (it should be): the session and remember-me cookies are then never sent over plain HTTP. Leave it unset locally over `http://`, or the browser won't send the cookie and sign-in won't work.
- `SESSION_ENCRYPT`: sessions are stored in the database (`SESSION_DRIVER=database`). They hold the user id, the CSRF token, a password hash fingerprint and flash messages, not passwords. `SESSION_ENCRYPT=true` is recommended in production, so a database dump or backup doesn't expose session contents; it costs a little CPU per request. Changing it signs everyone out once.
- `APP_BUSINESS_TIMEZONE=Asia/Hebron`: the club's local time zone (see [Business day and time zone](#business-day-and-time-zone)). Keep the server's time zone database up to date (below).
- `CASH_CLOSING_START_DATE=YYYY-MM-DD`: the first day whose operations are counted in cash closings (a local business day). Set it to the day staff start closing their drawers. Until it is set, closing is refused. Don't move it later once closings exist.
- Also: `APP_ENV=production`, `APP_DEBUG=false`, a strong `APP_KEY` (never shared; changing it signs everyone out), HTTPS, `SESSION_HTTP_ONLY` left at its default (true), `SESSION_SAME_SITE=lax` (default) or `strict`.

## 14. Subscription alerts (ending soon and ended without renewal)

**Description.** Phase 9A. A dashboard card with the number of subscriptions ending within the default period, and a read-only page with two sections: subscriptions ending within 3, 7 or 14 days, and subscriptions that ended in the last 30 days without being renewed. Nothing is sent (no email, SMS or WhatsApp), nothing is recorded and nothing changes: no table, no contact log, no renew button (each row links to the member's details page; renewing stays on the dashboard).

**Route.** `GET /subscription-alerts` (`subscription-alerts.index`), ability `view-subscription-alerts` (admin and cashier, active accounts), inside the signed-in group. Any other method is 405.

**Files.**
- `app/Services/SubscriptionAlertService.php` (both queries, the card's SQL, the period setting)
- `app/Http/Controllers/SubscriptionAlertController.php`
- `resources/views/subscription-alerts/index.blade.php`
- `app/Http/Controllers/DashboardController.php` and `resources/views/dashboard.blade.php` (card and top bar link), `resources/views/cash-closing/partials/topbar.blade.php` (top bar link on the other pages)
- `database/migrations/2026_12_11_000014_add_subscriptions_status_ends_at_index.php`
- `tests/Feature/SubscriptionAlerts/` (service, page, migration)

**Days.** "Today" is the local business day (`BusinessDay`, Asia/Hebron), the same as `subscriptions:expire` and the days left on the member page. Bounds are plain `Y-m-d` strings in half-open ranges (`ends_at >= from AND ends_at < to`), with no function on the column: they work with PostgreSQL/MySQL `date` columns and with SQLite, where Eloquent stores `Y-m-d 00:00:00`, and the `(status, ends_at)` index can be used.

**Ending within N days** (one row per subscription, soonest first):
- `active`, member not deleted, 1 to N days left counting today and the end date: `ends_at` from today to today + N − 1. "Ends today" is 1 day left. A subscription is never "ending soon" once its end date has passed, so it can't be listed after the expiry has ended it.
- `pending`, `frozen`, `cancelled` and `expired` are never listed.
- N is 3, 7 or 14 (`?days=`); any other value renders the page with a 422 and runs no subscription query. The default is `SUBSCRIPTION_ALERT_DAYS` (`config('app.subscription_alert_days')`), which only accepts 3, 7 or 14; anything else means 7.
- Flags (correlated `COUNT` subqueries, no join that repeats rows): "لديه اشتراك لاحق" (another `active` or `frozen` subscription of the member ending later; the ending one stays listed), "لديه اشتراك بانتظار الدفع" (another `pending` subscription, not counted as a later one), "تجديد بانتظار الدفع" (an `unpaid` invoice on this subscription, no amount shown), "معطّل" (inactive member). Two active subscriptions ending in the period are two rows; only the earlier is flagged.

**Ended in the last 30 days, not renewed** (one row per member, latest end first):
- Ended = `expired`, or still `active` with a past end date (the hourly expiry hasn't reached it yet; shown as "بانتظار التحديث التلقائي", never changed). `ends_at` from today − 30 to yesterday; anything older never appears. `cancelled` never appears.
- Renewed (left out): the same subscription renewed and paid (it is `active` again with a new end date); or the member has another `active` subscription ending today or later, or a `frozen` one. Not a renewal: a `pending` subscription or an `unpaid` invoice (the row stays, flagged).
- One row per member: their latest ended subscription in the window (same end date: the higher id).

**Members.** Deleted members never appear (in the list or the card). Inactive members appear with "معطّل". The page shows membership number, name, phone, plan name, end date and days left / days since; never the email (not even for admins) or any amount.

**Dashboard card.** "اشتراكات تنتهي خلال N أيام" with the count and a link (inside `@can('view-subscription-alerts')`). The count is a conditional `SUM(CASE ...)` added to the dashboard's existing subscriptions `GROUP BY status` query, with the same conditions as the list (`SubscriptionAlertService::endingSoonCountSql`), so the dashboard runs no extra query: still 24 for admins and 22 for cashiers (measured). A test checks the card equals the list's total for 3, 7 and 14 days.

**Queries.** The page runs 6 queries whatever the number of rows (per section: COUNT, rows, plans), checked by a test with 3 and 43 rows. Each section has its own paginator (`ending_page`, `ended_page`, 15 rows), and links keep the filter and the other section's page.

**Index.** Migration `000014` adds `subscriptions(status, ends_at)` only (CREATE/DROP INDEX; no row, column, constraint or trigger changes; on SQLite no table rebuild). Without it these queries scan the table (`SCAN subscriptions` in SQLite's plan).

**Tests.** `SubscriptionAlertServiceTest` (3/7/14-day bounds, ends today, statuses, order, later/pending/unpaid flags, two rows for two ending subscriptions, 30-day window, active with a past date, renewal paid vs unpaid, coverage by active/frozen, pending not a renewal, one row per member, inactive and deleted members, card = list, local midnight together with the expiry and days left, both Palestine DST days, dates stored with or without a time, the setting, read only), `SubscriptionAlertPageTest` (admin/cashier, guest, deactivated, forced password change, ability on the route, 405, flags, no email or amounts even for admins, no action forms, escaping, deleted members, filters, setting, invalid filters without queries, pagination, fixed query count, dashboard card and its 24/22 limit), `SubscriptionAlertIndexMigrationTest`.

## Business day and time zone

Phase 9-0. One local calendar decides "today" and every business day in the app: subscription start, end, extension and freeze dates, the expiry, days left on the member page, financial report periods, the daily cash closing and displayed times. It is Palestine time, `Asia/Hebron` (with its daylight saving time), read by `App\Support\BusinessDay` from `config('app.business_timezone')`.

- **Storage is unchanged.** `app.timezone` stays `UTC`; timestamps (`paid_at`, `refunded_at`, `cutoff_at`, ...) are stored in UTC. Date columns (`starts_at`, `ends_at`, `frozen_at`, `business_date`) hold the local calendar date. No migration, and no existing row is changed.
- **Setting.** `APP_BUSINESS_TIMEZONE` (default `Asia/Hebron`). Its old name `APP_REPORT_TIMEZONE` (reports and cash closing only, default `Africa/Cairo`) is still read when the new one is unset, so a `.env` that set it keeps its zone; the new name wins when both are set. Only named zones are accepted (`Asia/Hebron`, not `+02:00` or `EET`): anything else stops the app with a logged error instead of shifting days. The zone must have whole-hour offsets (the reports group by UTC hour).
- **What changed for subscriptions.** Before, "today" was the UTC date, so between local midnight and 02:00/03:00 it was still the previous day: a subscription created or paid then started a day early, and expiry happened at 02:00/03:00 local. Now dates follow the local day and a subscription expires from local midnight after `ends_at`. Old subscriptions keep their stored dates.
- **Reports.** Recomputed from UTC times on every request, nothing stored. Moving from Cairo to Palestine only changes which day an operation between 21:00 and 22:00 UTC belongs to while the two zones differ by an hour (2026: 28 March to 24 April and 24 to 30 October); outside those weeks both are UTC+2 or UTC+3. A CSV exported before keeps its numbers.
- **Cash closing.** Past closings keep their `business_date`, `cutoff_at` and items. Each payment or refund can be in one closing only (unique keys), and a closing takes every open operation up to its cutoff, so a change of zone can't count an operation twice or lose it; at worst an operation lands in the neighbouring day. Tested, including a switch inside the one-hour-difference weeks. Switching while both zones have the same offset (e.g. December) moves no day boundary at all.
- **Time zone database (tzdata).** Palestine's DST dates are set by decision each year and have changed at short notice. PHP takes the rules from its time zone database: on Linux usually the system `tzdata` package (`apt upgrade tzdata`), on Windows the copy built into PHP (update PHP, or install the `timezonedb` PECL extension). Check the version with `php -r "echo timezone_version_get();"` and the coming change with `php -r "print_r((new DateTimeZone('Asia/Hebron'))->getTransitions(time(), time() + 365*86400));"`. With an outdated database "today" is wrong by an hour around the change.
- **Tests.** `tests/Feature/BusinessDayTest.php` (setting, fallback, invalid zones, local midnight, both DST days, create, pay, renew, expired renewal, freeze/unfreeze, days left vs expiry, dashboard payment date), `ExpireSubscriptionsTest` (local midnight and both Palestine DST days), `FinancialReportServiceTest`/`ReportPageTest` (Palestine DST days and whole year, default zone on the page), `CashClosingServiceTest` (Palestine DST days, switch from Cairo).

---

## Permanent records

Members, subscriptions, invoices and payments are never deleted. Members are soft deleted (hidden from lists, kept in the table), and their history stays visible. The app has no hard delete anywhere, the models refuse it, the foreign keys are `RESTRICT`, and database triggers refuse any `DELETE` on the three tables. The same applies to refunds and to cash closings, their items and their corrections (section 12). See [Member management](#2-member-management) for details and limits.

## Concurrency and database support

`createSubscription` and `requestRenewal` lock the member row (`SubscriptionService::lockMember`) before checking dues. How that lock works depends on the database:

| Database | How the member lock works | Verified with parallel requests |
| --- | --- | --- |
| PostgreSQL | `SELECT ... FOR UPDATE` on the member row: the second request waits until the first commits | Yes, PostgreSQL 16 locally and in CI |
| MySQL / MariaDB (InnoDB) | Same, `SELECT ... FOR UPDATE` | Yes, MariaDB locally and MySQL 8.4 in CI |
| SQLite (default) | SQLite has no row locks and Laravel drops `FOR UPDATE`. On PHP 8.3, transactions also start as `DEFERRED` (Laravel's `transaction_mode` setting only applies on PHP 8.4+). So `lockMember` first runs a no-op `UPDATE members SET id = id WHERE id = ?`, which takes SQLite's database-wide write lock at once. A second request then waits (busy timeout) before it reads anything. | Yes, file-based SQLite locally and in CI |

What the tests showed (`tests/Concurrency/ConcurrentSubscriptionTest.php`, 8 parallel PHP processes per scenario):
- With the current code, every database gives exactly one subscription or invoice. The other requests get the normal Arabic "unpaid dues" or "already processed" message, and none fail with an error.
- With the member lock removed, PostgreSQL created duplicate subscriptions and invoices (two unpaid invoices for one member).
- With only the SQLite no-op write removed, SQLite did not create duplicates, but most requests failed with `database is locked` (an error page for staff).

Limits:
- SQLite's lock covers the whole database, not one member, so all writes queue behind each other. This is fine for a single front desk. For several busy branches, use PostgreSQL or MySQL.
- The SQLite busy timeout is PDO's default (60 seconds). A request that waits longer than that fails with an error page, and nothing is saved.
- `recordPayment`, invoice and subscription cancellation and refunds also lock first (payment or member row, with the SQLite no-op write) and re-check on the locked rows. The parallel tests also cover: 8 refunds of 30.00 at once on a 100.00 payment (exactly 3 recorded), paying and cancelling one invoice at once (exactly one wins and the subscription matches it), and 8 cancellations of one subscription (one succeeds). `freezeSubscription` and `unfreezeSubscription` use `lockForUpdate()` but were not part of the parallel tests.
- Refunds and cash closings take a shared lock (`FOR SHARE`) on the user rows involved, in id order, so a staff deactivation (which locks users `FOR UPDATE` in id order) can't deadlock with them or slip in between. Parallel tests: deactivating a drawer owner while refunds from their drawer run (every refund recorded before the deactivation commits, none after); 8 parallel closings of one day (exactly one); closing while payments or refunds are being recorded (every operation ends up in exactly one closing or stays open, never in two).
- Every one of these operations re-reads its acting account on the locked row inside the transaction. Parallel tests: another admin deactivates or demotes the acting admin while they refund, close another drawer, approve or correct (nothing is recorded by them after the change commits, no deadlock or error); and, deterministically, the change is held uncommitted while the operation starts, the operation waits on the lock and is refused once the change commits (also for a staff member closing their own drawer while being deactivated). That test fails if the re-check is removed.
- Self-approval of an admin's own closing: deterministic tests hold the other admin's deactivation or demotion uncommitted; the approval waits, then succeeds if the change commits (now the only active admin) and is refused if it is rolled back. A parallel race of self-approvals against the other admin's deactivation or demotion never approves while the other admin still counted. Both fail if the lock or the rule is removed.

How to run: `CONCURRENCY_TESTS=1 DB_CONNECTION=pgsql DB_DATABASE=<test db> ... php artisan test --group=concurrency`. The tests rebuild the database they point at, so only point them at a throwaway test database. Without `CONCURRENCY_TESTS=1`, or with an in-memory database, they are skipped. CI's `databases` job runs the full suite plus these tests on SQLite (file), PostgreSQL 16 and MySQL 8.4.

## Not implemented yet

These are gaps found in the code, listed so nobody assumes they exist:

- No password recovery by email (owner's decision for now): an admin sets a new password, which must be changed at the next sign-in.
- No sign-in log (who signed in, when, from where).
- No search or filters on the dashboard itself (member search is `/members`, section 13; financial reports are on their own page, section 9).
- No history of member deactivation/reactivation, edits, freezes and unfreezes, or deletion actor: only the current state is stored, so the member page's timeline doesn't show them (a full operations log is left for a later phase).
- No English translation files; all strings are hard-coded Arabic.

## Tests

| File | What it covers |
| --- | --- |
| `tests/Feature/Services/SubscriptionServiceTest.php` | All service rules: create (pending/paid, method required, blocked by dues), renewal (invoice only, blocked by dues, blocked for frozen/cancelled, re-checks a stale model), payment (activate pending, extend active, restart expired, no double payment), freeze/unfreeze (allowance, compensation cap, status checks), idempotency keys (duplicate refused, rollback keeps key usable, unique index) |
| `tests/Feature/Auth/LoginTest.php` | Login, same message for wrong email/password, lockout after 5 failures, logout, redirects |
| `tests/Feature/Auth/StaffAccountsTest.php` | `staff:create` command (hashing, validation), `role` not mass-assignable, `StaffSeeder` |
| `tests/Feature/Database/SeedersEnvironmentTest.php` | Demo data only in `local`/`testing`: `db:seed --force` and `migrate --seed` in production create only the admin, `WorkspaceSeeder` run directly in production fails and writes nothing, existing plans unchanged, staging and other environments skipped, local unchanged; `StaffSeeder` refuses an invalid email or a short password, accepts the minimum length, forces a password change, still creates nothing without `ADMIN_*` |
| `tests/Feature/Http/AccessControlTest.php` | Guests blocked from every route, cashier vs admin permissions on every write route (no data change when refused), hidden buttons, CSRF (419), rate limit (429) |
| `tests/Feature/Http/FinancialOperationsTest.php` | Create/renew/pay through the forms, double-submit protection, invalid method, business errors shown and not logged, Arabic 404 |
| `tests/Feature/Http/ErrorDisclosureTest.php` | Unexpected errors on all 5 service-backed write routes, with `APP_DEBUG` on and off: only the safe Arabic message is shown, nothing leaks into the page or session, and the error is logged with operation, class, user and record ids but no password or token. A database error on GET shows the 500 page. Validation, business-rule, 403 and 404 responses still work and aren't logged. No controller contains `getMessage(`, `catch (Throwable` or `getTrace`. |
| `tests/Concurrency/ConcurrentSubscriptionTest.php` (+ `worker.php`) | Opt-in, real parallel processes: second request waits for the member lock and re-checks dues; 8 parallel creates → 1 subscription; 8 parallel renewals → 1 invoice; 8 parallel double submits of one form → 1 paid subscription; 8 parallel refunds never exceed the amount paid; parallel pay and cancel of one invoice → exactly one wins; 8 parallel subscription cancellations → 1; two admins deactivating each other at once → exactly one succeeds, one active admin left; three admins demoting each other at once → one admin left; deactivating a drawer owner during refunds; 8 parallel closings of one day → 1; closing while payments or refunds are recorded → no operation counted twice; the acting admin deactivated or demoted during refunds, closings, approvals and corrections → nothing recorded after the change, and an operation waiting on the change is refused once it commits |
| `tests/Feature/Http/InvoiceCancellationTest.php` | Admin and cashier cancel an unpaid invoice with reason, user and time recorded; only that row changes and nothing is deleted; a cancelled invoice no longer blocks create or renew and can't be paid; paid and already cancelled invoices refused; cancelling a pending subscription's invoice cancels the subscription (dates kept); reason validation; forged user/status/amount/duration fields ignored; guests and 404; forms and audit text on the dashboard |
| `tests/Feature/Http/SubscriptionCancellationTest.php` | Admin cancels active, frozen and pending subscriptions at once with reason, user and time; dates and paid payments unchanged, no refund created; not counted active, can't be renewed, frozen or expired; unpaid first and renewal invoices cancelled with it (fixed duration kept); cancelled/expired refused; cashier and guest refused by direct request; forged fields ignored; nothing deleted; form for admins only; member can then be deleted with history kept |
| `tests/Feature/Http/RefundTest.php` | Full and partial refunds, several partials up to the amount, anything above refused with the remaining amount; zero, negative, text, 3-decimal and huge amounts refused (form and service); reason required; unpaid and cancelled invoices refused; cashier and guest refused; payment and subscription unchanged; forged `refunded_by`/`payment_id`/status ignored; double submit recorded once; refunds can't be updated or deleted (model and trigger); a payment with refunds can't be deleted; form and refund list on the dashboard |
| `tests/Feature/Database/CancellationMigrationTest.php` | Cancellation and refunds migrations on a database with history: rows identical, new columns added, status CHECK widened (still rejects other values), new foreign keys enforced, delete triggers kept and added for refunds; clean rollback restores the old schema and rows; rollback refused (nothing changed) once cancellations or refunds exist |
| `tests/Feature/Http/MemberManagementTest.php`, `tests/Unit/MemberStatusTest.php` | Member edit/status/delete: each operation for admin, cashier and guest (allowed or 403/login with no data change), CSRF, buttons and confirmations by role, edit validation (empty, bad email, too long, arrays, unique phone/email except own), 404 for missing members, editing and deactivating change no subscription or payment, inactive members blocked from create/renew but can still pay and aren't offered in the form, soft delete only, deleted members hidden from lists and counts, delete refused with active/frozen/pending subscription or unpaid dues, members with only completed history deleted with all history kept, deleted member rejected everywhere, delete re-checks on the locked row, safe message on unexpected errors |
| `tests/Feature/Database/FinancialRecordProtectionTest.php` | All financial foreign keys are RESTRICT; the database refuses to hard delete a member with subscriptions or payments, or a subscription with payments (rows unchanged, links kept); UI delete is a soft delete that changes only `deleted_at`/`updated_at` and keeps subscriptions, invoices and payments; a soft-deleted member with history still can't be hard deleted; `forceDelete()` on members and `delete()` on payments/subscriptions are blocked; the only DELETE route is `members.destroy`; no code calls `forceDelete(` or deletes financial rows |
| `tests/Feature/Http/PlanManagementTest.php` | Plans: admin sees all plans with details and status, cashier sees only active ones and no controls; cashier and guest refused for add/edit/deactivate/delete (no data change), CSRF; valid add (usable at once), 16 invalid inputs refused on add and edit with Arabic messages; edit changes no subscription or payment and keeps status; 404 for missing plans; activate/deactivate; inactive plan not offered and refused by the server (also with a stale model); deactivating changes no subscription or payment; existing subscriptions on an inactive plan can still be paid, frozen, unfrozen, renewed and expire; delete refused for a plan with a subscription of each status, also by the model guard and the foreign key; unused plan deleted; delete re-checks on the locked row; safe message on unexpected errors; confirmations |
| `tests/Feature/Database/PermanentRecordsTriggerTest.php` | The triggers exist; a direct `DELETE` of one row and raw `DELETE FROM` SQL (with and without `WHERE`) are refused on all three tables with the clear message, rows unchanged (including a member with no history); `TRUNCATE` refused on PostgreSQL; member soft delete, create, pay, renew, freeze/unfreeze, edit, deactivate and expiry still work |
| `tests/Feature/Database/PreventDeletesMigrationTest.php` | The trigger migration's `down()`/`up()` only drop/create triggers (rows unchanged); the SQLite table rebuild of the foreign key migration keeps the triggers |
| `tests/Feature/Database/RestrictDeletesMigrationTest.php` | Runs the foreign key migration's `down()`/`up()` on a database with data: rows, columns and indexes identical, only delete rules change; status CHECK constraints still reject bad values; hard deletes refused afterwards |
| `tests/Feature/Http/InvoiceDurationTest.php` | Invoice duration fixed at creation: an invoice made at 30 days still grants 30 after the plan changes to 60; invoices made after the change grant 60; pay-now and renewal invoices; several edits don't change earlier invoices; paid invoices and past subscriptions untouched; forged `duration_days`/date fields on the create and pay forms ignored; the model refuses to change the duration; an invoice without a duration is refused, not paid with the current plan duration |
| `tests/Feature/Database/InvoiceDurationMigrationTest.php` | The duration migration on old data: only unpaid invoices of a subscription get their plan's duration, every other row and column identical; stops without any change when a pending subscription's dates disagree with its plan; `down()`/`up()` keep rows, the status CHECK, RESTRICT foreign keys and the delete trigger |
| `tests/Feature/Console/ExpireSubscriptionsTest.php` | Automatic expiry: active through the whole end date, expired the day after, never earlier (checked at day boundaries), only `active` rows change, second run changes nothing, no dates or payments touched, renewal of an expired subscription, count-only log, hourly schedule with `withoutOverlapping`/`onOneServer`, `--isolated` |
| `tests/Unit/SearchTextTest.php` | Arabic letter folding (each rule), harakat, superscript alef, tatweel, case, spaces; Arabic-Indic and Persian digits; phone separators; LIKE escaping (`%`, `_`, `!`, backslash); the SQL uses only `REPLACE`/`LOWER` and refuses untrusted column names; how a text is read (empty, `#`/`M-` numbers, 3+ digits, too few digits, 2-letter minimum after normalisation, 100-character maximum, mixed text) |
| `tests/Feature/Http/MemberSearchTest.php` | Member search on the real driver: full and partial Arabic names, every letter variant both ways, harakat and tatweel stored or searched, English in any case, phone parts with spaces/dashes, Arabic/Persian digits typed or stored, exact matches first, `#123`/`M-123`, no results, 35 similar names over 3 pages with no gap or repeat, links keeping filters, `%`/`_`/backslash/`!` literal, empty/1-letter/2-digit/101-character/bad filter input (422, no search), status filters, deleted members (cashier never, 403 on the option; admin on request with badge), HTML escaping, SQL as data, nothing logged, fixed query count, guest/deactivated/forced password change, dashboard link |
| `tests/Feature/Http/MemberDetailsTest.php` | Member details: admin and cashier views, guest/deactivated/forced password change, email and refunded total for admins only, deleted member 404 for cashiers and read-only for admins (write routes 404), missing member 404, current and past subscriptions with Arabic statuses and days left, invoice duration from the invoice after a plan change, paid/unpaid/cancelled invoices with actors, new and old refunds (no guessed drawer or method), exact cents matching `Member::unpaidAmount()`, NULL actors as "غير مسجّل", timeline content and order, no table changes, no action forms and server refusals, query count not growing, pagination of long histories |
| `tests/Feature/DashboardTest.php` | Seeded data, unpaid totals (matching `Member::unpaidAmount()` / `hasUnpaidDues()`), database pagination for all 3 tables, numbered links that keep the other tables' pages, summary statistics (including decimals and an empty database), net revenue card for admins only (and negative), cashier view, query count independent of row count |
| `tests/Feature/Reports/FinancialReportServiceTest.php` | Report figures: Egypt DST days (24 April 2026 = 23 h, 29 October 2026 = 25 h) for payments, refunds and cancellations, a whole-year check against per-row conversion, local month/year edges, half-open ranges, empty periods, exact cents (30 × 0.10, 99,999,999.99), refunds in their own period and negative net, several refunds counted once, attribution to the original plan and method, plan rename, cancelled invoices apart, the two unpaid figures, anomalies excluded and unchanged, fixed query count (9) |
| `tests/Feature/Reports/ReportPageTest.php` | Guests to login, cashiers 403 on page and CSV, read-only routes (405), Arabic RTL page without member data, anomaly warning, default ranges, Arabic validation errors (end before start, 1-year and 10-year limits, bad dates and type), longest allowed ranges, CSV file content (BOM, header, rows, numbers, negative net) and formula-injection protection |
| `tests/Feature/Reports/ReportIndexesMigrationTest.php` | The three report indexes exist, and down/up only drop and add them (tables, triggers and rows unchanged) |
| `tests/Feature/Staff/StaffManagementTest.php` | Staff list, create (forced password change), edit name and role, validation, cashier 403 and guest redirect on every staff route with no change, links shown by role, no delete route and model refuses delete, protected fields not mass assignable |
| `tests/Feature/Staff/AccountDeactivationTest.php` | Deactivated account can't sign in, deactivation deletes the account's sessions and replaces its remember-me token (open sessions and remember-me cookies signed out), a surviving session is signed out on its next request, no abilities when inactive, reactivation allows signing in without restoring old sessions |
| `tests/Feature/Staff/AdminProtectionTest.php` | No self-deactivation or self-demotion, the last active admin can't be deactivated or demoted, the actor is re-checked on the locked row, invalid roles refused |
| `tests/Feature/Staff/PasswordTest.php` | Own password change, wrong current password, minimum 10 characters and confirmation, must differ, other sessions and remember-me ended, admin-set password forces a change at next sign-in (every other page redirects), new accounts too, no plain password stored |
| `tests/Feature/Staff/OperationActorsTest.php` | `created_by` on subscription and invoice, `paid_by` at creation and on payment, renewal invoice actors, forged ids in the request ignored, old records stay NULL, names kept after deactivation, actors can't be changed, the database refuses deleting a user named on a record |
| `tests/Feature/Database/StaffAccountsMigrationTest.php` | Migration 000011 on existing data: rows unchanged, accounts active, constraints and triggers kept, new keys enforced, rollback restores the old schema, rollback refused once data was recorded |
| `tests/Feature/CashClosing/CashClosingServiceTest.php` | Closing math per method (cash, card, transfer, old refunds by payment method), blind expected cash and difference, start date unset/before start/future refused, days in order, older day refused, empty day allowed, late operations carried and flagged, Cairo day edges and DST, cutoff for today, unlinked operations never counted, double closing refused, idempotency, unique keys refuse an operation in two closings, approval and corrections (an admin with another active admin cannot approve their own closing, the only active admin can, any active admin approves a cashier's closing, inactive or demoted admins cannot, the rule reads the admins as they are now), records can't be updated or deleted |
| `tests/Feature/CashClosing/CashClosingPagesTest.php` | Pages and permissions: an admin with another active admin sees a note instead of the approve button for their own closing and is refused by the server, the other admin approves it; cashier sees and closes only their own drawer (no expected amount shown), 403 for other drawers, admin list, closing for another member, approve and correction forms with validation, guests to login |
| `tests/Feature/Http/RefundSourceTest.php` | Refund drawer and method required, drawer owner must exist and be active (also re-checked in the service), `refunded_by` from the session even with a forged field, old refunds untouched and counted by their payment's method |
| `tests/Feature/Database/CashClosingItemCheckTest.php` | The `cash_closing_items_kind_link_check` constraint: six wrong combinations of `kind`, `payment_id` and `refund_id` inserted with plain SQL are refused by the database, valid items are accepted, and plain SQL updates can't turn a valid item into a wrong one |
| `tests/Feature/Database/CashClosingMigrationTest.php` | Migrations 000012/000013 on existing data: rows unchanged, new columns and keys enforced, triggers present, rollback restores the old schema |
| `tests/Feature/ExampleTest.php`, `tests/Unit/ExampleTest.php` | Guest redirect to the Arabic login page; stock unit example |

Run with `php artisan test` (or `composer test`). The concurrency group is skipped unless `CONCURRENCY_TESTS=1` is set (see [Concurrency and database support](#concurrency-and-database-support)).
