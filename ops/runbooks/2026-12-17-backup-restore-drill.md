# Backup and restore drill

For: the owner or whoever looks after the Railway database.

The SRS asks for **backup restoration testing** with a recovery target of **4 hours (RTO)** and at most **1 hour of lost data (RPO)**. Every deploy runbook already takes a `pg_dump` (Step 1). This runbook proves such a backup can be restored, and says what to do in an emergency.

The script is `ops/restore-drill.sh`, with two steps:

| Step | Does |
|---|---|
| `backup <source-url> <out-dir>` | Writes a `pg_dump` file and a **manifest**: the exact row count of every table, the migrations (count and last), and the number of row-level-security tables, policies, views and triggers. |
| `verify <dump> <manifest> <empty-target-url>` | Restores the dump into an **empty** database, builds the same manifest from it, compares the two, and prints how long the restore took. It refuses a target that already has tables. |

Use a connection that sees every business's rows: the Railway `DATABASE_PUBLIC_URL` (superuser) or the owner role. **Never give the live database as the target.**

## Result of the first drill (local database, 17 Dec 2026)

- Backup: 468 KB, 68 tables.
- Restore into a new database: **1 second**. All 68 row counts, all 90 migrations, 48 row-level-security tables, 156 policies, 3 views and 12 triggers matched.
- The app's database user could sign in to the restored copy. Without a business set it saw nothing; with business 1 set it saw that business's 4 locations and 6 users, the same as the live database. So grants and row-level security came back too.
- The drill database was then dropped.

## Drill on production (every 3 months)

Needs the PostgreSQL client tools on this computer (`C:\Program Files\PostgreSQL\18\bin`). In Git Bash:

```bash
export PGBIN="/c/Program Files/PostgreSQL/18/bin"
export PROD='<DATABASE_PUBLIC_URL from Railway → Postgres → Variables>'
bash ops/restore-drill.sh backup "$PROD" ./backups
```

Restore into a **local** scratch database (never into Railway's live one):

```bash
"$PGBIN/createdb" -h 127.0.0.1 -U postgres drill_restore
bash ops/restore-drill.sh verify ./backups/backup_<stamp>.dump ./backups/backup_<stamp>.manifest "postgresql://postgres@127.0.0.1:5432/drill_restore"
"$PGBIN/dropdb" -h 127.0.0.1 -U postgres drill_restore
```

Expected: `OK: restored in Ns; … every row count … matches.` The local server needs the roles the dump refers to (`hairbeauty_owner`, `hairbeauty_app`); create them first if this computer has never run the app. On the live database a few rows may change between the counts and the dump; a handful of `table … N` differences on busy tables (sales, sms) is not a failure.

Write the date, the restore time and the result in this file under a "Drills" heading.

## In an emergency (the live database is lost or damaged)

1. **Stop writes.** In Railway, scale the backend service to 0 (or pause it), so nothing writes to a damaged database.
2. **Pick the backup.** Use the newest good `pg_dump` (or Railway's own backup, if enabled, see below).
3. **Create a new, empty Postgres** in Railway (a new service, or a new database on the same service). Do not restore over the damaged one, so it can still be examined.
4. **Create the roles** the dump expects on the new server, with the same passwords as in the backend Variables (`DB_USERNAME`, `DB_OWNER_USERNAME`), if they do not exist.
5. **Restore and verify:** `bash ops/restore-drill.sh verify <dump> <manifest> <new-database-url>`.
6. **Point the backend** at the new database (`DB_HOST`, `DB_PORT`, `DB_DATABASE` in the backend Variables) and start it again. The deploy runs `migrate`, which finds nothing to do.
7. **Check** sign-in, one sale, one rent payment, and the dashboard.
8. **Files:** logos and fleet documents live on the volume, not in the database. If the volume is also lost, they must come from a separate copy.

Steps 1 to 7 fit well inside the 4-hour target: the restore itself is fast, and most of the time goes to steps 3, 4 and 6.

## The 1-hour data-loss target is not met yet

Backups are only taken before deploys, so a failure could lose everything since the last deploy. To meet **at most 1 hour lost**, one of these is needed (owner's choice):

- **Railway's own Postgres backups**, if your Railway plan offers them: check the Postgres service's **Backups** tab, turn scheduled backups on, and see how often they run.
- **An hourly `pg_dump`** to storage outside Railway (for example a scheduled job that runs `ops/restore-drill.sh backup` and uploads the file). This needs a place to keep the files and a secret holding the database URL. Ask the developer to set it up.

## Drills

| Date | Where | Restore time | Result |
|---|---|---|---|
| 2026-12-17 | Local dev database | 1 s | OK: 68 tables, 90 migrations, 156 policies matched; app role and RLS work |
