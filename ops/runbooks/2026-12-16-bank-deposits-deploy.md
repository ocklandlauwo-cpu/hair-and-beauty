# Deploy: Record Deposit and the Bank Transactions menu

For: the person deploying to Railway.

## What changes

| Area | Change |
|---|---|
| Migration `2026_12_16_120000_create_bank_manual_deposits` | Adds the table `bank_manual_deposits` (amount, date, reason, recorded by). It is admin only and business scoped, like `bank_withdrawals`. Additive: no existing row changes. One transaction with a 10-second `lock_timeout`. |
| Dashboard, Bank Details | A **Record deposit** button next to **Record withdrawal**. Both open the Bank Transactions page with that form open. |
| Bank Transactions page | **Record deposit** and **Record withdrawal** buttons. Recorded deposits are listed as Money in and marked "Recorded deposit". |
| Money In | Now verified sales deposits **plus** recorded deposits, on the card and on the page. |
| Sidebar | **Bank Transactions**, right after Subscription (admins with bank access, plans with bank and cash). |
| Permissions and Railway variables | None new. Uses `bank.manage`. |

## Steps

1. **Back up** the database, as in Step 1 of the V1 runbook.
2. **Push:**

   ```bash
   git fetch origin
   git status -sb   # ahead N, NOT "ahead N, behind M"
   git push origin feature/multi-tenant-foundation
   ```

   In the deploy logs, look for `2026_12_16_120000_create_bank_manual_deposits ... DONE`.
3. **Verify (owner connection).** Expected: one row from the first query, and the policies `business_isolation`, `bank_manual_deposits_select` and `bank_manual_deposits_insert` from the second.

   ```sql
   SELECT migration FROM migrations WHERE migration = '2026_12_16_120000_create_bank_manual_deposits';
   SELECT policyname FROM pg_policies WHERE tablename = 'bank_manual_deposits' ORDER BY policyname;
   ```

4. **Smoke test** as an admin of a test business:
   1. On the dashboard, click **Record deposit**. The Bank Transactions page opens with the deposit form.
   2. Save 1,000 with the reason "Smoke test". Back on the dashboard, Money In and Current Amount are both 1,000 higher.
   3. On **Bank Transactions** in the sidebar, choose **Money in**. The deposit is listed, marked "Recorded deposit".
   4. Recorded deposits cannot be edited or deleted. To cancel the test deposit, record a withdrawal of 1,000 with the reason "Reverse smoke test".

## If it must be undone

**Before any deposit is recorded**, redeploying the previous version is safe. The empty table stays and is harmless. Do not run `migrate:rollback`.

**After deposits are recorded**, the previous code ignores them, so Money In and Current Amount would drop. **Roll forward instead:** send the error to the developer.

## Test results (local, dev DB)

- **Backend:** `BankTest` and the access, plan-gating and tenancy tests passed, 42 tests. Full suite: 1217 passed, 9 failed; the 9 failures are the known baseline.
- **Frontend:** `npx vitest run` passed 97 files and 451 tests, and `npm run build` is clean.
