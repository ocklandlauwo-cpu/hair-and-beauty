# Project 2 (Super Admin, plans and subscriptions): follow-ups

Reviewers deferred these items. None of them lets one business read or change another business's data, and none blocks the deploy.

## Must happen in a specific later project

- **Project 3 (plan limits):**
  - Enforce `max_shops` on `POST /api/v1/locations` and in the Super Admin location create. Count and insert under a lock, and return `plan_limit_reached`.
  - Enforce `max_users` and `max_products` the same way.
  - Hide plan-gated features using `plans.features` (`Plan::FEATURES`).
- **Before November 2027:** the backend test suite assumes business 1 is active until 2027-11-25, and `BusinessAccessMiddlewareTest` asserts that date. Give test fixtures their own subscription entries before then.

## Hardening (any time)

- ~~Add `BEFORE DELETE` triggers on `subscription_entries` and `impersonation_logs`, and a `BEFORE UPDATE` trigger on `subscription_entries` that allows only the void columns.~~ **Done 2026-12-16** (migration `2026_12_16_100000_append_only_history_triggers`, commit 9647198; also blocks deletes on rent payments, rent corrections and vehicle expenses).
- ~~Expired impersonation tokens leave their `impersonation_logs.ended_at` NULL and their token rows in place.~~ **Done 2026-12-16**: hourly `auth:prune-sessions` (commit dbcafc8) closes those logs and deletes expired staff and driver tokens.
- ~~A `business_inactive` 403 (not impersonating) drops the token in the browser without revoking it on the server.~~ **Done 2026-12-16**: the middleware revokes it (commit 384a8bf).
- Multi-tab sync while impersonating: listen for `storage` events.
- `BusinessContext` static state is never reset between requests in long-lived workers. This only matters if Octane or queue workers are introduced.
- Two concurrent requests can still return a 500 instead of a 422: a slug race in the business wizard, and a race on the duplicate email/phone check. Either way the data stays consistent.
- ~~`businesses.contact_phone` is not normalized.~~ **Done 2026-12-16** (b50eb1f).
- ~~The Super Admin can deactivate a business's only store.~~ **Done 2026-12-16** (b3c0658).
- ~~The revenue payments list is not paginated; `business_id` is not validated.~~ **Done 2026-12-16** (31d79eb). Filters still apply to the list only (by design).
- A blocked write to a missing id returns 404 rather than 403.

## Product choices to confirm later

- `090600` also gives a 30-day trial to switched-off businesses and to businesses whose only entries are voided.
- The Plans page saves without a confirmation step.
- `todayStr()` in the payment dialog uses the browser's date. That's fine for EAT users.

## Tests and tidiness

- No tests yet for the platform nav and active-route highlighting, or for the idle timeout with an already-expired impersonation token.
- Frontend test output shows jsdom network noise (AggregateError) from unmocked requests.
- The read-only allowlist in `EnsureBusinessAccess` is inert, because logout and impersonation-end sit outside the middleware.
