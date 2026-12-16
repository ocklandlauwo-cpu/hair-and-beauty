# Deploy runbook: rent-to-own contracts and ownership transfer (2026-12-16)

**For:** the project owner, deploying branch `feature/multi-tenant-foundation` to Railway.

**What this deploy adds:** rent-to-own agreements (the driver buys the vehicle in instalments), a remaining balance, an expected payoff date, and ownership transfer once the vehicle is fully paid.

**Before:** hardening batch 3 is live (origin head de83d00).

**Design:** `docs/superpowers/specs/2026-12-16-vehicle-rent-to-own-design.md`.

## What this deploy changes

| Area | Change |
|---|---|
| Migration `2026_12_16_110000_rent_to_own` | Rent agreements get a **type** (`rent` or `rent_to_own`) and contract amounts: total, purchase deposit and cash value. They also get the transfer record and a new status, **completed**. Vehicles get a new status, **transferred**. Existing agreements stay **rent** and nothing else changes. The migration runs in one transaction with a 10-second `lock_timeout`. |
| Creating an agreement | In **Assign driver** and **Add agreement**, a new **Agreement type** field offers Rent or Rent-to-own. Rent-to-own asks for the **contract total**, an optional **purchase deposit** (counts toward the total) and an optional **cash value**. A line estimates how many days or weeks the instalments take. The existing **Deposit** stays a refundable security deposit. |
| Instalments | Instalments stop when they reach the contract total minus the purchase deposit. Maintenance days and approved pauses push the schedule later; they never raise the total. |
| Agreement page | A **Rent-to-own contract** card shows a progress bar, the remaining amount to own and the expected payoff date. Overpayment is flagged. **Transfer ownership** appears once the contract is fully paid. |
| Transfer | Needs both "Set, change and correct rent" and "Add and edit vehicles". It records the date, a reference (sale document or receipt) and notes. It ends the assignment and the agreement (shown as **Transferred**). The vehicle becomes **Transferred**: it no longer counts toward the plan's vehicle limit, cannot be assigned again, and its status cannot change. All history stays. |
| Elsewhere | **Rent page:** a "Rent-to-own" chip, a "Remaining to own" column, and a "Transferred" filter. **Dashboard:** "Remaining on rent-to-own". **Reports:** a "Rent-to-own contracts" report. **Driver portal:** "Remaining to own", in Swahili or English. |
| Permissions and Railway variables | None new. |

## Steps

1. **Back up** the database, as in Step 1 of the V1 runbook.
2. **Push:**

   ```bash
   git fetch origin
   git status -sb   # ahead N, NOT "ahead N, behind M"
   git push origin feature/multi-tenant-foundation
   ```

   In the deploy logs, look for `2026_12_16_110000_rent_to_own ... DONE`.
3. **Verify (owner connection).** Expected: one row from the first query; every existing agreement counted as `rent` in the second.

   ```sql
   SELECT migration FROM migrations WHERE migration = '2026_12_16_110000_rent_to_own';
   SELECT kind, count(*) FROM rental_agreements GROUP BY kind;
   ```

4. **Smoke test** in the test business `ZZ Test Fleet`:
   1. **Assign the driver.** Assign a driver to an available vehicle with **Rent-to-own**: daily 10,000, contract total 30,000, start 2 days ago. The estimate reads "≈ 3 days".
   2. **Check the agreement.** The agreement shows the contract card: paid 0%, remaining 30,000.
   3. **Pay in full.** Record 30,000. The card shows "Fully paid" and **Transfer ownership**.
   4. **Transfer.** Transfer with the reference "Smoke test". The agreement shows **Transferred** with the reference. On Fleet, the vehicle is **Transferred** and **Change status** is gone.
   5. **Check the reports.** **Reports → Rent-to-own contracts** lists it as Transferred.
   6. **Clean up.** Deactivate the test business. Nothing is deleted by hand.

## If it must be undone

**Before any rent-to-own agreement exists**, redeploying the previous version of both services is safe. Do not run `migrate:rollback`.

**After rent-to-own agreements exist**, the previous code treats them as open-ended rent, so rent would keep falling due past the contract total, and transferred vehicles would show an unknown status. **Roll forward instead:** send the error to the developer.

## Test results (local, dev DB)

- **Backend:** the `RentToOwnTest` file passed 8 of 8. It includes the requirements document's worked example: 2,400,000 at 10,000 a day; after 30 days with 250,000 paid, arrears are 50,000 and 2,150,000 remains to pay. Full suite: 1210 passed, 9 failed; the 9 failures are the known baseline.
- **Frontend:** `npx vitest run` passed 96 files and 438 tests, and `npm run build` is clean.
