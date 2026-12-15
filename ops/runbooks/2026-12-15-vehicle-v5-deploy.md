# Deploy runbook: Vehicle V5, expenses, incidents and expiry reminders (2026-12-15)

**For:** the project owner, deploying branch `feature/multi-tenant-foundation` to Railway.

**What it adds:**
- vehicle expenses;
- incidents (accidents, theft, breakdowns, repossessions);
- expiry reminders (insurance, road licence and others, plus drivers' licences).

**Before:** production has every migration up to and including `2026_12_15_100000_create_rent_v4_tables` (Vehicle V4 is live, origin head 0e33eb4).

**Design:** `docs/superpowers/specs/2026-12-15-vehicle-v5-expenses-incidents-reminders-design.md`.

## What this deploy changes

Applies automatically on deploy (`docker-start.sh` runs the migrations).

| Change | Detail |
|---|---|
| Migration `2026_12_15_110000_create_fleet_v5_tables` | **Three new tenant tables:** `vehicle_expenses`, `vehicle_incidents` and `fleet_reminders`, each with row level security and composite foreign keys. Additive: nothing existing changes. Runs in one transaction with a 10-second `lock_timeout`. |
| Permissions | Two new keys in the **Fleet** group, vehicle businesses only: `fleet.expenses` (record and void expenses) and `fleet.incidents` (record and resolve incidents). The built-in Administrator gets both automatically; **custom roles get neither**. Reminders use the existing "Add and edit vehicles" permission (`fleet.manage`). Anyone with `fleet.view` can see all three pages. |
| Menu | Vehicle businesses get **Expenses** (`/vehicle-expenses`), **Incidents** and **Reminders** after Rent. The Fleet page shows "Reminders due: N" when something is due. The vehicle page links to its expenses, incidents and reminders. |
| Vehicle status | An incident changes the vehicle's status only when "Also set the vehicle to …" is ticked, and only for users who may change vehicle status ("Add and edit vehicles", `fleet.manage`); others don't see the box. A **theft** with that box ticked sets the vehicle to Stolen, which ends the driver's assignment and rent agreement (V1/V2 rule). |
| Rent | Unchanged. Expenses never change rent figures. |
| Retail (Hair & Beauty) | Unchanged. The retail Expenses page is separate and keeps `/expenses`. |
| Railway variables | **None new.** |

## Rules for this deploy

- **Build:** the backend builds from the Dockerfile. Do **not** set `PORT` manually.
- **Deploy order:** deploy backend and frontend together, wait until both are Active, then ask users to reload.
- **Never run** `migrate:fresh`, `migrate:refresh`, `migrate:reset`, `migrate:rollback` or `db:seed` on production.

## Step 1. Back up production

Do this exactly as in Step 1 of the V1 runbook: run `pg_dump -Fc`, check the dump with `pg_restore --list`, then copy the file off the computer.

## Step 2. Pre-check (owner connection)

Expected: `1 | 0 | 0`.

```sql
SELECT (SELECT count(*) FROM migrations WHERE migration = '2026_12_15_100000_create_rent_v4_tables') AS previous_deploy,
       (SELECT count(*) FROM migrations WHERE migration = '2026_12_15_110000_create_fleet_v5_tables') AS this_deploy,
       (SELECT count(*) FROM pg_tables WHERE tablename IN ('vehicle_expenses', 'vehicle_incidents', 'fleet_reminders')) AS v5_tables;
```

## Step 3. Deploy

```bash
git fetch origin
git status -sb                     # ahead N, NOT "ahead N, behind M"
git push origin feature/multi-tenant-foundation
```

In the backend logs, look for `2026_12_15_110000_create_fleet_v5_tables ... DONE`, followed by `[start] launching on port ...`.

## Step 4. Verify (owner connection)

Expected: one row from the first query, then `t | t` for each of the three tables.

```sql
SELECT migration, batch FROM migrations WHERE migration = '2026_12_15_110000_create_fleet_v5_tables';
SELECT relname, relrowsecurity, relforcerowsecurity FROM pg_class
WHERE relname IN ('vehicle_expenses', 'vehicle_incidents', 'fleet_reminders') ORDER BY 1;
```

## Step 5. Smoke test (test business `ZZ Test Fleet`)

Reload the frontend first.

1. **Expense.**
   1. On **Expenses**, click **Add expense** and enter: test vehicle, Repair, 50,000, today, "Smoke test clutch".
   2. It appears in the list and "Total spent" shows 50,000.
   3. **Void** it with a reason. It disappears from the list and the total goes back.
2. **Incident.**
   1. On **Incidents**, click **Record incident** and enter: test vehicle, Breakdown, today, "Smoke test". Leave "Also set the vehicle to Maintenance" ticked.
   2. The vehicle is now in **Maintenance** on the Fleet page.
   3. Click **Edit**, set Insurance to Claimed, and save.
   4. Click **Resolve** with "Repaired". The incident shows Resolved.
   5. Put the vehicle back to Available or Assigned with **Change status**.
3. **Reminder.**
   1. On **Reminders**, click **Add reminder** and enter: test vehicle, Insurance, due in 5 days (remind 14 days before).
   2. It shows under **Due soon** as "In 5 days", and the Fleet page shows "Reminders due: 1" or more.
   3. Click **Done**, with the next due date one year later. A new open reminder is listed, and the old one leaves Due soon.
4. **Licence.** Give the test driver a licence expiry within 30 days on the driver page. It shows under Due soon as "Driving licence".
5. **Retail unchanged.** Log in as the Hair & Beauty Administrator. **Expenses** still opens the retail expenses page, and there is no Incidents or Reminders entry.
6. **Clean up.** As Super Admin, deactivate the test business.

## If the deploy fails or must be undone

**Code rollback is safe** (redeploy the previous deployment of both services). The previous code doesn't use the three tables, so their rows stay and come back with the next deploy. Do **not** run `migrate:rollback`.

Vehicle statuses changed by incidents stay as they are; they are normal status changes.

## Known limits (not bugs)

- **Driver-paid expenses** are recorded for information only. They are not added to the driver's rent.
- **Mileage-based reminders** are not supported (no odometer reading is recorded). Reminders are shown in the app only; nothing is sent by SMS or e-mail.
- **Incident evidence** (photos, police forms): upload them as the vehicle's documents.
- **Vehicle profit and loss** comes in V6, the dashboard and reports.

## Test results before writing this runbook (local, dev DB)

- **Backend full suite:** 1166 passed and 9 failed. The 9 failures are the known baseline failures and are unrelated. The new `FleetV5Test` passed all 10 tests.
- **Frontend:** `npx vitest run` passed 92 files and 415 tests; `npx tsc -b` and `npm run build` are clean.
- **Not done:** the Railway steps were not rehearsed.
