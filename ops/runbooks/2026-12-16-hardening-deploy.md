# Deploy runbook: hardening batch 1 (2026-12-16)

For: the project owner, deploying branch `feature/multi-tenant-foundation` to Railway. This deploy contains safety fixes only; there are no new screens.

Before: V7 is live (origin head bcd8148).

## What this deploy changes

| Change | Detail |
|---|---|
| **Driver portal: lock rules** | Five wrong PINs now block only the phone or network that typed them, for 15 minutes; the driver can still sign in from their own phone. Twenty wrong PINs within an hour, from anywhere, lock the account for an hour. The driver card shows the lock, and **Reset PIN** clears it. Before this deploy, anyone who knew a driver's phone number could lock that driver out. |
| **Driver portal: office notes** | On the driver's Requests screen, pauses entered by staff show their dates and status, but not the office notes. |
| **Migration `2026_12_16_100000_append_only_history_triggers`** | Database triggers protect history. Subscription payments and "log in as" logs can never be deleted. Subscription entries can only be voided (once), and logs can only be ended (once). Rent payments, rent corrections and vehicle expenses can never be deleted. Until now, only the app's own code prevented this. The migration adds triggers only; no data changes. It runs in one transaction with a 10-second `lock_timeout`. |
| **New hourly job `auth:prune-sessions`** | Runs in the existing scheduler loop; no Railway change is needed. It closes "log in as" logs whose token expired without **Exit**, recording an end time 2 hours after the start. It also deletes expired staff and driver sign-in tokens. |
| **Switched-off business** | When a switched-off business's user is refused, their sign-in token is now deleted on the server, not only in the browser. **Staff must sign in again after the business is switched back on.** "Log in as" sessions behave as before. |
| **Railway variables** | None new. |

## Steps

1. **Back up** as in the V1 runbook, Step 1.
2. **Push:**

   ```bash
   git fetch origin
   git status -sb                     # ahead N, NOT "ahead N, behind M"
   git push origin feature/multi-tenant-foundation
   ```

   In the logs, look for `2026_12_16_100000_append_only_history_triggers ... DONE`.
3. **Verify (owner connection).** Expected: 7 triggers.

   ```sql
   SELECT tgname FROM pg_trigger WHERE tgname LIKE '%_no_delete' OR tgname LIKE '%_update_guard' ORDER BY 1;
   ```

4. **Smoke test.**
   - **"Log in as":** from Super Admin, log in as a test business and press **Exit**. It works as before, and the Revenue/Businesses pages load.
   - **Voiding:** void a test subscription entry. It works as before.
   - **Driver portal:** type a wrong PIN 5 times from one browser; that browser is blocked. From another phone or network, the correct PIN still signs in.
   - **Next morning:** the backend logs show `auth:prune-sessions` running each hour (`Closed N impersonation log(s)…`).

## If it must be undone

Code rollback is safe: redeploy the previous deployment of both services. The triggers stay in the database. They only block deleting history, and editing subscription entries other than voiding them, which the previous code never does. Do not run `migrate:rollback`.

## Test results (local, dev DB)

- **Backend, full suite:** 1191 passed, 10 failed. The 10 failures are the 9 known baseline failures, plus `RentSchemaTest`, whose manual cleanup tried to delete rent payments; the new trigger correctly refused. The cleanup was removed, since tests already run in a rolled-back transaction, and the file now passes 6 of 6.
- **New tests:** `AppendOnlyHistoryTest` 3 of 3, `PruneSessionsCommandTest` 1 of 1, `DriverPortalTest` 12 of 12. The business-access and business-management tests were updated for the token revoke.
- **Frontend:** the portal tests pass 7 of 7, and `npx tsc -b` is clean.
