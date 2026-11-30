# Deploy runbook: Super Admin and subscriptions (2026-11-27)

For: the project owner, deploying branch `feature/multi-tenant-foundation` (Project 2 on top of the multi-business foundation) to Railway.
Stack: Laravel 12 backend, React frontend, PostgreSQL 17.
Before: production has every migration up to and including the `2026_11_26_*` set (see `2026-11-26-multi-tenant-deploy.md`).

## What this deploy changes

All of this happens automatically on deploy. `docker-start.sh` runs `db:bootstrap`, then `migrate --force --database=pgsql_owner`, then `db:bootstrap` again.

| Migration | What it does | What can make it stop |
|---|---|---|
| `090000_create_plans_table` | Runs the preflight for this whole deploy first (see the right-hand column), then creates `plans` with Starter, Business and Professional. | **A super admin user that has a location**, or business 1 missing. Because it is checked first, **nothing of this deploy has been applied** when it stops. |
| `090100_add_subscription_columns_to_businesses` | Adds `owner_name`, `address`, `tin`, `plan_id`, `trial_ends_at` to `businesses` (all empty at first). | Nothing expected. |
| `090200_create_subscription_entries_table` | Creates `subscription_entries` (payments, add-ons, extensions). | Nothing expected. |
| `090300_create_impersonation_logs_table` | Creates `impersonation_logs` (one row per "Log in as"). | Nothing expected. |
| `090400_migrate_hair_beauty_subscription` | Business 1 (Hair & Beauty): owner `SmartOne Company`, plan Professional, no trial, one paid entry: annual subscription 2026-11-26 to 2027-11-25, 862,500 TZS, method `other`, paid 2026-11-26, note `Migrated: paid 12 months at platform launch`. **Every other business with no owner name gets `Owner not set`.** Then makes `owner_name` required. | Business 1 missing (already checked by the preflight). The Professional plan is created by `090000` just before. |
| `090500_add_super_admin_location_check` | Adds a CHECK: a super admin never has a location. | A super admin with a location (already checked by the preflight). |
| `090600_give_existing_businesses_trial` | Every business other than 1 that has no trial date and no payment, add-on or extension (not voided) gets a **30-day free trial from deploy day**: `trial_ends_at` = deploy day + 29, by the calendar in Africa/Dar_es_Salaam. Safe to re-run. Its rollback changes nothing (it cannot tell these trials apart from ones set later). | Nothing expected. |

Every migration runs inside a transaction. A migration that fails is rolled back completely; earlier migrations of the same deploy that already finished stay applied. The preflight in `090000` checks every known reason to stop before anything is changed, so a data problem stops the deploy with the database exactly as before.

### Other businesses you created by hand

If you created extra businesses in production by hand (tinker) before this deploy:
- Their owner becomes `Owner not set`. Edit it later in Super Admin, Businesses, the business, Details.
- They have no plan and no payment, so `090600` gives each of them a **30-day free trial from deploy day** (status Trial; their users keep working). Before the trial ends, record a payment or use "Add days" in Super Admin (see Step 6), or they become read-only after it ends (plus the 7-day grace).

Hair & Beauty is not affected: it is paid until 2027-11-25.

## Rules for this deploy

- **Deploy backend and frontend together.** Never one without the other. The new frontend calls `/platform/*` and `/business/subscription`, which the old backend does not have; the new backend blocks writes for unpaid businesses, which the old frontend cannot explain to users. Push once and wait for both services to finish.
- Pick a quiet time. Users may see one failed request while the backend restarts.
- Never run `migrate:fresh`, `migrate:refresh`, `migrate:reset` or `db:seed` on production.

## Step 1. Back up production

Get the production connection string from Railway: Postgres service, Variables, `DATABASE_PUBLIC_URL` (this connects as the Postgres superuser). Run this on your computer (needs the PostgreSQL 17 client tools):

```bash
export PGURL='<paste DATABASE_PUBLIC_URL here>'
pg_dump -Fc -d "$PGURL" -f "hairbeauty_prod_$(date +%Y-%m-%d_%H%M).dump"
```

Keep ownership in the dump (no `--no-owner`). The tables are owned by the owner role (`DB_OWNER_USERNAME` in the backend service's Variables), and `migrate --database=pgsql_owner` can only alter tables that role owns. Note which role owns them now, so you can compare after a restore:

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

Connect with the owner credentials. Take `DB_OWNER_USERNAME` and `DB_OWNER_PASSWORD` from the Railway backend service's Variables, and the host, port and database name from `DATABASE_PUBLIC_URL` (the part after `@`, which looks like `<host>:<port>/<database>`):

```bash
export OWNERURL='postgresql://<DB_OWNER_USERNAME>:<DB_OWNER_PASSWORD>@<host>:<port>/<database>'
psql "$OWNERURL"
```

If the password contains `@`, `:`, `/` or `#`, percent-encode those characters in the URL (`@` is `%40`). Run the queries below inside that `psql` session.

**2a. Super admins with a location.** Must return no rows:

```sql
SELECT id, email, location_id FROM users WHERE role = 'super_admin' AND location_id IS NOT NULL;
```

If rows come back, clear their location (a super admin never works at a shop), then run the query again:

```sql
UPDATE users SET location_id = NULL WHERE role = 'super_admin' AND location_id IS NOT NULL;
```

**2b. Business 1 exists.** Must return one row, `1 | Hair & Beauty Intelligence`:

```sql
SELECT id, name FROM businesses WHERE id = 1;
```

**2c. Which businesses will get `Owner not set`.** Every row except id 1 will get the placeholder and a 30-day trial from deploy day (see "Other businesses you created by hand"). Write them down:

```sql
SELECT id, name, slug, is_active FROM businesses WHERE id <> 1 ORDER BY id;
```

**2d. Nothing of this deploy is applied yet.** Returns 0 before the deploy:

```sql
SELECT count(*) FROM migrations WHERE migration LIKE '2026_11_27_%';
```

(If you skip these checks the deploy still cannot half-apply: the preflight stops it before anything changes. Checking first just avoids a failed deploy.)

## Step 3. Deploy

Push the branch Railway deploys:

```bash
git push origin feature/multi-tenant-foundation
```

Watch the backend service's deploy log in Railway (Deployments, latest, View logs). Success looks like:
- `INFO  Running migrations.` followed by seven `2026_11_27_...` lines ending in `DONE`, starting with `2026_11_27_090000_create_plans_table`.
- `[start] launching on port ...`.

Wait until the frontend service also shows the new deploy as Active.

## Step 4. Verify the data (owner connection)

Connect as in Step 2 (`psql "$OWNERURL"`).

**4a. Three plans.** Expected exactly these three rows:

```sql
SELECT code, name, monthly_price, annual_price, max_shops, max_users, max_products, sms_per_month FROM plans ORDER BY id;
```

```
 starter      | Starter      | 25000.00 | 287500.00 | 1 |  3 |  2000 |   0
 business     | Business     | 40000.00 | 460000.00 | 3 | 10 | 10000 |  40
 professional | Professional | 75000.00 | 862500.00 | 6 | 30 | 10000 | 200
```

**4b. Hair & Beauty: plan, owner, entry.**

```sql
SELECT b.id, b.owner_name, p.code AS plan, b.trial_ends_at
FROM businesses b LEFT JOIN plans p ON p.id = b.plan_id
WHERE b.id = 1;
```

Expected: `1 | SmartOne Company | professional | ` (trial empty).

```sql
SELECT type, billing_cycle, period_start, period_end, amount, payment_method, paid_at, note, voided_at
FROM subscription_entries WHERE business_id = 1;
```

Expected: one row, `subscription | annual | 2026-11-26 | 2027-11-25 | 862500.00 | other | 2026-11-26 | Migrated: paid 12 months at platform launch | ` (not voided).

**4c. No business without an owner.** Must return 0:

```sql
SELECT count(*) FROM businesses WHERE owner_name IS NULL;
```

**4d. Other businesses got the placeholder.** Every business from Step 2c shows `Owner not set`:

```sql
SELECT id, name, owner_name FROM businesses ORDER BY id;
```

**4e. Hand-made businesses got a trial.** No business other than 1 is left with neither a trial nor an entry. Must return 0:

```sql
SELECT count(*) FROM businesses b
WHERE b.id <> 1 AND b.trial_ends_at IS NULL
  AND NOT EXISTS (SELECT 1 FROM subscription_entries e WHERE e.business_id = b.id AND e.voided_at IS NULL);
```

Their trial end is deploy day + 29 (`SELECT id, name, trial_ends_at FROM businesses WHERE id <> 1 ORDER BY id;`).

**4f. All seven migrations ran.** Must return 7:

```sql
SELECT count(*) FROM migrations WHERE migration LIKE '2026_11_27_%';
```

If any check fails, do not carry on. See "If the deploy fails".

## Step 5. Smoke test as Hair & Beauty

Open `https://<your frontend>/biashara-kidigit` and log in as a Hair & Beauty admin.

1. **No subscription banner** at the top of the page. The banner only shows in the last 7 days before the end date, and Hair & Beauty runs until 2027-11-25.
2. Record one small sale and confirm it saves (the business is `active`, so writes work).
3. Open the Stock page; numbers match what you saw before the deploy.

## Step 6. Smoke test as Super Admin

Log in at `/biashara-kidigit` with the super admin account (created in the Project 1 runbook, Step 6). You land on `/platform/businesses`.

1. **Businesses list.** Hair & Beauty shows plan Professional, status Active, ends 2027-11-25. Any business from Step 2c shows owner `Owner not set` and status Trial, ending deploy day + 29.
2. **Create a test business with the wizard.** Click New business. Fill Details (business name e.g. `Smoke Test`, owner name, phone), Plan and start (Starter, 30-day free trial), First administrator (use an email and phone you do not use elsewhere), Store and shops. Save. It opens with status Trial.
3. **Record a payment.** On the test business, click Record payment: plan Starter, billing cycle Monthly, amount 25000, payment method Cash, paid on today. Save. The entry appears in the history and the end date moves.
4. **Add days.** Click Add days, enter 3 days and a reason (e.g. `smoke test`). Save. The end date moves 3 days later.
5. **Log in as.** Click Log in as, pick the test business's admin, confirm. You are now inside that business as its admin, with the impersonation banner at the top. Open the dashboard.
6. **Exit.** Click Exit in the banner. You are back on the test business's detail page (`/platform/businesses/<id>`) as super admin, still logged in.
7. **Plans page.** Open Plans. The three plans show with the prices from Step 4a. Do not change them unless you mean to.
8. **Revenue page.** Open Revenue. The payment from step 3 (25,000 TZS) and Hair & Beauty's migrated 862,500 TZS show for their months.
9. **Clean up.** On the test business, switch it off (Deactivate) so it does not count as a customer. Its admin can no longer log in. If the 25,000 payment should not count as revenue, void it (Void entry) with reason `smoke test`.

Then, for each business from Step 2c, open it and set the real owner name. Before its 30-day trial ends, record its payment or use Add days if it should keep working.

## If the deploy fails

### Read the deploy log

Railway, backend service, Deployments, click the failed deploy, View logs. Find the first red error after `Running migrations.`. The last migration line without `DONE` is the one that failed.

**If it is `090000_create_plans_table`** with a message starting `Subscription migrations stopped before any change.`: nothing of this deploy was applied and no restore is needed. Redeploy the previous commit on both services so the old app keeps running, fix what the message lists, and deploy again:
- `Super admins with a location (must be NULL): a@x.com.` Run the `UPDATE` in Step 2a.
- `Business 1 (Hair & Beauty) does not exist.` Do not continue. Send the message to the developer.

Any other error: send the full message to the developer.

### What state is the database in?

```sql
SELECT migration FROM migrations WHERE migration LIKE '2026_11_27_%' ORDER BY migration;
```

- **No rows:** nothing was applied. Redeploy the previous commit on both services; no restore needed.
- **All seven rows:** the migrations finished. If the app itself misbehaves, you can redeploy the previous commit on both services without restoring. The new tables and columns are only additions and the previous code does not use them (it never creates businesses, so the now-required `owner_name` does not affect it). Payments recorded in the new app stay in the database for the next deploy.
- **Some rows:** a later migration failed after earlier ones finished. Restore the backup (next section), then redeploy the previous commit. Do not run the new code on a half-migrated database.

Do not roll back migrations by hand with `migrate:rollback` on production; restore the backup instead.

### Restore the backup

1. **Stop the backend first.** In Railway, backend service, Settings, scale it to 0 replicas (or remove the active deployment). `pg_restore --clean` drops and recreates tables; a running app would write into a half-restored database or hold locks that make the restore fail.
2. Restore as the superuser, keeping the original owners (no `--no-owner`):

   ```bash
   pg_restore --clean --if-exists -d "$PGURL" hairbeauty_prod_<date>.dump
   ```

   `--clean` only drops objects that are in the dump. The new tables (`plans`, `subscription_entries`, `impersonation_logs`) are not in it, so drop them as the owner after the restore:

   ```bash
   psql "$OWNERURL" -c "DROP TABLE IF EXISTS impersonation_logs, subscription_entries, plans CASCADE"
   ```
3. Check the owner is the same as before the backup (the `DB_OWNER_USERNAME` role, not `postgres`):

   ```bash
   psql "$PGURL" -c "SELECT tableowner FROM pg_tables WHERE tablename = 'businesses'"
   ```
4. Confirm `SELECT count(*) FROM migrations WHERE migration LIKE '2026_11_27_%'` returns 0, then start the backend again (scale back to 1) with the previous commit deployed on both services.

Data entered after the backup was taken is lost, so do this as early as possible and tell users to re-enter anything recent.

## Proof before writing this runbook (local, throwaway databases)

Run on two throwaway local PostgreSQL 18 databases (production runs PostgreSQL 17; the migrations use no 18-only features) (`hairbeauty_scratch_20261130110722_a` and `_b`), built with every migration up to `2026_11_26_090240`, plus business 1, a shop, a Hair & Beauty admin and seller, a second hand-made business (`Tinker Test Salon`) with its admin, and a super admin. Both were dropped afterwards. The dev database was not touched.

- **A, super admin without a location:** `migrate --force --database=pgsql_owner` ran the six `2026_11_27` migrations that existed then (`090000` to `090500`). Three plans with the values above; business 1 `SmartOne Company`, Professional, no trial, one entry 2026-11-26 to 2027-11-25, 862500, `other`, paid 2026-11-26; business 2 `Owner not set`; `owner_name IS NULL` count 0; status of business 1 `active`, ends 2027-11-25, 360 days left; status of business 2 `read_only`. A second `migrate` printed `Nothing to migrate.` (`090600` was added afterwards, so business 2 now gets a trial instead; it is covered by an automated replay test and was applied on the dev database with a rollback round trip.)
- **B, super admin with a location:** the deploy stopped at `090000` with `Subscription migrations stopped before any change. Super admins with a location (must be NULL): super@platform.test.` Afterwards: 0 `2026_11_27` migrations recorded, no `plans`, `subscription_entries` or `impersonation_logs` tables, no new `businesses` columns. After the Step 2a `UPDATE`, `migrate` ran all six migrations that existed then.

## Test results before writing this runbook (local, dev DB)

- Backend `artisan test` (after the final review fixes, including `090600`): 9 failed, 380 passed. The 9 failures are exactly the known baseline caused by real data in the dev database, not regressions.
- Frontend `npx vitest run`: 97 passed (33 files). `npx tsc -b`: no errors.
