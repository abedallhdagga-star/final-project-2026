---
name: project-code-review
description: Steps and criteria for reviewing code changes in this Laravel 13 project (correctness, security, permissions, money, locking, localization, scope). Use when reviewing a diff, a branch or a pull request, or before committing.
---

# Project code review

Review a change for bugs, vulnerabilities and risks. The review reports findings; it does not edit code. The human-readable policy is `docs/development/code-review-policy.md`.

## 1. Establish the target

- Uncommitted work: `git status`, `git diff`, `git diff --cached`.
- A branch: `git diff origin/main...HEAD` and `git log --oneline origin/main..HEAD`. Do not fetch. If the local `origin/main` may be stale, the main session updates it (`git fetch origin main`) before calling the reviewer; the review only reads the refs it finds.
- A pull request: `gh api repos/{owner}/{repo}/pulls/{n}/files` (only `gh api` works in cloud sessions), or the PR branch if it is checked out locally. If neither is available, say the PR could not be reviewed. Never report findings or a verdict for code you could not read.
- Read the task or PR description so you know what the change is meant to do. Review what changed, plus the code it calls or is called by. Do not review untouched code unless the change breaks it.

## 2. Criteria (in priority order)

1. **Correctness.** Logic errors, wrong conditions, off-by-one dates, null handling, wrong return values, behaviour that does not match the task.
2. **Security.** Missing `auth`/`can:` middleware or Gate on a route; actor taken from request input instead of `$request->user()`; missing server-side validation; mass assignment of non-fillable columns (`role`, `is_active`, `created_by`, ...); unescaped output (`{!! !!}`); CSRF; secrets, tokens, passwords or personal data in logs or responses; `$e->getMessage()` shown to users.
3. **Permissions.** Admin vs cashier split as described in `CLAUDE.md` > Architecture; views hide what the user can't do (`@can`); new signed-in routes stay inside the `auth`, `auth.session`, `active`, `password.changed` group; POST routes use `staff-writes`.
4. **Money and financial records.** Amounts summed as integer cents (`Money::sumCentsSql`), never floats; `payments.amount` never changed after insert; no hard delete or update of `payments`, `refunds`, `cash_closing*`, `payment_discounts`; no `cascadeOnDelete()`/`nullOnDelete()` on financial tables; `created_by`/`paid_by` set on new invoices; `duration_days` set on subscription invoices.
5. **Concurrency.** State changes inside `DB::transaction` with the documented lock order (member → payment → subscription) and re-checks on the locked row; reuse `LocksMembers`/`LocksPayments`/`LocksPlans`.
6. **Business rules.** Violations thrown as `BusinessRuleException` with `__()` messages; no catch of `Throwable` in controllers; rules live in services, controllers stay thin.
7. **Dates.** Business dates through `App\Support\BusinessDay`, never `today()`/`Carbon::today()`.
8. **Performance.** No N+1 queries; dashboard, reports, receipts and member pages keep their fixed query counts.
9. **Localization.** Every user-facing string in both `lang/ar` and `lang/en` with the same keys and placeholders; no Arabic literals in `app/` or `resources/views` (except receipts); `lang`/`dir` from `Locale`.
10. **Database.** Migrations reversible and safe on SQLite, PostgreSQL and MySQL; SQLite rebuild rules from `CLAUDE.md` > Data model.
11. **Tests.** Changed behaviour has tests; tests assert outcomes, not implementation trivia; no skipped or deleted tests.
12. **Scope.** Changes unrelated to the task (see the `minimal-changes` skill). Report them as findings.

## 3. Severity

| Level | Meaning |
| --- | --- |
| Critical | Data loss, money error, security hole or permission bypass reachable in normal use. Must fix before merge. |
| High | Wrong behaviour in a main path, broken invariant, missing authorization check, crash. Must fix before merge. |
| Medium | Edge-case bug, missing test for changed behaviour, performance regression, missing translation. Should fix; blocks a merge recommendation only in the cases below. |
| Low | Minor issue with small impact, unclear code that could cause a future bug. Optional. |
| Info | Observation or question, no action required. |

**Merge recommendation.** Critical and High always go under "Required before merge" and the verdict is `Changes requested`. A Medium finding also goes there, with the same verdict, when it touches money, permissions, security, financial records or data integrity, or is a missing test for a change in one of those areas. Other Medium findings get `Approve with comments` and stay listed as should-fix, unless the owner waives them.

Only report a finding you can point to in the code. If you are not sure, say so and mark the confidence.

## 4. Report format

```
## Review summary
Target: <diff/branch/PR> · Files reviewed: <n> · Verdict: <Approve | Approve with comments | Changes requested>

## Findings
| # | Severity | File:line | Finding | Reason / impact | Suggested fix |
|---|----------|-----------|---------|-----------------|---------------|

## Required before merge
- #1, #3 ...

## Optional improvements (not required by the task)
- ...

## Not checked
- <what you could not verify, e.g. tests not run, PostgreSQL behaviour>
```

Use `path/to/file.php:123` for every finding. Never state that tests pass unless you ran them and saw the output.
