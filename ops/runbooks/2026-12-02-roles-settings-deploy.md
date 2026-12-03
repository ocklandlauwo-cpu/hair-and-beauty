# Deploy runbook: Roles, payment methods and business branding (2026-12-02)

For: the project owner, deploying branch `feature/multi-tenant-foundation` (Project 4: per-business roles and permissions, per-business payment methods, business logo and display name, branded login page) to Railway.
Stack: Laravel 12 backend (Docker image from `backend/Dockerfile`), React frontend (separate service), PostgreSQL 17.
Before: production has every migration up to and including `2026_12_01_090000_add_modules_settings_and_features` (see `2026-12-01-plan-limits-deploy.md`), plus the "Top Shops This Month" dashboard hotfix (commit `8a34864` on origin).

## What this deploy changes

All of this happens automatically on deploy. `docker-start.sh` makes the logo folder writable, then runs `db:bootstrap`, `migrate --force --database=pgsql_owner`, `db:bootstrap` again.

Three migrations. Each one checks everything it depends on first and runs in one transaction; if a check fails it stops with `... stopped before any change` (or `Preflight (up) failed, nothing was changed`) and the database is exactly as before.

| Migration | What it does |
|---|---|
| `2026_12_02_090000_roles_and_payment_methods` | Renames the old, unused Spatie table `roles` (3 global rows, never assigned) to `spatie_roles`. Creates a new per-business `roles` table and gives **every business** three built-in roles: Administrator, Store Keeper, Seller. Adds `users.role_id` and fills it from each user's current role (`admin` gets Administrator, and so on); the super admin has none. Creates `payment_methods` and gives every business today's five: NMB (bank), Airtel, Vodacom, Tigo (mobile money), Cash. Drops the fixed list check on `sales.payment_method` (the app validates against the business's methods instead). |
| `2026_12_02_090100_seed_builtin_role_permissions` | Gives the built-in Store Keeper and Seller exactly what those roles can do today (the Administrator stores `[]`, which means "everything"). |
| `2026_12_02_090200_payment_method_codes_and_deposit_channels` | Payment method names are unique per business (ignoring case), codes are lowercase letters/digits/underscores. `bank_deposits.channel` loses its fixed list (`cash, nmb, mobile, saloon`), widens to 30 characters and takes a method code. Existing rows are unchanged. |

What users get:
- **Roles** (admin menu, People): the admin can create roles such as "Senior Seller" on top of a base role (Administrator, Store Keeper or Seller) and tick permissions. Users are assigned a role on the Users page. Everyone keeps exactly what they can do today (their built-in role).
- **Payment methods** (Business Settings): add, rename, reorder or switch off methods, for example M-Pesa. The sale form, the sales report columns and the bank deposit verify card follow the business's methods.
- **Branding** (Business Settings, and Super Admin → Businesses): display name, logo, default wholesale threshold. The logo shows in the header/sidebar and on the business's own login page `/biashara-kidigit/<slug>`. On that page only that business's staff can sign in.
- **Visible changes to existing screens:** the **Sales Report** gains one column per payment method plus a **Mobile money total** column (verified as one deposit); the **sale form** groups the methods (Mobile money, Bank, Cash) under their new names, for example "AIRTEL (LIPA)" becomes "Airtel"; the **sales list** shows the method names.
- **Unchanged:** purchases, stock, distributions, the other reports, the dashboard (including "Top Shops This Month"), plan features and modules.

## Rules for this deploy

- **Deploy backend and frontend together** (one push; wait for both services). The new frontend reads roles, permissions and payment methods from the new backend.
- **Order after the push:** the frontend usually finishes before the backend is Active. That is expected and harmless: until the new backend answers, the sale form falls back to the five old methods (NMB, Airtel, Vodacom, Tigo, Cash), the Sales Report shows the old Cash / NMB / Mobile money columns, and the Roles page shows "Roles could not be loaded". Everything switches over once the backend is Active (users may need to reload).
- **If the backend does not go live** (build failure, Step 3a; deploy or migration failure, Step 3b / "If the deploy fails"), **immediately redeploy the previous FRONTEND deployment too** (Railway → frontend service → Deployments → previous successful → ⋮ → Redeploy), so both services run the old code.
- Pick a quiet time. The migrations lock `users`, `sales` and `bank_deposits` for a moment while they run; users may see one failed request while the backend restarts.
- Never run `migrate:fresh`, `migrate:refresh`, `migrate:reset`, `migrate:rollback` or `db:seed` on production.

## Step 0. Before the deploy day

### 0a. The branch is rebased on origin

Origin already has the "Top Shops This Month" hotfix (`8a34864`, a cherry-pick of the local `e2bc928`). The local branch is rebased on `origin/feature/multi-tenant-foundation` before pushing, so the push is a fast-forward (no force push). Check:

```bash
git fetch origin
git status -sb                      # must say: ahead N, NOT "ahead N, behind M"
git log --oneline origin/feature/multi-tenant-foundation..HEAD   # only Project 4 commits
grep -n "Top Shops This Month" frontend/src/pages/DashboardPage.tsx   # still there
```

### 0b. Add a Railway volume to the backend (logos must survive redeploys)

Logos are saved as files under `storage/app/public/logos` in the backend container. Without a volume, every redeploy starts from a fresh container and the logos are gone. Do this **before** the deploy:

1. Open the Railway project. Click the **backend** service (the one built from `backend/Dockerfile`, not the frontend and not Postgres).
2. Right-click the service on the canvas (or open the command palette with `Ctrl+K`) and choose **Attach volume** / **Create volume**. In newer Railway versions: service → **Settings** → **Volumes** → **+ New Volume**.
3. **Mount path:** type exactly `/var/www/html/storage/app/public` (no trailing slash). Size: the smallest offered is plenty (logos are at most 1 MB each).
4. Confirm. Railway shows the volume attached to the backend service. It will redeploy the backend once; that is fine (it runs the current production code).
5. After that redeploy, open the backend deploy log: it must still reach `[start] launching on port ...`.

Why the start script matters: Railway mounts the volume owned by `root`, but the app runs as `www-data`. `docker-start.sh` (this deploy) creates `logos/` and hands both folders to `www-data` at every start, refusing symlinks. The volume only becomes writable once **this** deploy's start script runs; the current production code does not upload files, so nothing is lost in between.

### 0c. APP_URL on the backend is the backend's public https address

Logo links are built as `<APP_URL>/storage/logos/<file>`. In Railway: backend service → **Variables** → `APP_URL`. It must be the backend's public address, starting with `https://`, with no trailing slash, for example `https://<backend>.up.railway.app` (backend service → Settings → Networking → Public domain shows it). Not the frontend address, not `http://localhost`.

Quick check from your computer (any existing route works; this one needs no login):

```bash
curl -s https://<backend>/api/v1/public/businesses/hair-beauty
```

**Before the deploy this always returns a 404** (the route is new in this deploy); that is expected and only shows the address answers. After the deploy it returns JSON with `"name"` and `"logo_url"` (`null` until a logo is uploaded); once a logo is uploaded, `logo_url` must start with the same `https://<backend>` origin.

## Step 1. Back up production

Get the production connection string from Railway: Postgres service, Variables, `DATABASE_PUBLIC_URL` (this connects as the Postgres superuser). Run this on your computer (needs the PostgreSQL 17 client tools):

```bash
export PGURL='<paste DATABASE_PUBLIC_URL here>'
pg_dump -Fc -d "$PGURL" -f "hairbeauty_prod_$(date +%Y-%m-%d_%H%M).dump"
```

Keep ownership in the dump (no `--no-owner`). The tables are owned by the owner role (`DB_OWNER_USERNAME`), and `migrate --database=pgsql_owner` can only alter tables that role owns. **Write down** the table owner, the production database name and its server address now; a restore uses them to make sure it is talking to production and not to some other database:

```bash
psql "$PGURL" -c "SELECT tableowner FROM pg_tables WHERE tablename = 'businesses'"
psql "$PGURL" -c "SELECT current_database(), inet_server_addr(), inet_server_port()"
```

(On Railway the database name is usually `railway`.)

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

If the password contains `@`, `:`, `/` or `#`, percent-encode those characters (`@` is `%40`). Run the queries below inside that session. If counts of users/sales come back 0, the connecting role doesn't bypass RLS — re-run with the superuser URL (`$PGURL`).

**2a. Project 3 is in, this deploy is not.** Expected `1 | 0 | t | 0`:

```sql
SELECT (SELECT count(*) FROM migrations WHERE migration LIKE '2026_12_01_%') AS modules_deploy,
       (SELECT count(*) FROM migrations WHERE migration LIKE '2026_12_02_%') AS this_deploy,
       to_regclass('public.payment_methods') IS NULL AS no_payment_methods,
       (SELECT count(*) FROM information_schema.columns
         WHERE table_schema = 'public' AND table_name = 'users' AND column_name = 'role_id') AS role_id_cols;
```

**2b. Every user role is one of the four.** The first query lists them (only `admin`, `seller`, `store_keeper`, `super_admin` may appear); the second must be `0`:

```sql
SELECT role, count(*) FROM users GROUP BY role ORDER BY role;
SELECT count(*) AS bad_roles FROM users WHERE role NOT IN ('admin', 'store_keeper', 'seller', 'super_admin');
```

**2c. Every sale uses one of the five payment codes.** Only `airtel`, `cash`, `nmb`, `tigo`, `vodacom` may appear; the second must be `0`:

```sql
SELECT payment_method, count(*) FROM sales GROUP BY 1 ORDER BY 1;
SELECT count(*) AS bad_methods FROM sales WHERE payment_method NOT IN ('nmb', 'airtel', 'vodacom', 'tigo', 'cash');
```

**2d. Every bank deposit channel is one of the four.** Only `cash`, `mobile`, `nmb`, `saloon` may appear; the second must be `0`. (The migration does not check this itself: the old fixed-list check guarantees it today. This query just confirms the existing channel list before that check is removed.)

```sql
SELECT channel, count(*) FROM bank_deposits GROUP BY 1 ORDER BY 1;
SELECT count(*) AS bad_channels FROM bank_deposits WHERE channel NOT IN ('cash', 'nmb', 'mobile', 'saloon');
```

**2e. The objects the migrations expect.** Expected `1 | 1 | 1 | 0 | t | t`, then the three Spatie rows (`admin`, `store_keeper`, `seller`):

```sql
SELECT
  (SELECT count(*) FROM pg_constraint WHERE conname = 'sales_payment_method_check' AND conrelid = 'public.sales'::regclass) AS sales_check,
  (SELECT count(*) FROM pg_constraint WHERE conname = 'bank_deposits_channel_check' AND conrelid = 'public.bank_deposits'::regclass) AS channel_check,
  (SELECT count(*) FROM pg_constraint WHERE conname = 'users_id_business_id_unique' AND conrelid = 'public.users'::regclass) AS users_unique,
  (SELECT count(*) FROM information_schema.columns WHERE table_schema = 'public' AND table_name = 'roles' AND column_name = 'business_id') AS roles_business_col,
  to_regclass('public.spatie_roles') IS NULL AS no_spatie_roles,
  to_regclass('public.roles_id_seq') IS NOT NULL AS roles_seq;
SELECT id, name, guard_name FROM roles ORDER BY id;
```

2b, 2c and 2e mirror the checks the migrations themselves make before changing anything; 2d confirms the existing channel list. If any of 2b to 2e differs, **stop** and send the output to the developer: the migration would refuse to run anyway (with the same reason), but it is better to know before the push.

**2f. Note the numbers that must not change.** Run these as the **superuser** (`psql "$PGURL"`, from Step 1), so row security cannot hide any rows. Pick **one fixed past day** with sales (for example yesterday) and use that same date in every query below, now and again in Step 4h. Note, for Hair & Beauty on that day:

```sql
SELECT payment_method, count(*) AS sales, sum(total_amount) AS total
FROM sales WHERE business_id = 1 AND sale_date = '<YYYY-MM-DD>' AND NOT is_reverted
GROUP BY 1 ORDER BY 1;
SELECT channel, count(*), sum(amount) FROM bank_deposits WHERE business_id = 1 AND deposit_date = '<YYYY-MM-DD>' GROUP BY 1 ORDER BY 1;
SELECT count(*) AS movements, sum(quantity) AS net_units
FROM stock_movements WHERE business_id = 1 AND created_at::date = '<YYYY-MM-DD>';
SELECT slug FROM businesses WHERE id = 1;   -- expected: hair-beauty
```

Only that past day is compared: sales and stock moves made today, between this step and the deploy, are normal and do not matter.

Also, in the app as a Hair & Beauty admin, open **Sales Report** for that same day and write down (or screenshot) the totals per column (NMB, Airtel, Vodacom, Tigo, Cash, total) and the bank verify card.

## Step 3. Deploy

The controller/developer rebases on origin first (Step 0a), then:

```bash
git push origin feature/multi-tenant-foundation
```

### 3a. Watch the backend **build** log (GD was never build-tested locally)

This deploy changes the Dockerfile: the image now builds PHP's GD extension (JPEG, WebP, FreeType) to resize logos. It could not be built locally (no Docker daemon on the development machine), so watch the build. Railway: backend service → Deployments → the new one → **Build Logs**. Look for, in order:

1. The `apt-get install` step listing `libpng-dev libjpeg62-turbo-dev libwebp-dev libfreetype-dev ...` finishing without `E: Unable to locate package ...`.
2. `docker-php-ext-configure gd --with-jpeg --with-webp --with-freetype` printing `checking for JPEG support in GD... yes` / `checking for WebP support in GD... yes` / `checking for FreeType 2... yes` (wording may vary), no `configure: error`.
3. `docker-php-ext-install ... gd` compiling and finishing; the next steps (OPcache, Composer) run.

**What failure looks like:** the build stops red with `configure: error: ...` (for example `Package requirements (freetype2) were not met`), `E: Unable to locate package ...`, or `ERROR: failed to solve: process "/bin/sh -c docker-php-ext-configure gd ..." did not complete successfully`. **A failed build does not replace the running deployment**: production keeps running the previous image and no migration has run. Do not push fixes blindly; send the build log to the developer. **Immediately redeploy the previous FRONTEND deployment too** (Railway → frontend service → Deployments → previous successful → ⋮ → Redeploy): the frontend built from the same push is already live and must go back to match the old backend. If a broken build somehow became active, Railway: backend service → Deployments → the last good deployment → **⋮ → Redeploy** (and the frontend as above).

### 3b. Watch the backend **deploy** log

Success looks like:
- no `chown`/`chmod` error at the very start (the start script fixes the volume's ownership);
- `INFO  Running migrations.` followed by the three lines `2026_12_02_090000_roles_and_payment_methods ... DONE`, `2026_12_02_090100_seed_builtin_role_permissions ... DONE`, `2026_12_02_090200_payment_method_codes_and_deposit_channels ... DONE`;
- `[start] launching on port ...`.

Wait until the frontend service also shows the new deploy as Active.

**If the deploy or a migration fails** (the backend deploy turns red, or Railway keeps the previous backend): follow "If the deploy fails" below, and **immediately redeploy the previous FRONTEND deployment too** (Railway → frontend service → Deployments → previous successful → ⋮ → Redeploy), so the frontend matches the backend that is actually running.

## Step 4. Verify (owner connection)

Connect as in Step 2 (`psql "$OWNERURL"`).

**4a. Migrations recorded.** Expected three rows, same batch:

```sql
SELECT migration, batch FROM migrations WHERE migration LIKE '2026_12_02_%' ORDER BY migration;
```

**4b. Every business has 3 built-in roles and 5 payment methods.** Expected, for **every** business row: `3 | admin,seller,store_keeper | 5 | nmb,airtel,vodacom,tigo,cash`:

```sql
SELECT b.id, b.name,
  (SELECT count(*) FROM roles r WHERE r.business_id = b.id AND r.is_builtin) AS builtin_roles,
  (SELECT string_agg(r.base_role, ',' ORDER BY r.base_role) FROM roles r WHERE r.business_id = b.id AND r.is_builtin) AS bases,
  (SELECT count(*) FROM payment_methods p WHERE p.business_id = b.id) AS methods,
  (SELECT string_agg(p.code, ',' ORDER BY p.sort_order) FROM payment_methods p WHERE p.business_id = b.id) AS codes
FROM businesses b ORDER BY b.id;
```

**4c. Every business user has a role_id with the matching base role.** Expected `0`, `0`, then one row per role where `users = with_role_id`, except `super_admin` with `with_role_id = 0`:

```sql
SELECT count(*) AS users_without_role FROM users WHERE role <> 'super_admin' AND role_id IS NULL;
SELECT count(*) AS mismatched FROM users u JOIN roles r ON r.id = u.role_id
WHERE r.business_id <> u.business_id OR r.base_role <> u.role OR NOT r.is_builtin;
SELECT u.role, count(*) AS users, count(u.role_id) AS with_role_id FROM users u GROUP BY u.role ORDER BY u.role;
```

**4d. Built-in permissions equal the defaults.** Expected one row per base role where `roles = equal_to_defaults` (both equal to the number of businesses). The JSON below is `App\Support\Permissions::DEFAULTS` for `store_keeper` and `seller`; the Administrator stores `[]` (it holds every permission):

```sql
SELECT base_role, count(*) AS roles,
  count(*) FILTER (WHERE permissions = CASE base_role
    WHEN 'admin' THEN '[]'::jsonb
    WHEN 'store_keeper' THEN '["sales.view_all","purchases.view","purchases.record","stock.view","distributions.create","distributions.revert","batches.manage","expenses.record","expenses.view_all","reports.pnl","reports.download","attendance.clock","attendance.view_all"]'::jsonb
    WHEN 'seller' THEN '["sales.record","sales.discount","sales.price_override","stock.view","distributions.confirm","clients.create","expenses.record","reconciliations.submit","reports.pnl","attendance.clock","saloon.record"]'::jsonb
  END) AS equal_to_defaults
FROM roles WHERE is_builtin GROUP BY base_role ORDER BY base_role;
```

**4e. Fixed lists gone, new format checks in place.** Expected `0 | 0 | 1 | 1 | 1 | 30`:

```sql
SELECT
  (SELECT count(*) FROM pg_constraint WHERE conname = 'sales_payment_method_check') AS sales_check,
  (SELECT count(*) FROM pg_constraint WHERE conname = 'bank_deposits_channel_check') AS old_channel_check,
  (SELECT count(*) FROM pg_constraint WHERE conname = 'bank_deposits_channel_format_check') AS channel_format_check,
  (SELECT count(*) FROM pg_constraint WHERE conname = 'payment_methods_code_format_check') AS code_format_check,
  (SELECT count(*) FROM pg_indexes WHERE indexname = 'payment_methods_business_name_unique') AS name_unique,
  (SELECT character_maximum_length FROM information_schema.columns
    WHERE table_schema = 'public' AND table_name = 'bank_deposits' AND column_name = 'channel') AS channel_len;
```

**4f. The Spatie table was renamed.** Expected `renamed from roles by 2026_12_02_090000_roles_and_payment_methods | 3 | t | spatie_roles_name_guard_name_unique,spatie_roles_pkey`:

```sql
SELECT obj_description('public.spatie_roles'::regclass, 'pg_class') AS spatie_comment,
       (SELECT count(*) FROM spatie_roles) AS spatie_rows,
       to_regclass('public.spatie_roles_id_seq') IS NOT NULL AS spatie_seq,
       (SELECT string_agg(indexname, ',' ORDER BY indexname) FROM pg_indexes WHERE tablename = 'spatie_roles') AS spatie_indexes;
```

**4g. Security on the new tables.** Replace `<DB_USERNAME>` with the backend's `DB_USERNAME`. Expected `payment_methods | t | t | t | 5` and `roles | t | t | t | 5`, then one row `users_resolve_role`:

```sql
SELECT relname, relrowsecurity, relforcerowsecurity,
  has_table_privilege('<DB_USERNAME>', oid, 'SELECT,INSERT,UPDATE,DELETE') AS app_dml,
  (SELECT count(*) FROM pg_policies p WHERE p.tablename = c.relname) AS policies
FROM pg_class c WHERE relname IN ('roles', 'payment_methods') AND relkind = 'r' ORDER BY relname;
SELECT tgname FROM pg_trigger WHERE tgname = 'users_resolve_role';
```

**4h. Nothing moved.** Re-run the Step 2f queries as the superuser (`psql "$PGURL"`), with **the same past date** as in Step 2f. The numbers for that day must be exactly the same as you noted. (Totals for today will differ; that is normal and not checked.)

If any check fails, do not carry on. See "If the deploy fails".

## Step 5. Smoke test

Use the frontend's public address. Business 1's slug is `hair-beauty` (Step 2f).

### 5.1 Hair & Beauty is unchanged, for each role

1. **Admin.** Open `https://<frontend>/biashara-kidigit` and log in as a Hair & Beauty admin. The menu is the same as before plus **Roles** (People) and the Business Settings page now has Logo, Display name, Default wholesale threshold and Payment methods. The dashboard still shows **"Top Shops This Month"**. Record a small test sale (any method); it saves.
2. **Sales report.** Open Sales Report for the day noted in Step 2f: the columns NMB, Airtel, Vodacom, Tigo, Cash and the totals are **the same as before the deploy**, and the bank verify card shows the same deposits.
3. **Store keeper.** Log in as a Hair & Beauty store keeper: same menu as before. Record a small purchase into the store (or start a distribution to a shop): it saves.
4. **Seller.** Log in as a Hair & Beauty seller: same menu as before. Confirm the distribution from step 3 (or record a sale in the seller's shop; the payment choices are the five as before): it saves.
5. Revert/cancel the test sale, purchase and distribution afterwards as you normally would.

### 5.2 A custom role

As the Hair & Beauty admin: **Roles** → **New role** → name `Senior Seller`, base role **Seller**, tick the defaults plus **Revert sales** → save. On **Users**, give one seller the role `Senior Seller`. Log in as that seller: they can revert one of their own test sales (Sales → revert). Another seller (still "Seller") does not see the revert action. Afterwards set the user back to "Seller" if wanted (the role can stay).

### 5.3 A payment method

As the admin: **Business Settings** → **Payment methods** → add `M-Pesa`, type **Mobile money** → save. The sale form now offers M-Pesa; record a small test sale with it. Sales Report for today shows an M-Pesa column with that amount (and it is counted under mobile money on the bank verify card). Revert the test sale. (Switch M-Pesa off again if it is not really used: methods with sales are switched off, not deleted.)

### 5.4 Logo, branded login and the volume

1. As the admin: **Business Settings** → **Logo** → upload a PNG or JPG wider than 512 px (at most 1 MB). It shows in the header/sidebar straight away.
2. Right-click the logo → open image in new tab: the address starts with `https://<backend>/storage/logos/1-...` (APP_URL correct) and the image opens. If it was wider than 512 px, it is now at most 512 px wide (GD works).
3. Log out. Open `https://<frontend>/biashara-kidigit/hair-beauty`: the page shows the business name and the logo. Log in there as a Hair & Beauty user: it works.
4. **Wrong business refused.** On the same page, try a user of another business (or the Super Admin): the answer is "The provided credentials are incorrect." The general page `/biashara-kidigit` still lets everyone in as before.
5. **Volume check.** Railway: backend service → Deployments → latest → **⋮ → Redeploy**. When it is Active again, reload the app and the branded page: the logo is still there. If it is gone (broken image), the volume is not mounted at `/var/www/html/storage/app/public` — fix Step 0b and upload again.

### 5.5 Super Admin

As the Super Admin: Businesses → open a business: the logo/upload card and the business login link (with Copy) are there. Optional: upload a logo for a test business and open its link.

## If the deploy fails

### Read the deploy log

Railway, backend service, Deployments, the failed deploy, View logs (build failures: see Step 3a). Find the first red error after `Running migrations.`.

**`... stopped before any change`** or **`Preflight (up) failed, nothing was changed`**: that migration did not apply (the message lists why, for example a user role or a payment method code outside the expected lists). Note: the three migrations are separate transactions. Check how far it got:

```sql
SELECT migration FROM migrations WHERE migration LIKE '2026_12_02_%' ORDER BY 1;
```

- **0 rows:** nothing was applied. Redeploy the previous successful deployment on both services (Railway → Deployments → last good one → ⋮ → Redeploy); no restore needed. Send the message to the developer.
- **1 or 2 rows:** the first migration(s) are in, the rest stopped. Leave the database as it is, keep the previous code running (redeploy it on both services) and send the message to the developer; the fix is a code change and the next deploy will run the missing migration(s).
- **3 rows:** the migrations finished; the problem is elsewhere (read the log after `DONE`).

**`chown`/`chmod` error at start:** the volume path is wrong or mounted read-only. Check Step 0b.

### Going back to the previous code

Redeploy the previous successful deployment on **both** services. The previous code ignores `payment_methods`, `roles` and `users.role_id` (the database trigger still fills `role_id` for new users). Things done after the deploy (custom roles, new payment methods, logos) stay in the database but are not shown; sales recorded with a new method such as M-Pesa will not appear in the old sales report's columns. Not tested: the previous code still loads the Spatie trait on `User` with the table name `roles`, which now is the business roles table; the app never calls Spatie's role functions, so this is not expected to matter.

### Rolling the schema back

Do not run `migrate:rollback` on production. The `down()` steps refuse to run once a custom role exists or a sale uses a new method, and they would delete every business's roles and payment methods. Redeploying the previous code is the way back.

### Restore the backup (last resort)

Only if the database itself is damaged. Data entered after the backup is lost. Do every step in **one** terminal window, in order, and do not skip the checks: the commands below delete tables in whatever database they are pointed at.

1. **Stop the backend first.** Railway → backend service → **Deployments** → the deployment marked **Active** → **⋮** (three dots) → **Remove**. The service then shows no active deployment. A running backend holds connections and keeps writing (and a restart would run the migrations).
2. **Stop automatic deploys of this branch until the restore is finished and checked.** Do not push to `feature/multi-tenant-foundation`, and do not click Redeploy on the new code: every start of the new code runs the migrations again. (If unsure, Railway → backend service → Settings → Source → disconnect the branch, and reconnect it afterwards.)
3. **Set the production address again in this terminal.** A new terminal does not remember `PGURL` from Step 1. Copy `DATABASE_PUBLIC_URL` from Railway (Postgres service → Variables) again:

   ```bash
   export PGURL='<paste DATABASE_PUBLIC_URL here>'
   ```
4. **Check that `PGURL` points at production.** Run:

   ```bash
   if [ -z "$PGURL" ]; then echo "PGURL is empty - STOP"; else psql "$PGURL" -c "SELECT current_database(), inet_server_addr(), (SELECT slug FROM businesses WHERE id = 1)"; fi
   ```

   It must print the **same database name and server address you wrote down in Step 1**, and `hair-beauty`. If it prints `PGURL is empty - STOP`, a different database name or address, or connects to `localhost`/`127.0.0.1`: **stop**, go back to step 3.
5. **Drop the new objects first.** A plain `pg_restore --clean` fails here (tested): the new `roles` and `payment_methods` tables point at `businesses`, so it cannot drop and recreate `businesses`.

   Save the SQL below as a file named `predrop.sql` **in the folder where you run psql** (the same folder as the `.dump` file). Copy only the lines between the ```` ``` ```` fences, not the fences themselves, and remove the three spaces of indentation at the start of each line (every line must start at the left edge).

   ```sql
   \set ON_ERROR_STOP on
   SELECT set_config('restore.prod_db', :'prod_db', false);
   BEGIN;
   DO $$ BEGIN
     IF current_database() <> current_setting('restore.prod_db') THEN
       RAISE EXCEPTION 'connected to %, not to the production database %: stop, nothing dropped',
         current_database(), current_setting('restore.prod_db');
     END IF;
     IF NOT EXISTS (SELECT 1 FROM information_schema.columns
                    WHERE table_schema = 'public' AND table_name = 'roles' AND column_name = 'business_id') THEN
       RAISE EXCEPTION 'roles is not the new tenant table: stop, nothing dropped';
     END IF;
   END $$;
   DROP TRIGGER IF EXISTS users_resolve_role ON users;
   DROP FUNCTION IF EXISTS users_resolve_role();
   ALTER TABLE users DROP CONSTRAINT IF EXISTS users_role_id_foreign;
   DROP TABLE IF EXISTS payment_methods;
   DROP TABLE IF EXISTS roles;
   DROP TABLE IF EXISTS spatie_roles CASCADE;   -- also drops the two Spatie foreign keys; the dump recreates them
   COMMIT;
   ```

   Run it, replacing `<production database name>` with the name you wrote down in Step 1 (for example `railway`):

   ```bash
   if [ -z "$PGURL" ]; then echo "PGURL is empty - STOP"; else psql "$PGURL" -v prod_db='<production database name>' -f predrop.sql; fi
   ```

   Success ends with `DROP TABLE` (three times) and `COMMIT`. If it prints `ERROR` anywhere (for example `not to the production database` or `syntax error at or near ":"` because `-v prod_db=...` was left out), **nothing was dropped**: stop and send the output to the developer.
6. Restore as the superuser, keeping the original owners (no `--no-owner`), all-or-nothing:

   ```bash
   if [ -z "$PGURL" ]; then echo "PGURL is empty - STOP"; else pg_restore --clean --if-exists --single-transaction --exit-on-error -d "$PGURL" hairbeauty_prod_<date>.dump; echo "pg_restore exit code: $?"; fi
   ```

   Success prints nothing from `pg_restore` and then `pg_restore exit code: 0`. **If it prints an error or a non-zero exit code, do NOT start the backend.** The new tables are already dropped, so the database is in a half state. Leave everything as it is and send the full output to the developer.
7. Check the owner is the same as before the backup (the `DB_OWNER_USERNAME` role, not `postgres`):

   ```bash
   psql "$PGURL" -c "SELECT tableowner FROM pg_tables WHERE tablename = 'businesses'"
   ```
8. Re-run the Step 2a and 2e queries: expected `1 | 0 | t | 0` and `1 | 1 | 1 | 0 | t | t`.
9. Only then deploy the **previous** commit on both services (Railway → Deployments → the last good deployment from before this deploy → ⋮ → Redeploy) and reconnect the branch if you disconnected it. Do **not** push or redeploy this branch's new code until the developer has found the cause: it would run the migrations again.

Logo files on the volume are not part of the database backup; after a restore they are simply unused.

## Proof before writing this runbook (local, throwaway database)

Run on a throwaway local PostgreSQL 18 database (production runs PostgreSQL 17; the migrations use no 18-only features), `hairbeauty_scratch_20261203112555_p4`, created and owned by the owner role. The dev database was not touched (every command pointed at the scratch database through a `DB_DATABASE` environment override; `.env` was not edited); the scratch database was dropped afterwards (only `hairbeauty` remains in the list of `hairbeauty%` databases).

- Built with every migration up to and including `2026_12_01_090000_add_modules_settings_and_features` (copied to a separate folder and run with `--path`), as the production state. A fresh build creates the Spatie table directly as `spatie_roles` (the config now names it so), so it was renamed back to `roles` with `roles_id_seq`, `roles_pkey`, `roles_name_guard_name_unique` and the three global rows, as on production. Added business 2 (Starter) and 3 (no plan), six locations, a super admin and 7 business users (3 admins, 1 store keeper, 3 sellers), sales with each of the five codes and deposits with each of the four channels.
- Pre-checks 2a to 2e as expected (`1 | 0 | t | 0`, no bad roles/methods/channels, `1 | 1 | 1 | 0 | t | t`).
- Ran the deploy chain like `docker-start.sh`: `db:bootstrap`, `migrate --force --database=pgsql_owner`, `db:bootstrap`. The migrate step ran exactly the three `2026_12_02_*` migrations, `DONE`. `db:bootstrap` fails locally at `ALTER ROLE ... NOBYPASSRLS` (the local owner role may not alter the app role; on Railway it works as in earlier deploys); its grants were replayed by hand.
- Checks 4a to 4h as expected: 3 rows in batch 3; every business `3 | admin,seller,store_keeper | 5 | nmb,airtel,vodacom,tigo,cash`; 0 users without a role, 0 mismatched; built-ins equal the defaults (3/3 per base); `0 | 0 | 1 | 1 | 1 | 30`; Spatie table renamed with its comment, 3 rows, renamed sequence and indexes; RLS on and forced, app role has DML, 5 policies each; trigger present; sales and deposit totals unchanged.
- In a rolled-back transaction, a new business's first store keeper got a built-in Store Keeper created by the trigger, with the default permissions.
- A second `migrate` printed `Nothing to migrate.`
- `migrate:rollback --step=3`: three `DONE`; pre-checks back to `1 | 0 | t | 0` and `1 | 1 | 1 | 0 | t | t`, Spatie table back to `roles` with indexes `roles_pkey`, `roles_name_guard_name_unique` and no comment, channel back to varchar(10), trigger function gone. `migrate` again: three `DONE`, all checks as above.
- Restore rehearsal: a `pg_dump -Fc` taken before the deploy chain, restored over the migrated database. A plain `pg_restore --clean --if-exists --single-transaction --exit-on-error` failed (`cannot drop constraint businesses_pkey ... roles_business_id_foreign ... payment_methods_business_id_foreign depend on it`) and changed nothing (still 3 `2026_12_02` rows). With the drop-first script above, the restore exited 0: pre-check `1 | 0 | t | 0`, owner `hairbeauty_owner`, 3 businesses, 8 users, Spatie `roles` with its 3 rows and both Spatie foreign keys, the two fixed-list checks back, no `spatie_roles`, no `payment_methods`, no trigger function, app role DML intact. `migrate` afterwards ran the three migrations again (9 built-in roles, 15 methods).
- Restore steps re-tested on a second throwaway database, `hairbeauty_scratch_20261203114158_r1` (same production-state build, deploy chain, then dropped; only `hairbeauty` remains), with `predrop.sql` copied out of this runbook exactly as instructed (fences and indentation removed) and the exact commands above: an empty `PGURL` printed `PGURL is empty - STOP` and ran nothing; the identity check printed the database name, address and `hair-beauty`; without `-v prod_db` psql stopped at `syntax error at or near ":"` (exit 3) and with `-v prod_db='hairbeauty'` (the wrong name) it stopped with `connected to ..., not to the production database hairbeauty: stop, nothing dropped` (exit 3), both times with `payment_methods` and `spatie_roles` still present; with the right name it dropped them (exit 0); `pg_restore` then printed `pg_restore exit code: 0`, owner `hairbeauty_owner`, pre-checks `1 | 0 | t | 0` and `1 | 1 | 1 | 0 | t | t`.

## Test results before writing this runbook (local, dev DB)

See `.superpowers/sdd/2026-12-02-roles-settings/task-8-report.md` for the full list.
- Backend `artisan test`: 9 failed, 662 passed. The 9 failures are exactly the known baseline caused by real data in the dev database (DashboardSaloon, Purchasing, SaloonCenterRls x2, SendReportCommand x2, ReferenceTables LocationSeeder, UatSeeder, UserModel token), not regressions.
- Frontend `npx vitest run`: 223 passed (57 files). `npx tsc -b`: no errors.
- Docker: the image (with GD) was not built locally: the Docker daemon is not running on the development machine. Hence Step 3a.
