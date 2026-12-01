# Plan Limits, Features, Modules & Direct-to-Shop Purchases — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development. Steps use checkbox (`- [ ]`) syntax.

**Goal:** Each business gets exactly what it pays for:
- plan features locked below their plan, shown with a lock
- optional modules visible only when the Super Admin ticks them
- shop, user and product limits (plan plus active add-ons) enforced without race conditions

It also adds receiving purchases directly into a shop.

**Architecture:**
- One `Entitlements` service, computed per request and memoised in a request attribute, like `AccessStatus`.
- Route middleware `feature:{key}` / `module:{key}`, plus in-controller checks for the shared endpoints.
- `assertCanAdd()` under a business row lock in each create or reactivate path.
- Entitlements exposed on `/auth/me` and login, so the React nav and forms can lock, hide and show usage.

**Tech Stack:** Laravel 12 / PHP 8.4, PostgreSQL 17 (RLS), Pest 4; React 19 + TS + TanStack Query 5; Vitest 4.

**Spec:** `docs/superpowers/specs/2026-11-30-plan-limits-modules-design.md` (approved, including the Addendum)

## Global Constraints

- PHP binary `"/c/laragon/bin/php/php-8.4.12-nts-Win32-vs17-x64/php"` ($PHP).
- Never run `migrate:fresh` / `refresh` / `reset` / `db:seed` on the dev DB `hairbeauty`. Apply with `migrate --database=pgsql_owner`. `--step` round-trip only your own new migration.
- Migrations: preflight-before-change, one transaction, faithful `down()`.
- Backend baseline: 9 known failures by name:
  - DashboardSaloon
  - Purchasing
  - SaloonCenterRls ×2
  - SendReportCommand ×2
  - ReferenceTables LocationSeeder
  - UatSeeder
  - UserModel token

  No new failures. Frontend must stay green and `npx tsc -b` clean.
- Tests that expect a DB error use nested `DB::transaction` savepoints.
- Git: stage only your files; trailer `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`; **never push** (Railway deploys this branch).
- Some files use CRLF; verify every edit landed. Commit in small steps. Run the full backend suite once at the end of each task, with a 600000 ms timeout.
- **Exact keys:**
  - features: `Plan::FEATURES` = existing 8 + `ai_reports`, `asked_products`
  - modules: `Business::MODULES` = `customers`, `saloon_center`, `attendance`, `distribution`, `expiry_tracking`, `wholesale_tier`
  - limits: `shops`, `users`, `products`
  - roles for `direct_purchase_roles`: `admin`, `store_keeper`, `seller`; the default when absent is `["admin","store_keeper"]`
- **Error bodies** (exact codes; messages as in the spec):
  - 403 `{code:"plan_feature_locked", feature, required_plan, message}`
  - 403 `{code:"module_disabled", module, message}`
  - 422 `{code:"plan_limit_reached", limit, max, used, message}`
- **Hair & Beauty:** business 1 gets all 6 modules. The Professional plan gains `ai_reports` and `asked_products`. Nothing Hair & Beauty uses today may become locked or hidden.
- **Feature → route mapping** (gate exactly these):
  - `bank_cash`: `/bank/summary`, `/bank-deposits*`, `/bank-withdrawals*`. Do NOT gate `/reports/sales` — sales records are on every plan.
  - `purchase_forecast`: `/purchases/forecast`
  - `branch_transfers`: `/distributions/suggested-movements`, plus `POST /distributions` whose source is a shop (in-controller)
  - `attendance`: `/attendance*` (also module `attendance`)
  - `consolidated_dashboard`: the dashboard "All shops" view (in-controller)
  - `branch_comparison`: `/charts/*` (Graphical View)
  - `excel_pdf_reports`: `/reports/weekly`, `/reports/monthly` (PDF), scheduled emailed reports, and any CSV/Excel export endpoint or frontend export button found by grep
  - `ai_reports`: `/ai-reports/*`, and the slow-products endpoint if it is used only by the AI report page (check its other consumers first)
  - `asked_products`: `/asked-products*`
- **Module → route mapping:**
  - `customers`: `/clients*`, plus `client_id` on `POST /sales` (in-request); top-clients is also behind `ai_reports`
  - `saloon_center`: `/saloon-*`
  - `attendance`: `/attendance*`
  - `distribution`: `/distributions*` (all)
  - `expiry_tracking`: `/stock/alerts/expiry`; batch expiry fields are ignored when off
  - `wholesale_tier`: POS uses retail always (in sale pricing)

## Review Focus

1. **Hair & Beauty regression.** Every screen and endpoint business 1 uses today still works after the migration: Professional with all modules. Pinned in Task 3: a test hits each gated route as a business-1 admin and expects non-403.
2. **Limit race.** Two concurrent creates at the limit allow only one through. Pinned in Task 4: a real two-connection test or a lock assertion.
3. **Add-on expiry.** The limit drops back on the day after an add-on's `period_end`, with no event or job. Pinned in Task 2.
4. **Direct-to-shop purchase stock.** The movement lands at the chosen shop. Corrections then treat that shop as the receiving location, and `addLine` writes to it. Pinned in Task 5.
5. **No screen-only gating.** Every locked or disabled thing is refused by the API, not just hidden. Pinned in Task 3: the route mapping tests.

---

### Task 1: Schema

- **Create:** `backend/database/migrations/2026_12_01_090000_add_modules_settings_and_features.php`
  - `businesses.modules` jsonb NOT NULL default `'[]'`
  - `businesses.settings` jsonb NOT NULL default `'{}'`
  - business 1 `modules` = all six
  - append `ai_reports` and `asked_products` to the professional plan's `features` if missing
  - `down()` drops both columns and removes the two keys from professional
  - preflight: business 1 and the professional plan exist
- **Modify:**
  - `backend/app/Models/Plan.php`: `FEATURES` adds the 2 keys
  - `backend/app/Models/Business.php`: `MODULES` constant; `modules` and `settings` array casts
  - frontend `PLAN_FEATURES` labels in `frontend/src/api/platform.ts`: "AI reports", "Most-asked products"
  - `PlanController` validation, through `Plan::FEATURES`
- **Test:** `backend/tests/Feature/Plans/ModulesSchemaTest.php`
  - business 1 has all modules
  - professional has both new keys
  - a new business defaults to `[]` / `{}`
  - plan update accepts the new keys
- [ ] Write the test → FAIL → implement → migrate + round trip → test + Tenancy + full suite → commit `feat(plans): modules, settings and two new plan features`

### Task 2: Entitlements service, `/me` exposure, Super Admin modules

- **Create:** `backend/app/Support/Subscription/Entitlements.php`, with the interface from the spec "Entitlements service":
  - `for(Business)`, `features`, `modules`, `hasFeature`, `hasModule`
  - `requiredPlanFor(feature)`: the cheapest active plan by `monthly_price` that includes the feature
  - `limit(name)`: `{max: ?int, used: int}`
  - `canAdd(name, n=1)`
  - `assertCanAdd(name, n=1)`: throws a 422 HttpResponseException with the exact body
  - `directPurchaseRoles()`
  - `toArray()`
  - memoised per request through the request attribute `business_entitlements`
- **Counting:**
  - shops = active locations with `type='shop'`
  - users = active users of the business (scope-free query filtered by `business_id`)
  - products = all products
  - max = plan max + the sum of active (non-voided, today in `[period_start, period_end]` EAT) add-on quantities: `branch` for shops, `user` for users; products have no add-on
- **Modify:**
  - `MeController::payload` adds `business.entitlements` = `toArray()`, with shape `{plan:{code,name}|null, features, modules, limits:{shops:{max,used},users:{...},products:{...}}, direct_purchase_roles, locked:{feature:required_plan_name}}`
  - Platform `BusinessController@show` adds `modules` and `limits`
  - new `PATCH /platform/businesses/{id}/modules {modules: string[]}`: validated against `Business::MODULES`, distinct, Super Admin only
- **Test:** `backend/tests/Feature/Plans/EntitlementsTest.php`
  - features per plan
  - modules
  - an add-on raises the limit; the day after `period_end` it doesn't (Review Focus 3, with fixed today values)
  - voided add-on ignored
  - NULL `max_products` gives unlimited
  - `requiredPlanFor('bank_cash')` = Business
  - `/me` shape
  - the modules PATCH: validation, 403 for non-super-admin, and a business-side effect on the next request
- [ ] Write the test → FAIL → implement → full suite → commit `feat(plans): entitlements service and modules management`

### Task 3: Feature and module enforcement

- **Create:**
  - `backend/app/Http/Middleware/RequireFeature.php` (alias `feature`)
  - `backend/app/Http/Middleware/RequireModule.php` (alias `module`)
  - both with the exact error bodies; super admin requests pass through (they have no business)
- **Modify:**
  - `backend/routes/api.php`: wrap routes per the Global Constraints mappings, without moving routes out of `business-access`
  - `DistributionController@store`: a shop source needs `branch_transfers`
  - `SaleController@store` / its request: `client_id` needs `customers`; pricing uses retail when `wholesale_tier` is off
  - `DashboardController`:
    - accepts `location_id`
    - without `consolidated_dashboard`, an admin request with no `location_id` returns the first active shop's data plus `shops: [{id, name}]`
    - an explicit "all" (`location_id=all`) without the feature → 403
  - Purchase/batch creation: ignore expiry fields when `expiry_tracking` is off
  - `RunsPerBusiness` (scheduled reports): skip businesses without `excel_pdf_reports`
- **Test:** `backend/tests/Feature/Plans/FeatureGatingTest.php`
  - for each mapped route: a Starter business with no modules → the right 403 code
  - business 1 (Professional with all modules) → not 403 (Review Focus 1)
  - each in-controller case
  - the dashboard picker shape
  - scheduled report skip
  - super admin unaffected
- [ ] Write the test → FAIL → implement → full suite. Existing tests must still pass, because business 1 keeps everything. → commit `feat(plans): enforce plan features and modules`

### Task 4: Limits enforcement

- **Modify the create and reactivate paths:**
  - `LocationController@store` and `@update` (`is_active` false→true, shops only)
  - `UserController@store` and `@update` (reactivation)
  - `ProductController@store`
  - Platform `BusinessLocationController@store` and `@update`: Super Admin NOT limited. When over the limit, the response gets `warning: "Over plan limit: {used}/{max} shops"`.
  - The platform new-business wizard: no limit check (the plan was just chosen), but validate that the number of shops is ≤ plan max_shops, or return a warning.
- **Mechanism:** inside a `DB::transaction`, `SELECT … FROM businesses WHERE id = ? FOR UPDATE`, then `Entitlements::assertCanAdd()`, then the insert or update.
- **Test:** `backend/tests/Feature/Plans/LimitsTest.php`
  - at the limit → 422 exact body for each path
  - an add-on lifts the limit
  - existing over-limit records keep working (edit allowed, the list still shows them)
  - Super Admin allowed with a warning
  - **concurrency** (Review Focus 2): two connections — one holds the business row lock while the other's create waits or fails — or a lock assertion if a true parallel test isn't feasible, documented
- [ ] Write the test → FAIL → implement → full suite → commit `feat(plans): enforce shop, user and product limits`

### Task 5: Direct-to-shop purchases and business settings

- **Modify:**
  - `StorePurchaseRequest` / `PurchaseController@store`:
    - accepts `location_id`, which must be the business's store or an active shop
    - store requires the `distribution` module plus role admin/store_keeper
    - shop requires the role in `directPurchaseRoles()`; a seller only into their own `location_id`
    - default: the store when `distribution` is on; otherwise `location_id` is required
    - the stock movement goes to that location
  - `PurchaseCorrection::addLine`: write the movement to the purchase's receiving location (the location of its original `purchase` movement), per the Addendum
  - Verify `availability`/`plan()` already use the receiving location as "store", and that the receiving shop can't also appear in allocations
- **Create:** `PUT /api/v1/business/settings {direct_purchase_roles: string[]}`
  - admin only
  - validated against the 3 roles, distinct, must include `admin`
  - stored in `businesses.settings`
- **Test:** `backend/tests/Feature/Purchases/DirectToShopPurchaseTest.php`
  - admin buys into a shop: the movement lands at the shop (Review Focus 4)
  - a seller with the setting: own shop OK, other shop 403
  - a seller without the setting → 403
  - store purchase with `distribution` off → 422/403 per the spec
  - the correction of a shop purchase reduces from that shop first
  - addLine writes to the shop
  - the settings endpoint: validation and admin-only
- [ ] Write the test → FAIL → implement → full suite → commit `feat(purchases): receive purchases directly into a shop`

### Task 6: Frontend — business side

- **Types:** `User.business.entitlements` in `frontend/src/types/index.ts`.
- **Hook:** `useEntitlements()`, reading from the `['me']` query so it refreshes, with a fallback to the auth user.
- **Navigation** (Sidebar):
  - items tagged with `feature` and/or `module`
  - module off → hidden
  - feature locked → shown with a lucide `Lock` icon and the tooltip `Available on {Plan} plan — contact Biashara Kidigit`
  - a locked route renders `UpgradePage` with the same text
- **Axios interceptor:** `plan_feature_locked` and `module_disabled` show a toast with the message. `plan_limit_reached` is NOT toasted globally; forms show it.
- **Sale form:** the client field shows only with `customers`; wholesale pricing UI shows only with `wholesale_tier`.
- **Product form:** expiry fields only with `expiry_tracking`; wholesale fields only with `wholesale_tier`.
- **Purchase form:**
  - "Receive into" selector: store (if `distribution` and the role allows) plus shops (if the role is in `direct_purchase_roles`; a seller sees only their own)
  - form hidden for roles allowed neither
  - the Purchases nav for sellers appears only if `seller` is in `direct_purchase_roles`
- **Dashboard:** a shop picker for admins; an "All shops" option only with `consolidated_dashboard`.
- **Usage badges with add buttons disabled when full:**
  - Users page "Users: 7 of 10"
  - Subscription page Shops "Shops: 2 of 3"
  - Products page "Products: 1,240 of 2,000" or "unlimited"
- **New admin Settings page** (route `/settings`, sidebar "Settings"): checkboxes "Who can receive purchases directly into a shop", with admin always checked and disabled.
- **Tests:**
  - the nav matrix (hidden / locked / normal)
  - upgrade page
  - toasts
  - form field visibility
  - purchase "Receive into" options per role
  - the dashboard picker
  - usage badges and disabled add
  - the Settings page save payload
- [ ] Write the tests → FAIL → implement → `npx vitest run` + `npx tsc -b` → commit in small steps (`feat(frontend): ...`)

### Task 7: Frontend — Super Admin

- Business detail page:
  - **Modules card:** six checkboxes with labels — Customers, Saloon Center, Attendance, Store→shop distribution, Expiry tracking, Wholesale price tier — saving through `PATCH /platform/businesses/{id}/modules`
  - **Usage card:** shops, users and products used/max, including add-ons
  - the location add response warning shown as a toast
- Tests: modules save payload; usage card render; warning toast.
- [ ] Commit `feat(frontend): super admin modules and usage`

### Task 8: Scratch DB proof, runbook, final runs

- [ ] Scratch DB (`hairbeauty_scratch_*`, never `hairbeauty`), in production state (everything through 2026_11_30), with business 1 plus an extra Starter business:
  - run the chain
  - business 1 has all modules
  - professional features include the 2 new keys
  - the extra business has `modules = []`
  - `down()` round trip
  - drop, with proof
- [ ] Runbook `ops/runbooks/2026-12-01-plan-limits-deploy.md`, in the Project 2 runbook style:
  - backup without `--no-owner`
  - restore order safe: drop new objects first, `--single-transaction --exit-on-error`
  - verification SQL
  - smoke test:
    1. Hair & Beauty sees everything as before
    2. a Starter test business shows locks on Bank, Forecast, AI reports, Most-asked, Graphical View and PDF reports, with Customers, Saloon, Attendance and Distribution hidden
    3. its second shop is refused
    4. the Super Admin ticks Customers and it appears
    5. buy straight into a shop
- [ ] Final runs: full backend (baseline by name), vitest, tsc. Commit `docs(ops): plan limits deploy runbook`.
