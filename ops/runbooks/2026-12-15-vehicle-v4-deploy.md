# Deploy runbook: Vehicle V4, rent suspensions, vehicle replacement and reconciliation (2026-12-15)

For: the project owner, deploying branch `feature/multi-tenant-foundation` to Railway. This deploy adds:
- **rent suspensions:** pause rent for illness, an accident, a breakdown or another reason, with approval;
- **vehicle replacement:** move a driver to another vehicle under the same rent agreement;
- **rent reconciliation:** compare expected rent with collections and close a period.

**Stack:** Laravel backend (Docker image from `backend/Dockerfile`), React frontend (a separate service), PostgreSQL 17.

**Before:** production has every migration up to and including `2026_12_15_090000_rent_payment_approval_and_receipts` (Vehicle V3 is live, origin head 2580290).

**Design:** `docs/superpowers/specs/2026-12-15-vehicle-v4-suspensions-replacement-reconciliation-design.md`.

## What this deploy changes

Everything below applies automatically on deploy. `docker-start.sh` runs `db:bootstrap`, `migrate --force --database=pgsql_owner`, `db:bootstrap` again, then the scheduler and the web server.

| Change | Detail |
|---|---|
| Migration `2026_12_15_100000_create_rent_v4_tables` | **Three new tenant tables**: `rent_suspensions`, `rental_vehicle_changes` and `rent_reconciliations`. Each has row level security and composite foreign keys. The migration is additive: no existing table or row is touched. It runs in one transaction with a 10-second `lock_timeout`. |
| Permissions | Two new keys in the **Rent** group, for vehicle businesses only: **`suspensions.approve`** ("Approve or reject rent suspensions") and **`rent.reconcile`** ("Close and reopen rent reconciliations"). The built-in Administrator gets both automatically. **Custom roles get neither**: a custom role with "Set, change and correct rent agreements" can still ask for a suspension, but it waits for approval. |
| Rent figures | **Unchanged for existing data.** Only approved suspensions and vehicle changes, which don't exist yet, change dues. |
| Reconciliation lock | Once a period is closed, payments dated inside it can't be recorded, approved, rejected or voided until the period is reopened. No period is closed by the deploy. |
| Retail (Hair & Beauty) | Unchanged. The new routes return 403 for retail businesses. |
| Railway variables | **None new.** |

## Rules for this deploy

- The backend builds from the Dockerfile. Do **not** set `PORT` manually.
- Deploy backend and frontend together: one push, then wait until both services show Active. Ask users to reload the page afterwards.
- Never run `migrate:fresh`, `migrate:refresh`, `migrate:reset`, `migrate:rollback` or `db:seed` on production.

## Step 1. Back up production

Do this exactly as in Step 1 of the V1 runbook: `pg_dump -Fc` with `DATABASE_PUBLIC_URL`, check the dump with `pg_restore --list`, then copy the file off the computer.

## Step 2. Pre-check (owner connection)

Expected result: `1 | 0 | 0`.

```sql
SELECT (SELECT count(*) FROM migrations WHERE migration = '2026_12_15_090000_rent_payment_approval_and_receipts') AS previous_deploy,
       (SELECT count(*) FROM migrations WHERE migration = '2026_12_15_100000_create_rent_v4_tables') AS this_deploy,
       (SELECT count(*) FROM pg_tables WHERE tablename IN ('rent_suspensions', 'rental_vehicle_changes', 'rent_reconciliations')) AS v4_tables;
```

## Step 3. Deploy

```bash
git fetch origin
git status -sb                     # ahead N, NOT "ahead N, behind M"
git push origin feature/multi-tenant-foundation
```

In the backend logs, look for `2026_12_15_100000_create_rent_v4_tables ... DONE`, followed by `[start] launching on port ...`.

If the migration fails, its transaction rolled back and nothing changed.

## Step 4. Verify (owner connection)

Expected: one row from the first query, then `t | t` for each of the three tables.

```sql
SELECT migration, batch FROM migrations WHERE migration = '2026_12_15_100000_create_rent_v4_tables';
SELECT relname, relrowsecurity, relforcerowsecurity FROM pg_class
WHERE relname IN ('rent_suspensions', 'rental_vehicle_changes', 'rent_reconciliations') ORDER BY 1;
```

## Step 5. Smoke test

Reload the frontend first, then use the test vehicle business `ZZ Test Fleet`. It needs one driver on an active rent agreement and one extra **available** vehicle.

1. **Pause rent.**
   1. Open the agreement and click **Pause rent**.
   2. Choose Illness, set the first day to 3 days ago and the last day to yesterday, and save. The message says "Rent paused for those days."
   3. Check the Schedule: those days show as paused, and Arrears drops by 3 days of rent.
   4. Check the Suspensions table: it shows the suspension as **Approved**.
2. **Cancel it.**
   1. Click **Cancel** on the suspension, with the reason "Smoke test".
   2. Arrears goes back up, and the suspension shows "Cancelled: Smoke test".
3. **Approval by someone else.**
   1. Give the "Cashier test" custom role "Set, change and correct rent agreements".
   2. As the cashier, use **Pause rent**. The dialog says the request will wait for approval.
   3. As the Administrator, open the Rent page. It shows "Suspensions waiting for approval: 1".
   4. Open the agreement and **Reject** the request with a note.
4. **Replace vehicle.**
   1. On the agreement, click **Replace vehicle** and choose the available vehicle. Leave the date as today and give the reason "Engine".
   2. The page title shows the new plate, and **Vehicle history** shows old → new.
   3. Arrears and Paid are unchanged.
   4. On the Fleet page, the old vehicle is **Available** (or still Maintenance if it was in maintenance) and the new one is **Assigned**.
5. **Reconcile.**
   1. On the Rent page, click **Reconcile**, then **This week**.
   2. Expected is rent that fell due this week, and Collected is the approved payments, by method.
   3. Type the cash you actually hold into Counted. The Difference column shows the gap.
   4. Click **Close period**. The banner says it is closed.
6. **Lock.**
   1. Record a payment dated inside the closed week. Expected: "<date> is in a closed reconciliation (…). Reopen it first."
   2. On the Reconcile page, click **Reopen** with the reason "Smoke test". Recording the payment now works.
7. **Retail unchanged.** Log in as the Hair & Beauty Administrator: the menus are the same as before.
8. **Clean up.** As Super Admin, deactivate the test business. Do not delete rows by hand.

## If the deploy fails or must be undone

**Code rollback** (redeploy the previous deployment of both services) is safe **while the three new tables are empty**. Check with the owner connection:

```sql
SELECT (SELECT count(*) FROM rent_suspensions), (SELECT count(*) FROM rental_vehicle_changes), (SELECT count(*) FROM rent_reconciliations);
```

Do **not** run `migrate:rollback`.

Once rows exist, the previous code would ignore approved suspensions (rent would be due again for those days). It would also ignore vehicle history (pauses would follow only the current vehicle) and closed periods (payments in them could change). So don't roll back at that point. **Roll forward** instead: send the error to the developer.

## Known limits (not bugs)

- **Evidence for a suspension** is a text note. Upload documents to the driver's page if needed.
- **The rent card on an old vehicle's page** no longer shows the agreement after a replacement, because it follows the current vehicle. The old vehicle's assignment history still lists the driver.
- **Receipts printed after a replacement** show the current vehicle.
- **A closed period does not lock rent corrections or suspensions:** those change dues, not collections. The closed snapshot keeps the expected figure as it was when the period was closed.
- **Statements are not imported or matched line by line.** The owner types the counted totals per payment method.
- **Suspensions** last at most 90 days each and cannot overlap. A replacement needs a different, available vehicle, and at most one replacement per agreement per day.

## Test results before writing this runbook (local, dev DB)

- **Backend, full suite:** 1156 passed and 9 failed. The 9 failures are the known baseline failures and are unrelated to rent. The new `RentV4Test` passed 13 of 13, and the Vehicle folder passed 261 of 261.
- **Frontend:** `npx vitest run` passed 91 files and 406 tests; `npx tsc -b` and `npm run build` are clean.
- **Not done:** the Railway steps were not rehearsed.
