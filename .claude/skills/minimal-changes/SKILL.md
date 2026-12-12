---
name: minimal-changes
description: Method for making the smallest sufficient change in this Laravel project and for checking a diff against the task's scope. Use before editing code, before committing, and whenever deciding whether a file or change belongs to the task.
---

# Minimal changes

Make the smallest change that fully solves the task, and nothing else. The human-readable policy, with the reasons behind each rule, is `docs/development/minimal-changes-policy.md`. This skill is the working procedure.

## Mandatory rules

1. Do not change working code only to improve its style, naming or structure.
2. Do not rewrite a whole file when a limited edit is enough.
3. Do not add packages or dependencies (`composer.json`, `package.json`, lock files) without a proven need and the owner's approval.
4. Do not add migrations or change the database without a clear need from the task.
5. Do not change financial calculations, permissions (Gates, `can:` middleware, `@can`) or business rules outside the task.
6. Do not delete existing features or tests without a reason and the owner's approval.
7. Do not edit user files, studies or reports unrelated to the task (including untracked files in the project root).
8. Never run `git add .` or `git add -A`. Stage files by name.
9. Check `git status` and `git diff` before and after the work.
10. Keep required changes separate from optional improvements. Optional ones are proposed, not made.
11. Never merge pull requests and never run destructive commands (`migrate:fresh`, `db:wipe`, `git reset --hard`, `git push --force`, deleting files you did not create).
12. When unsure whether a change is needed, stop, state the reason and wait for approval.

`AGENTS.md` asks agents to install `laravel/boost`. That conflicts with rule 3: do not install it unless the owner asks.

## Procedure

1. **Before editing.** Run `git status` and `git diff --stat`. Note any changes or untracked files that already exist: they are not yours and must stay untouched.
2. **Restate the scope.** Write one or two sentences: what the task requires, and what it explicitly does not. List the files you expect to touch.
3. **Find the existing pattern.** Look for the service, helper, Gate, translation key or test that already does something similar (see `CLAUDE.md` > Architecture). Reuse it instead of creating a new one.
4. **Edit narrowly.** Change only the lines that need to change. Keep the file's formatting, ordering and naming. Do not reorder imports, rename variables or reformat untouched code.
5. **Supporting changes that are part of the task, not extras:**
   - a user-facing string goes in both `lang/ar/<area>.php` and `lang/en/<area>.php` (never hard-coded Arabic in `app/` or `resources/views`);
   - a behaviour change gets or updates a test;
   - a new write route gets a Gate ability and an `@can` in the view.
6. **After editing.** Run `git status` and `git diff`. For every changed file, be able to say why the task needs it. Revert anything you cannot justify.
7. **Formatting.** If PHP files changed, run `vendor/bin/pint --dirty`, never a full `vendor/bin/pint` on the whole project. `--dirty` formats every uncommitted file, so if step 1 found changes that are not yours, run `vendor/bin/pint <your paths>` instead.
8. **Staging.** `git add <path> <path> ...` with explicit paths only, then `git diff --cached --stat` to confirm.

## Sensitive files (need an explicit reason from the task)

| Area | Paths |
| --- | --- |
| Dependencies | `composer.json`, `composer.lock`, `package.json`, `package-lock.json` |
| Database | `database/migrations/*`, triggers, CHECK constraints |
| Environment and config | `.env*`, `config/*`, `phpunit.xml`, `.github/workflows/*` |
| Permissions | `app/Providers/AppServiceProvider.php` (Gates), `routes/web.php` middleware, `@can` in views |
| Money and business rules | `app/Services/*`, `app/Support/Money.php`, `DiscountCalculator`, `Percent`, `BusinessDay` |
| Agent instructions | `CLAUDE.md`, `AGENTS.md`, `.claude/*` |
| Documents | `docs/*`, studies and reports (often untracked) |

## Reporting

When the work is done, list: files changed (each with its reason), required versus optional changes, anything you left out on purpose, and any change you were unsure about.
