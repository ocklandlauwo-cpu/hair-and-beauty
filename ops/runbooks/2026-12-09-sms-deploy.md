# Deploy runbook: SMS through Beem Africa (2026-12-09)

For: the project owner, deploying branch `feature/multi-tenant-foundation` (SMS: daily/weekly/monthly sales summaries to Administrators, and messages to selected customers, sent through Beem Africa) to Railway.
Stack: Laravel backend (Docker image from `backend/Dockerfile`), React frontend (separate service), PostgreSQL 17.
Before: production has every migration up to and including `2026_12_08_090000_measured_products_schema`.

## What this deploy changes

Automatic on deploy. `docker-start.sh` runs `db:bootstrap`, `migrate --force --database=pgsql_owner`, `db:bootstrap`, then starts the scheduler loop and the web server.

| Change | Detail |
|---|---|
| Migration `2026_12_09_090000_create_sms_tables` | Two new tenant tables, `sms_messages` and `sms_charges` (business_id, row level security, composite foreign keys). Additive: no existing table is touched. (The permission `sms.send` is defined in code, not in the migration; it is admin-only.) |
| Scheduler loop | `docker-start.sh` now runs `php artisan schedule:run` every 60 seconds as `www-data`, in the background. A failed run never stops the web server. Its output goes to the backend logs. |
| Schedule | Only `sms:send-summaries` (every minute, no overlap, 5 minute lock). Summaries are sent only between 07:00 and 23:00 Africa/Dar_es_Salaam. A send that stayed pending is recovered on every run. |
| Old report emails | The `reports:send-*` commands stay in the code but are no longer scheduled. Production never ran the scheduler, so nothing changes for report emails: they were not sent before and are not now. |
| Config | `services.beem` reads `BEEM_API_URL` (default `https://apisms.beem.africa/v1/send`), `BEEM_API_KEY`, `BEEM_SECRET_KEY`, `BEEM_SENDER_ID`. Without the keys SMS is disabled and the screens say so. |

The scheduler's mutex lives in the cache, which is the `database` store, so it needs the cache table (already present).

## Rules for this deploy

- **Set the Beem variables BEFORE the deploy** (Step 2). The values come from your Beem Africa dashboard. Never paste them into git, chat or documents.
- **Backend "App Sleeping" must be OFF** (Railway → backend service → Settings → Serverless / App Sleeping). A sleeping service stops the scheduler loop and no summary is sent.
- **One replica only** (Settings → Deploy → Replicas = 1). Each replica runs its own scheduler loop; the lock prevents double sends but a single replica is the supported setup.
- Deploy backend and frontend together (one push; wait for both services Active). Ask users to reload the page afterwards.
- Never run `migrate:fresh`, `migrate:refresh`, `migrate:reset`, `migrate:rollback` or `db:seed` on production.
- **Keys hygiene.** The Beem keys were shared in `Documentations/Readme`. Remove them from that file before any commit, and **regenerate the secret key in the Beem dashboard** (then put the new one in Railway). Never commit that file with the keys in it.

## Step 1. Back up production

This backup is the safety net. Get the production connection string from Railway: Postgres service, Variables, `DATABASE_PUBLIC_URL` (the Postgres superuser). On your computer (needs the PostgreSQL 17 client tools):

```bash
export PGURL='<paste DATABASE_PUBLIC_URL here>'
pg_dump -Fc -d "$PGURL" -f "hairbeauty_prod_$(date +%Y-%m-%d_%H%M).dump"
ls -lh hairbeauty_prod_*.dump
pg_restore --list hairbeauty_prod_*.dump | head
psql "$PGURL" -c "SELECT current_database(), inet_server_addr(), inet_server_port()"
```

Keep ownership in the dump (no `--no-owner`). Copy the file off this computer too.

## Step 2. Set the Railway Variables (before the deploy)

Railway → backend service → Variables. Add:

| Variable | Value |
|---|---|
| `BEEM_API_KEY` | from the Beem dashboard (regenerated secret if you already rotated it) |
| `BEEM_SECRET_KEY` | from the Beem dashboard |
| `BEEM_SENDER_ID` | `INVITEEY` |

`BEEM_API_URL` is optional; leave it unset to use the default. Do not set `PORT`.

Then check Settings: App Sleeping **off**, replicas **1**.

**Logging.** Summary failures are only logged, and Railway shows only what goes to stderr. Check the backend Variables send logs there: `LOG_CHANNEL=stderr`, or `LOG_CHANNEL=stack` together with `LOG_STACK=stderr` (`config/logging.php` defaults to `stack` with `LOG_STACK=single`, a file Railway does not show). Without it a failing summary is invisible.

## Step 3. Pre-check (owner connection)

```bash
export OWNERURL='postgresql://<DB_OWNER_USERNAME>:<DB_OWNER_PASSWORD>@<host>:<port>/<database>'
psql "$OWNERURL"
```

Expected `1 | 0 | 0`:

```sql
SELECT (SELECT count(*) FROM migrations WHERE migration = '2026_12_08_090000_measured_products_schema') AS previous_deploy,
       (SELECT count(*) FROM migrations WHERE migration LIKE '2026_12_09_%') AS this_deploy,
       (SELECT count(*) FROM pg_tables WHERE tablename IN ('sms_messages', 'sms_charges')) AS sms_tables;
```

**Cache store.** The scheduler's `withoutOverlapping(5)` lock needs a shared cache. `config/cache.php` defaults to `CACHE_STORE=database`; check that the backend Variables do not set `CACHE_STORE` to `array` or `file`, and that the cache tables exist (created by migration `0001_01_01_000001_create_cache_table`). Expected `2`:

```sql
SELECT count(*) FROM pg_tables WHERE tablename IN ('cache', 'cache_locks');
```

## Step 4. Deploy

```bash
git fetch origin
git status -sb                     # ahead N, NOT "ahead N, behind M"
git push origin feature/multi-tenant-foundation
```

Watch Railway → backend service → Deployments → the new one → logs. Success looks like:
- `INFO  Running migrations.` then `2026_12_09_090000_create_sms_tables ... DONE`;
- `[start] launching on port ...`.

The migration waits at most 10 seconds for table locks (`lock_timeout`). If it fails, its transaction rolled back and nothing changed; Railway keeps the previous backend. If the error mentions a lock timeout, redeploy at a quieter moment; otherwise send the error to the developer.

## Step 5. Verify

**5a. Migration recorded and tables exist** (owner connection). Expected one row, then `2`, then `t` for both (RLS on):

```sql
SELECT migration, batch FROM migrations WHERE migration LIKE '2026_12_09_%';
SELECT count(*) FROM pg_tables WHERE tablename IN ('sms_messages', 'sms_charges');
SELECT relname, relrowsecurity FROM pg_class WHERE relname IN ('sms_messages', 'sms_charges') ORDER BY 1;
```

**5b. The scheduler loop is running.** In the backend service logs, within about two minutes of `[start] launching`, a line like `Running [sms:send-summaries]` (the scheduler's own output) appears, and repeats about every minute. If no such line appears after 3 minutes, the loop is not running: check App Sleeping is off and that the deploy finished.

**5c. Keys are picked up.** Log in as Hair & Beauty admin and open the SMS settings page: it must not say that SMS is disabled.

## Step 6. Smoke test

Use the frontend's public address. Reload first.

1. **Usage and allowance.** As a Hair & Beauty administrator (Professional plan), open SMS usage (or `GET /api/sms/usage`): status 200, and the monthly allowance shows **200**, with 0 used.
2. **One customer SMS.** Open Send SMS to customers, select **one customer whose phone is your own test phone** (create a test customer with your number if needed), write a short message, send. Your phone receives it from `INVITEEY` within a minute; the message shows as sent in the history and usage goes up by the number of segments.
3. **Top-up.** As Super Admin, open a **test business** and add a **10-SMS top-up**. As that business's administrator, usage reflects the extra 10 (allowance plus 10).
4. **Daily summary.** As Hair & Beauty administrator, set **Daily summary** on for **one** Administrator (with a valid phone). Confirm the summary SMS arrives **the next day at 07:00 EAT** (not earlier; nothing is sent before 07:00). Check the SMS history for it.

## If the deploy fails or must be undone

### Stop sending immediately

In Railway → backend service → Variables, **remove `BEEM_API_KEY`** and redeploy the backend. With no key SMS is disabled: nothing is sent, the screens say so, nothing else changes.

### Code rollback

Safe. The migration only adds two tables (`sms_messages`, `sms_charges`) ; the previous code ignores them. Redeploy the previous deployment of **both** services (Railway → service → Deployments → the last good one → ⋮ → Redeploy). Do **not** run `migrate:rollback`; leave the tables in place.

### Restore the backup

Only for a damaged database; data entered after the backup is lost. The migration is additive, so a code rollback is almost always enough. If a restore is truly needed: stop the backend (Deployments → Active → ⋮ → Remove), do not push or redeploy this branch, set `PGURL` again, check it prints the database name and address you wrote down in Step 1, then:

```bash
if [ -z "$PGURL" ]; then echo "PGURL is empty - STOP"; else pg_restore --clean --if-exists --single-transaction --exit-on-error -d "$PGURL" hairbeauty_prod_<date>.dump; echo "pg_restore exit code: $?"; fi
```

Expect `pg_restore exit code: 0`; on any error leave everything as is and send the output to the developer. Then redeploy the previous deployment on both services. (A dump taken before this deploy does not contain the SMS tables, so `--clean --if-exists` leaves them; they are harmless for the previous code. If you want them gone, drop `sms_charges` then `sms_messages` as the owner, and delete the row from `migrations` where `migration = '2026_12_09_090000_create_sms_tables'`.)

## Test results before writing this runbook (local, dev DB)

- Backend `artisan test`: 9 failed, 878 passed (5711 assertions). The 9 failures are the known baseline caused by real data in the dev database, not regressions.
- Frontend `npx vitest run`: 308 passed (65 files). `npx tsc -b`: no errors. `npm run build`: clean (only the usual chunk-size warning).
- Local `php artisan schedule:list` shows only `* * * * *  php artisan sms:send-summaries`.
- The Beem sending itself was tested only with faked HTTP; the smoke tests above are the first real send. The Railway steps were not rehearsed.
