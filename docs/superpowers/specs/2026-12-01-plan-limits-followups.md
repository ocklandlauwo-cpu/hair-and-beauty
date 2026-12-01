# Project 3 (plan limits, features, modules): follow-ups

Reviewers deferred these items. None of them blocks the deploy.

## Product choices to confirm later

- **Single-shop dashboard:** with one shop selected, the dashboard still shows business-wide store asset value, expiry alerts, active users and the top-sellers ranking. Sales analysis, P&L and the Sales Report show cross-shop data on every plan ("on-screen reports on every plan"). Consider labelling the business-wide figures.
- **Manual price override:** a manually overridden `unit_price` on a sale still works with the wholesale tier off (same as the POS override). The price tier stays "retail".
- **Gate order:** on attendance, top-clients and suggested movements the module check runs before the feature check, so a Starter business without the module sees "module disabled".

## Hardening

- Platform over-limit warnings are computed without the business lock. They are informational only, so a race only affects the warning text.
- The new-business wizard doesn't check the user limit (the Super Admin is unlimited).
- Purchases into the store don't check the store's `is_active`. There is no store-deactivation flow today.
- The `2026_12_01_090000` migration's `down()` removes `ai_reports` / `asked_products` from Professional even if they were there before. The runbook forbids rollback in production anyway.
- Set a migration `lock_timeout`, so the `ALTER TABLE businesses` can't queue requests behind a long transaction.
- The existing **`GET /charts/purchases-by-month` returns 500**: it sums `purchases.total_amount`, a column that doesn't exist. This was already broken in production before this branch.

## Tests

- The business-1 sweep hits bound routes with a placeholder id, so the 404 comes before the gate. Add one real-id case.
- The lock tests depend on business 1 staying under its limits in the dev DB.
- Add a test that pins `locked` serialising as `{}`.
- The `SalesPage.test.tsx` jsdom AggregateError noise was already there before this branch.
- The reactivate-warning test clicks "Switch off". It's the same handler.
