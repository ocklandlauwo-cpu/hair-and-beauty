# Deploy runbook: Vehicle V1, fleet management (2026-12-10)

For: the project owner, deploying branch `feature/multi-tenant-foundation` (a new "vehicle" business type: vehicles, vehicle types, drivers with guarantors, assignments, private documents, six vehicle plans) to Railway.
Stack: Laravel backend (Docker image from `backend/Dockerfile`), React frontend (separate service), PostgreSQL 17.
Before: production has every migration up to and including `2026_12_09_090000_create_sms_tables`.

## What this deploy changes

Automatic on deploy. `docker-start.sh` runs `db:bootstrap`, `migrate --force --database=pgsql_owner`, `db:bootstrap`, then starts the scheduler loop and the web server.

| Change | Detail |
|---|---|
| Migration `2026_12_10_090000_add_business_type_and_vehicle_plans` | Adds `business_type` to `businesses` and `plans` (default `retail`, so every existing business and plan stays Retail), adds `plans.max_vehicles`, and seeds **six vehicle plans** (Micro, Starter, Standard, Professional, Business, Enterprise). Columns have defaults: existing rows are not rewritten by hand. |
| Migration `2026_12_10_090100_create_fleet_tables` | **Seven new tenant tables**: `vehicle_types`, `vehicles`, `vehicle_status_changes`, `drivers`, `guarantors`, `vehicle_assignments`, `fleet_documents` (business_id, row level security, composite foreign keys). Additive: no existing table is touched. |
| Storage links | `config/filesystems.php` now links only `public/storage/logos`. `docker-start.sh` removes an old `public/storage` link (the old one pointed at the whole volume), creates a real `public/storage` directory, runs `storage:link`, and creates `storage/app/public/fleet-docs` on the volume. Result: logos keep working at `/storage/logos/...`; fleet documents are never reachable by URL, only through the logged-in API. |
| Super Admin wizard | "New business" now asks **Retail or Vehicle** first. Existing businesses are Retail and unchanged. The Hair & Beauty sidebar and screens do not change. |
| Railway variables | **None new.** Do not add or change any. |

Both migrations run automatically at start. Each waits at most 10 seconds for table locks (`lock_timeout`) and runs in one transaction.

## Rules for this deploy

- **Confirm the backend builds from the Dockerfile**, not Nixpacks: Railway, backend service, Settings, Build. It must say Dockerfile (path `backend/Dockerfile`). Only the Dockerfile path runs `docker-start.sh`; a Nixpacks build would skip the storage and migration steps above.
- Do **not** set `PORT` manually.
- Deploy backend and frontend together (one push; wait for both services Active). Ask users to reload the page afterwards.
- Never run `migrate:fresh`, `migrate:refresh`, `migrate:reset`, `migrate:rollback` or `db:seed` on production.
- App Sleeping stays off and replicas stay at 1 (as for the SMS deploy).

## Step 1. Back up production

This backup is the safety net. Get the production connection string from Railway: Postgres service, Variables, `DATABASE_PUBLIC_URL` (the Postgres superuser). On your computer (needs the PostgreSQL 17 client tools):

```bash
export PGURL='<paste DATABASE_PUBLIC_URL here>'
pg_dump -Fc -d "$PGURL" -f "hairbeauty_prod_$(date +%Y-%m-%d_%H%M).dump"
ls -lh hairbeauty_prod_*.dump
pg_restore --list hairbeauty_prod_*.dump | head
psql "$PGURL" -c "SELECT current_database(), inet_server_addr(), inet_server_port()"
```

Keep ownership in the dump (no `--no-owner`). Copy the file off this computer too. Write down the database name and address printed by the last command.

Note: the backup covers the database only. Files on the volume (logos) are not in it; this deploy does not delete any file.

## Step 2. Pre-check (owner connection)

```bash
export OWNERURL='postgresql://<DB_OWNER_USERNAME>:<DB_OWNER_PASSWORD>@<host>:<port>/<database>'
psql "$OWNERURL"
```

Expected `1 | 0 | 0`:

```sql
SELECT (SELECT count(*) FROM migrations WHERE migration = '2026_12_09_090000_create_sms_tables') AS previous_deploy,
       (SELECT count(*) FROM migrations WHERE migration LIKE '2026_12_10_%') AS this_deploy,
       (SELECT count(*) FROM pg_tables WHERE tablename IN ('vehicles', 'vehicle_types', 'vehicle_status_changes', 'drivers', 'guarantors', 'vehicle_assignments', 'fleet_documents')) AS fleet_tables;
```

Then write down how many businesses and plans exist now (you compare after the deploy):

```sql
SELECT (SELECT count(*) FROM businesses) AS businesses, (SELECT count(*) FROM plans) AS plans;
```

## Step 3. Deploy

```bash
git fetch origin
git status -sb                     # ahead N, NOT "ahead N, behind M"
git push origin feature/multi-tenant-foundation
```

Watch Railway, backend service, Deployments, the new one, logs. Success looks like these lines, in order:

- `[start] removing old storage link /var/www/html/public/storage` (appears once, on this first deploy only; later deploys do not print it). If it does not appear, that is fine only if there was no old link.
- No error from `storage:link`. (It runs with `--quiet`, so a good run prints nothing. Any "link already exists" or permission error is a failure: send it to the developer.)
- `INFO  Running migrations.` then `2026_12_10_090000_add_business_type_and_vehicle_plans ... DONE` and `2026_12_10_090100_create_fleet_tables ... DONE`.
- `[start] launching on port ...`.

There is no log line for creating `fleet-docs`; it is created silently on the volume by `mkdir -p` before the app starts. You confirm it in Step 4c and in the smoke test (a document upload must work).

If a migration fails, its transaction rolled back and nothing changed in the database; Railway keeps the previous backend running. If the error mentions a lock timeout, redeploy at a quieter moment; otherwise send the error to the developer.

## Step 4. Verify

**4a. Migrations recorded, tables exist, RLS on** (owner connection). Expected two rows, then `7`, then `t` on all seven:

```sql
SELECT migration, batch FROM migrations WHERE migration LIKE '2026_12_10_%';
SELECT count(*) FROM pg_tables WHERE tablename IN ('vehicles', 'vehicle_types', 'vehicle_status_changes', 'drivers', 'guarantors', 'vehicle_assignments', 'fleet_documents');
SELECT relname, relrowsecurity FROM pg_class
WHERE relname IN ('vehicles', 'vehicle_types', 'vehicle_status_changes', 'drivers', 'guarantors', 'vehicle_assignments', 'fleet_documents') ORDER BY 1;
```

**4b. Existing data untouched, six vehicle plans seeded.** Expected: every existing business and plan is `retail` (the first query returns only `retail | <your count>`), and exactly six `vehicle` plans:

```sql
SELECT business_type, count(*) FROM businesses GROUP BY 1;
SELECT business_type, count(*) FROM plans GROUP BY 1 ORDER BY 1;
SELECT code, name, max_vehicles FROM plans WHERE business_type = 'vehicle' ORDER BY max_vehicles;
```

The last query lists: `veh_micro 2`, `veh_starter 5`, `veh_standard 10`, `veh_professional 30`, `veh_business 50`, `veh_enterprise 100`. The retail plan count equals what it was before the deploy.

**4c. Storage.** Railway, backend service, open a shell if your plan allows it (or skip to the smoke test, which proves the same thing):

```bash
ls -la /var/www/html/public/storage          # a real directory containing a link: logos -> .../storage/app/public/logos
ls -la /var/www/html/storage/app/public      # logos and fleet-docs, both owned by www-data
```

`public/storage` must be a directory (not itself a link) and must contain only `logos`.

Upload limits (the image sets `upload_max_filesize=6M` and `post_max_size=8M` in `conf.d/uploads.ini`; fleet documents allow up to 5 MB). In the same shell:

```bash
php -i | grep -E 'upload_max_filesize|post_max_size'    # expect 6M and 8M
```

## Step 5. Smoke test

Use the frontend's public address. Reload first. Use a browser private window for the test business so you do not sign out of your Super Admin session.

1. **Logo still loads (Hair & Beauty).** Log in as the Hair & Beauty administrator. The business logo shows in the header or settings. Open the logo's address directly, `https://<backend>/storage/logos/<file>`: the image loads. This is the most important check: it proves the narrower storage link did not break existing uploads. If the logo is broken, see "If the deploy fails".
2. **Hair & Beauty sidebar unchanged.** Same menu entries as before this deploy; no Fleet entries appear. Open Stock and Sales: they load.
3. **Six vehicle plans.** As Super Admin open Plans: the six vehicle plans (Micro, Starter, Standard, Professional, Business, Enterprise) are present, with a type column or filter; the existing retail plans are unchanged.
4. **Create a test vehicle business.** As Super Admin choose **New business**; the first question is Retail or Vehicle. Choose **Vehicle**, plan **Starter** (this is the 30-day trial: 5 vehicles). Use a clearly named test business (for example `ZZ Test Fleet`) and an email you control for its administrator.
5. **Log in as the test business administrator** (private window). The sidebar shows the fleet menus, not shop menus. Then:
   - add a **vehicle type** (the three starter types already exist; add a fourth to prove writing works);
   - add a **vehicle**;
   - add a **driver with a guarantor**;
   - upload a **licence photo** on the driver and **open it** (it displays; this proves `fleet-docs` is writable and served through the logged-in API);
   - **assign** the driver to the vehicle, then **end** the assignment.
6. **Documents are never public.** The upload creates a folder per business under `fleet-docs`. Request `GET https://<backend>/storage/fleet-docs/<business_id>/` (the business id is shown on the Super Admin business page, or in the SQL result of `SELECT id FROM businesses WHERE name = 'ZZ Test Fleet'`). Expected **404**. Also try `https://<backend>/storage/fleet-docs/<business_id>/<file>` with a real file name: also 404.
7. **Retail URLs are closed to a vehicle business.** The API uses Bearer tokens (no cookies), so opening `/api/v1/stock` in a tab always answers 401 and proves nothing. While logged in as the test administrator, open the browser DevTools Console on the frontend page and run (the token is stored under Local Storage key `auth_token`; replace `<backend>` with the backend address, the same host the frontend's `VITE_API_URL` points at):

   ```js
   fetch('https://<backend>/api/v1/stock', { headers: { Authorization: 'Bearer ' + localStorage.getItem('auth_token'), Accept: 'application/json' } }).then(r => r.json().then(b => console.log(r.status, b)))
   ```

   Expected status **403** with `code: "business_type_mismatch"`. (A 401 means the token is missing or expired: log in again and retry.)
8. **Clean up.** As Super Admin, **deactivate** the test business. Do not delete rows from the database by hand.

## If the deploy fails or must be undone

### Code rollback

Safe **while no vehicle business exists** (that is, before step 4 of the smoke test, or after the test business has been deactivated and nothing real was created). The migrations only add columns with defaults, six plans and seven tables; the previous code ignores them. Redeploy the previous deployment of **both** services (Railway, service, Deployments, the last good one, the three dots, Redeploy). Do **not** run `migrate:rollback`; leave the tables and columns in place.

**After a real vehicle business exists**, do not roll the code back: the previous code does not know the new tables and the vehicle business would break. Keep the tables (they are additive and harmless) and **roll forward**: send the error to the developer and ship a fix.

A redeploy of the previous image will not recreate the old whole-volume `public/storage` link by itself; the previous `docker-start.sh` runs `storage:link`, which does recreate it on its next start. After the old `storage:link --force` runs, the real `public/storage` directory (with its `logos` link) is left in place, so logos keep working and no restart is needed.

### If the logo is broken after the deploy

Send to the developer: the start-log lines around `storage:link`, and the result of `ls -la /var/www/html/public/storage`. The logo files themselves are safe on the volume.

### Restore the backup

Only for a damaged database; data entered after the backup is lost. The migrations are additive, so a code rollback (before any vehicle business exists) or a roll forward is almost always enough. If a restore is truly needed: stop the backend (Deployments, Active, the three dots, Remove), do not push or redeploy this branch, set `PGURL` again, check it prints the database name and address you wrote down in Step 1, then:

```bash
if [ -z "$PGURL" ]; then echo "PGURL is empty - STOP"; else pg_restore --clean --if-exists --single-transaction --exit-on-error -d "$PGURL" hairbeauty_prod_<date>.dump; echo "pg_restore exit code: $?"; fi
```

Expect `pg_restore exit code: 0`; on any error leave everything as is and send the output to the developer. Then redeploy the previous deployment on both services. (A dump taken before this deploy does not contain the fleet tables or the new columns; `--clean --if-exists` leaves the tables, which are harmless for the previous code.)

## Developer note: local machines with an old storage link

A developer machine that created `public/storage` with `php artisan storage:link` before this release has a link (a junction on Windows) that points at **all** of `storage/app/public`. It keeps serving `fleet-docs` over `/storage/fleet-docs/...` locally until it is removed and recreated. On Windows (Laragon):

1. Remove the junction without touching its target: in PowerShell run `(Get-Item backend\public\storage).Delete()`, or in File Explorer delete the `storage` entry under `backend\public` (a junction deletes as a shortcut; confirm the files under `backend\storage\app\public` are still there afterwards). Do not use `rm -r` on it.
2. From `backend`, re-run the link command with Laragon's PHP 8.4, not the bare `php` (which is 7.4): `C:\Laragon\bin\php\php-8.4.12-nts-Win32-vs17-x64\php.exe artisan storage:link`. It now creates `public\storage\logos` only. If `public\storage` does not exist as a directory first, create it (`mkdir backend\public\storage`) before running the command.

Production needs none of this: `docker-start.sh` does it on every start.

## Test results before writing this runbook (local, dev DB)

See the Task 14 report: `.superpowers/sdd/2026-12-10-vehicle-v1-fleet/task-14-report.md`. The Railway steps were not rehearsed.
