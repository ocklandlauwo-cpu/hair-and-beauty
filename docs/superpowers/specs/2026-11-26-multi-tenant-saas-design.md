# Biashara Kidigit — Multi-Tenant SaaS Platform Design

**Date:** 2026-11-26
**Status:** Draft for approval
**Scope of this document:** Part A records the agreed platform decisions (all six sub-projects). Part B is the buildable design for **Project 1 — Multi-business foundation & Hair & Beauty migration**. Projects 2–6 each get their own design doc later, built on Part A.

---

## Part A — Platform decisions (agreed)

### Intent

Turn the single-business Hair & Beauty Intelligence system into **Biashara Kidigit** ("Biashara Yako, Mkononi Mwako") — a centralized SaaS platform for wholesale & retail businesses. Each business is fully isolated (own admin, employees, products, customers, stock, financial records, branches, dashboard) and may use the system only while it has an active subscription period. A platform **Super Administrator** manages all businesses. The existing Hair & Beauty business becomes the first tenant with no data loss and no interruption.

### Target industries

Shelf-based wholesale & retail: hair & beauty, pharmacy, hardware, boutique, supermarkets (wholesale & retail).
**Not in scope:** restaurants (menus, recipes, tables, kitchen orders).

### Subscription plans (from the price sheet)

| | Starter | Business | Professional |
|---|---|---|---|
| Monthly price (TZS) | 25,000 | 40,000 | 75,000 |
| Annual price | 11.5 × monthly | 11.5 × monthly | 11.5 × monthly |
| Business locations (shops) | 1 | 3 | 6 |
| System users | 3 | 10 | **30** |
| Products | 2,000 | 10,000 | 10,000 (inherits) |
| SMS / month | — | 40 | 200 |
| Features | Product registration, sales & purchases, stock & expiry, expenses, daily/monthly dashboard, gross & net profit reports | + Bank & cash management, purchase forecasting, transfers between branches, sellers' attendance | + Consolidated branch dashboard, branch performance comparison, Excel & PDF reports, priority support |

- 30-day free trial.
- **Locations count shops only.** The central store does not count toward the location limit.
- **Add-ons** (recorded manually by Super Admin, no payment integration): additional branch TZS 15,000/month, additional user TZS 3,000/month, additional SMS TZS 100 each. Training, data migration, on-site support and integrations are services billed outside the system.
- No payment gateway. Super Admin records subscription periods manually.

### Subscription lifecycle

Trial → Active → (end date passes) → **Grace period** (full access with warning) → **Read-only** (can view and export, cannot create/edit). Super Admin can **add days** to any business at any time. The business admin sees warnings before the end date.

### Super Administrator

- Platform-level user, belongs to no business.
- **Creates every business** (no public self-signup) and its first administrator.
- Manages plans, subscriptions, add-ons, "add days".
- Can see inside any business and **"log in as"** a business admin for support (audited).

### Roles inside a business

- Each business can create custom roles and assign permissions.
- Ready-made defaults: **Administrator**, **Store Keeper**, **Seller**. (Super Administrator is the platform role above them.)

### Per-business settings

Currency, timezone, payment methods, wholesale threshold, business name & logo (receipts, PDFs).

### Per-business feature switches

Set by Super Admin during configuration, on top of what the plan allows: **Customers** (optional; not every business tracks customers), **Saloon Center**, attendance/geofence, store→shop distribution, expiry tracking, wholesale price tier.

### Login

- One shared login page at **`/biashara-kidigit`**, branded Biashara Kidigit.
- Username is **email or mobile number**.
- **One login belongs to exactly one business** (email and phone are globally unique).

### Hosting

Same Railway deployment, one PostgreSQL database. Hair & Beauty keeps running on the same codebase throughout.

### Hair & Beauty after migration

Business #1, **Professional** plan, paid for 12 months, with Saloon Center and Customers switched on. Store Keeper role retained.

### Approaches considered (data isolation)

| Approach | Trade-off | Decision |
|---|---|---|
| **A. Shared tables + `business_id` + PostgreSQL RLS** | Reuses the existing RLS model and per-request context; one migration set; trivial cross-business Super Admin queries; trivial Hair & Beauty migration (stamp `business_id = 1`). Isolation depends on every table having the column and policy, so this is enforced by an automated test. | **Chosen** |
| B. Schema per business | Stronger walls, but every migration/trigger/policy runs N times, cross-business reports loop schemas, Hair & Beauty must be moved into a new schema. | Rejected — too many moving parts at this scale |
| C. Database per business | Heaviest, costliest on Railway; contradicts "one database". | Rejected |

### Sub-projects and order

1. **Multi-business foundation & Hair & Beauty migration** (Part B)
2. Super Admin: businesses, plans, subscriptions, add-ons, add days, trial/grace/read-only enforcement, log-in-as
3. Plan limits & feature switches (locations, users, products, plan-gated features, Customers/Saloon toggles)
4. Per-business settings & custom roles/permissions editor
5. Units of measure (buy in cartons, sell in pieces)
6. Beem Africa SMS (user already has an account), with monthly quotas per plan

**Deferred (not scheduled):** supermarket barcode scanning.

### Platform-wide non-goals / anti-goals

- No payment integration.
- No self-signup.
- Anti-goal: **any** path by which one business can read or change another business's data. This is a failure even if everything else works.
- Anti-goal: Hair & Beauty losing data or downtime beyond a short planned deploy window.

---

## Part B — Project 1: Multi-business foundation & Hair & Beauty migration

### Goal

After this project, the database and API are multi-business: every business-owned row carries a `business_id`, the database refuses cross-business access, Hair & Beauty runs as business #1 exactly as it does today, users log in at `/biashara-kidigit` with email or phone, and a Super Administrator account exists. No subscription, plan or limit logic yet (Project 2/3).

### Non-goals for Project 1

- Business creation UI, subscriptions, plans, read-only mode (Project 2).
- Custom roles (Project 4). The existing `users.role` values stay; RLS policies keep checking them.
- Any change to how Hair & Beauty users experience the app, apart from the login page URL/branding and the email-or-phone field.

### Current state (what exists today)

- Laravel 12 API + React SPA; PostgreSQL 17.
- Two DB connections: `pgsql` (app role, NOBYPASSRLS, used by web requests; verified that production on Railway also uses this role, created by `db:bootstrap`) and `pgsql_owner` (BYPASSRLS, migrations).
- `SetDbSessionContext` middleware sets `app.user_id`, `app.role`, `app.location_ids` GUCs per request and restores them afterwards.
- RLS enabled + forced on business tables; permissive policies check `app.role` and `app.location_ids`.
- Views `v_current_stock`, `v_expiry_alerts`, `v_low_stock_alerts` are `security_invoker` (respect RLS).
- `users.role` enum: `admin`, `store_keeper`, `seller`. `users.email` unique, `users.phone` nullable (not unique).
- Global unique constraints that must become per-business: `categories.name`, `products.sku`.
- Scheduled commands `reports:send-weekly` / `reports:send-monthly` email all active admins.
- Login (`LoginController`) is email-only.

### Design

#### 1. `businesses` table (new)

| column | type | notes |
|---|---|---|
| id | bigint PK | Hair & Beauty = 1 |
| name | string(150) | |
| slug | string(80) unique | for future use / display |
| industry | string(50) | free text in P1 (e.g. `beauty`, `pharmacy`, `hardware`, `boutique`, `supermarket`) |
| contact_phone, contact_email | nullable | |
| is_active | boolean default true | Super Admin kill-switch; inactive → its users cannot log in |
| timestamps | | |

Not RLS-protected (platform table); only Super Admin endpoints write it. Business users read only their own row via a `GET /api/v1/business` endpoint.

#### 2. `business_id` on every business-owned table

Add `business_id bigint NOT NULL REFERENCES businesses(id)` + index to:

`users` (nullable — NULL only for super admin), `locations`, `categories`, `products`, `batches`, `purchases`, `purchase_items`, `stock_movements`, `distributions`, `distribution_items`, `clients`, `sales`, `sale_items`, `reconciliations`, `expenses`, `attendance`, `news`, `asked_products`, `providers`, `saloon_services`, `saloon_sales`, `saloon_tools`, `bank_deposits`, `bank_withdrawals`. (Verified 2026-11-26: these are all business tables in `database/migrations`; there is no `activity_log` table yet.)

Child tables (`*_items`) get their own `business_id` (denormalized) so the isolation policy is a simple column check and indexable.

**Column default:** `DEFAULT NULLIF(current_setting('app.business_id', true), '')::bigint`. Inserts made inside a request context fill it automatically. Combined with `NOT NULL`, an insert with no context fails loudly.

**Model layer:** a `BelongsToBusiness` trait on every corresponding model that (a) sets `business_id` from the current context on `creating`, and (b) adds a global scope `where business_id = current`. This is the application layer of the existing 3-layer rule. The database layer below is the guarantee.

#### 3. Database isolation — one RESTRICTIVE policy per table

For every table in §2 (except `users`, see §5):

```sql
CREATE POLICY business_isolation ON <table> AS RESTRICTIVE FOR ALL
  USING      (business_id = NULLIF(current_setting('app.business_id', true), '')::bigint)
  WITH CHECK (business_id = NULLIF(current_setting('app.business_id', true), '')::bigint);
```

Restrictive policies are AND-ed with the existing permissive ones, so **none of the existing 43 role/location policies need rewriting**. With no business context, the comparison is NULL, so zero rows are visible (fail closed).

Uniqueness becomes per-business:
- `categories`: drop unique(name) → unique(business_id, name)
- `products`: drop unique(sku) → unique(business_id, sku)
- Location-keyed uniques (`reconciliations`, `bank_deposits`) stay as they are, because locations already belong to one business.

Views (`security_invoker`) inherit the policy automatically. `SECURITY DEFINER` functions (e.g. `fn_update_product_latest_cost`) bypass RLS. Each must be reviewed to confirm it only touches rows identified by IDs from the triggering row, never a broad scan.

#### 4. Request context

`SetDbSessionContext` additionally sets `app.business_id` from `$user->business_id` (empty for super admin and guests) and restores it in `finally`, like the other GUCs.

A small `BusinessContext` service exposes the current business id to PHP code (the trait, controllers) and provides `BusinessContext::run(Business $b, callable $fn)` for code with no HTTP request (console commands, queued jobs). This sets and restores the GUC around `$fn`.

#### 5. Users and login

- `users` is **not** given the restrictive policy. Login must look users up before any context exists. Isolation for `users` is enforced in the app layer (global scope + policy checks in `UserController`), and covered by tests.
- `users.role` enum gains `super_admin`. Super admin has `business_id = NULL`.
- `users.phone` becomes **unique** (nullable). The migration first checks for duplicate phones and aborts with a list if any are found.
- Login request field `email` → `login`. If it contains `@`, look up by email; otherwise normalize the phone (strip spaces; accept `07…`, `+2557…`, `2557…` as the same number) and look up by phone.
- Login refuses if the user's business is `is_active = false`.
- Login response adds `business: {id, name}` (null for super admin).

#### 6. Super Administrator (minimal in P1)

- Artisan command `platform:create-super-admin {email} {name}` (prompts for password) creates the account. Not seeded with a default password.
- Super admin logs in at the same page and lands on a placeholder **Businesses** page: a read-only list of businesses (name, industry, active, user count). Full management is Project 2.
- Super admin has no business context, so all business data endpoints return empty or forbidden for them in P1. "Log in as" comes in Project 2.

#### 7. Hair & Beauty migration (one migration, additive)

Runs on `pgsql_owner`, in one transaction:

1. Create `businesses` row id=1 ("Hair & Beauty Intelligence", industry `beauty`) and reset the sequence.
2. Add `business_id` columns as nullable → `UPDATE … SET business_id = 1` → set `NOT NULL` + default + FK + index.
3. Swap the unique constraints (§3).
4. Create the restrictive policies.

Safety rules:
- **Take a `pg_dump` of production before deploying.** Restore steps go in the deploy notes.
- Never `migrate:fresh` / `refresh` / `db:seed` on the dev DB. Test on a copy restored from a dump.
- Verification query after deploy: row count per table where `business_id = 1` equals the total row count.
- The `down()` method drops policies, constraints and columns in reverse, restoring the original unique constraints.

`MigrateFromMysqlCommand` (legacy ETL) is updated to run inside `BusinessContext::run(business 1)`.

#### 8. Scheduled reports and other context-less code

`reports:send-weekly` / `reports:send-monthly` loop over active businesses. For each one, they use `BusinessContext::run` to build the report and email **that business's** active admins. The builder must grep for every other console command, job, listener and notification that queries business tables and wrap it the same way. Without context these silently return zero rows.

#### 9. Frontend

- New route **`/biashara-kidigit`**: the login page, with Biashara Kidigit branding (logo/wordmark + tagline). Field label "Email or phone number". `/login` redirects to it. The logged-out redirect goes to it.
- Top bar / sidebar shows the logged-in user's business name.
- `super_admin` role: a separate minimal layout with the Businesses list page only.
- Query cache is already cleared on login/logout (recent fix), which prevents one business's cached data showing after switching users on the same browser.

### Testing

- **Schema guard test:** queries `pg_catalog` and fails if any table in `public` (outside an allowlist: `businesses`, `users`, `migrations`, `jobs`, `failed_jobs`, `cache*`, `sessions`, `password_reset_tokens`, `personal_access_tokens`, Spatie permission tables) lacks a `business_id` column or the `business_isolation` policy. This protects every future table.
- **Isolation tests:** create business 2 with its own users and data. For each table, a business-2 admin cannot list, show, update or delete business-1 rows, both through the API and through raw queries on the app connection. Inserting a row with another business's id fails.
- Super admin sees no business data in P1.
- Login works by email, by phone in each format, and is refused for an inactive business.
- Scheduled report sends business 1's report only to business 1's admins.
- The existing suite passes unchanged (Hair & Beauty behavior preserved). Note: tests run against the dev DB, and 9 count-based tests already fail from real data. Isolation tests must create and clean up their own data and never reset the DB.

### Rollout

1. Build on a feature branch off `develop`; test against a restored copy of production.
2. **`docker-start.sh` runs `migrate --force` on every Railway deploy**, so the production `pg_dump` must be taken *before* pushing to the branch Railway deploys from. Then push → deploy (migration runs) → run the verification query → smoke test Hair & Beauty (sale, distribution, stock, reports).
3. Create the super admin account with the artisan command.
4. Tell Hair & Beauty users the new login URL (`/login` keeps redirecting).

### Left to the builder

- Exact migration file split (one big migration vs one per concern), as long as it is transactional and reversible.
- Index choices beyond a plain `business_id` index (composite indexes where hot queries filter by location as well).
- Visual details of the login page within the existing design system.
