# Custom Roles, Business Settings & Branded Login — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development. Steps use checkbox (`- [ ]`) syntax.

**Goal:**
- Per-business custom roles built on the three base roles, with a permission catalogue replacing the hard-coded role checks, and defaults equal to today's behaviour.
- Per-business payment methods (types: mobile money, bank, cash).
- A business logo and display name on a branded login `/biashara-kidigit/{slug}`, the app header, and PDF/emailed reports.
- A default wholesale threshold per business.

**Architecture:**
- `users.role` stays the base role and drives RLS, unchanged.
- New tenant tables `roles` (name, `base_role`, `permissions` jsonb) and `payment_methods`, plus `users.role_id`.
- A `Permissions` service with `User::can()` and a `permission:{key}` middleware replace role-name checks.
- A route-access matrix test, written *before* the replacement, pins today's behaviour so the replacement can't change it.

**Tech Stack:** Laravel 12 / PHP 8.4, PostgreSQL 17 (RLS), Pest 4; React 19 + TS + TanStack Query 5; Vitest 4.

**Spec:** `docs/superpowers/specs/2026-12-02-roles-settings-design.md` (approved)

## Global Constraints

- PHP binary: `"/c/laragon/bin/php/php-8.4.12-nts-Win32-vs17-x64/php"` ($PHP).
- **Never** run `migrate:fresh`, `refresh`, `reset` or `db:seed` on the dev DB `hairbeauty`. Apply with `migrate --database=pgsql_owner`; `--step` round-trip only your own new migration.
- **Migrations:** preflight-before-change, one transaction, faithful `down()`. New tenant tables follow the tenant pattern (GUC default `business_id`, RESTRICTIVE `business_isolation`, ENABLE+FORCE RLS, composite FKs, app-role grants) and must pass `TenantSchemaGuardTest`.
- **Backend baseline:** 9 known failures by name — DashboardSaloon, Purchasing, SaloonCenterRls ×2, SendReportCommand ×2, ReferenceTables LocationSeeder, UatSeeder, UserModel token. No new failures. Frontend green and `npx tsc -b` clean.
- Tests that expect DB errors use nested `DB::transaction` savepoints.
- **Git:** stage only your files; trailer `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`; **never push** (Railway deploys this branch).
- Some files use CRLF; verify edits landed. Commit in small steps. Full backend suite once per task (timeout 600000 ms).
- **Exact values:**
  - base roles: `admin`, `store_keeper`, `seller`
  - built-in role names: `Administrator`, `Store Keeper`, `Seller`
  - payment method types: `mobile_money`, `bank`, `cash`
  - seeded payment methods, by code / name / type:
    - `nmb` / NMB / bank
    - `airtel` / Airtel / mobile_money
    - `vodacom` / Vodacom / mobile_money
    - `tigo` / Tigo / mobile_money
    - `cash` / Cash / cash
  - settings keys: `default_wholesale_threshold` (default 12), `logo_path`, `display_name`
  - logo: png/jpg/jpeg/webp/svg, ≤ 1 MB, stored under `storage/app/public/logos/`
  - branded login route `/biashara-kidigit/:slug`; public API `GET /api/v1/public/businesses/{slug}` → `{data:{name, logo_url}}`, active businesses only
- **Invariants:**
  - Plan features and modules (Project 3) are checked before permissions; a permission never unlocks them.
  - The built-in Administrator always has every permission and is immutable.
  - Seller-based roles can't receive whole-business permissions (`allowed_bases`).

## Review Focus

1. **Nobody's access changes on deploy.** Every route that a base role can call today still works with its built-in role; every refused route stays refused. Pinned in Task 2 (matrix written before Task 3 changes anything).
2. **Base role still scopes data.** A custom role on the Seller base can't see other shops' data, even with extra permissions. Pinned in Task 4.
3. **Admin lock-out impossible.** The Administrator can't be edited or deleted, and the last active admin can't be moved to a non-admin role. Pinned in Task 4.
4. **Branded login doesn't leak.** The public endpoint returns only name and logo for active businesses. A slugged login refuses another business's user with the generic credentials error. Pinned in Task 6.
5. **Past sales with switched-off or renamed payment methods** still display and total correctly. Pinned in Task 5.

---

### Task 1: Schema

- Create migration `backend/database/migrations/2026_12_02_090000_roles_and_payment_methods.php`:
  - **`roles`** tenant table:
    - id, `name` varchar(60), `base_role` CHECK in the 3, `permissions` jsonb NOT NULL default `'[]'`, `is_builtin` bool default false, timestamps
    - unique index `(business_id, lower(name))`
    - permissive policies: SELECT for any business role; INSERT/UPDATE/DELETE for `app.role = 'admin'`
  - **`users.role_id`**:
    - nullable column + composite FK `(role_id, business_id)` → `roles(id, business_id)`
    - backfill: for every business, create the 3 built-in roles. Leave `permissions` `[]` for now; Task 2's migration fills the defaults.
    - set each user's `role_id` to the built-in role matching `users.role`
    - CHECK: `role = 'super_admin' OR role_id IS NOT NULL`
  - **`payment_methods`** tenant table:
    - id, `code` varchar(30), `name` varchar(60), `type` CHECK in the 3, `is_active` bool default true, `sort_order` int, timestamps
    - unique `(business_id, code)`
    - seed the 5 for every business
    - drop `sales_payment_method_check` (validation takes over); down restores it
  - **New businesses** get the built-in roles and payment methods through the new-business service; see Task 4/5.
  - **Preflight:** no user has a role outside the 3 base roles plus super_admin; the existing payment method codes in `sales` are a subset of the 5.
- Create models `Role`, `PaymentMethod` (BelongsToBusiness, casts). `User::role()` belongsTo (named `customRole()` to avoid clashing with the `role` attribute).
- Test `backend/tests/Feature/Roles/RolesSchemaTest.php`:
  - every business has the 3 built-ins and 5 methods
  - every business user has `role_id`, with matching base
  - tenant guard passes
  - a cross-business `role_id` fails on the FK
- [ ] Write the test → FAIL → implement → migrate plus round trip → test + Tenancy + full suite → commit `feat(roles): roles and payment methods schema`

### Task 2: Permission catalogue, service, and the "today" matrix

- Create `backend/app/Support/Permissions.php`:
  - `ALL`: key → `{label, group, allowed_bases[]}`. Start from the spec table; the implementer finalises keys by mapping every existing role check (`grep -rn "role ===\|role !==\|role ==\|in_array(.*role" app/`) and records the mapping in the report.
  - `DEFAULTS`: base → keys, equal to today's behaviour per base role
  - `for(User): array` of keys (Administrator → all), memoised per request
  - `has(User, key): bool`
- `User::hasPermission(string $key): bool`.
- Middleware `permission:{key}` (alias), returning 403 `{code: "permission_denied", permission, message: "You don't have permission to do this."}`.
- Migration `2026_12_02_090100_seed_builtin_role_permissions.php`: fills the built-in Store Keeper and Seller `permissions` with `DEFAULTS`. Administrator is stored with `[]` and treated as all.
- **Matrix test** `backend/tests/Feature/Roles/AccessMatrixTest.php`:
  - for every business route (iterate the router, as Project 3's FeatureGatingTest does), for each base role with its built-in role in business 1, assert the response is "allowed" (not 403) or "refused" (403), exactly matching today
  - build the expected table by running against the current code first and freezing it in the test file as data. **This must be committed before Task 3 changes any check.**
- `/auth/me` adds `permissions: string[]` and `role: {id, name, base_role}`.
- [ ] Write the tests → implement → full suite → commit `feat(roles): permission catalogue, service and access matrix`

### Task 3: Replace hard-coded role checks with permissions

- Replace role-name checks in controllers, FormRequests, Policies and Dashboard branches with `hasPermission(key)` or the route `permission:` middleware, per the Task 2 mapping.
- **Keep `users.role` checks where they express *data scope*** (own shop / own records), which RLS also enforces. List each kept check with its reason.
- **Do not touch RLS policies or `SetDbSessionContext`.**
- The Task 2 AccessMatrixTest must stay green with **no expectation changes**. Add a test that a custom Seller-based role with an extra permission (e.g. `sales.revert`) gains exactly that action.
- Split into commits by area: sales; purchases + stock + distributions; products + catalogue; money + reports; people + business.
- [ ] Implement area by area, with the matrix green after each → full suite → commits `refactor(roles): permission checks for {area}`

### Task 4: Roles management + user role assignment

- **API** (`roles.manage`; built-in Administrator only by default):
  - `GET/POST /roles`, `PUT /roles/{role}`, `DELETE /roles/{role}`
  - validation:
    - name unique per business, case-insensitive
    - `base_role` in the 3, immutable after create
    - permissions ⊆ keys whose `allowed_bases` include the base
  - built-in Administrator → 403 on update or delete
  - built-ins can't be deleted
  - deleting a role with users → 422 `role_in_use`
  - `Permissions` memo cleared after writes
- **Users** (`UserController` store/update) accept `role_id` (a role of the same business). `users.role` is set from the role's `base_role` automatically; the request no longer takes `role` directly, but stays backward compatible if `role` is sent without `role_id` by mapping it to the built-in role.
  - Moving the last active Administrator-role user elsewhere, or deactivating them → 422 `last_admin`.
  - Project 3's limits still apply.
- **New-business service** (Platform wizard) creates the 3 built-ins and 5 payment methods. The first admin gets Administrator.
- **Tests:**
  - CRUD rules
  - Review Focus 2: a Seller-based custom role with many permissions still gets only its shop's sales in list endpoints
  - Review Focus 3: last-admin protection
  - cross-business role invisible
  - the wizard creates roles and methods
- [ ] Commit `feat(roles): roles management and role assignment`

### Task 5: Payment methods

- **API:**
  - `GET /payment-methods` (any business user; active ones by default, `?all=1` for admins)
  - `POST/PUT /payment-methods` (`settings.manage`): code is auto-generated from the name, unique, immutable; name, type, `is_active`, `sort_order` are editable
  - no delete; switch off instead
- **Replace the fixed list everywhere it's validated or grouped:**
  - `StoreSaleRequest` (`payment_method` must be an active method code of the business)
  - bank deposit `channel`
  - reconciliation
  - Sales Report / P&L groupings
  - dashboard
  - The builder greps for `nmb`, `airtel`, `vodacom`, `tigo`, `cash` and lists each place.
- Reports gain totals by type (mobile money / bank / cash).
- **Tests:**
  - an inactive or other-business method on a sale → 422
  - a renamed method shows its new name on old sales
  - a switched-off method still shows and totals on past sales (Review Focus 5)
  - totals by type
- [ ] Commit `feat(payments): per-business payment methods`

### Task 6: Settings, logo, reports branding, branded login (backend)

- **`PUT /business/settings`** extends to `display_name` (max 100), `default_wholesale_threshold` (int 1..10000), plus the existing `direct_purchase_roles`.
- **`POST /business/logo`** (multipart) and **`DELETE /business/logo`**:
  - `settings.manage`
  - validates type and size
  - stores under `logos/{business_id}-{random}.{ext}` on the public disk, deletes the old file, saves `logo_path`
- **Super Admin:** `POST/DELETE /platform/businesses/{id}/logo`, same rules.
- **Product create:** `wholesale_threshold` defaults to the business's `default_wholesale_threshold` when not sent.
- **`/auth/me`** business adds `display_name` and `logo_url`.
- **PDF and emailed report templates** (`resources/views/reports/*`, `mail/report-email.blade.php`) use the business display name and logo in place of "Hair & Beauty". Embed the logo as a data URI for dompdf.
- **Public endpoint** `GET /public/businesses/{slug}` → `{data:{name: display_name ?? name, logo_url}}`, active only, rate-limited (`throttle:30,1`).
- **`POST /auth/login`** optional `business_slug`: when present and the user isn't in that business, return the same 422 credentials error.
- **Tests:**
  - settings validation
  - logo upload, type and size rejection, old-file deletion (`Storage::fake`)
  - product default threshold
  - PDF view contains the business name
  - the public endpoint for active / inactive / unknown slugs, and no other fields leak
  - slugged login refusal is indistinguishable (Review Focus 4)
- [ ] Commit `feat(settings): logo, display name, default threshold, branded login`

### Task 7: Frontend

- **Roles page** (`/roles`, admin with `roles.manage`):
  - list
  - create/edit: name, base role (create only), permissions as grouped checkboxes filtered by `allowed_bases`
  - delete with `role_in_use` handling
  - Administrator read-only
- **Users page:** a role select (custom roles) replaces the base-role select; `last_admin` error shown.
- **Gating:** frontend `can(key)` from `/me` permissions. The nav and buttons that today check `user.role` switch to `can()`, mirroring Task 3. Keep base-role checks only for data scope.
- **Business Settings page:**
  - logo upload with preview, and remove
  - display name
  - default wholesale threshold
  - payment methods manager: list with type badges, add, rename, change type, reorder, on/off
- **POS / sale form, bank deposit, reconciliation:** payment method options from `GET /payment-methods`, grouped by type.
- **App header:** business logo and display name.
- **Branded login `/biashara-kidigit/:slug`:**
  - fetch the public endpoint; show the logo and name with "powered by Biashara Kidigit"; send `business_slug` on login
  - an unknown slug shows "Business not found" with a link to the general login
  - remember the slug locally and return there after logout
- **Super Admin business page:** a "Login link" with Copy, plus logo upload.
- **Tests:**
  - roles form filtering and immutability
  - user role select
  - `can()` gating
  - settings logo and methods
  - POS options from the API
  - branded login page (found, not found, slug sent)
  - logout returns to the slug
- [ ] Commit in small steps `feat(frontend): ...`

### Task 8: Scratch DB proof, runbook, final runs

- [ ] **Scratch DB** (`hairbeauty_scratch_*`, never `hairbeauty`) in production state (through 2026_12_01):
  - run the chain
  - every business has 3 built-ins + 5 methods
  - every user has the matching `role_id`
  - built-in permissions equal `DEFAULTS`
  - `sales` CHECK dropped
  - `down()` round trip
  - drop, with proof
- [ ] **Runbook** `ops/runbooks/2026-12-02-roles-settings-deploy.md`, in the earlier style:
  - **before deploy: add a Railway volume** to the backend service mounted at `/var/www/html/storage/app/public` (step-by-step)
  - backup, no `--no-owner`
  - pre-checks: user roles subset; payment codes subset
  - verification SQL
  - smoke test:
    - Hair & Beauty unchanged for each role
    - create a "Senior Seller" with Revert sales
    - add an M-Pesa method
    - upload a logo; it appears on the branded login and the header
    - open `/biashara-kidigit/hair-beauty`
    - redeploy once and confirm the logo survives (volume check)
- [ ] **Final runs:** full backend (baseline by name), vitest, tsc. Commit `docs(ops): roles and settings deploy runbook`.
