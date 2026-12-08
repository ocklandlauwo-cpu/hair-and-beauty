# Deploy runbook: Products sold by measure (2026-12-08)

For: the project owner, deploying branch `feature/multi-tenant-foundation` (Project 5: products sold by kilogram, litre or metre, with decimal quantities) to Railway.
Stack: Laravel backend (Docker image from `backend/Dockerfile`), React frontend (separate service), PostgreSQL 17.
Before: production has every migration up to and including `2026_12_03_090000_link_distributions_to_purchases`.

## What this deploy changes

All of this happens automatically on deploy. `docker-start.sh` runs `db:bootstrap`, `migrate --force --database=pgsql_owner`, `db:bootstrap` again.

One migration, `2026_12_08_090000_measured_products_schema`, on the owner connection, in one transaction. If it fails the transaction rolls back and the database is exactly as before.

| Change | Detail |
|---|---|
| `products.measure` | New column, `NOT NULL DEFAULT 'piece'`, allowed values `piece`, `kg`, `litre`, `metre`. Every existing product becomes `piece`. |
| Quantity columns | `purchase_items.quantity`, `stock_movements.quantity`, `distribution_items.quantity_sent`, `distribution_items.quantity_received`, `sale_items.quantity`, `saloon_sales.product_quantity` and `products.wholesale_threshold` change from integer to `numeric(12,3)`. Existing whole numbers keep their value (3 becomes 3.000). |
| Stock views and function | `v_current_stock` (also exposes `measure`), `v_expiry_alerts`, `v_low_stock_alerts` and `fn_get_stock` are dropped and rebuilt for decimals, with the same grants. |
| Module `measured_products` | New per-business module "Products sold by measure". Off for every existing business, including Hair & Beauty (business 1). |

What users get:
- **Super Admin → business → modules:** the new switch "Products sold by measure".
- **Businesses with the module on:** the product form has a "Sold by" field (Piece, Kilogram, Litre, Metre); the sale screen has portion buttons (1/8, 1/4, 1/2, 1) and accepts typed decimals; purchases, distributions, stock adjustments, the stock page, movement history, saloon product use, the forecast and the suggested movement accept and show decimals with the unit (`0.25 kg`).
- **Hair & Beauty and other businesses with the module off:** nothing changes on screen. Every product stays a piece and quantities show as whole numbers.

Rules the app enforces:
- A piece product accepts whole numbers only; a measured product accepts up to 3 decimals.
- Changing a product from piece to a measure is allowed at any time (the product form asks for confirmation: existing quantities will be read in that measure). Changing a measured product back to piece is refused while any quantity of that product has decimals.
- If the module is switched off later, measured products keep working with decimals; only creating measured products and changing a measure is blocked.

## Rules for this deploy

- **Deploy backend and frontend together** (one push; wait for both services). The API now returns every quantity as a numeric string (`"3.000"`) and only the new frontend formats it. **A split deploy is not safe in either direction:** the old frontend against the new backend shows `3.000` and `0.000`-style quantities and breaks whole-number inputs; the new frontend against the old backend receives plain integers it does not expect for measured fields (and has no `measure` on products). If one service fails to go live, redeploy the previous deployment of the **other** one too (Railway → service → Deployments → previous successful → ⋮ → Redeploy).
- **Pick a quiet time.** The type change rewrites `stock_movements` (and `sale_items`, `purchase_items`, `distribution_items`, `saloon_sales`) and takes an exclusive lock on them for the duration. Expect seconds on a small table, longer as it grows; sales and stock moves made during that window fail once. Stock pages may be briefly unavailable while the views are rebuilt.
- **The old frontend tab keeps working only until the backend switches.** After the deploy, ask users to reload the page.
- Never run `migrate:fresh`, `migrate:refresh`, `migrate:reset`, `migrate:rollback` or `db:seed` on production.

## Step 1. Back up production

This backup is the rollback. Get the production connection string from Railway: Postgres service, Variables, `DATABASE_PUBLIC_URL` (the Postgres superuser). Run this on your computer (needs the PostgreSQL 17 client tools):

```bash
export PGURL='<paste DATABASE_PUBLIC_URL here>'
pg_dump -Fc -d "$PGURL" -f "hairbeauty_prod_$(date +%Y-%m-%d_%H%M).dump"
```

Keep ownership in the dump (no `--no-owner`): the tables are owned by the owner role (`DB_OWNER_USERNAME`). **Write down** the table owner, the production database name and its server address now; a restore uses them to confirm it is talking to production:

```bash
psql "$PGURL" -c "SELECT tableowner FROM pg_tables WHERE tablename = 'businesses'"
psql "$PGURL" -c "SELECT current_database(), inet_server_addr(), inet_server_port()"
```

Check the file is not empty and can be read, and copy it off this computer too:

```bash
ls -lh hairbeauty_prod_*.dump
pg_restore --list hairbeauty_prod_*.dump | head
```

## Step 2. Pre-checks (owner connection)

Connect with the owner credentials (`DB_OWNER_USERNAME`, `DB_OWNER_PASSWORD` from the backend service's Variables; host, port and database from `DATABASE_PUBLIC_URL`):

```bash
export OWNERURL='postgresql://<DB_OWNER_USERNAME>:<DB_OWNER_PASSWORD>@<host>:<port>/<database>'
psql "$OWNERURL"
```

Percent-encode `@`, `:`, `/`, `#` in the password. If counts of rows come back 0, the role does not bypass RLS: re-run with `$PGURL`.

**2a. The previous deploy is in, this one is not.** Expected `1 | 0 | 0 | integer`:

```sql
SELECT (SELECT count(*) FROM migrations WHERE migration = '2026_12_03_090000_link_distributions_to_purchases') AS previous_deploy,
       (SELECT count(*) FROM migrations WHERE migration LIKE '2026_12_08_%') AS this_deploy,
       (SELECT count(*) FROM information_schema.columns
         WHERE table_schema = 'public' AND table_name = 'products' AND column_name = 'measure') AS measure_cols,
       (SELECT data_type FROM information_schema.columns
         WHERE table_schema = 'public' AND table_name = 'stock_movements' AND column_name = 'quantity') AS movement_type;
```

**2b. Every quantity column is still an integer.** Expected 7 rows, all `integer`:

```sql
SELECT table_name, column_name, data_type FROM information_schema.columns
WHERE table_schema = 'public'
  AND (table_name, column_name) IN (('purchase_items','quantity'), ('stock_movements','quantity'),
       ('distribution_items','quantity_sent'), ('distribution_items','quantity_received'),
       ('sale_items','quantity'), ('saloon_sales','product_quantity'), ('products','wholesale_threshold'))
ORDER BY 1, 2;
```

**2c. The objects the migration rebuilds exist.** Expected 3 views and 1 function:

```sql
SELECT relname FROM pg_class WHERE relname IN ('v_current_stock', 'v_expiry_alerts', 'v_low_stock_alerts') AND relkind = 'v' ORDER BY 1;
SELECT proname FROM pg_proc WHERE proname = 'fn_get_stock';
```

**2d. Table sizes (for the lock window).** Note them; a million rows in `stock_movements` means a longer lock:

```sql
SELECT 'stock_movements' AS t, count(*) FROM stock_movements
UNION ALL SELECT 'sale_items', count(*) FROM sale_items
UNION ALL SELECT 'purchase_items', count(*) FROM purchase_items
UNION ALL SELECT 'distribution_items', count(*) FROM distribution_items;
```

**2e. Note the numbers that must not change.** As the **superuser** (`psql "$PGURL"`). Pick **one fixed past day** with sales (for example yesterday) and use that same date now and again in Step 4e. For Hair & Beauty on that day:

```sql
SELECT payment_method, count(*) AS sales, sum(total_amount) AS total
FROM sales WHERE business_id = 1 AND sale_date = '<YYYY-MM-DD>' AND NOT is_reverted
GROUP BY 1 ORDER BY 1;
SELECT count(*) AS movements, sum(quantity) AS net_units
FROM stock_movements WHERE business_id = 1 AND created_at::date = '<YYYY-MM-DD>';
SELECT count(*) AS movement_rows, sum(quantity) AS total_stock FROM stock_movements WHERE business_id = 1;
SELECT slug FROM businesses WHERE id = 1;   -- expected: hair-beauty
```

Also, in the app as a Hair & Beauty admin, screenshot the **Stock** page (a few products) and note the totals on the **Sales Report** for that day. Sales and stock moves made today, between this step and the deploy, are normal and not compared.

## Step 3. Deploy

```bash
git fetch origin
git status -sb                     # ahead N, NOT "ahead N, behind M"
git push origin feature/multi-tenant-foundation
```

### 3a. Watch the backend deploy log

Railway: backend service → Deployments → the new one → logs. Success looks like:
- `INFO  Running migrations.` followed by `2026_12_08_090000_measured_products_schema ... DONE`;
- `[start] launching on port ...`.

Wait until the frontend service also shows the new deploy as **Active**. The two usually finish a few minutes apart; use the app only after both are Active, and reload the page.

The migration sets `lock_timeout = '10s'`: if a long-running query holds one of the tables, it gives up after 10 seconds instead of queueing every request behind its exclusive lock. That also fails the deploy and rolls back (same handling as below); **retry in a quieter moment** (redeploy the backend once the long query has finished) rather than changing anything.

**If the migration fails** (the backend deploy turns red and Railway keeps the previous backend): the transaction rolled back, so the database is unchanged. Confirm with `SELECT count(*) FROM migrations WHERE migration LIKE '2026_12_08_%'` (expected `0`) and Step 2a. **Immediately redeploy the previous FRONTEND deployment too**, then send the error to the developer. No restore is needed.

## Step 4. Verify (owner connection)

Connect as in Step 2.

**4a. Migration recorded.** Expected one row:

```sql
SELECT migration, batch FROM migrations WHERE migration LIKE '2026_12_08_%';
```

**4b. Columns and defaults.** Expected 7 rows, all `numeric | 12 | 3`, then `piece | <number of products>` (every product is a piece) and the check:

```sql
SELECT table_name, column_name, data_type, numeric_precision, numeric_scale FROM information_schema.columns
WHERE table_schema = 'public'
  AND (table_name, column_name) IN (('purchase_items','quantity'), ('stock_movements','quantity'),
       ('distribution_items','quantity_sent'), ('distribution_items','quantity_received'),
       ('sale_items','quantity'), ('saloon_sales','product_quantity'), ('products','wholesale_threshold'))
ORDER BY 1, 2;
SELECT measure, count(*) FROM products GROUP BY 1;
SELECT count(*) AS measure_check FROM pg_constraint WHERE conname = 'products_measure_check';   -- 1
```

**4c. Views and function rebuilt, with security.** Expected 3 views, each `security_invoker = true`, `v_current_stock` has a `measure` column, `fn_get_stock` returns `numeric`, and the app role (`<DB_USERNAME>`, the backend's `DB_USERNAME`) can read the views:

```sql
SELECT c.relname, c.reloptions FROM pg_class c
WHERE c.relname IN ('v_current_stock', 'v_expiry_alerts', 'v_low_stock_alerts') AND c.relkind = 'v' ORDER BY 1;
SELECT count(*) AS measure_in_view FROM information_schema.columns
WHERE table_name = 'v_current_stock' AND column_name = 'measure';   -- 1
SELECT pg_get_function_result('fn_get_stock(bigint, bigint)'::regprocedure);   -- numeric
SELECT relname, has_table_privilege('<DB_USERNAME>', oid, 'SELECT') AS app_select FROM pg_class
WHERE relname IN ('v_current_stock', 'v_expiry_alerts', 'v_low_stock_alerts') ORDER BY 1;   -- all t
```

**4d. The module exists and is off for Hair & Beauty.** `modules` is a JSON list of switched-on modules. Expected `f` for business 1:

```sql
SELECT modules ? 'measured_products' AS measured_on FROM businesses WHERE id = 1;
```

**4e. Nothing moved.** Re-run the Step 2e queries as the superuser with **the same past date**. Sales count and total, movement count and net units, and the stock totals must be **exactly** the same as you noted (`sum` now prints with three decimals, for example `412.000`; the value is the same).

If any check fails, do not carry on. See "If the deploy fails".

## Step 5. Smoke test

Use the frontend's public address. Reload the page first.

### 5.1 Hair & Beauty is unchanged

Log in as a Hair & Beauty admin (module off).
1. **Stock page:** quantities are whole numbers with **no `.000`**, same as the Step 2e screenshot. The product form has no "Sold by" field.
2. **A purchase:** record a small purchase into the store. The quantity shows as a whole number everywhere (purchase list, stock page). Revert/correct it afterwards as you normally would.
3. **A sale:** record a small test sale in a shop. The line, the receipt and the sales list show whole numbers, no `.000`. Revert it afterwards.
4. **A distribution:** send a few pieces from the store to a shop and confirm them as the seller. Both the sent and received quantities show whole numbers. Revert it afterwards.
5. **Sales Report** for the day in Step 2e shows the same totals as before.

### 5.2 Switch the module on for a test business (Super Admin)

As the Super Admin: Businesses → open a **test business** (not Hair & Beauty) → Modules → switch on **Products sold by measure** → save. Log in to that business as its admin and reload: the product form now has **Sold by**.

### 5.3 Rice, sold by the kilogram

In the test business:
1. Create the product **Rice**, **Sold by: Kilogram**, with a selling price per kg.
2. **Buy 10 kg** of Rice into the store (a purchase of quantity `10`). Stock page: Rice shows `10 kg` in the store. Then **distribute 10 kg to the shop** and have the shop's seller **confirm** the receipt, so the shop has `10 kg`.
3. In the shop's POS, sell in one sale or several: **1/2** (portion button), **1/4**, **1/8**, then type **9.125**. Each line total is the price times the quantity, rounded to whole cents; the portions show as `0.5 kg`, `0.25 kg`, `0.125 kg`.
4. The shop's stock for Rice shows **`0 kg`** (10 minus 0.5 minus 0.25 minus 0.125 minus 9.125). Also check in SQL that the sum is exactly zero:

   ```sql
   SELECT sum(quantity) FROM stock_movements WHERE product_id = <rice product id> AND location_id = <shop id>;   -- 0.000
   ```
5. **Sanity prompt:** the shop has 0 kg after step 4, so first **buy and send another 10 kg to the shop** (as in step 2) and have the seller confirm it. Then, on the shop with 10 kg of Rice, add a line with quantity `35`. The screen asks **"Sell 35 kg? The shop has 10 kg."**; cancel it.
6. Revert the test sales afterwards if you want the test data cleaned up.

### 5.4 Changing a product's measure

In the test business:
1. Take a **piece** product that has stock history. Change **Sold by** to **Kilogram**. A confirmation appears (existing quantities will be read as kg). Confirm: saved, and its existing stock now shows as kg with the same numbers. Change it back to **Piece** (allowed: every quantity is still whole).
2. Take the **Rice** product, which now has fractional sales (5.3). Change **Sold by** to **Piece**: refused. The form explains that decimal quantities exist, and "Piece" is disabled with a note. This refusal must hold **even after the fractional sales were reverted** (step 5.3.6): the decimal stock movements remain in the history.

### 5.5 Module switched off

As the Super Admin, switch the module off for the test business. Rice keeps working (stock, sales with decimals, reports); the "Sold by" field is hidden for new products and the measure of existing products can no longer be changed.

## If the deploy fails

### The migration failed

See Step 3a: the transaction rolled back, the database is unchanged, redeploy the previous deployment of **both** services and send the log to the developer.

### Something is wrong after the deploy went through

Do not run `migrate:rollback`. `down()` converts the columns back to integers only while every quantity is whole; once any decimal quantity exists (a measured product was bought or sold) it **refuses to run**, by design, so no quantity is silently rounded. **Redeploying the previous code alone is not a rollback:**

- The previous **frontend** against the migrated database shows `3.000` for every quantity.
- The previous **backend** against the migrated database receives decimal values it casts to integers for measured products, which silently loses data.

So there are only two safe paths:

1. **Fix forward** (preferred when the problem is a display or validation bug): send the details to the developer and keep the new code running.
2. **Restore the pre-deploy backup** (below), then redeploy the previous deployment on **both** services. Everything entered after the backup (sales, purchases, stock moves) is lost.

### Restore the backup (last resort)

Only for a damaged database or a failure that cannot be fixed forward. Data entered after the backup is lost. Do every step in **one** terminal window, in order.

1. **Stop the backend first.** Railway → backend service → **Deployments** → the deployment marked **Active** → **⋮** → **Remove**. A running backend holds connections and keeps writing, and every start of the new code would run the migration again.
2. **Stop automatic deploys of this branch until the restore is checked.** Do not push to `feature/multi-tenant-foundation` and do not Redeploy the new code. (If unsure, Railway → backend service → Settings → Source → disconnect the branch, and reconnect it afterwards.)
3. **Set the production address again in this terminal** (a new terminal does not remember `PGURL`):

   ```bash
   export PGURL='<paste DATABASE_PUBLIC_URL here>'
   ```
4. **Check that `PGURL` points at production.** It must print the **same database name and server address you wrote down in Step 1**, and `hair-beauty`:

   ```bash
   if [ -z "$PGURL" ]; then echo "PGURL is empty - STOP"; else psql "$PGURL" -c "SELECT current_database(), inet_server_addr(), (SELECT slug FROM businesses WHERE id = 1)"; fi
   ```

   If it prints `PGURL is empty - STOP`, a different name or address, or `localhost`/`127.0.0.1`: **stop**, go back to step 3.
5. **Restore as the superuser**, keeping the original owners (no `--no-owner`), all-or-nothing. This migration adds no new tables, so no drop-first script is needed (unlike the roles deploy); `--clean` drops and recreates the dumped objects, including the views and function:

   ```bash
   if [ -z "$PGURL" ]; then echo "PGURL is empty - STOP"; else pg_restore --clean --if-exists --single-transaction --exit-on-error -d "$PGURL" hairbeauty_prod_<date>.dump; echo "pg_restore exit code: $?"; fi
   ```

   Success prints nothing from `pg_restore` and then `pg_restore exit code: 0`. **If it prints an error or a non-zero exit code, do NOT start the backend**; leave everything as it is and send the full output to the developer.
6. Check the owner is the same as before the backup (the `DB_OWNER_USERNAME` role, not `postgres`):

   ```bash
   psql "$PGURL" -c "SELECT tableowner FROM pg_tables WHERE tablename = 'businesses'"
   ```
7. Re-run the Step 2a and 2b queries: expected `1 | 0 | 0 | integer` and seven `integer` rows.
8. Only then deploy the **previous** commit on **both** services (Railway → Deployments → the last good deployment from before this deploy → ⋮ → Redeploy) and reconnect the branch if you disconnected it. Do **not** push or redeploy this branch's new code until the developer has found the cause.

## Test results before writing this runbook (local, dev DB)

- Backend `artisan test`: 9 failed, 766 passed (5272 assertions). The 9 failures are exactly the known baseline caused by real data in the dev database (DashboardSaloon admin dashboard, Purchasing store keeper purchase, SaloonCenterRls x2, SendReportCommand x2, ReferenceTables LocationSeeder, UatSeeder, UserModel token), not regressions.
- Frontend `npx vitest run`: 275 passed (62 files). `npx tsc -b`: no errors. `npm run build`: clean (only the usual chunk-size warning).
- This runbook's SQL and the Railway steps were not rehearsed against a throwaway production-state database (unlike the roles deploy); the migration itself is covered by the backend schema tests. Run Steps 2 and 4 carefully and stop on any difference.
