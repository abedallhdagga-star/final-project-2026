---
name: code-testing
description: Rules for deciding, writing, running and analysing PHPUnit tests in this Laravel 13 project, including test quality and coverage. Use when adding or changing behaviour, writing tests, running the test suite or investigating a failing test.
---

# Code testing

How to test changes in this project. The human-readable policy is `docs/development/testing-policy.md`.

## Ground rules

- **Never claim a test passed unless you ran it and saw the result.** Report the exact command and the summary line (format only: `Tests: N passed (M assertions)`).
- If a command cannot run (missing `vendor/`, PHP extension, database), say so and why. Do not guess the result.
- Do not skip, delete, weaken or mark tests incomplete to get a green run.
- Tests are written only under `tests/`. Do not change application code (`app/`, `bootstrap/`, `routes/`, `resources/`, `database/`, `config/`, `lang/`) to make a test pass. If a test needs an application change or reveals a bug, stop and report it; only the main session changes application code, after the owner approves.

## Stack

- PHPUnit `^12.5` through `php artisan test`. Suites: `Unit`, `Feature`, `Concurrency` (`phpunit.xml`).
- Tests run on in-memory SQLite with `APP_LOCALE=ar`. CI (`.github/workflows/tests.yml`) also runs the suite on SQLite files, PostgreSQL and MySQL with `CONCURRENCY_TESTS=1`.
- Layout: `tests/Unit` (pure classes such as `DiscountCalculator`, `Percent`, `SearchText`), `tests/Feature/<Area>/` (HTTP, services, database, localization). Put a new test next to the existing tests of the same area.

## 1. Decide what to test

For the change under test, list:
1. The behaviour that changed (happy path).
2. Each business rule or refusal it touches (`BusinessRuleException` messages, validation errors).
3. Permissions: admin allowed, cashier allowed or refused (403), guest redirected, inactive account refused.
4. Data invariants: amounts in cents, statuses, actors (`created_by`, `paid_by`), `duration_days`, snapshots.
5. Edge cases: boundaries of dates (`BusinessDay`, half-open ranges), zero/one/many rows, deleted or inactive members.
6. Fixed query counts if the change touches the dashboard, reports, receipts or member pages.
7. Both languages if user-facing text changed (keys in `lang/ar` and `lang/en`).

Tests that already cover a case are reused, not duplicated.

## 2. Write tests that match the project

- Feature tests that touch the database use `RefreshDatabase`.
- HTTP tests sign in with `$this->actingAs(User::factory()->admin()->create())` or `->cashier()`.
- Use factories and the services (`SubscriptionService`, ...) to build state, not raw inserts, unless the test is about the database layer.
- Never delete rows from `members`, `subscriptions`, `payments`, `refunds`, `cash_closing*` or `payment_discounts` (triggers refuse it). To assert a refusal, run it inside `DB::transaction` so PostgreSQL keeps the test transaction usable.
- Tests that roll back older migrations use `Tests\Feature\Database\Concerns\WithoutPaymentDiscounts`.
- Use business dates through `BusinessDay` and freeze time with `$this->travelTo(...)` when dates matter.
- Assert user-facing messages through `__('key')`, not hard-coded text, unless the test is checking the text itself.
- One behaviour per test method, with a descriptive name (`test_cashier_cannot_refund_payment`).
- Assert outcomes (status, database rows, redirects, flash, response content), not internal calls.

## 3. Run

```sh
php artisan test --filter=SomeTest                  # the test you are writing
php artisan test tests/Feature/Area/SomeTest.php    # one file
php artisan test                                    # full suite before finishing
vendor/bin/pint tests/Feature/Area/SomeTest.php    # format only the test files you changed
```

Do not use `vendor/bin/pint --dirty` here: it formats every uncommitted PHP file, including application files that are not yours.

- `php artisan test` writes only gitignored caches (`.phpunit.result.cache`, compiled views under `storage/framework/views`, logs). It uses the in-memory SQLite from `phpunit.xml` only when `DB_CONNECTION`, `DB_DATABASE` and `DB_URL` are not already set in the environment; check that before running, so `RefreshDatabase` never rebuilds a real database.
- `composer test` runs `config:clear` first, which deletes `bootstrap/cache/config.php`. The main session may use it when config may be cached; the `test-engineer` agent uses `php artisan test` instead.
- While fixing failures, re-run only the failing tests; run the full suite once at the end.
- The concurrency group (`CONCURRENCY_TESTS=1 ... php artisan test --group=concurrency`, see `CLAUDE.md` > Commands) needs a throwaway database shared between processes (a SQLite file, PostgreSQL or MySQL, never `:memory:`) because it rebuilds it. Without `CONCURRENCY_TESTS=1` those tests are skipped. Run it only when asked and never against a real database.

## 4. Analyse failures

For each failure report:
1. Test name and the assertion that failed (copy the relevant output lines).
2. Cause: test bug, application bug, environment problem, or flaky behaviour.
3. Evidence: file and line in the test or the application.
4. Proposed fix, and whether it touches application code (the main session asks the owner) or only the test.

## 5. Report

```
## Test report
Scope tested: ...
Tests added/changed: tests/Feature/...::test_... (why)
Commands run:
- php artisan test --filter=... → <actual summary line>
- php artisan test → <actual summary line>
Failures and analysis: ...
Not run and why: ...
Coverage gaps remaining: ...
```
