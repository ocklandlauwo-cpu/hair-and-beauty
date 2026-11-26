# Project 1 (Multi-business foundation): follow-ups for later projects

Reviewers deferred these items during Project 1. None of them allows one business to read or change another business's data. Most of them are about robustness, tests or tidy code.

## Must handle in a specific later project

- **Project 2 (Super Admin / log-in-as):** a deactivated business only blocks *new* logins. Its existing tokens keep working, so `SetDbSessionContext` must also enforce `businesses.is_active` (and subscription state) on every request.
- **Project 2:** tenant rows can never reference a super admin user (composite FKs, super admin has NULL business). So "log in as" must act as the business's own admin user, not as the super admin.
- **Project 2:** add a CHECK so that a `super_admin` user always has `location_id` NULL. MATCH SIMPLE currently leaves the super admin's location unchecked.
- **Project 4 (custom roles):** the frontend route guards in `frontend/src/router.tsx` bounce an unknown role between `/` and `/platform/businesses`. Fix this before custom roles exist.
- **Project 4 (per-business branding):** the weekly and monthly report PDFs and the report email are hard-branded "Hair & Beauty".

## Hardening (any time)

- `BusinessContext::run()` and `SetDbSessionContext`: restore the GUCs in independent try blocks, so a failed business restore cannot skip the role and location restores. There is little practical risk while we run `php -S` with a fresh process per request. Revisit if Octane or queue workers are added.
- Add composite indexes on child `(col, business_id)` columns. Without them, parent deletes with cascade or set-null scan the child tables.
- Make the tenant FK schema guard match `conkey`/`confkey` by position instead of `str_contains`.
- `2026_11_26_090100` `down()` recreates uniques with Laravel's default names rather than the original names it found.
- `PhoneNumber::normalize`: map a 9-digit local number (e.g. `754405596`) to `255…` as well.
- `users` keeps both `users_email_unique` and `users_email_lower_unique`. The first is now redundant.
- Login: run a dummy `Hash::check` when the user is not found, so response timing doesn't reveal which logins exist.

## Tests and code tidiness

- `BusinessContextTest`: assert `location_ids` after a throw.
- `SetDbSessionContextTest`: prove the admin case restores by starting from a different value, and assert the GUC after a guest request.
- Auth tests: assert `errors.login` everywhere, and add cases for an unknown login and a junk phone.
- `SuperAdminTest`: also check product ids in the leak check.
- `CreateSuperAdminCommand`: give a friendly error on a race with the unique constraint.
- Duplicate-phone and duplicate-email validation helpers are repeated in `StoreUserRequest` and `UpdateUserRequest`.
- Pint import order in `BusinessContextTest.php` and the report commands.
- Frontend: make `User.business` required (`{…} | null`), remove the role cast in `UsersPage.tsx`, and add inactive/empty/loading tests for `BusinessesPage`.
- The legacy MySQL import's wrapped path has no test, because it needs a MySQL connection.
- Local `db:bootstrap` fails at `ALTER ROLE` on PostgreSQL 18, because the owner role lacks ADMIN rights. This doesn't happen on Railway.
