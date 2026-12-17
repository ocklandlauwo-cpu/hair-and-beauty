# Deploy: cancel an agreement entered by mistake, and no overlapping assignments

For: the person deploying to Railway, and the owner cleaning up the JASTINE agreements.

## What changes

| Area | Change |
|---|---|
| Migration `2026_12_18_090000_cancel_rental_agreements` | `rental_agreements` gains the status **cancelled**, with who, when and why. A cancelled agreement keeps its dates. The one-agreement-per-assignment rule now skips cancelled agreements, so the same assignment can take the right agreement. Additive; nothing existing changes. One transaction with a 10-second `lock_timeout`. |
| Cancel agreement | On an agreement page: **Cancel agreement**, with a reason (`rent.manage`). Its payments must be voided or rejected first, and a transferred agreement cannot be cancelled. A cancelled agreement **counts nowhere**: not in the Rent list, dashboard, reports, reconciliation, arrears or the driver portal. It stays visible under **Rent → Status: Cancelled** and on its own page, with who cancelled it and why. Nothing is deleted. |
| No overlapping assignments | A new assignment cannot start before the vehicle's or the driver's previous assignment ended; starting on the day it ended is allowed. Assignments whose agreement was cancelled do not count. This stops the same days being charged twice. |
| Permissions and Railway variables | None new. |

## Steps

1. **Back up** the database, as in Step 1 of the V1 runbook.
2. **Push:**

   ```bash
   git fetch origin
   git status -sb   # ahead N, NOT "ahead N, behind M"
   git push origin feature/multi-tenant-foundation
   ```

   In the deploy logs, look for `2026_12_18_090000_cancel_rental_agreements ... DONE`.
3. **Verify (owner connection).** Expected: one row; then `0`.

   ```sql
   SELECT migration FROM migrations WHERE migration = '2026_12_18_090000_cancel_rental_agreements';
   SELECT count(*) FROM rental_agreements WHERE status = 'cancelled';
   ```

## Cleaning up JASTINE (TZABC541)

The two agreements cover the same days, and the payment of 14 Dec was recorded on both.

1. Open the **ended** agreement (Rent, 70,000/week, Mon). In its payments, **Void** the 70,000 payment with the reason "Recorded twice". This needs `payments.void`.
2. On the same agreement, **Cancel agreement** with the reason "Entered by mistake: replaced by the rent-to-own agreement". It disappears from the Rent list and the dashboard.
3. Open the **rent-to-own** agreement. Use **Correct** to set what was really agreed:
   - **Rent started on:** 7 Dec. If it refuses because the assignment started later, keep the date it allows.
   - **Due weekday:** Sunday, so the week Mon 7 – Sun 13 Dec is due on Sunday 13.
   - **Grace days:** 1, so paying on Monday morning is on time.
4. Check: the agreement shows 70,000 due to date and 70,000 paid. The dashboard for December shows **Rent expected 70,000** and **Rent collected 70,000**. The next 70,000 is due on Sunday 20 Dec.

## If it must be undone

**Before any agreement is cancelled**, redeploying the previous version is safe. Do not run `migrate:rollback`.

**After an agreement is cancelled**, the previous code would count it again as an ended agreement. **Roll forward instead:** send the error to the developer.

## Test results (local, dev DB)

- **Backend:** `AgreementCancelOverlapTest` passed 5 of 5:
  - overlapping assignments are refused, for the vehicle and the driver; a same-day handover is allowed;
  - cancelling needs the payments voided first and a reason;
  - a cancelled agreement leaves the list and the dashboard, but stays under the Cancelled filter and on its own page;
  - no payment, deposit settlement or contract on a cancelled agreement;
  - its assignment can take a new agreement;
  - `rent.manage` only.

  The vehicle, unit, roles and tenancy suites passed 560 tests.
- **Frontend:** `npx vitest run` passed 103 files and 487 tests, and `npm run build` is clean.
