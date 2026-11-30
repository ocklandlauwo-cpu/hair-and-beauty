# Deploy runbook: Purchase corrections (2026-11-30)

For: the project owner, deploying branch `feature/multi-tenant-foundation` (purchase corrections, on top of Project 2) to Railway.
Stack: Laravel 12 backend, React frontend, PostgreSQL 17.
Before: production has every migration up to and including the `2026_11_27_*` set (see `2026-11-27-subscriptions-deploy.md`).

## What this deploy changes

All of this happens automatically on deploy. `docker-start.sh` runs `db:bootstrap`, then `migrate --force --database=pgsql_owner`, then `db:bootstrap` again.

There is one migration, `2026_11_30_090000_purchase_corrections_schema`. It runs in one transaction:

| Change | Detail |
|---|---|
| Stock movement types | `stock_movements_movement_type_check` gains `purchase_correction`. Existing movements are not touched; corrections are written as new rows. |
| `purchases` | New empty columns `deleted_at`, `deleted_by`, `delete_reason`. A deleted purchase is kept and flagged, never removed. |
| `purchase_items` | New row-level policy `purchase_items_delete`: admins may delete a purchase line. |
| `purchase_adjustments` | New table: the audit trail of every correction (who, when, reason, old and new values, shop take-backs). Row-level security on, one business per row, admins only. |

**What can make it stop:** the migration checks first that the database is exactly as it expects (the movement type list is the current one, the new columns, policy and table do not exist yet, the unique keys it links to exist). If anything is off it stops with `Purchase corrections migration (up) stopped before any change.` and the database is exactly as before. Nothing is expected to trigger this on production.

What users get: on the Purchases page, an admin can edit or delete a line, add a line, or delete a whole purchase, for purchases dated within the last 30 days (Africa/Dar_es_Salaam calendar). Every change needs a reason. If the stock has already gone from the store to a shop, the admin picks which shops to take it back from. Stock already sold cannot be taken back; the app says how many can be removed.

## Rules for this deploy

- **Deploy backend and frontend together** (one push; wait for both services). The new frontend calls correction endpoints the old backend does not have.
- Pick a quiet time. Users may see one failed request while the backend restarts.
- Never run `migrate:fresh`, `migrate:refresh`, `migrate:reset` or `db:seed` on production.

## Step 1. Back up production

Get the production connection string from Railway: Postgres service, Variables, `DATABASE_PUBLIC_URL` (this connects as the Postgres superuser). Run this on your computer (needs the PostgreSQL 17 client tools):

```bash
export PGURL='<paste DATABASE_PUBLIC_URL here>'
pg_dump -Fc -d "$PGURL" -f "hairbeauty_prod_$(date +%Y-%m-%d_%H%M).dump"
```

Keep ownership in the dump (no `--no-owner`). The tables are owned by the owner role (`DB_OWNER_USERNAME`), and `migrate --database=pgsql_owner` can only alter tables that role owns. Note the owner now, to compare after a restore:

```bash
psql "$PGURL" -c "SELECT tableowner FROM pg_tables WHERE tablename = 'purchases'"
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

**2a. Project 2 is in, this deploy is not.** Expected `7 | 0`:

```sql
SELECT (SELECT count(*) FROM migrations WHERE migration LIKE '2026_11_27_%') AS project2,
       (SELECT count(*) FROM migrations WHERE migration LIKE '2026_11_30_%') AS this_deploy;
```

**2b. Movement types are the current list.** Expected one row ending in `'adjustment'::text])))`, without `purchase_correction`:

```sql
SELECT pg_get_constraintdef(oid) FROM pg_constraint
WHERE conname = 'stock_movements_movement_type_check' AND conrelid = 'public.stock_movements'::regclass;
```

**2c. Stock before.** Note the totals so you can compare after the deploy (the migration does not change stock):

```sql
SELECT count(*) AS movements, sum(quantity) AS net_units FROM stock_movements;
```

## Step 3. Deploy

```bash
git push origin feature/multi-tenant-foundation
```

Watch the backend service's deploy log in Railway (Deployments, latest, View logs). Success looks like:
- `INFO  Running migrations.` followed by `2026_11_30_090000_purchase_corrections_schema ... DONE`.
- `[start] launching on port ...`.

Wait until the frontend service also shows the new deploy as Active.

## Step 4. Verify (owner connection)

Connect as in Step 2 (`psql "$OWNERURL"`).

**4a. Migration recorded.** Expected one row:

```sql
SELECT migration, batch FROM migrations WHERE migration LIKE '2026_11_30_%';
```

**4b. The movement check contains `purchase_correction`.** Expected `t`:

```sql
SELECT pg_get_constraintdef(oid) LIKE '%''purchase_correction''::text%' AS has_correction
FROM pg_constraint
WHERE conname = 'stock_movements_movement_type_check' AND conrelid = 'public.stock_movements'::regclass;
```

**4c. The `purchase_adjustments` policies and the purchase line delete policy exist.** Expected exactly these four rows:

```sql
SELECT tablename, policyname, permissive, cmd FROM pg_policies
WHERE schemaname = 'public'
  AND (tablename = 'purchase_adjustments' OR (tablename = 'purchase_items' AND cmd = 'DELETE'))
ORDER BY 1, 2;
```

```
 purchase_adjustments | business_isolation          | RESTRICTIVE | ALL
 purchase_adjustments | purchase_adjustments_insert | PERMISSIVE  | INSERT
 purchase_adjustments | purchase_adjustments_select | PERMISSIVE  | SELECT
 purchase_items       | purchase_items_delete       | PERMISSIVE  | DELETE
```

**4d. Row-level security is on and forced, and the owner is right.** Expected `t | t | <DB_OWNER_USERNAME>`:

```sql
SELECT relrowsecurity, relforcerowsecurity, pg_get_userbyid(relowner)
FROM pg_class WHERE oid = 'public.purchase_adjustments'::regclass;
```

**4e. The app role can use the new table.** Replace `<DB_USERNAME>` with the backend's `DB_USERNAME` variable. Expected `t | t`:

```sql
SELECT has_table_privilege('<DB_USERNAME>', 'purchase_adjustments', 'SELECT,INSERT') AS tbl,
       has_sequence_privilege('<DB_USERNAME>', 'purchase_adjustments_id_seq', 'USAGE') AS seq;
```

**4f. New purchase columns exist and are empty; stock unchanged.** Expected the three columns, `0`, and the same totals as Step 2c:

```sql
SELECT column_name FROM information_schema.columns
WHERE table_schema = 'public' AND table_name = 'purchases' AND column_name IN ('deleted_at', 'deleted_by', 'delete_reason') ORDER BY 1;
SELECT count(*) FROM purchases WHERE deleted_at IS NOT NULL;
SELECT count(*) AS movements, sum(quantity) AS net_units FROM stock_movements;
```

If any check fails, do not carry on. See "If the deploy fails".

## Step 5. Smoke test (Hair & Beauty admin)

Open `https://<your frontend>/biashara-kidigit` and log in as a Hair & Beauty **admin**. Pick a cheap product for the test and note its stock on the Stock page (store and each shop) before you start.

1. **Edit a line +1, then -1.** On the Purchases page, open a recent purchase (dated within the last 30 days). Click the pencil (Edit line) on one line, raise the quantity by 1, reason `smoke test`, save. Then edit the same line back down by 1, reason `smoke test`, save (the store holds the unit just added, so no take-back is asked). On the Stock page the product's store stock is back to what it was.
2. **Delete a test line with take-back from a shop.**
   - Record a small test purchase today: the cheap product, quantity 2, supplier `Smoke test`.
   - Distribute 1 of it from the store to a shop and receive it there, as usual.
   - Back on Purchases, on the test purchase click the bin (Delete line) on that line, reason `smoke test`. The store only holds 1 of the 2, so the take-back step shows the shops: enter 1 for the shop you distributed to. The total reads 1 of 1; Confirm.
   - On the Stock page, the store and that shop are back to the numbers you noted.
   - Finally, on the test purchase click **Delete purchase** (reason `smoke test`) so no empty purchase is left behind.
   - Note: editing a real line in step 1 may change that product's latest cost (it is recomputed from the most recent remaining line by purchase date).
3. **Corrections history.** Under each purchase you changed, open "Corrections". It lists the edits and the delete with your reason, your name and the time.
4. **Show deleted.** If you deleted a whole purchase, it is hidden from the list; tick "Show deleted" and it shows, read-only.
5. **Store keeper view.** Sellers cannot open Purchases. As a store keeper: no edit/delete/Add line/Delete purchase controls, no Show deleted, no Corrections.

The ledger keeps everything: these test changes show in stock movement history as `purchase_correction` rows. That is expected and correct.

## If the deploy fails

### Read the deploy log

Railway, backend service, Deployments, the failed deploy, View logs. Find the first red error after `Running migrations.`.

**`Purchase corrections migration (up) stopped before any change.`** Nothing was applied, no restore is needed. Redeploy the previous commit on both services and send the full message to the developer (it lists exactly what was unexpected).

Any other error inside the migration: the migration runs in one transaction, so it is rolled back completely. Check with:

```sql
SELECT count(*) FROM migrations WHERE migration LIKE '2026_11_30_%';
SELECT to_regclass('public.purchase_adjustments');
```

- `0` and empty: nothing was applied. Redeploy the previous commit on both services; no restore needed. Send the error to the developer.
- `1` and `purchase_adjustments`: the migration finished. If the app misbehaves, you can redeploy the previous commit on both services without restoring: the previous code does not use the new columns or table. Corrections already made stay in the database.

### Rolling the schema back

Do not run `migrate:rollback` on production. Its rollback (`down()`) also **refuses once any correction data exists** (any `purchase_correction` movement, any purchase marked deleted, or any `purchase_adjustments` row), with `Purchase corrections migration (down) stopped before any change.`, because removing the schema would lose that data or leave movements the old check forbids. Redeploying the previous commit is the way back; the extra schema does no harm.

### Restore the backup (last resort)

Only if the database itself is damaged.

1. **Stop the backend first.** Railway, backend service, Settings, scale to 0 replicas (or remove the active deployment).
2. `--clean` only drops objects that are in the dump, and `purchase_adjustments` is not in it. Drop it first, as the owner, so it cannot block the restore:

   ```bash
   psql "$OWNERURL" -c "DROP TABLE IF EXISTS purchase_adjustments CASCADE"
   ```

   Then restore as the superuser, keeping the original owners (no `--no-owner`). `--single-transaction` and `--exit-on-error` make it all-or-nothing:

   ```bash
   pg_restore --clean --if-exists --single-transaction --exit-on-error -d "$PGURL" hairbeauty_prod_<date>.dump
   ```
3. Check the owner is the same as before the backup (the `DB_OWNER_USERNAME` role, not `postgres`):

   ```bash
   psql "$PGURL" -c "SELECT tableowner FROM pg_tables WHERE tablename = 'purchases'"
   ```
4. Confirm `SELECT count(*) FROM migrations WHERE migration LIKE '2026_11_30_%'` returns 0 and there is no `purchase_items_delete` policy (`SELECT policyname FROM pg_policies WHERE tablename = 'purchase_items' AND cmd = 'DELETE'` returns no rows), then start the backend again with the previous commit deployed on both services.

Data entered after the backup was taken is lost, so do this as early as possible and tell users to re-enter anything recent.

## Proof before writing this runbook (local, throwaway database)

Run on a throwaway local PostgreSQL 18 database (production runs PostgreSQL 17; the migration uses no 18-only features), `hairbeauty_scratch_20261130193250_a`, owned by the owner role. The dev database was not touched; the scratch database was dropped afterwards (only `hairbeauty` remains in the database list).

- Built with every migration up to `2026_11_26_090240`, then real-looking data for business 1 (a store and a shop, an admin, two products, a purchase dated 3 days ago with two lines, two `purchase` movements and one `adjustment` movement), then the seven `2026_11_27` migrations: the production state.
- Ran the deploy chain like `docker-start.sh`: `db:bootstrap`, `migrate --force --database=pgsql_owner`, `db:bootstrap`. The migrate step ran only `2026_11_30_090000_purchase_corrections_schema ... DONE`. `db:bootstrap` fails locally at `ALTER ROLE ... NOBYPASSRLS` (on local PostgreSQL 18 the owner role may not alter the app role; on Railway the bootstrap works as in earlier deploys); its grants were replayed by hand.
- Checks 4a to 4f all as expected: the check list ends with `'purchase_correction'::text`, the four policies above, RLS on and forced, owner `hairbeauty_owner`, app role grants `t | t`, three new columns, existing purchase, lines and movements unchanged.
- `migrate:rollback --step=1` on the scratch database: `DONE`; the check list was back to the eight types, no new columns, no policies, no `purchase_adjustments`, data unchanged. `migrate` again: `DONE`, checks as before.
- As the app role (business 1, admin): inserted a `purchase_correction` movement, deleted a purchase line (1 row) and inserted a `purchase_adjustments` row. As a seller: 0 adjustments visible and deleting a line affected 0 rows.
- `migrate:rollback --step=1` then stopped with `Purchase corrections migration (down) stopped before any change. 1 stock movement(s) of type purchase_correction exist. 1 purchase adjustment(s) exist.`; the schema stayed in place.

## Test results before writing this runbook (local, dev DB)

- Backend `artisan test`: 9 failed, 410 passed. The 9 failures are exactly the known baseline caused by real data in the dev database (DashboardSaloon, Purchasing, SaloonCenterRls x2, SendReportCommand x2, ReferenceTables LocationSeeder, UatSeeder, UserModel token), not regressions.
- Frontend `npx vitest run`: 124 passed (41 files). `npx tsc -b`: no errors.
