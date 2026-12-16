# Deploy runbook: Vehicle V6, dashboard and reports (2026-12-16)

For: the project owner, deploying branch `feature/multi-tenant-foundation` to Railway. This deploy adds the vehicle dashboard as the home page, and five reports you can download as Excel or PDF.

Before: Vehicle V5 is live (origin head ee28d70).

Design: `docs/superpowers/specs/2026-12-15-vehicle-v6-dashboard-reports-design.md`.

## What this deploy changes

| Change | Detail |
|---|---|
| **Database** | **No migration.** V6 only reads data that already exists. |
| **Home page** | For a vehicle business, `/` is now the **Dashboard** for anyone who can see the fleet or the rent; before, it jumped to Fleet. The sidebar shows **Dashboard** first and **Reports** after Reminders. Users with neither permission keep the old behaviour. |
| **Dashboard** | For a period (this month by default; last month, this year, or custom), it shows: rent expected and collected, arrears today, payments waiting for approval, expenses paid by the business, cash surplus (collected − expenses), a 6-month bar chart, vehicle counts, a to-do list (pending payments and suspensions, reminders due, open incidents), and per-vehicle performance (rent collected, expenses, net, arrears). Rent figures need *View rent*; expenses need *View vehicles*; surplus and per-vehicle performance need both. |
| **Reports** | Rent collections, arrears aging (1–7, 8–30, 31–60 and over 60 days), vehicle expenses, vehicle profitability, and driver statement (balance brought forward and a running balance). Each one shows on screen and downloads as **Excel** (a `.csv` file that opens in Excel) or **PDF**. |
| **Figures** | The dashboard and reports use the same rules as the Rent page and Reconcile, so the numbers match. After a vehicle replacement, a payment counts for the vehicle the driver had on the day it was paid. |
| **Permissions** | **None new.** |
| **Railway variables** | **None new.** |
| **Retail** | Unchanged. |

## Rules for this deploy

- Deploy backend and frontend together (one push), wait until both are Active, then ask users to reload.
- Do not set `PORT` manually. Never run `migrate:fresh`, `migrate:refresh`, `migrate:reset`, `migrate:rollback` or `db:seed`.

## Step 1. Back up production

No migration runs in this deploy, so the backup is a precaution. Take it as in the V1 runbook, Step 1.

## Step 2. Deploy

```bash
git fetch origin
git status -sb                     # ahead N, NOT "ahead N, behind M"
git push origin feature/multi-tenant-foundation
```

The backend logs show `INFO  Nothing to migrate.` and then `[start] launching on port ...`.

## Step 3. Smoke test

Use the test business `ZZ Test Fleet`. Reload the page first.

1. **Home.** Log in as the test Administrator. The first screen is **Dashboard**.
2. **Check the figures.**
   - Rent collected for this month equals the total of approved payments.
   - Arrears today equals "Total arrears" on the Rent page.
   - Expenses equals business-paid expenses on the Expenses page for this month.
   - Cash surplus is collected minus expenses.
3. **To-do links.** Each link (for example "reminders due") opens its page.
4. **Reports.** Open **Reports**.
   1. *Rent collections* lists this month's approved payments, with a total.
   2. Download **Excel**: the file opens in Excel with a Total row.
   3. Download **PDF**: it shows the business name and the table.
5. **Driver statement.** Choose a driver. The first row is "Balance brought forward", and the last balance matches what the driver owes (arrears) or, if negative, how much they are ahead.
6. **Limited role.** A custom role with only *View vehicles* sees the Dashboard without rent money, and only the *Vehicle expenses* report.
7. **Retail unchanged.** The Hair & Beauty dashboard is as before.

## If the deploy fails or must be undone

Code rollback is always safe: redeploy the previous deployment of both services. There is no data change to undo.

## Known limits (not bugs)

- The Excel download is a CSV file (it opens in Excel; numbers have no thousands separators). A true `.xlsx` file can come later.
- The dashboard works out its figures on each visit. It is sized for fleets up to about 100 vehicles.
- Not included yet: rent-to-own balances, asset value, the SMS and audit-trail report, and scheduled or e-mailed reports.

## Test results before writing this runbook (local, dev DB)

- **Backend:** the new `FleetV6Test` passes 8 of 8. The full suite has 1175 passed and 9 failed; the 9 are the known baseline failures, unrelated to vehicles.
- **Frontend:** `npx vitest run` passes 93 files and 422 tests, and `npx tsc -b` and `npm run build` are clean. The routing and sidebar tests were updated for the new home page.
- **Not done:** the Railway steps were not rehearsed.
