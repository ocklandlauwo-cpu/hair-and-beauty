# Deploy runbook: Vehicle V2, rent (2026-12-14)

For: the project owner, deploying branch `feature/multi-tenant-foundation` (rent agreements per assignment, rent changes and audited corrections, rent payments with void, computed dues/arrears/credit, Rent page and rent cards) to Railway.
Stack: Laravel backend (Docker image from `backend/Dockerfile`), React frontend (separate service), PostgreSQL 17.
Before: production has every migration up to and including `2026_12_10_090100_create_fleet_tables` (Vehicle V1 is live).

## What this deploy changes

Automatic on deploy. `docker-start.sh` runs `db:bootstrap`, `migrate --force --database=pgsql_owner`, `db:bootstrap`, then starts the scheduler loop and the web server.

| Change | Detail |
|---|---|
| Migration `2026_12_14_090000_create_rent_tables` | **Four new tenant tables**: `rental_agreements`, `rental_terms`, `rental_corrections`, `rent_payments` (business_id, row level security, composite foreign keys, partial unique index on payment references). Additive: no existing table is touched. One transaction, `lock_timeout` 10 seconds. |
| Permissions | Four new keys in a **Rent** group, vehicle businesses only: `rent.view`, `rent.manage`, `payments.record`, `payments.void`. The built-in Administrator gets them automatically (no data change). **Custom roles get none**: an owner who wants a custom role to see or record rent ticks them in Roles. |
| Assign driver | A user with `rent.manage` (every Administrator) must now enter the rent when assigning a driver. Users without it assign as before, with no rent. |
| Existing V1 assignments | Are **not** given rent automatically. They appear on the Rent page under "N assignments have no rent agreement" with an **Add agreement** button. |
| Retail (Hair & Beauty) | Unchanged. The rent routes are closed to retail businesses (403). |
| Railway variables | **None new.** Do not add or change any. |

## Rules for this deploy

- Backend builds from the Dockerfile (Railway, backend service, Settings, Build: `backend/Dockerfile`). Do **not** set `PORT` manually.
- Deploy backend and frontend together (one push; wait for both services Active). The new frontend needs the new API, and the new backend makes rent **required** on Assign for administrators, which the old frontend does not send. Ask users to reload the page afterwards.
- Never run `migrate:fresh`, `migrate:refresh`, `migrate:reset`, `migrate:rollback` or `db:seed` on production.

## Step 1. Back up production

Same as the V1 runbook, Step 1 (`pg_dump -Fc` with `DATABASE_PUBLIC_URL`, check with `pg_restore --list`, copy the file off the computer, write down the database name and address).

## Step 2. Pre-check (owner connection)

```bash
export OWNERURL='postgresql://<DB_OWNER_USERNAME>:<DB_OWNER_PASSWORD>@<host>:<port>/<database>'
psql "$OWNERURL"
```

Expected `1 | 0 | 0`:

```sql
SELECT (SELECT count(*) FROM migrations WHERE migration = '2026_12_10_090100_create_fleet_tables') AS previous_deploy,
       (SELECT count(*) FROM migrations WHERE migration LIKE '2026_12_14_%') AS this_deploy,
       (SELECT count(*) FROM pg_tables WHERE tablename IN ('rental_agreements', 'rental_terms', 'rental_corrections', 'rent_payments')) AS rent_tables;
```

Write down the number of open assignments now (you compare on the Rent page):

```sql
SELECT count(*) AS open_assignments FROM vehicle_assignments WHERE ends_on IS NULL;
```

## Step 3. Deploy

```bash
git fetch origin
git status -sb                     # ahead N, NOT "ahead N, behind M"
git push origin feature/multi-tenant-foundation
```

In the backend deploy logs, success looks like `INFO  Running migrations.`, then `2026_12_14_090000_create_rent_tables ... DONE`, then `[start] launching on port ...`.

If the migration fails, its transaction rolled back and nothing changed; Railway keeps the previous backend running. A lock timeout means: redeploy at a quieter moment. Any other error: send it to the developer.

## Step 4. Verify (owner connection)

Expected one row, then `4`, then `t | t` on all four:

```sql
SELECT migration, batch FROM migrations WHERE migration LIKE '2026_12_14_%';
SELECT count(*) FROM pg_tables WHERE tablename IN ('rental_agreements', 'rental_terms', 'rental_corrections', 'rent_payments');
SELECT relname, relrowsecurity, relforcerowsecurity FROM pg_class
WHERE relname IN ('rental_agreements', 'rental_terms', 'rental_corrections', 'rent_payments') ORDER BY 1;
```

## Step 5. Smoke test

Reload the frontend first. Use a private window and a **test vehicle business** (for example re-activate `ZZ Test Fleet` from the V1 test, or create a new Vehicle business on the Starter plan). Do not use a real customer's business.

1. **Rent menu.** Log in as the test administrator. The sidebar shows **Rent** after Assignments.
2. **Existing assignments listed.** If the test business has an open assignment from before this deploy, the Rent page shows "1 assignment has no rent agreement" (or N). The Rent page totals show 0.
3. **Back-dated weekly agreement.** Click **Add agreement** on it (or assign a driver to a vehicle, which now asks for rent). Weekly, 70,000, due Saturday, rent start **two weeks ago** (the start cannot be before the assignment start; if the assignment is newer, end it and assign again with a start date two weeks ago). The row shows Due to date and Arrears for the finished weeks; arrears are red.
4. **Record a payment** with reference `TEST 1`, method Cash. Paid and Arrears change.
5. **Same reference refused.** Record another payment with reference `test  1` (lower case, two spaces). Expected on the reference field: "This reference has already been recorded."
6. **Garage pauses rent.** Open the vehicle, change status to **Maintenance**, then back. Open the agreement (driver name on the Rent page): today's period shows paused day(s), or for a full paused week a **Paused** chip with Due 0.
7. **Change rent and the snapped date.** On the agreement, **Change rent**, pick next Saturday (the due day). Before saving it shows "Takes effect on" the following **Sunday**. Save; the Rent table lists the new line, with a Delete button while it has not started.
8. **Correct the amount.** **Correct**, change the first amount to 60,000, reason "Smoke test". The Schedule's past dues drop to 60,000 a week and **Correction history** shows Amount 70,000 → 60,000 with the reason.
9. **Void the payment.** In Payments, **Void** with a reason. The row is struck through with "Void: <reason>"; Paid drops back. Recording reference `TEST 1` again now succeeds.
10. **End the assignment.** On Assignments, **End** it (today). The agreement shows **Ended**; with Status "Ended" or "Behind only" on the Rent page it is still listed with its arrears; the Fleet page shows "Total arrears" and "Drivers behind".
11. **Retail unchanged and closed.** Log in as the Hair & Beauty administrator: same menu as before, no Rent entry. In the DevTools Console on the frontend page (the API uses Bearer tokens, so a plain tab proves nothing):

    ```js
    fetch('https://<backend>/api/v1/rental-agreements', { headers: { Authorization: 'Bearer ' + localStorage.getItem('auth_token'), Accept: 'application/json' } }).then(r => r.json().then(b => console.log(r.status, b)))
    ```

    Expected **403** with `code: "business_type_mismatch"`.
12. **Clean up.** As Super Admin, deactivate the test business. Do not delete rows by hand.

## If the deploy fails or must be undone

**Code rollback** is safe **while no rent agreement exists** in production (`SELECT count(*) FROM rental_agreements` = 0, run as the owner, which sees all businesses; the smoke-test business counts: deactivating it does not remove its rows, so only roll back before step 3 of the smoke test). Redeploy the previous deployment of **both** services. Do **not** run `migrate:rollback`; the four tables stay and the previous code ignores them.

**After agreements or payments exist**, do not roll back: the previous code would let assignments end and vehicles be marked stolen without ending their agreements, and the rent recorded would stop showing. Keep the tables and **roll forward**: send the error to the developer and ship a fix.

**Restore the backup** only for a damaged database, exactly as in the V1 runbook ("Restore the backup"); data entered after the backup is lost.

## Known limits (not bugs)

- **Payment methods** for rent come from the business's payment methods (Cash, NMB, Airtel, Vodacom, Tigo were created with every business). A vehicle business cannot yet edit them in Settings; ask the developer if one needs a different method.
- **Phone search** on the Rent page needs at least 4 digits, so a plate search like "MC 1" does not match every phone containing a 1.
- Rent figures are computed on each request (never stored). The Rent list is not paginated; it is sized for fleets up to about 100 vehicles.

## Test results before writing this runbook (local, dev DB)

- Backend, full suite: 1126 passed, 9 failed. The 9 are the known baseline failures (DashboardSaloonTest, PurchasingTest, SaloonCenterRlsTest ×2, SendReportCommandTest ×2, ReferenceTablesTest, UatSeederTest, UserModelTest), unrelated to rent.
- Frontend: `npx vitest run` 90 files / 390 tests passed; `npx tsc -b` clean; `npm run build` clean.
- The Railway steps were not rehearsed.
