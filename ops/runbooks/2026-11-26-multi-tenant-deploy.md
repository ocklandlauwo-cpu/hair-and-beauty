# Deploy runbook: multi-business foundation (2026-11-26)

For: the project owner, deploying branch `feature/multi-tenant-foundation` (merged into `develop`) to Railway.
Stack: Laravel 12 backend, React frontend, PostgreSQL 17.

## What this deploy changes

All of this happens automatically on deploy. `docker-start.sh` runs `db:bootstrap`, then `migrate --force --database=pgsql_owner`, then `db:bootstrap` again.

| Migration | What it does | What can make it stop |
|---|---|---|
| `085900_preflight_multi_tenant_migrations` | Changes nothing. Runs every check listed in the right-hand column below (duplicate phones, duplicate emails ignoring case, the expected foreign keys, the two single-column uniques, the role CHECK) **before any other migration of this deploy runs**, and lists every problem it finds in one message. | Any of the problems below. Because it runs first, **nothing has been committed** when it stops: the database is exactly as before the deploy. |
| `090000_create_businesses_table` | Creates `businesses`. Row id 1 is Hair & Beauty Intelligence. | Nothing expected. |
| `090100_add_business_id_to_tenant_tables` | Adds `business_id` to 23 tenant tables (every existing row becomes business 1), adds the RESTRICTIVE row-level-security policy `business_isolation`, replaces the unique on `categories.name` and `products.sku` with per-business uniques, tightens the latest-cost trigger function. | A missing single-column unique on `categories(name)` or `products(sku)`. |
| `090150_add_composite_tenant_foreign_keys` | Adds composite foreign keys between tenant tables so a row can never point at another business's row. | Stops with a readable error if the live foreign keys differ from the expected list. |
| `090200_add_tenancy_columns_to_users` | Adds `users.business_id` (everyone becomes business 1), adds the `super_admin` role, rewrites every phone to `255XXXXXXXXX`, makes phone unique. | **Two users with the same phone after normalization.** It lists the phones and emails and stops. Nothing is merged or deleted. |
| `090210`, `090220` | Composite foreign keys from tenant tables to users, and from users to locations. | Stops with a readable error if live foreign keys differ from the expected list. |
| `090230_add_phone_digits_check_to_users` | Adds a CHECK so phones are digits only. | Nothing expected after 090200 succeeded. |
| `090240_normalize_user_emails` | Trims and lowercases every email, adds a unique index on `lower(email)` (login ignores case, so `Owner@x.com` and `owner@x.com` must not be two users). | **Two users whose emails differ only in case or spaces.** It stops with `Duplicate emails (ignoring case): owner@x.com: Owner@x.com, owner@x.com. Give each user a distinct email and re-run the migration.` Nothing is merged or deleted. |

Every migration runs inside a transaction. If one fails, PostgreSQL rolls it back completely and the database stays as it was before that migration. Earlier migrations in the same deploy that already finished stay applied. That is why the preflight (`085900`) exists: every known reason to stop is checked before `090100` commits row-level security, so a data or schema problem stops the deploy with nothing changed. Each later migration still repeats its own check (same code) as a safety net.

The preflight only checks migrations that have not run yet, so on a database that already has them it does nothing.

Other changes in the same deploy:
- New login URL `/biashara-kidigit`. The old `/login` redirects to it.
- Users can log in with email or phone. The login request key changed from `email` to `login`.
- New command `platform:create-super-admin`.

## Rules for this deploy

- **Deploy backend and frontend together.** Never one without the other. The login payload key changed (`email` to `login`), so a new frontend against the old backend (or the reverse) cannot log anyone in. Push once and wait for both services to finish.
- **Do not run the new code against a half-migrated database.** If the migration step fails, redeploy the previous commit (see "If the deploy fails").
- Pick a quiet time. Tell users they may be logged out briefly.
- Never run `migrate:fresh`, `migrate:refresh`, `migrate:reset` or `db:seed` on production.

## Step 1. Back up production

Get the production connection string from Railway: Postgres service, Variables, `DATABASE_PUBLIC_URL` (this connects as the Postgres superuser). Run this on your computer (needs the PostgreSQL 17 client tools):

```bash
export PGURL='<paste DATABASE_PUBLIC_URL here>'
pg_dump -Fc -d "$PGURL" -f "hairbeauty_prod_$(date +%Y-%m-%d_%H%M).dump"
```

Keep ownership in the dump (no `--no-owner`). The tables are owned by the owner role (`DB_OWNER_USERNAME` in the backend service's Variables, `hairbeauty_owner` on dev), and `migrate --database=pgsql_owner` can only alter tables that role owns. Note which role owns them now, so you can compare after a restore:

```bash
psql "$PGURL" -c "SELECT tableowner FROM pg_tables WHERE tablename = 'products'"
```

Check the file is not empty and can be read:

```bash
ls -lh hairbeauty_prod_*.dump
pg_restore --list hairbeauty_prod_*.dump | head
```

Copy the `.dump` file off the server and off this computer too (cloud drive or external disk).

Restore command (only if you need it, see "If the deploy fails"):

```bash
pg_restore --clean --if-exists -d "$PGURL" hairbeauty_prod_<date>.dump
```

Run it as the superuser (`PGURL`) and without `--no-owner`, so every object gets back its original owner. With `--no-owner` the superuser would own everything and later `migrate --database=pgsql_owner` runs would fail. See "Restore the backup" for the full procedure.

## Step 2. Check production for duplicate phones

The migration normalizes every phone the same way the app does: remove everything that is not a digit; if the result is 10 digits starting with 0, replace the leading 0 with 255. Two users with the same result make the deploy fail. This query applies the same rule and finds the same duplicates:

```sql
WITH n AS (
  SELECT id, email,
         CASE
           WHEN length(d) = 10 AND left(d, 1) = '0' THEN '255' || substr(d, 2)
           ELSE d
         END AS phone_norm
  FROM (
    SELECT id, email, regexp_replace(phone, '\D', '', 'g') AS d
    FROM users
    WHERE phone IS NOT NULL
  ) s
)
SELECT phone_norm, string_agg(email, ', ' ORDER BY email) AS emails, count(*) AS users
FROM n
WHERE phone_norm <> ''
GROUP BY phone_norm
HAVING count(*) > 1
ORDER BY phone_norm;
```

Run it with `psql "$PGURL"`. Blank phones are ignored, as in the migration.

- **No rows:** go to Step 3.
- **Rows returned:** do not deploy. In the current (old) app, edit those users so each has a different phone, or clear the phone of the duplicate. Run the query again until it returns no rows.

Also check for emails that differ only in case or spaces (the email migration stops on these). Must return no rows:

```sql
SELECT lower(btrim(email)) AS email, string_agg(email, ', ') AS stored_as, count(*) AS users
FROM users
GROUP BY lower(btrim(email))
HAVING count(*) > 1;
```

If rows come back, change the email of one user in each group in the old app, then run it again.

(If you skip these checks the deploy still cannot half-apply: the preflight stops it before anything changes. Checking first just avoids a failed deploy.)

## Step 3. Deploy

Push the merged `develop` branch (or whichever branch Railway deploys):

```bash
git push origin develop
```

Watch the backend service's deploy log in Railway (Deployments, latest, View logs). Success looks like:
- `INFO  Running migrations.` followed by each `2026_11_26_...` line ending in `DONE`.
- `2026_11_26_085900_preflight_multi_tenant_migrations ... DONE` first.
- A line `users phone normalization: N row(s) changed`.
- A line `users email normalization: N row(s) changed`.
- `[start] launching on port ...`.

Wait until the frontend service also shows the new deploy as Active.

## Step 4. Verify the data (owner connection)

Connect with the owner credentials, not the app user (the app user is subject to the row-level-security policy and sees nothing without a business set). Take `DB_OWNER_USERNAME` and `DB_OWNER_PASSWORD` from the Railway backend service's Variables, and the host, port and database name from `DATABASE_PUBLIC_URL` (the part after `@`, which looks like `<host>:<port>/<database>`):

```bash
export OWNERURL='postgresql://<DB_OWNER_USERNAME>:<DB_OWNER_PASSWORD>@<host>:<port>/<database>'
psql "$OWNERURL"
```

If the password contains `@`, `:`, `/` or `#`, percent-encode those characters in the URL (`@` is `%40`). Run the queries below inside that `psql` session.

**4a. Every row of every tenant table belongs to business 1.** Every line must show `ok = t`:

```sql
SELECT 'locations' AS tbl, count(*) AS total, count(*) FILTER (WHERE business_id = 1) = count(*) AS ok FROM locations
UNION ALL
SELECT 'categories' AS tbl, count(*) AS total, count(*) FILTER (WHERE business_id = 1) = count(*) AS ok FROM categories
UNION ALL
SELECT 'products' AS tbl, count(*) AS total, count(*) FILTER (WHERE business_id = 1) = count(*) AS ok FROM products
UNION ALL
SELECT 'batches' AS tbl, count(*) AS total, count(*) FILTER (WHERE business_id = 1) = count(*) AS ok FROM batches
UNION ALL
SELECT 'purchases' AS tbl, count(*) AS total, count(*) FILTER (WHERE business_id = 1) = count(*) AS ok FROM purchases
UNION ALL
SELECT 'purchase_items' AS tbl, count(*) AS total, count(*) FILTER (WHERE business_id = 1) = count(*) AS ok FROM purchase_items
UNION ALL
SELECT 'stock_movements' AS tbl, count(*) AS total, count(*) FILTER (WHERE business_id = 1) = count(*) AS ok FROM stock_movements
UNION ALL
SELECT 'distributions' AS tbl, count(*) AS total, count(*) FILTER (WHERE business_id = 1) = count(*) AS ok FROM distributions
UNION ALL
SELECT 'distribution_items' AS tbl, count(*) AS total, count(*) FILTER (WHERE business_id = 1) = count(*) AS ok FROM distribution_items
UNION ALL
SELECT 'clients' AS tbl, count(*) AS total, count(*) FILTER (WHERE business_id = 1) = count(*) AS ok FROM clients
UNION ALL
SELECT 'sales' AS tbl, count(*) AS total, count(*) FILTER (WHERE business_id = 1) = count(*) AS ok FROM sales
UNION ALL
SELECT 'sale_items' AS tbl, count(*) AS total, count(*) FILTER (WHERE business_id = 1) = count(*) AS ok FROM sale_items
UNION ALL
SELECT 'reconciliations' AS tbl, count(*) AS total, count(*) FILTER (WHERE business_id = 1) = count(*) AS ok FROM reconciliations
UNION ALL
SELECT 'expenses' AS tbl, count(*) AS total, count(*) FILTER (WHERE business_id = 1) = count(*) AS ok FROM expenses
UNION ALL
SELECT 'attendance' AS tbl, count(*) AS total, count(*) FILTER (WHERE business_id = 1) = count(*) AS ok FROM attendance
UNION ALL
SELECT 'news' AS tbl, count(*) AS total, count(*) FILTER (WHERE business_id = 1) = count(*) AS ok FROM news
UNION ALL
SELECT 'asked_products' AS tbl, count(*) AS total, count(*) FILTER (WHERE business_id = 1) = count(*) AS ok FROM asked_products
UNION ALL
SELECT 'providers' AS tbl, count(*) AS total, count(*) FILTER (WHERE business_id = 1) = count(*) AS ok FROM providers
UNION ALL
SELECT 'saloon_services' AS tbl, count(*) AS total, count(*) FILTER (WHERE business_id = 1) = count(*) AS ok FROM saloon_services
UNION ALL
SELECT 'saloon_sales' AS tbl, count(*) AS total, count(*) FILTER (WHERE business_id = 1) = count(*) AS ok FROM saloon_sales
UNION ALL
SELECT 'saloon_tools' AS tbl, count(*) AS total, count(*) FILTER (WHERE business_id = 1) = count(*) AS ok FROM saloon_tools
UNION ALL
SELECT 'bank_deposits' AS tbl, count(*) AS total, count(*) FILTER (WHERE business_id = 1) = count(*) AS ok FROM bank_deposits
UNION ALL
SELECT 'bank_withdrawals' AS tbl, count(*) AS total, count(*) FILTER (WHERE business_id = 1) = count(*) AS ok FROM bank_withdrawals
ORDER BY tbl;
```

**4b. No user without a business, except super admins.** Must return 0:

```sql
SELECT count(*) FROM users WHERE business_id IS NULL AND role <> 'super_admin';
```

**4c. Business 1 exists:**

```sql
SELECT id, name, slug FROM businesses;
```

Expected: one row, `1 | Hair & Beauty Intelligence | hair-beauty`.

If any check fails, do not carry on. See "If the deploy fails".

## Step 5. Smoke test as Hair & Beauty

Open `https://<your frontend>/biashara-kidigit` and log in as a Hair & Beauty admin (try email once, and phone once). Then check:

1. Record one sale (a small one is fine) and confirm it saves.
2. Create and confirm one distribution.
3. Open the Stock page. Numbers should match what you saw before the deploy.
4. Open the Sales report for a recent period.
5. Open the Profit & Loss report.
6. Open `/login` and confirm it redirects to `/biashara-kidigit`.

## Step 6. Create the platform super admin

In the Railway backend service, open the shell (or use the Railway CLI) and run:

```bash
php artisan platform:create-super-admin you@example.com "Your Name"
```

It asks for a password twice (minimum 8 characters). Then log in at `/biashara-kidigit` with that email and check the super admin area opens.

## Step 7. Tell users

Send users the new login address: `https://<your frontend>/biashara-kidigit`. They can log in with email or phone number. The old `/login` address still redirects, so old bookmarks keep working.

## If the deploy fails

### Read the deploy log

Railway, backend service, Deployments, click the failed deploy, View logs. Find the first red error after `Running migrations.`. The last migration line without `DONE` is the one that failed.

**If it is `085900_preflight_multi_tenant_migrations`** (message starts `Multi-tenant migration preflight failed. Nothing has been changed.`): no migration of this deploy was applied, the database is as it was, and no restore is needed. Redeploy the previous commit on both services so the old app keeps running, fix every problem listed (one per `- ` line, same texts as below), and deploy again.

Typical messages (from the preflight or the migration itself):
- `Duplicate phone numbers: 255754405596: a@x.com, b@y.com ...` from 090200. Go back to Step 2, fix the users, redeploy.
- `Tenant foreign keys differ from what this migration expects: ...` (090150) or `Foreign keys ... differ ...` (090210, 090220). Production has a foreign key the migration did not expect. Send the full message to the developer. Do not edit constraints by hand.
- `Expected a unique constraint on categories(name)` or `products(sku)` (090100). Same: send the message to the developer.
- `Duplicate emails (ignoring case): ...` from 090240. Run the email query in Step 2, give each listed user a distinct email, redeploy.
- `Expected exactly one role CHECK constraint on users, found: ...` (090200). Send the message to the developer.

### What state is the database in?

A failed migration is rolled back completely, so the database is exactly as it was before that migration. Migrations that finished before it stay applied. See which ones ran:

```sql
SELECT migration FROM migrations WHERE migration LIKE '2026_11_26_%' ORDER BY migration;
```

### Do not leave the new code running on a half-migrated database

The new code expects `business_id` everywhere and would fail or hide data on a partly migrated database. In Railway, redeploy the previous good commit on both the backend and the frontend (Deployments, the last good deploy, Redeploy; or `git revert` the merge and push). The old code is only safe if the query above returns no rows. If any `2026_11_26_` migration was applied, restore the backup (next section) before, or together with, redeploying the old code.

### Restore the backup

Use this when a check in Step 4 fails, or when migrations were partly applied and you are going back to the old code:

1. **Stop the backend first.** In Railway, backend service, Settings, scale it to 0 replicas (or remove the active deployment). `pg_restore --clean` drops and recreates tables; a running app would write into a half-restored database or hold locks that make the restore fail.
2. Restore as the superuser, keeping the original owners (no `--no-owner`):

   ```bash
   pg_restore --clean --if-exists -d "$PGURL" hairbeauty_prod_<date>.dump
   ```

   If the dump was made with `--no-owner` (older backups), restore it as the owner role instead, so the owner role owns the recreated objects: `pg_restore --clean --if-exists --no-owner --role=<DB_OWNER_USERNAME> -d "$PGURL" <file>.dump`.
3. Check the owner is the same as before the backup (the `DB_OWNER_USERNAME` role, not `postgres`):

   ```bash
   psql "$PGURL" -c "SELECT tableowner FROM pg_tables WHERE tablename = 'products'"
   ```
4. Start the backend again (scale back to 1) with the previous commit deployed.

Then confirm the `migrations` table has no `2026_11_26_%` rows and redeploy the previous commit. Data entered after the backup was taken is lost, so do this as early as possible and tell users to re-enter anything recent.

## Test results before writing this runbook (local, dev DB)

- Backend `artisan test`: 9 failed, 292 passed. The 9 failures are exactly the known baseline caused by real data in the dev database, not regressions.
- Frontend `npx vitest run`: 47 passed. `npx tsc -b`: no errors.
