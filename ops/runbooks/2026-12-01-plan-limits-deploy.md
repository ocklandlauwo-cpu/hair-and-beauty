# Deploy runbook: Plan limits, plan features and modules (2026-12-01)

For: the project owner, deploying branch `feature/multi-tenant-foundation` (Project 3: plan limits, plan features, modules and direct-to-shop purchases, on top of purchase corrections and the dashboard top sellers) to Railway.
Stack: Laravel 12 backend, React frontend, PostgreSQL 17.
Before: production has every migration up to and including `2026_11_30_090000_purchase_corrections_schema` (see `2026-11-30-purchase-corrections-deploy.md`), plus the deployed top-sellers code.

## What this deploy changes

All of this happens automatically on deploy. `docker-start.sh` runs `db:bootstrap`, then `migrate --force --database=pgsql_owner`, then `db:bootstrap` again.

There is one migration, `2026_12_01_090000_add_modules_settings_and_features`. It runs in one transaction and adds **no new tables**:

| Change | Detail |
|---|---|
| `businesses.modules` | New column, jsonb, not null, default `[]`. Hair & Beauty (business 1) gets all six: `customers`, `saloon_center`, `attendance`, `distribution`, `expiry_tracking`, `wholesale_tier`. Every other business gets `[]`. |
| `businesses.settings` | New column, jsonb, not null, default `{}` for every business. With no `direct_purchase_roles` key, admins and store keepers may receive purchases straight into a shop. |
| `plans` (Professional) | `ai_reports` and `asked_products` are added to the Professional plan's features (only if missing). Other plans are not changed. |

**What can make it stop:** before any change it checks that business 1 (Hair & Beauty) and the `professional` plan exist. If not, it stops with `Modules migration stopped before any change.` and the database is exactly as before. Nothing is expected to trigger this on production.

What users get:
- **Plan features** are now enforced by the server (and shown with a lock icon in the menu): Bank (Business plan and up), Purchase forecast (Business), shop-to-shop moves and Suggested movement (Business), Attendance (Business), the dashboard "All shops" view (Professional), Graphical View (Professional), PDF reports, scheduled emailed reports and CSV exports (Professional), AI reports (Professional, new) and Most-asked products (Professional, new).
- **Modules**, ticked per business by the Super Admin: Customers, Saloon Center, Attendance, Distribution, Expiry tracking, Wholesale tier. An unticked module is hidden and its routes are refused.
- **Limits** on shops, users and products: Starter 1 / 3 / 2,000, Business 3 / 10 / 10,000, Professional 6 / 30 / 10,000, plus active add-ons for shops and users. Things already over a limit keep working; only adding more is refused. The Super Admin is not limited (adding a shop over the limit succeeds with a warning).
- **Purchases straight into a shop** ("Receive into" on the purchase form). A new admin page, **Business Settings**, chooses which roles may do it (admin always; store keeper and seller optional; a seller only into their own shop).
- **Unchanged on every plan:** News, daily reconciliation, P&L and profit, expenses, sales, purchases, stock, expiry, products, categories, providers, on-screen reports, store-to-shop distribution, and the dashboard **top sellers** ranking (it stays visible on all plans).
- A business with no plan set (`plan_id` NULL) is treated as the cheapest active plan (Starter).

## Rules for this deploy

- **Deploy backend and frontend together** (one push; wait for both services). The new frontend reads the entitlements the new backend sends; the old frontend would show nothing locked while the new backend refuses calls.
- Pick a quiet time. The migration takes a brief exclusive lock on `businesses`, so requests that touch it wait for a moment while it runs. Users may see one failed request while the backend restarts. Users already logged in see the locks after their next page load (the app refreshes their profile); until then the server still refuses anything locked.
- Never run `migrate:fresh`, `migrate:refresh`, `migrate:reset` or `db:seed` on production.

## Step 1. Back up production

Get the production connection string from Railway: Postgres service, Variables, `DATABASE_PUBLIC_URL` (this connects as the Postgres superuser). Run this on your computer (needs the PostgreSQL 17 client tools):

```bash
export PGURL='<paste DATABASE_PUBLIC_URL here>'
pg_dump -Fc -d "$PGURL" -f "hairbeauty_prod_$(date +%Y-%m-%d_%H%M).dump"
```

Keep ownership in the dump (no `--no-owner`). The tables are owned by the owner role (`DB_OWNER_USERNAME`), and `migrate --database=pgsql_owner` can only alter tables that role owns. Note the owner now, to compare after a restore:

```bash
psql "$PGURL" -c "SELECT tableowner FROM pg_tables WHERE tablename = 'businesses'"
```

Check the file is not empty and can be read:

```bash
ls -lh hairbeauty_prod_*.dump
pg_restore --list hairbeauty_prod_*.dump | head
```

Copy the `.dump` file off this computer too (cloud drive or external disk).

## Step 2. Pre-checks (owner connection)

Connect with the owner credentials. Take `DB_OWNER_USERNAME` and `DB_OWNER_PASSWORD` from the Railway backend service's Variables, and the host, port and database name from `DATABASE_PUBLIC_URL` (the part after `@`, `<host>:<port>/<database>`):

```bash
export OWNERURL='postgresql://<DB_OWNER_USERNAME>:<DB_OWNER_PASSWORD>@<host>:<port>/<database>'
psql "$OWNERURL"
```

If the password contains `@`, `:`, `/` or `#`, percent-encode those characters (`@` is `%40`). Run the queries below inside that session.

**2a. Purchase corrections are in, this deploy is not.** Expected `1 | 0 | 0`:

```sql
SELECT (SELECT count(*) FROM migrations WHERE migration LIKE '2026_11_30_%') AS corrections,
       (SELECT count(*) FROM migrations WHERE migration LIKE '2026_12_01_%') AS this_deploy,
       (SELECT count(*) FROM information_schema.columns
         WHERE table_schema = 'public' AND table_name = 'businesses' AND column_name IN ('modules', 'settings')) AS new_columns;
```

**2b. Hair & Beauty and the Professional plan.** Expected one row `1 | professional | 6 | 30 | 10000`:

```sql
SELECT b.id, p.code, p.max_shops, p.max_users, p.max_products
FROM businesses b JOIN plans p ON p.id = b.plan_id WHERE b.id = 1;
```

Then check Professional still has its original 8 features. Expected `t`:

```sql
SELECT features ?& array['bank_cash','purchase_forecast','branch_transfers','attendance','consolidated_dashboard','branch_comparison','excel_pdf_reports','priority_support'] FROM plans WHERE code='professional';
```

If it returns `f`, restore the missing features on the Professional plan in Super Admin → Plans BEFORE deploying — otherwise Hair & Beauty loses them immediately.

**2c. Hair & Beauty is within the Professional limits.** Expected products below 10,000, users at most 30, active shops at most 6:

```sql
SELECT (SELECT count(*) FROM products  WHERE business_id = 1)                                   AS products,
       (SELECT count(*) FROM users     WHERE business_id = 1 AND is_active)                     AS active_users,
       (SELECT count(*) FROM locations WHERE business_id = 1 AND type = 'shop' AND is_active)   AS active_shops;
```

If a number is at or over its limit, the deploy can still go ahead: everything that exists keeps working, but Hair & Beauty cannot add more of that item (a 10,000th product, a 31st user, a 7th shop) until the Super Admin adds an add-on or the plan limit is raised. Decide this before deploying.

If business 1 shows 0 products/shops, the connecting role doesn't bypass RLS — re-run with the superuser URL (`$PGURL`).

**2d. The app role can lock the business row.** Adding a shop, user or product takes a row lock on `businesses` (`SELECT ... FOR NO KEY UPDATE`), which needs `UPDATE` on that table. Replace `<DB_USERNAME>` with the backend's `DB_USERNAME` variable. Expected `t`:

```sql
SELECT has_table_privilege('<DB_USERNAME>', 'businesses', 'UPDATE');
```

If it is `f`, stop: every create of a shop, user or product would fail. (`db:bootstrap` grants it on every deploy, so `f` is not expected.)

**2e. Other businesses.** Every business other than Hair & Beauty starts with **no modules** after the deploy (Customers, Saloon, Attendance, Distribution, Expiry tracking and Wholesale tier hidden). List them so you can tick what each one needs straight after the deploy (Step 4f):

```sql
SELECT b.id, b.name, coalesce(p.code, '(none: treated as starter)') AS plan, b.trial_ends_at,
       (SELECT count(*) FROM locations l WHERE l.business_id = b.id AND l.type = 'shop' AND l.is_active) AS active_shops,
       (SELECT count(*) FROM users u WHERE u.business_id = b.id AND u.is_active) AS active_users,
       (SELECT count(*) FROM products pr WHERE pr.business_id = b.id) AS products
FROM businesses b LEFT JOIN plans p ON p.id = b.plan_id
WHERE b.id <> 1 ORDER BY b.id;
```

If business 1 shows 0 products/shops here or in 2c, the connecting role doesn't bypass RLS — re-run with the superuser URL (`$PGURL`).

**2f. Stock before.** Note the totals; the migration does not change stock:

```sql
SELECT count(*) AS movements, sum(quantity) AS net_units FROM stock_movements;
```

## Step 3. Deploy

```bash
git push origin feature/multi-tenant-foundation
```

Watch the backend service's deploy log in Railway (Deployments, latest, View logs). Success looks like:
- `INFO  Running migrations.` followed by `2026_12_01_090000_add_modules_settings_and_features ... DONE`.
- `[start] launching on port ...`.

Wait until the frontend service also shows the new deploy as Active.

## Step 4. Verify (owner connection)

Connect as in Step 2 (`psql "$OWNERURL"`).

**4a. Migration recorded.** Expected one row:

```sql
SELECT migration, batch FROM migrations WHERE migration LIKE '2026_12_01_%';
```

**4b. The new columns.** Expected two rows, `jsonb`, `NO`, defaults `'[]'::jsonb` and `'{}'::jsonb`:

```sql
SELECT column_name, data_type, is_nullable, column_default FROM information_schema.columns
WHERE table_schema = 'public' AND table_name = 'businesses' AND column_name IN ('modules', 'settings') ORDER BY 1;
```

**4c. Hair & Beauty has all six modules; every other business has none; settings are empty.** Expected `1 | 6 | {}` for business 1, then `0 | {}` for every other business:

```sql
SELECT id, jsonb_array_length(modules) AS modules, settings FROM businesses ORDER BY id;
SELECT modules FROM businesses WHERE id = 1;
```

The second query shows `["customers", "saloon_center", "attendance", "distribution", "expiry_tracking", "wholesale_tier"]`.

**4d. Professional has the two new features; the other plans are unchanged.** Expected `t | 10` (8 before plus 2), and Starter `[]`, Business the same four as before:

```sql
SELECT features ?& array['ai_reports', 'asked_products'] AS has_new, jsonb_array_length(features) AS n
FROM plans WHERE code = 'professional';
SELECT code, features FROM plans ORDER BY id;
```

**4e. Grants and stock.** Expected `t`, and the same totals as Step 2f:

```sql
SELECT has_table_privilege('<DB_USERNAME>', 'businesses', 'SELECT,UPDATE');
SELECT count(*) AS movements, sum(quantity) AS net_units FROM stock_movements;
```

**4f. Tick modules for the other businesses.** In the app, as the Super Admin: Businesses, open each business from Step 2e, and on the **Modules** card tick what it uses (for example Distribution if it moves stock from a store to shops, Customers if it records clients), then save. Do this before telling those businesses' users about the update.

If any check fails, do not carry on. See "If the deploy fails".

## Step 5. Smoke test

### 5.1 Hair & Beauty is unchanged

Open `https://<your frontend>/biashara-kidigit` and log in as a Hair & Beauty **admin**. Check that every menu item from before is there, with **no lock icons**: Dashboard (with the "Shop" picker offering "All shops"), Sales, Purchases (with Forecast), Stock (Move works from the store and from a shop), Distributions, Clients, Saloon Center, Saloon Services, Saloon Tools, Attendance, Graphical View, AI reports, Most-asked products, Reports (P&L "Download Monthly PDF" enabled). The dashboard still shows the top sellers of the month. Open a few of these screens; none shows an "Available on ... plan" page or a refusal toast.

The dashboard shows the Bank card, and Sales Report Verify/Undo work (there is no separate Bank menu item). On the Users page the badge reads "Users: N of 30"; on the Products page "Products: N of 10,000".

### 5.2 A Starter test business

As the **Super Admin**, create a test business with the new-business wizard: plan **Starter**, start with a trial, one shop, an admin with a test email. Do not tick any modules. Log out and log in as that test admin.

1. **Locks.** In the menu, these show a lock icon, and opening them shows "Available on ... plan — contact Biashara Kidigit" instead of the screen: Purchase forecast (Purchases, Forecast tab), AI reports, Most-asked products, Graphical View. On the P&L report, "Download Monthly PDF" is disabled with the lock text. The dashboard shows one shop at a time (no "All shops"). On Starter the dashboard Bank card is hidden and Sales Report Verify/Undo shows the lock.
2. **Hidden.** Clients (Customers), Saloon Center, Saloon Services, Saloon Tools, Attendance and Distributions are **not in the menu at all**. Typing their address (for example `/clients`) shows "This module is not enabled for your business."
3. **Still there.** News, Sales, Purchases, Stock, Products, Categories, Providers, Expenses, Reconciliation, the on-screen reports and the dashboard top sellers work as normal.
4. **Second shop refused.** The Subscription page Shops section reads "Shops: 1 of 1" and the add button is disabled with the limit message. (The server refuses it too, with `plan_limit_reached`; that is covered by automated tests.)
5. **Super Admin ticks Customers.** Log in as the Super Admin in another browser (or log out and back in), open the test business, tick **Customers** on the Modules card, save. Back as the test admin, reload: **Clients** appears in the menu and the sale form shows the client field. (AI reports stay locked: top clients also need the Professional plan.)
6. **Buy straight into a shop.** As the test admin, Purchases, Record Purchase. With Distribution unticked the "Receive into" choice offers only the shop (no central store). Record a small purchase of a test product into the shop. On the Stock page the units are in that shop immediately, with no distribution step.
7. **Seller buys into their own shop.** As the test admin, Users, add a seller assigned to the shop (Starter allows 3 users). Settings group, **Business Settings**, tick "Seller" under "Who can receive purchases directly into a shop", save. Log in as the seller: a Purchases link (Record Purchase) is in the menu; "Receive into" offers only the seller's own shop. Record a small purchase; the units land in that shop.

When done, as the Super Admin you can leave the test business in place (it is isolated) or deactivate it.

### 5.3 Note

The dashboard top-sellers ranking is not behind any plan feature: it stays visible on every plan. This is intended.

## If the deploy fails

### Read the deploy log

Railway, backend service, Deployments, the failed deploy, View logs. Find the first red error after `Running migrations.`.

**`Modules migration stopped before any change.`** Nothing was applied, no restore is needed. Redeploy the previous commit on both services and send the full message to the developer.

Any other error inside the migration: the migration runs in one transaction, so it is rolled back completely. Check with:

```sql
SELECT count(*) FROM migrations WHERE migration LIKE '2026_12_01_%';
SELECT count(*) FROM information_schema.columns WHERE table_schema = 'public' AND table_name = 'businesses' AND column_name IN ('modules', 'settings');
```

- `0` and `0`: nothing was applied. Redeploy the previous commit on both services; no restore needed. Send the error to the developer.
- `1` and `2`: the migration finished. If the app misbehaves, you can redeploy the previous commit on both services without restoring: the previous code ignores the two new columns. One catch: the previous Super Admin plan editor rejects the two new feature keys, so do not edit the Professional plan with the previous code, or first remove the keys:

  ```sql
  UPDATE plans SET features = features - 'ai_reports' - 'asked_products' WHERE code = 'professional';
  ```

### Rolling the schema back

Do not run `migrate:rollback` on production. Its `down()` removes the two new features from Professional and drops both columns, so any modules the Super Admin ticked and any Business Settings saved are lost. Redeploying the previous commit is the way back; the extra columns do no harm.

### Restore the backup (last resort)

Only if the database itself is damaged.

1. **Stop the backend first.** Railway, backend service, Settings, scale to 0 replicas (or remove the active deployment). A running backend holds connections and keeps writing.
2. This deploy creates **no new tables, sequences or policies**, so nothing has to be dropped by hand first: `--clean` drops and recreates `businesses` and `plans` from the dump, which removes the two new columns and the two new Professional features. Restore as the superuser, keeping the original owners (no `--no-owner`). `--single-transaction` and `--exit-on-error` make it all-or-nothing:

   ```bash
   pg_restore --clean --if-exists --single-transaction --exit-on-error -d "$PGURL" hairbeauty_prod_<date>.dump
   ```
3. Check the owner is the same as before the backup (the `DB_OWNER_USERNAME` role, not `postgres`):

   ```bash
   psql "$PGURL" -c "SELECT tableowner FROM pg_tables WHERE tablename = 'businesses'"
   ```
4. Confirm `SELECT count(*) FROM migrations WHERE migration LIKE '2026_12_01_%'` returns 0, the `modules` and `settings` columns are gone (the 4b query returns no rows) and `SELECT features FROM plans WHERE code = 'professional'` has no `ai_reports` or `asked_products`. Then start the backend again **with the previous commit deployed on both services** (otherwise the next deploy runs the migration again).

Data entered after the backup was taken is lost, so do this as early as possible and tell users to re-enter anything recent.

## Proof before writing this runbook (local, throwaway database)

Run on a throwaway local PostgreSQL 18 database (production runs PostgreSQL 17; the migration uses no 18-only features), `hairbeauty_scratch_20261201152335_a`, created and owned by the owner role. The dev database was not touched; the scratch database was dropped afterwards (only `hairbeauty` remains in the list of `hairbeauty%` databases).

- Built with every migration up to and including `2026_11_30_090000_purchase_corrections_schema` (the production state; business 1 `Hair & Beauty Intelligence` on Professional), then added a store and two shops for business 1, business 2 `Starter Test Shop` on Starter with a store and a shop, and business 3 `No Plan Test` with `plan_id` NULL.
- Ran the deploy chain like `docker-start.sh`: `db:bootstrap`, `migrate --force --database=pgsql_owner`, `db:bootstrap`. The migrate step ran only `2026_12_01_090000_add_modules_settings_and_features ... DONE`. `db:bootstrap` fails locally at `ALTER ROLE ... NOBYPASSRLS` (on local PostgreSQL 18 the owner role may not alter the app role; on Railway the bootstrap works as in earlier deploys); its grants were replayed by hand.
- Checks 4a to 4e as expected: two jsonb not-null columns with defaults `'[]'` and `'{}'`; business 1 modules = the six keys, businesses 2 and 3 `[]`; all settings `{}`; Professional has 10 features ending in `ai_reports`, `asked_products`; Starter and Business unchanged; app role `SELECT,UPDATE` on `businesses` `t`. Pre-check 2c ran (0 products, 0 users, 2 active shops on the scratch data).
- A second `migrate` printed `Nothing to migrate.`
- `migrate:rollback --step=1`: `DONE`; no migration row, no `modules`/`settings` columns, Professional back to its 8 features, businesses and plans unchanged. `migrate` again: `DONE`, same results as above.
- Restore rehearsal: rolled back, took a `pg_dump -Fc` (the pre-deploy state), migrated again, then `pg_restore --clean --if-exists --single-transaction --exit-on-error` over the migrated database (as the owner role, which owns everything in the scratch database): exit 0, columns gone, no `2026_12_01` row, Professional back to 8 features, owner `hairbeauty_owner`, 3 businesses, app role still has `UPDATE` on `businesses`.

## Test results before writing this runbook (local, dev DB)

- Backend `artisan test`: 9 failed, 497 passed. The 9 failures are exactly the known baseline caused by real data in the dev database (DashboardSaloon, Purchasing, SaloonCenterRls x2, SendReportCommand x2, ReferenceTables LocationSeeder, UatSeeder, UserModel token), not regressions.
- Frontend `npx vitest run`: 186 passed (50 files). `npx tsc -b`: no errors.
