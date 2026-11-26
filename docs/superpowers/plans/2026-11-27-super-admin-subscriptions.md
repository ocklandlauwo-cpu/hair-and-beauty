# Super Admin, Plans & Subscriptions — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Give the Super Admin screens to create and manage businesses, plans, subscription history (payments, add-ons, add days), revenue and "log in as". Enforce trial/active → 7-day grace → read-only-until-paid, plus "switched off", on every request.

**Architecture:**
- Three new platform tables (`plans`, `subscription_entries`, `impersonation_logs`) plus new `businesses` columns. These tables are not tenant-isolated and are written only by Super Admin endpoints.
- One `AccessStatus` service derives each business's status from its subscription history. An `EnsureBusinessAccess` middleware enforces it per request. The status is exposed on login and `/me`.
- "Log in as" issues a 2-hour Sanctum token for a business admin and logs it.

**Tech Stack:** Laravel 12 / PHP 8.4, PostgreSQL 17, Sanctum 4, Pest 4; React 19 + TS + React Router 7 + TanStack Query 5 + RHF 7 + Zod 4 + sonner (toasts) + recharts; Vitest 4.

**Spec:** `docs/superpowers/specs/2026-11-27-super-admin-subscriptions-design.md`

## Global Constraints

- PHP binary: always `"/c/laragon/bin/php/php-8.4.12-nts-Win32-vs17-x64/php"`, never bare `php`. Below, `$PHP` means this path.
- Never run `migrate:fresh`, `migrate:refresh`, `migrate:reset`, `migrate:rollback` (except `--step` of your own new migration for a round-trip) or `db:seed` on the dev DB `hairbeauty`. Apply with `$PHP artisan migrate --database=pgsql_owner`.
- **Migration preflight convention (from Project 1):** every condition that can abort a migration is checked at the top, before any change. Migrations use `protected $connection = 'pgsql_owner';` and run in one transaction.
- Backend baseline: 9 pre-existing failures (by name):
  - DashboardSaloon
  - Purchasing
  - SaloonCenterRls ×2
  - SendReportCommand ×2
  - ReferenceTables LocationSeeder
  - UatSeeder
  - UserModel token

  No new failures are allowed. The frontend must be all green, with `npx tsc -b` clean.
- Tests expecting a DB error wrap the statement in a nested `DB::transaction(fn)` (savepoint).
- Repo files use CRLF. Verify that every edit landed.
- **Git:**
  - stage only the files you changed (the tree has unrelated user files)
  - commit trailer: `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`
  - **never push**: Railway deploys from this branch (`feature/multi-tenant-foundation`)
- Platform tables are NOT tenant tables. Add `plans`, `subscription_entries` and `impersonation_logs` to the allowlist in `backend/tests/Feature/Tenancy/TenantSchemaGuardTest.php`.
- Status names (exact): `inactive`, `trial`, `active`, `grace`, `read_only`. Grace length: **7** days. Banner window: **7** days before the end date.
- Error codes (exact):
  - `business_inactive`, message `This business account is not active.`
  - `subscription_read_only`, message `Your subscription has expired. You can view and export data. Contact Biashara Kidigit to renew.`
- Payment methods (exact keys): `cash, bank, mpesa, tigo_pesa, airtel_money, halopesa, other`.
- Entry types: `subscription, addon, extension`. Add-on types: `branch, user, sms`. Billing cycles: `monthly, annual`.
- Plan seed values:

  | | starter | business | professional |
  |---|---|---|---|
  | Name | Starter | Business | Professional |
  | Monthly (TZS) | 25000 | 40000 | 75000 |
  | Annual (TZS) | 287500 | 460000 | 862500 |
  | max_shops | 1 | 3 | 6 |
  | max_users | 3 | 10 | 30 |
  | max_products | 2000 | 10000 | 10000 |
  | sms_per_month | 0 | 40 | 200 |

  Features (cumulative):
  - starter: `[]`
  - business: `["bank_cash","purchase_forecast","branch_transfers","attendance"]`
  - professional: business's features + `["consolidated_dashboard","branch_comparison","excel_pdf_reports","priority_support"]`
- Hair & Beauty migration values:
  - owner_name `SmartOne Company`
  - plan professional
  - one entry: `subscription`, annual, period 2026-11-26 → 2027-11-25, amount 862500, method `other`, note `Migrated: paid 12 months at platform launch`
  - trial_ends_at NULL
- Impersonation token: name `impersonation`, expires in **120** minutes.
- Dates are evaluated in `Africa/Dar_es_Salaam` (app timezone).

## Review Focus

1. **Boundary days.** The last active day, grace day 1, grace day 7 and read-only day 8 must each produce the exact status. An off-by-one blocks paying customers or lets expired ones write. Pinned in Task 2.
2. **Tokens issued before a business was switched off** must stop working on the very next request, not at their next login. Pinned in Task 3.
3. **A payment recorded for a read-only business** must unlock its next request with no cache or job delay. Pinned in Task 5.
4. **Wizard failure halfway** (e.g. duplicate admin email after the business row was created) must leave no business, store, shop or user behind. Pinned in Task 4.
5. **An impersonated admin token** must never reach `/platform/*`, must die after 120 minutes or on exit, and must be logged. The Super Admin's own token must survive the round-trip in the browser. Pinned in Tasks 6 and 9.

---

### Task 1: Schema — plans, business columns, subscription entries, impersonation logs, Hair & Beauty data

**Files:**
- Create: `backend/database/migrations/2026_11_27_090000_create_plans_table.php` (creates and seeds the 3 plans)
- Create: `backend/database/migrations/2026_11_27_090100_add_subscription_columns_to_businesses.php`
- Create: `backend/database/migrations/2026_11_27_090200_create_subscription_entries_table.php`
- Create: `backend/database/migrations/2026_11_27_090300_create_impersonation_logs_table.php`
- Create: `backend/database/migrations/2026_11_27_090400_migrate_hair_beauty_subscription.php`
- Create: `backend/database/migrations/2026_11_27_090500_add_super_admin_location_check.php`
- Create: `backend/app/Models/Plan.php`, `backend/app/Models/SubscriptionEntry.php`, `backend/app/Models/ImpersonationLog.php`
- Modify: `backend/app/Models/Business.php` (fillable + `plan()` belongsTo, `subscriptionEntries()` hasMany)
- Modify: `backend/tests/Feature/Tenancy/TenantSchemaGuardTest.php` (allowlist)
- Test: `backend/tests/Feature/Platform/SubscriptionSchemaTest.php`

**Interfaces:**
- Produces:
  - `Plan` (casts: `features` array, prices decimal:2, `is_active` bool)
  - `SubscriptionEntry`:
    - casts: dates as `date`, `amount` decimal:2, `voided_at` datetime
    - scope `notVoided()`
    - `belongsTo business, plan`
  - `Business` new fillable: `owner_name, address, tin, plan_id, trial_ends_at`; `trial_ends_at` cast date
  - DB:
    - `subscription_entries.type` CHECK in (subscription, addon, extension)
    - `billing_cycle` CHECK in (monthly, annual) or NULL
    - `addon_type` CHECK in (branch, user, sms) or NULL
    - `payment_method` CHECK in the 7 keys or NULL
    - CHECK `type <> 'subscription' OR (plan_id IS NOT NULL AND billing_cycle IS NOT NULL)`
    - CHECK `type <> 'extension' OR note IS NOT NULL`
    - CHECK `period_end >= period_start`
    - index `(business_id, voided_at)`
  - Grants: `SELECT, INSERT, UPDATE` on the new tables and `USAGE, SELECT` on their sequences to the app role (name from `config('database.connections.pgsql.username')`), as the `businesses` migration did.
  - `users_super_admin_no_location_check`: `role <> 'super_admin' OR location_id IS NULL`. Preflight: abort with a list if any super admin has a location.
  - `businesses.owner_name`: added nullable, set for id 1, then `SET NOT NULL`.

- [ ] **Step 1: Write `SubscriptionSchemaTest`:**
  - the 3 plans exist with the exact seed values
  - business 1 has `owner_name = 'SmartOne Company'`, plan `professional`, and exactly one non-voided entry with period 2026-11-26..2027-11-25 and amount 862500
  - inserting an `extension` without a note throws; inserting `payment_method = 'visa'` throws (savepoints)
  - a super admin with a location_id throws
- [ ] **Step 2: Run it.** Expected: FAIL.
- [ ] **Step 3: Implement.** Migrate with the owner connection, then do one `--step` round trip per new migration, newest first. Confirm the business and user counts are unchanged.
- [ ] **Step 4: Run** the test, `--filter=Tenancy` and the full suite. Expected: only the baseline failures.
- [ ] **Step 5: Commit** `feat(platform): plans, subscription entries and impersonation log schema`

---

### Task 2: `AccessStatus` service

**Files:**
- Create: `backend/app/Support/Subscription/AccessStatus.php`
- Test: `backend/tests/Unit/Subscription/AccessStatusTest.php` (Feature folder if it needs the DB)

**Interfaces:**
- Consumes: `Business`, `SubscriptionEntry` (Task 1)
- Produces: `final class AccessStatus`
  - readonly props:
    - `string $status`
    - `?Carbon $endsAt`
    - `?Carbon $graceEndsAt`
    - `?int $daysLeft` (days from today to `endsAt`; negative once past)
  - `static for(Business $b, ?Carbon $today = null): self` (today defaults to `now('Africa/Dar_es_Salaam')->startOfDay()`)
  - `static endsAt(Business $b): ?Carbon`: the max of `trial_ends_at` and non-voided `subscription`/`extension` `period_end` values (add-ons excluded)
  - `isWritable(): bool`: false for `inactive` and `read_only`
  - `toArray(): array` → `{status, ends_at (Y-m-d|null), grace_ends_at, days_left}`
- Rules: exactly the spec's status table. `trial` applies only when there is no non-voided `subscription` entry. A business with no trial and no entries is `read_only`.

- [ ] **Step 1: Write tests**, using fixed `$today` values:
  - trial day 30 → `trial`; trial day 31 → `grace`; day 37 → `grace`; day 38 → `read_only`
  - paid annual, last day → `active`; +1 → `grace`; +7 → `grace`; +8 → `read_only`
  - trial with a paid entry → `active`, not `trial`
  - two stacked annual entries → endsAt is the second's end
  - an extension after expiry restores `active`
  - a voided entry is ignored
  - an add-on doesn't move endsAt
  - `is_active = false` → `inactive` regardless of dates
  - `daysLeft` on the last active day = 0
- [ ] **Step 2: Run.** Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** (PASS).
- [ ] **Step 5: Commit** `feat(platform): derive business access status from subscription history`

---

### Task 3: Enforcement middleware + access in auth responses

**Files:**
- Create: `backend/app/Http/Middleware/EnsureBusinessAccess.php` (alias `business-access` in `backend/bootstrap/app.php`)
- Modify: `backend/routes/api.php`:
  - apply `business-access` to the authenticated business route group (the big `auth:sanctum` group)
  - NOT to `/platform/*`, `/auth/login`, `/auth/logout`, `/auth/me`
- Modify: `backend/app/Http/Controllers/Api/V1/Auth/MeController.php` (`payload()` adds `business.access` = `AccessStatus::for($business)->toArray()`)
- Test: `backend/tests/Feature/Platform/BusinessAccessMiddlewareTest.php`

**Interfaces:**
- Consumes: `AccessStatus` (Task 2)
- Produces:
  - **`inactive`** → 403 JSON `{code:'business_inactive', message}` for every method. The login endpoint already refuses inactive businesses (Project 1).
  - **`read_only`** → 403 `{code:'subscription_read_only', message}` for POST, PUT, PATCH and DELETE.
  - The read-only allowlist is the routes named `auth.logout` and `auth.impersonation.end` (Task 6). No POST export endpoints exist (verified: no export/report/pdf POST routes in `routes/api.php`).
  - `/auth/me` and login: `data.user.business.access` = `{status, ends_at, grace_ends_at, days_left}`. Super admin: `business` stays null.

- [ ] **Step 1: Write tests** (manipulate business 1's entries/trial inside the test transaction, or use a new business):
  - read-only: `GET /api/v1/products` → 200; `POST /api/v1/categories` → 403 `subscription_read_only`; `POST /api/v1/auth/logout` → 200
  - grace: `POST /categories` → 201
  - inactive: a token created BEFORE `is_active = false` gets 403 `business_inactive` on `GET /products` (Review Focus 2)
  - `/auth/me` includes `business.access.status`
  - a super admin hitting `/platform/businesses` is unaffected
- [ ] **Step 2: Run.** Expected: FAIL.
- [ ] **Step 3: Implement.** Compute the status once per request and attach it to the request attributes for reuse.
- [ ] **Step 4: Run** the test and the full suite (baseline only). Existing tests rely on business 1 being `active`, which Task 1's migration guarantees until 2027-11-25.
- [ ] **Step 5: Commit** `feat(platform): enforce read-only and inactive business access per request`

---

### Task 4: Platform API — businesses, wizard, locations

**Files:**
- Modify: `backend/app/Http/Controllers/Api/V1/Platform/BusinessController.php` (index enriched; add show, store, update, setActive)
- Create: `backend/app/Http/Controllers/Api/V1/Platform/BusinessLocationController.php` (store, update)
- Create: `backend/app/Http/Requests/Api/V1/Platform/StoreBusinessRequest.php`, `UpdateBusinessRequest.php`
- Create: `backend/app/Services/Platform/CreateBusiness.php`
- Modify: `backend/routes/api.php` (platform group)
- Test: `backend/tests/Feature/Platform/BusinessManagementTest.php`

**Interfaces:**
- Consumes:
  - `BusinessContext::run`
  - `AccessStatus`
  - `PhoneNumber::normalize`
  - global email/phone uniqueness rules (lowercase email, normalized phone, checked across all businesses), as in `StoreUserRequest`
- Produces (all under `auth:sanctum` + `super-admin`, prefix `/api/v1/platform`):
  - `GET /businesses?status=&expiring_within=30` → `data[]`: `{id, name, slug, industry, owner_name, phone (contact_phone), plan:{id,code,name}|null, is_active, users_count, access:{status,ends_at,grace_ends_at,days_left}}`
  - `GET /businesses/{id}` → the same plus:
    - `email, address, tin, trial_ends_at`
    - `users[]` (`id, name, email, phone, role, is_active`)
    - `locations[]` (`id, name, type, is_active`)
    - `entries[]` (all, including voided, newest first)
  - `POST /businesses` body:
    ```
    {
      name, industry, contact_phone, owner_name,
      contact_email?, address?, tin?,
      plan_id,
      start: 'trial' | 'payment',
      payment?: { billing_cycle, period_start?, amount, payment_method, payment_reference?, paid_at },
      admin: { name, email?, phone?, password },
      store_name = 'Main Store',
      shops: string[] (min 1)
    }
    ```
    → 201 `{data: {id}}`. Rules:
    - slug is generated from the name and made unique
    - `trial` sets `trial_ends_at` = today + 29 days (30 days including today)
    - `payment` creates a `subscription` entry
    - admin needs an email or a phone
    - everything happens in one owner-connection-safe DB transaction, with business-scoped rows created inside `BusinessContext::run($business)`
  - `PUT /businesses/{id}`: editable fields only (not plan; plan changes via payment)
  - `PATCH /businesses/{id}/active {is_active}`
  - `POST /businesses/{id}/locations {name, type: 'store'|'shop'}`
  - `PATCH /businesses/{id}/locations/{location} {name?, is_active?}`. Writes run inside `BusinessContext::run($business)`, and the location must belong to the business (404 otherwise).

- [ ] **Step 1: Write tests:**
  - the wizard creates a business + store + 2 shops + admin. The admin can log in and sees only its own locations.
  - validation 422 for a missing owner_name and for admin without email or phone
  - **Review Focus 4:** an admin email that already exists in business 1 → 422 and no new business row, by counting `businesses` before and after. Also force a failure after the business insert (e.g. a shop name over the length limit) → nothing remains.
  - `index` shows `access.status = 'trial'` for the new business; the `status=trial` filter works
  - deactivating blocks that business's existing admin token (403 `business_inactive`)
  - location store/update are scoped to the business; another business's location id → 404
  - a non-super-admin gets 403 on every route
- [ ] **Step 2: Run.** Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** the test and the full suite (baseline).
- [ ] **Step 5: Commit** `feat(platform): create and manage businesses, stores and shops`

---

### Task 5: Platform API — subscription entries, plans, revenue

**Files:**
- Create: `backend/app/Http/Controllers/Api/V1/Platform/SubscriptionEntryController.php` (store, void)
- Create: `backend/app/Http/Controllers/Api/V1/Platform/PlanController.php` (index, update)
- Create: `backend/app/Http/Controllers/Api/V1/Platform/RevenueController.php`
- Create: `backend/app/Services/Platform/RecordSubscriptionEntry.php`
- Modify: `backend/routes/api.php`
- Test: `backend/tests/Feature/Platform/SubscriptionEntryTest.php`, `PlanAndRevenueTest.php`

**Interfaces:**
- Consumes: `AccessStatus::endsAt`
- Produces:
  - `POST /platform/businesses/{id}/entries`
    - Body:
      - `type: subscription` — `plan_id, billing_cycle, period_start?, period_end?, amount, payment_method, payment_reference?, paid_at`
      - `type: addon` — `addon_type, addon_quantity (≥1), amount, payment_method?, payment_reference?, paid_at?`; the period defaults to today → current endsAt
      - `type: extension` — `days (1..366), note (required)`; amount 0
    - Defaults per spec:
      - subscription start = later of (today, endsAt + 1 day)
      - end = start + 1 month − 1 day or + 12 months − 1 day
      - extension start = endsAt + 1 day (or today + 0 if endsAt is null), end = endsAt + days
    - A `subscription` entry sets `businesses.plan_id`.
    - `payment_method`, `paid_at` required when amount > 0.
    - `created_by` = auth id.
    - Returns 201 with the entry and the new `access`.
  - `POST /platform/entries/{entry}/void {reason}` sets `voided_at`, `voided_by`, `void_reason`. Voiding twice → 422.
  - `GET /platform/plans`; `PUT /platform/plans/{plan}` (`name, monthly_price, annual_price, max_shops, max_users, max_products?, sms_per_month, features[], is_active`; code is immutable)
  - `GET /platform/revenue?from=&to=&business_id=` → `{ totals:{this_month,last_month,this_year}, by_month:[{month:'YYYY-MM', amount}] (last 12 months, zero-filled), payments:[{id, business:{id,name}, type, amount, payment_method, payment_reference, paid_at}], expiring:[{id,name,ends_at,days_left}] (next 30 days, status active/grace) }`. Excludes voided entries and amount = 0.

- [ ] **Step 1: Write tests:**
  - **Review Focus 3:** a read-only business; record a monthly payment, and the business's admin `POST /categories` → 201 on the very next request
  - renewal stacking: paying early on an active business starts the day after endsAt
  - add days 10 with a reason extends endsAt by 10; without a note → 422
  - an add-on doesn't change endsAt
  - voiding the only paid entry makes the business read_only again; voiding twice → 422
  - plan update persists, and the code can't change
  - revenue totals and by_month exclude voided entries and zero-amount entries; by_month has 12 rows
  - a non-super-admin gets 403
- [ ] **Step 2: Run.** Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** the tests and the full suite (baseline).
- [ ] **Step 5: Commit** `feat(platform): subscription entries, plans and revenue`

---

### Task 6: "Log in as" API

**Files:**
- Create: `backend/app/Http/Controllers/Api/V1/Platform/ImpersonationController.php` (start)
- Create: `backend/app/Http/Controllers/Api/V1/Auth/EndImpersonationController.php`
- Modify: `backend/routes/api.php`:
  - `POST /platform/businesses/{id}/impersonate`
  - `POST /auth/impersonation/end`, named `auth.impersonation.end`, under `auth:sanctum`
- Modify: `backend/app/Http/Middleware/EnsureSuperAdmin.php` if needed, so impersonation tokens can never pass (they belong to admins, so they already fail; assert it in a test)
- Test: `backend/tests/Feature/Platform/ImpersonationTest.php`

**Interfaces:**
- Produces:
  - start `{user_id}` →
    - 422 if the business is inactive or the user isn't an active `admin` of that business
    - otherwise creates `createToken('impersonation', ['*'], now()->addMinutes(120))` for that admin, writes `impersonation_logs` (with `token_id`, ip, user_agent)
    - returns `{data:{token, user: MeController::payload($admin), business:{id,name}, expires_at}}`
  - end: if the current token's name is `impersonation`, delete it and set the matching log's `ended_at`; otherwise 422
  - `/auth/me` for an impersonation token adds `data.impersonation = {expires_at}`; for normal tokens it's null

- [ ] **Step 1: Write tests (Review Focus 5):**
  - only a super admin can start
  - inactive business → 422; a seller target → 422
  - the log row is created
  - the returned token works on `GET /products` scoped to that business, and gets 403 on `/platform/businesses`
  - the token is refused after `travel(121)->minutes()`
  - end revokes it (next request 401) and sets `ended_at`
- [ ] **Step 2: Run.** Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** the tests and the full suite (baseline).
- [ ] **Step 5: Commit** `feat(platform): log in as a business admin with audit and expiry`

---

### Task 7: Business-side API — own subscription, add shop

**Files:**
- Create: `backend/app/Http/Controllers/Api/V1/BusinessSubscriptionController.php`
- Modify: `backend/app/Http/Controllers/Api/V1/LocationController.php` (add `store`)
- Modify: `backend/routes/api.php` (`GET /business/subscription`; `POST /locations`)
- Test: `backend/tests/Feature/Platform/BusinessSideSubscriptionTest.php`

**Interfaces:**
- Produces:
  - `GET /api/v1/business/subscription` (admin only, 403 otherwise) → `{plan:{code,name,max_shops,max_users,max_products,sms_per_month}, access:{...}, entries:[non-voided, newest first: {type, plan_name?, billing_cycle?, addon_type?, addon_quantity?, period_start, period_end, amount, paid_at, note}]}`. Payment references are excluded.
  - `POST /api/v1/locations {name}` (admin only) creates a `shop` in the caller's business. No plan limit yet (Project 3).

- [ ] **Step 1: Write tests:**
  - an admin sees only their business's entries; another business's entries are absent
  - a seller gets 403
  - an admin creates a shop and it appears in `GET /locations`
  - a seller gets 403
  - a read-only business gets 403 `subscription_read_only` on `POST /locations`
- [ ] **Step 2: Run.** Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** the tests and the full suite (baseline).
- [ ] **Step 5: Commit** `feat(business): own subscription view and add shop`

---

### Task 8: Frontend — business side (access banners, 403 handling, My subscription, add shop)

**Files:**
- Modify: `frontend/src/types/index.ts` (`BusinessAccess` type; `User.business.access`; `User.impersonation?`)
- Modify: `frontend/src/lib/axios.ts`:
  - 403 `business_inactive` → clear auth and redirect to `/biashara-kidigit?reason=inactive`
  - 403 `subscription_read_only` → `toast.error(message)` via sonner, then reject
- Create: `frontend/src/components/layout/SubscriptionBanner.tsx` (rendered in `AppLayout`)
- Create: `frontend/src/pages/SubscriptionPage.tsx`, `frontend/src/api/business.ts`
- Modify: `frontend/src/router.tsx` (`/subscription`, admin only), `frontend/src/components/layout/Sidebar.tsx` (admin link "Subscription")
- Modify: the page that lists locations for admins (find the `LocationController@index` consumer; if none lists them editable, add an "Add shop" button where locations are managed and say where) — add-shop dialog
- Modify: `frontend/src/pages/auth/LoginPage.tsx` (show `This business account is not active.` when `?reason=inactive`)
- Tests: `SubscriptionBanner.test.tsx`, `SubscriptionPage.test.tsx`, an axios interceptor test

**Interfaces:**
- Consumes: Task 3 access payload, Task 7 endpoints
- Banner rules (exact copy):
  - admin + `active`/`trial` with `days_left` 0..7 → `Your subscription ends in {N} days.` (`today` when N = 0), amber
  - admin + `grace` → `Your subscription ended on {ends_at}. Access becomes read-only on {grace_ends_at}.`, red
  - any role + `read_only` → `Read-only: your subscription has expired. You can view and export data. Contact Biashara Kidigit to renew.`, red
  - nothing otherwise
  - `trial` additionally shows `Free trial` in the admin banner text when within 7 days
- The banner re-reads `/auth/me` on load (TanStack Query key `['me']`, staleTime 5 min) so the status stays fresh after a payment.

- [ ] **Step 1: Write tests:**
  - the banner matrix (admin/seller × active-far / active-3-days / grace / read_only)
  - the interceptor shows a toast for `subscription_read_only` and redirects for `business_inactive`
  - SubscriptionPage renders the plan, end date and history
- [ ] **Step 2: Run** `npx vitest run`. Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** `npx vitest run` and `npx tsc -b` (green).
- [ ] **Step 5: Commit** `feat(frontend): subscription banners, read-only handling, my subscription, add shop`

---

### Task 9: Frontend — Super Admin businesses, wizard, detail, log in as

**Files:**
- Modify: `frontend/src/api/platform.ts` (all Task 4/5/6 endpoints, typed)
- Modify: `frontend/src/pages/platform/BusinessesPage.tsx`:
  - columns: Name, Industry, Owner, Plan, Status badge, Ends, Days left
  - filters: status and "Expiring in 30 days"
  - "New business" button
- Create: `frontend/src/pages/platform/NewBusinessPage.tsx` (one page, sections per spec; RHF + Zod; shops as a dynamic list, min 1)
- Create: `frontend/src/pages/platform/BusinessDetailPage.tsx`:
  - details edit
  - activate/deactivate with confirm
  - users table
  - locations add/rename/toggle
  - entries table with void (reason prompt)
  - dialogs: Record payment, Add add-on, Add days, Log in as (choose admin)
- Create: `frontend/src/components/layout/ImpersonationBanner.tsx` (rendered in `AppLayout` when `user.impersonation`)
- Modify: `frontend/src/contexts/AuthContext.tsx`:
  - `startImpersonation(token, user)` saves the current `auth_token`/`auth_user` to `platform_auth_token`/`platform_auth_user`, then logs in with the impersonation token and navigates to `/`
  - `endImpersonation()` calls `/auth/impersonation/end` (ignoring errors), restores the platform token and user, and navigates to `/platform/businesses/{id}`
  - on a 401 during impersonation, restore the platform session instead of logging out fully
- Modify: `frontend/src/router.tsx` (`/platform/businesses/new`, `/platform/businesses/:id`)
- Tests: `NewBusinessPage.test.tsx`, `BusinessDetailPage.test.tsx`, `ImpersonationBanner.test.tsx`, AuthContext impersonation round-trip test

**Interfaces:**
- Payment dialog pre-fills the amount from the chosen plan and cycle (`monthly_price`/`annual_price`).
- Impersonation banner copy: `Viewing {business} as {admin} — Exit`. It's fixed at the top, with an amber background.

- [ ] **Step 1: Write tests:**
  - the wizard requires owner name and at least 1 shop, and submits the exact payload shape from Task 4
  - the detail page lists entries with a voided style
  - the Add days dialog requires a reason
  - the impersonation round trip restores the super admin token in localStorage (Review Focus 5)
- [ ] **Step 2: Run.** Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** `npx vitest run` and `npx tsc -b`.
- [ ] **Step 5: Commit** `feat(frontend): super admin business management and log in as`

---

### Task 10: Frontend — Plans and Revenue pages

**Files:**
- Create: `frontend/src/pages/platform/PlansPage.tsx` (editable table/forms per plan; features as checkboxes from the 8 known keys)
- Create: `frontend/src/pages/platform/RevenuePage.tsx`:
  - 3 stat tiles (this month, last month, this year)
  - a recharts bar chart of `by_month`, following the project's existing chart styling
  - a payments table with date range and business filters
  - an expiring list
- Modify: `frontend/src/components/layout/PlatformLayout.tsx` (nav: Businesses, Plans, Revenue)
- Modify: `frontend/src/router.tsx`
- Tests: `PlansPage.test.tsx`, `RevenuePage.test.tsx`

- [ ] **Step 1: Write tests:**
  - plans save sends the edited prices
  - revenue renders the totals formatted as TZS and the expiring list
- [ ] **Step 2: Run.** Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** `npx vitest run` and `npx tsc -b`.
- [ ] **Step 5: Commit** `feat(frontend): plans editor and revenue view`

---

### Task 11: Scratch-database verification and deploy runbook

**Files:**
- Create: `ops/runbooks/2026-11-27-subscriptions-deploy.md`

Steps:
- [ ] **Step 1: Scratch-DB proof.** Reuse the Project 1 method:
  - make a throwaway `hairbeauty_scratch_*` database at the pre-Project-2 state (all 2026_11_26 migrations applied, plus data); never touch `hairbeauty`
  - run the new migrations exactly as `docker-start.sh` does, and confirm they complete
  - confirm business 1 shows Professional, `active`, ends 2027-11-25
  - seed a super admin with a location in a second scratch DB and confirm the 090500 preflight aborts before anything changes
  - drop the scratch DBs and record the commands and outputs
- [ ] **Step 2: Write the runbook.** Mirror Project 1's runbook:
  - backup
  - pre-check SQL for super admins with a location
  - deploy (push to the Railway deploy branch)
  - verification SQL: 3 plans exist; business 1's plan, owner and entry; `SELECT count(*) FROM businesses WHERE owner_name IS NULL` = 0
  - smoke test: admin sees no banner (ends 2027); super admin creates a test business via the wizard, records a payment, adds days, logs in as its admin and exits
  - rollback notes
- [ ] **Step 3: Final runs.** Full backend suite (baseline by name), `npx vitest run`, `npx tsc -b`.
- [ ] **Step 4: Commit** `docs(ops): subscriptions deploy runbook`
