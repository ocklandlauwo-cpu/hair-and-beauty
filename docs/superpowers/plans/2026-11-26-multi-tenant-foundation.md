# Multi-Business Foundation & Hair & Beauty Migration — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Make the system multi-business: every business-owned row carries `business_id`, PostgreSQL refuses cross-business access, Hair & Beauty becomes business #1 unchanged, login moves to `/biashara-kidigit` with email-or-phone, and a Super Administrator account exists.

**Architecture:** A new `businesses` table. Each business table gets a `business_id` column whose DB default comes from a new `app.business_id` session variable, plus one RESTRICTIVE RLS policy per table that AND-s with the existing role/location policies. A `BusinessContext` service holds the current business id in PHP, sets the session variable (request middleware, console commands, tests), and feeds a model trait. `users` stays outside RLS (login needs it) and is scoped in the app layer.

**Tech Stack:** Laravel 12 / PHP 8.4, PostgreSQL 17 RLS, Pest 4, React 19 + TypeScript + React Router 7 + Zod 4, Vitest 4.

**Spec:** `docs/superpowers/specs/2026-11-26-multi-tenant-saas-design.md` (Part B)

## Global Constraints

- PHP binary: always `"/c/laragon/bin/php/php-8.4.12-nts-Win32-vs17-x64/php"`, never bare `php` (bare resolves to PHP 7.4). Below, `$PHP` means this path.
- Never run `migrate:fresh`, `migrate:refresh`, `migrate:reset` or `db:seed` on the local DB. Apply new migrations with `$PHP artisan migrate --database=pgsql_owner` only.
- Tests run against the dev DB inside transactions. 9 count-based tests already fail because of real data. Compare against a baseline, not against "all green".
- Migrations use `protected $connection = 'pgsql_owner';` (existing convention).
- Hair & Beauty business: id `1`, name `Hair & Beauty Intelligence`, slug `hair-beauty`, industry `beauty`.
- Session variable name: `app.business_id`. Policy name on every tenant table: `business_isolation`.
- Login URL path: `/biashara-kidigit`. Brand: **Biashara Kidigit**, tagline **Biashara Yako, Mkononi Mwako**.
- Role value for the platform admin: `super_admin`.
- Branch: work on `feature/multi-tenant-foundation` off `develop`; push to `develop` after merge.

**Tenant tables (exact list, used by Tasks 2, 3 and 5):**
`locations, categories, products, batches, purchases, purchase_items, stock_movements, distributions, distribution_items, clients, sales, sale_items, reconciliations, expenses, attendance, news, asked_products, providers, saloon_services, saloon_sales, saloon_tools, bank_deposits, bank_withdrawals`

**Non-tenant allowlist (schema guard):**
`businesses, users, migrations, jobs, job_batches, failed_jobs, cache, cache_locks, sessions, password_reset_tokens, personal_access_tokens, permissions, roles, model_has_permissions, model_has_roles, role_has_permissions`

## Review Focus

1. **Context-less code paths** (scheduler, artisan commands, sync queue jobs) silently see zero rows once the restrictive policy is live. Expect every such path to run inside `BusinessContext::run`. Pinned by the Task 8 report test.
2. **Phone formats:** `0754 405 596`, `+255754405596`, `255754405596` and `0754-405-596` must all log in to the same user. Pinned in Task 6.
3. **Duplicate phones already in production** must stop the migration with a readable list, never truncate or merge data. Pinned in Task 3.
4. **Super admin with no business context** must not crash any business endpoint (it gets empty data or 403, never a 500). Pinned in Task 7.
5. **A row created by a DB trigger or a `SECURITY DEFINER` function** (e.g. stock movements written by triggers) must still get the right `business_id` from the session default. Pinned in Task 2 (insert via the purchase flow).

---

### Task 1: `businesses` table, `Business` model, `BusinessContext` service

**Files:**
- Create: `backend/database/migrations/2026_11_26_090000_create_businesses_table.php`
- Create: `backend/app/Models/Business.php`
- Create: `backend/app/Support/BusinessContext.php`
- Modify: `backend/tests/TestCase.php` (set context to business 1 in `setUp`, clear in `tearDown`)
- Test: `backend/tests/Feature/Tenancy/BusinessContextTest.php`

**Interfaces:**
- Produces:
  - `App\Models\Business` (fillable: `name, slug, industry, contact_phone, contact_email, is_active`; casts `is_active` boolean; `hasMany users()`)
  - `App\Support\BusinessContext` (static API):
    - `set(?int $businessId): void` sets the PHP value and `set_config('app.business_id', '<id or empty>', false)`
    - `id(): ?int`
    - `clear(): void` equals `set(null)` plus `RESET app.business_id`
    - `run(Business|int $business, callable $fn, string $role = 'admin'): mixed` saves the previous business/role/location GUCs, sets business + `app.role` = `$role` + `app.location_ids` = `[]`, calls `$fn`, and restores everything in `finally`

Migration: `businesses` columns per spec §1 (`name` string 150, `slug` string 80 unique, `industry` string 50, `contact_phone` string 20 nullable, `contact_email` nullable, `is_active` bool default true, timestamps). In the same migration, insert row id 1 (Hair & Beauty constants above) and `SELECT setval('businesses_id_seq', (SELECT MAX(id) FROM businesses))`. `GRANT SELECT ON businesses TO` the app role (read the name from `config('database.connections.pgsql.username')`). Writes go through the app role too, so grant `INSERT, UPDATE` as well. `db:bootstrap` re-grants on deploy anyway.

- [ ] **Step 1: Write failing tests** in `BusinessContextTest.php`:
  - `business 1 exists as Hair & Beauty`: `Business::find(1)->slug === 'hair-beauty'`
  - `set() writes the session variable`: after `BusinessContext::set(1)`, `DB::selectOne("select current_setting('app.business_id', true) v")->v === '1'` and `BusinessContext::id() === 1`
  - `run() restores previous context`: with context 1 set, call `run(2-or-a-new-business, fn)` and assert that inside `id()` is the new id and `current_setting('app.role')` is `'admin'`; after it, `id() === 1` and the role is back to its previous value, even when `$fn` throws (assert with `expect(fn() => ...)->toThrow()` then re-check)
- [ ] **Step 2: Run** `cd backend && $PHP artisan test --filter=BusinessContextTest`. Expected: FAIL (class/table missing).
- [ ] **Step 3: Implement** the migration, model and service. Run `$PHP artisan migrate --database=pgsql_owner`.
- [ ] **Step 4: Update `TestCase`:** `setUp` calls `BusinessContext::set(1)` after the existing GUC lines. `tearDown` calls `BusinessContext::clear()` inside the existing try.
- [ ] **Step 5: Run** the filter again. Expected: PASS. Run the full suite (`$PHP artisan test`) and record the failing-test list as the **baseline** in the task notes.
- [ ] **Step 6: Commit** `feat(tenancy): businesses table and BusinessContext service`

---

### Task 2: `business_id` + isolation policy on all tenant tables

**Files:**
- Create: `backend/database/migrations/2026_11_26_090100_add_business_id_to_tenant_tables.php`
- Test: `backend/tests/Feature/Tenancy/TenantSchemaGuardTest.php`
- Test: `backend/tests/Feature/Tenancy/RlsIsolationTest.php`

**Interfaces:**
- Consumes: `BusinessContext::set/run`, `Business` (Task 1)
- Produces: every tenant table has `business_id bigint NOT NULL DEFAULT NULLIF(current_setting('app.business_id', true), '')::bigint REFERENCES businesses(id)`, an index `<table>_business_id_index`, and policy `business_isolation` (RESTRICTIVE, FOR ALL, USING + WITH CHECK `business_id = NULLIF(current_setting('app.business_id', true), '')::bigint`). Uniques: `categories (business_id, name)`, `products (business_id, sku)`.

Migration `up()` in one transaction, per table in the tenant list: add nullable column → `UPDATE <t> SET business_id = 1` → `SET DEFAULT …` → `SET NOT NULL` → FK + index → create policy. Then swap the two unique constraints (look up the existing constraint names from `pg_constraint`; they are Laravel defaults `categories_name_unique`, `products_sku_unique`). `down()` reverses in reverse order and restores the original uniques.

- [ ] **Step 1: Write `TenantSchemaGuardTest`:**
  - `every public table is either allowlisted or tenant-scoped`: query `information_schema.tables` (schema `public`, type `BASE TABLE`). For each table not in the allowlist, assert that `information_schema.columns` has `business_id` with `is_nullable = 'NO'`, and that `pg_policies` has `policyname = 'business_isolation'` with `permissive = 'RESTRICTIVE'`. The failure message names the offending table.
- [ ] **Step 2: Write `RlsIsolationTest`** (create business B via `Business::create`, then insert B's fixtures inside `BusinessContext::run($b, …)` using the same `DB::table()->insertGetId` style as `tests/Feature/Schema/RlsPoliciesTest.php`):
  - `rows from another business are invisible`: B's location, category, product and sale are not returned by `DB::table(...)->where('id', …)->first()` under context 1 (assert `null`)
  - `rows default to the current business`: insert a category under context 1 without `business_id`, then `business_id === 1`
  - `cannot insert a row for another business`: under context 1, inserting a category with `business_id => $b->id` throws `QueryException` (RLS violation)
  - `no context sees nothing`: after `BusinessContext::clear()`, `DB::table('products')->count() === 0`
  - `stock views are isolated`: B's product has stock in B (a `stock_movements` row inserted under B). Under context 1, `DB::table('v_current_stock')->where('product_id', $bProduct)->count() === 0`
  - `same category name allowed in two businesses`: insert `'Shampoo'` in 1 and in B without error; inserting `'Shampoo'` twice in 1 throws
  - `trigger-written rows inherit business` (Review Focus 5): under context B, run a purchase insert that fires the existing stock trigger path (purchase + purchase_item + stock_movement as `PurchaseTest` does), then assert the resulting `stock_movements` row has `business_id = B`
- [ ] **Step 3: Run** `$PHP artisan test --filter=Tenancy`. Expected: FAIL.
- [ ] **Step 4: Implement the migration**, then run `$PHP artisan migrate --database=pgsql_owner`.
- [ ] **Step 5: Review each `SECURITY DEFINER` function** (`grep -rn "SECURITY DEFINER" database/migrations`) and confirm that it reads or writes only by ids from `NEW`/arguments. Record the result in the commit body. If any one scans broadly, add `AND business_id = NULLIF(current_setting('app.business_id', true), '')::bigint` to it in this migration.
- [ ] **Step 6: Run** the Tenancy tests (PASS), then the full suite. Expected: no failures beyond the Task 1 baseline.
- [ ] **Step 7: Commit** `feat(tenancy): business_id and RLS isolation on tenant tables`

---

### Task 3: users — `business_id`, `super_admin` role, unique normalized phone

**Files:**
- Create: `backend/app/Support/PhoneNumber.php`
- Create: `backend/database/migrations/2026_11_26_090200_add_tenancy_columns_to_users.php`
- Modify: `backend/app/Models/User.php` (add `business_id` cast int, `phone` mutator using `PhoneNumber::normalize`, `business()` belongsTo, `isSuperAdmin(): bool`)
- Modify: `backend/database/factories/UserFactory.php` (`'business_id' => 1` by default; new `superAdmin()` state with `role => 'super_admin', business_id => null, location_id => null`)
- Test: `backend/tests/Unit/PhoneNumberTest.php`, `backend/tests/Feature/Tenancy/UserTenancySchemaTest.php`

**Interfaces:**
- Produces:
  - `App\Support\PhoneNumber::normalize(string $raw): string` strips non-digits; `0XXXXXXXXX` (10 digits) → `255XXXXXXXXX`; `255XXXXXXXXX` stays; anything else returns the digits unchanged
  - `users.business_id` nullable FK to businesses (NULL only for `super_admin`) with a DB CHECK: `(role = 'super_admin') = (business_id IS NULL)`
  - `users.role` allows `super_admin`. The column is a Laravel enum, which is a CHECK constraint in PG: drop `users_role_check` and re-create it with the 4 values.
  - `users.phone` unique (nullable)

Migration order: add nullable `business_id` → set it to 1 for all users → normalize existing phones in PHP (`PhoneNumber::normalize`, via the owner connection) → **duplicate check:** `SELECT phone, string_agg(email, ', ') … GROUP BY phone HAVING count(*) > 1`. If any rows come back, throw `RuntimeException("Duplicate phone numbers: …")` listing each phone and its emails, before any constraint is added → add unique + role check + business CHECK.

- [ ] **Step 1: Write `PhoneNumberTest`** with a dataset: `'0754 405 596' → '255754405596'`, `'+255754405596' → '255754405596'`, `'255754405596' → '255754405596'`, `'0754-405-596' → '255754405596'`.
- [ ] **Step 2: Write `UserTenancySchemaTest`:** factory user has `business_id === 1`; `User::factory()->superAdmin()->create()` succeeds with null business; creating `role => 'seller', business_id => null` throws `QueryException`; two users with phones `'0754405596'` and `'+255754405596'` → the second throws `QueryException` (same normalized value).
- [ ] **Step 3: Run** both. Expected: FAIL.
- [ ] **Step 4: Implement**; migrate with the owner connection.
- [ ] **Step 5: Run** both (PASS) and the full suite (baseline only).
- [ ] **Step 6: Commit** `feat(tenancy): users business_id, super_admin role, unique phone`

---

### Task 4: `BelongsToBusiness` trait on tenant models + users app-layer scoping

**Files:**
- Create: `backend/app/Models/Concerns/BelongsToBusiness.php`
- Modify: every tenant model in `backend/app/Models/` (`AskedProduct, Attendance, BankDeposit, BankWithdrawal, Batch, Category, Client, Distribution, DistributionItem, Expense, Location, News, Product, Provider, Purchase, PurchaseItem, Reconciliation, Sale, SaleItem, SaloonSale, SaloonService, SaloonTool, StockMovement`). Add `use BelongsToBusiness;`.
- Modify: `backend/app/Models/User.php` (uses the same trait)
- Modify: `backend/app/Http/Controllers/Api/V1/UserController.php` (`store` relies on the trait; no change to index/update needed beyond the scope)
- Test: `backend/tests/Feature/Tenancy/UserScopingTest.php`

**Interfaces:**
- Consumes: `BusinessContext::id()`
- Produces: trait `BelongsToBusiness`:
  - `creating` hook: if `business_id` is empty and `BusinessContext::id()` is not null, set it
  - global scope `business`: **only when `BusinessContext::id()` is not null**, `where <table>.business_id = id`. With no context the scope is a no-op. This is required: Sanctum resolves the user before the context exists. Tenant tables stay protected by RLS regardless.
  - `business(): BelongsTo`

- [ ] **Step 1: Write `UserScopingTest`** (create business B and a B admin with the factory `['business_id' => $b->id]`):
  - `admin lists only own business users`: act as a business-1 admin, `GET /api/v1/users`; B's admin email is absent from `data.*.email`
  - `admin cannot update another business's user`: `PUT /api/v1/users/{B admin id}` → 404
  - `created user joins creator's business`: `POST /api/v1/users` as a business-1 admin, then the new row has `business_id = 1`
- [ ] **Step 2: Run.** Expected: FAIL on the first two (no scoping yet; the middleware context is added in Task 5, so for this task set `BusinessContext::set(1)` in the test before the request).
- [ ] **Step 3: Implement** the trait and apply it to the models.
- [ ] **Step 4: Run** (PASS) and the full suite (baseline).
- [ ] **Step 5: Commit** `feat(tenancy): BelongsToBusiness trait and user scoping`

---

### Task 5: Request context — middleware sets `app.business_id`

**Files:**
- Modify: `backend/app/Http/Middleware/SetDbSessionContext.php`
- Modify: `backend/tests/Feature/SetDbSessionContextTest.php`

**Interfaces:**
- Consumes: `BusinessContext::set/id`
- Produces: during every request, `BusinessContext::id()` equals `$user->business_id` (null for guests and super admin), and `app.business_id` equals the same value or empty. The previous value is restored in `finally`, the same way as the three existing GUCs (restore the PHP value too).

- [ ] **Step 1: Add tests** to `SetDbSessionContextTest`: inside a request by a business-1 admin, a test route (or `GET /api/v1/auth/me` plus a temporary assertion hook, following the file's existing pattern) sees `current_setting('app.business_id') = '1'`; for a super admin it is `''`; after the request, the value is back to what the test set before it.
- [ ] **Step 2: Run.** Expected: FAIL.
- [ ] **Step 3: Implement** using `BusinessContext::set()`. Capture the previous `app.business_id` in the existing `$prev` select.
- [ ] **Step 4: Run** (PASS) and the full suite (baseline).
- [ ] **Step 5: Commit** `feat(tenancy): set business context per request`

---

### Task 6: Login with email or phone; business in auth responses

**Files:**
- Modify: `backend/app/Http/Controllers/Api/V1/Auth/LoginController.php`
- Modify: `backend/app/Http/Controllers/Api/V1/Auth/MeController.php`
- Modify: `backend/tests/Feature/Auth/AuthTest.php`, `backend/tests/Feature/Auth/LoginThrottleTest.php` (payload key rename)

**Interfaces:**
- Consumes: `PhoneNumber::normalize`, `User::business()`
- Produces (API contract used by Task 10):
  - `POST /api/v1/auth/login` body `{ login: string, password: string }`. If `login` contains `@`, look up by lowercased email; otherwise look up by `PhoneNumber::normalize(login)`.
  - Errors (422, key `login`): `The provided credentials are incorrect.` / `Your account has been deactivated.` / new: `This business account is not active.` (when `business.is_active` is false)
  - Success `data.user` = existing fields + `phone`, plus `data.user.business` = `{ id, name } | null`
  - `GET /api/v1/auth/me` returns the same user shape including `business`

- [ ] **Step 1: Update/add tests in `AuthTest`:** login by email; by phone in each Review Focus 2 format (seed user phone `0754405596`); wrong password → 422 `login`; user of an inactive business → 422 with the new message; super admin login → `data.user.business` is null; `me` includes `business.name === 'Hair & Beauty Intelligence'` for a business-1 user. Rename `email` → `login` in existing payloads in both auth test files.
- [ ] **Step 2: Run** `--filter=Auth`. Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** (PASS) and the full suite (baseline).
- [ ] **Step 5: Commit** `feat(auth): login with email or phone; expose business`

---

### Task 7: Super admin — create command, businesses list endpoint, safe on business endpoints

**Files:**
- Create: `backend/app/Console/Commands/CreateSuperAdminCommand.php` (signature `platform:create-super-admin {email} {name}`; asks for the password with `secret()` twice and fails if they don't match or if it is under 8 chars)
- Create: `backend/app/Http/Middleware/EnsureSuperAdmin.php` (alias `super-admin` in `bootstrap/app.php`; 403 unless `$user->isSuperAdmin()`)
- Create: `backend/app/Http/Controllers/Api/V1/Platform/BusinessController.php` (`index`)
- Modify: `backend/routes/api.php` (`Route::middleware(['auth:sanctum','super-admin'])->prefix('platform')->get('/businesses', …)`)
- Test: `backend/tests/Feature/Platform/SuperAdminTest.php`

**Interfaces:**
- Produces: `GET /api/v1/platform/businesses` → `{ data: [{ id, name, slug, industry, is_active, users_count }] }` ordered by name. `users_count` uses `withCount('users')`. That query runs with no business context, so the User scope is a no-op and the count is correct.

- [ ] **Step 1: Write tests:**
  - command creates a `super_admin` with null business (use `expectsQuestion` for both password prompts)
  - super admin `GET /platform/businesses` → 200, contains `hair-beauty` with `users_count >= 1`
  - business admin `GET /platform/businesses` → 403
  - **Review Focus 4:** a super admin calling `GET /api/v1/products`, `/sales`, `/locations` and `/dashboard` gets a non-5xx status each, and no business-1 product id is present in any response body
- [ ] **Step 2: Run.** Expected: FAIL.
- [ ] **Step 3: Implement.** If a business endpoint 500s for the super admin (e.g. it assumes `location_id`/role), add `abort_if($user->isSuperAdmin(), 403)` in that controller rather than special-casing the data.
- [ ] **Step 4: Run** (PASS) and the full suite (baseline).
- [ ] **Step 5: Commit** `feat(platform): super admin account and businesses list`

---

### Task 8: Context-less code runs per business (reports, legacy ETL)

**Files:**
- Modify: `backend/app/Console/Commands/SendWeeklyReportCommand.php`, `SendMonthlyReportCommand.php`
- Modify: `backend/app/Console/Commands/MigrateFromMysqlCommand.php` (wrap the import body in `BusinessContext::run(1, …)`)
- Test: `backend/tests/Feature/Console/SendReportCommandTest.php` (extend)

**Interfaces:**
- Consumes: `BusinessContext::run`, `Business`
- Behavior: loop `Business::where('is_active', true)->get()`. For each business, inside `run($business, …)`: gather data, build the PDF, and mail that business's active `admin` users (`User::where('role','admin')->where('is_active',true)`, which the trait scopes because context is set). The output line becomes `"<Business name>: weekly report sent to N admin(s)."`

- [ ] **Step 1: Add test:** with business B + a B admin, run `reports:send-weekly`; `Mail::fake()` asserts business-1 admins received exactly one mail each and the B admin received one; the B admin's mail does not go to any business-1 admin (assert recipients per mailable).
- [ ] **Step 2: Grep for other context-less paths:** `grep -rn "Schedule::\|implements ShouldQueue\|class .* extends Command" app routes`. Any that touch tenant tables get the same wrapping in this task. List them in the commit body (expected: only the three commands above).
- [ ] **Step 3: Run.** Expected: FAIL.
- [ ] **Step 4: Implement.**
- [ ] **Step 5: Run** (PASS), including the existing `MigrateFromMysqlCommandTest`, then the full suite (baseline).
- [ ] **Step 6: Commit** `feat(tenancy): run reports and legacy import per business`

---

### Task 9: Cross-business API isolation suite

**Files:**
- Test: `backend/tests/Feature/Tenancy/ApiIsolationTest.php`

**Interfaces:**
- Consumes: everything above. No production code is expected. If a test fails, fix the leaking controller in this task.

- [ ] **Step 1: Write tests.** Create business B with one location, category, product, client, sale, expense and news item, plus a B admin. Acting as a **business-1 admin**:
  - each of `GET /api/v1/products/{B product}`, `/clients/{B client}` (if the route exists), `/sales/{B sale}` returns 404
  - `GET /api/v1/products`, `/categories`, `/locations`, `/expenses`, `/news` contain none of B's ids
  - `PUT /api/v1/products/{B product}` → 404, and the B product is unchanged (re-read under B's context)
  - `POST /api/v1/sales` using B's location id fails validation (422); `exists:` rules go through RLS
- [ ] **Step 2: Run** `--filter=ApiIsolationTest`. Expected: PASS if Tasks 2–5 are correct. Fix any leak found.
- [ ] **Step 3: Commit** `test(tenancy): cross-business API isolation`

---

### Task 10: Frontend — `/biashara-kidigit` login, business name, super admin area

**Files:**
- Modify: `frontend/src/types/index.ts` (`Role` adds `'super_admin'`; `User` adds `phone?: string | null` and `business: { id: number; name: string } | null`)
- Modify: `frontend/src/api/auth.ts` (`LoginPayload { login: string; password: string }`)
- Modify: `frontend/src/pages/auth/LoginPage.tsx` and `LoginPage.test.tsx`
- Modify: `frontend/src/router.tsx` (`/biashara-kidigit` → `LoginPage`; `/login` → `<Navigate to="/biashara-kidigit" replace />`; new super admin branch)
- Modify: `frontend/src/components/ProtectedRoute.tsx`, `frontend/src/lib/axios.ts`, `frontend/src/components/layout/Header.tsx` (every `/login` redirect → `/biashara-kidigit`)
- Modify: `frontend/src/components/layout/Header.tsx` (show `user.business?.name`)
- Create: `frontend/src/components/layout/PlatformLayout.tsx`, `frontend/src/pages/platform/BusinessesPage.tsx`, `frontend/src/api/platform.ts`
- Test: `frontend/src/pages/platform/BusinessesPage.test.tsx`

**Interfaces:**
- Consumes: Task 6 login/me contract; Task 7 `GET /platform/businesses`
- Produces:
  - Login form schema: `login: z.string().trim().min(1, 'Email or phone number is required')`, `password` unchanged. Label "Email or phone number", `type="text"`, `autoComplete="username"`. Server error text: `Invalid login or password.`; the 422 message from the server is shown as-is when present (inactive account / business). Header shows the wordmark **Biashara Kidigit** and the tagline **Biashara Yako, Mkononi Mwako**.
  - Routing: after login, a `super_admin` goes to `/platform/businesses` (`PlatformLayout`: brand header + logout, no business sidebar); other roles go to `/` as today. A `super_admin` hitting `/` is redirected to `/platform/businesses`; non-super-admins hitting `/platform/*` are redirected to `/` (use the existing `RoleRoute`).
  - `BusinessesPage`: table with columns Name, Industry, Users, Status (Active/Inactive badge), using TanStack Query key `['platform','businesses']`.

- [ ] **Step 1: Update `LoginPage.test.tsx`:** renders the "Email or phone number" label and the Biashara Kidigit wordmark; submitting `0754405596` / `secret` calls `authApi.login` with `{ login: '0754405596', password: 'secret' }`; an empty login shows `Email or phone number is required`.
- [ ] **Step 2: Write `BusinessesPage.test.tsx`:** with mocked `platformApi.businesses` returning one row, it shows `Hair & Beauty Intelligence`, `beauty` and `Active`.
- [ ] **Step 3: Run** `cd frontend && npx vitest run src/pages`. Expected: FAIL.
- [ ] **Step 4: Implement.** Follow the existing design system (Tailwind tokens, `cn()`, lucide icons).
- [ ] **Step 5: Run** `npx vitest run` (PASS) and `npx tsc --noEmit -p .` (no errors).
- [ ] **Step 6: Manual check:** run the backend and `npm run dev`. Log in at `/biashara-kidigit` by phone as a Hair & Beauty admin: the header shows the business name and the dashboard loads. Log in as the super admin: you land on the businesses list. Visiting `/login` redirects.
- [ ] **Step 7: Commit** `feat(frontend): Biashara Kidigit login, business name, super admin area`

---

### Task 11: Deploy runbook

**Files:**
- Create: `ops/runbooks/2026-11-26-multi-tenant-deploy.md`

Contents (exact steps):
1. Before pushing to the Railway deploy branch: run `pg_dump -Fc` against production into a dated file and copy it off the server. Restore command: `pg_restore --clean --if-exists -d <db>`.
2. Check production for duplicate phones first (same SQL as the Task 3 guard). Fix duplicates in the app before deploying, otherwise the deploy's migration step fails.
3. Push. `docker-start.sh` runs `db:bootstrap` → `migrate --force` → `db:bootstrap`.
4. Verification SQL (owner connection): for each tenant table, `SELECT count(*) FILTER (WHERE business_id = 1) = count(*) FROM <t>` must be true for all of them.
5. Smoke test as Hair & Beauty: one sale, one distribution confirm, stock page, sales report, P&L.
6. `php artisan platform:create-super-admin <email> "<name>"` via the Railway shell.
7. Tell users the new login URL `/biashara-kidigit` (`/login` keeps redirecting).

- [ ] **Step 1: Write the runbook.**
- [ ] **Step 2: Final full-suite run** of the backend (`$PHP artisan test`: only baseline failures) and frontend (`npx vitest run`).
- [ ] **Step 3: Commit** `docs(ops): multi-tenant deploy runbook`
