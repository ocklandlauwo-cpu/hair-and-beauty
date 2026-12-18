# Deploy: stationery stage 4 (dashboard and reports)

For: the person deploying to Railway. Spec: `docs/superpowers/specs/2026-12-18-stationery-business-design.md`. Stages 1–3 must already be deployed. This completes stationery Phase 1.

## What changes

| Area | Change |
|---|---|
| Migration | None. |
| Dashboard (admin, stationery) | A **Products and services** section: products and services sold today and this month, and a **Services by activity** table for this month (jobs, sales, and profit after materials). It follows the shop picker (one shop or all shops). The figures are line totals before any sale discount. |
| Profit by shop (all business types) | The dashboard's profit-by-shop rows now also count service lines. Other business types have no service lines, so their figures do not change. |
| Weekly and monthly reports (PDF and email) | Revenue, cost and gross profit include service lines, with material cost as the cost. No change for other business types. |
| Material Use report (stationery) | **Report → Material Use**: what each service took from stock in a date range, by service and by material, with its cost at average cost. Reverted sales are left out. Needs **View the sales report** (`reports.sales`), the same as the Sales Report. |
| Permissions and Railway variables | None new. |

The P&L report, dashboard gross profit and the SMS sales summary already included services from stage 3.

## Steps

1. **Push.** There is no migration, so no backup step is needed beyond the usual.
2. **Smoke test** in the stationery test business from stage 3:
   1. **Dashboard:** *Products and services* shows the day's product and service sales, and *Services by activity* lists Printing (or whichever services were sold).
   2. **Report → Material Use:** today's range lists the paper the print jobs used and its cost. Revert one of those sales: its row goes away.
   3. A Hair & Beauty business: its dashboard and reports look as before, and it has no *Material Use* or *Products and services*.

## If it must be undone

Redeploying the previous version is safe: nothing in the database changed.

## Test results (local, dev DB)

- **Backend:** `StationeryDashboardTest` passed 5 of 5, and the stationery tests together passed 25 of 25. They cover:
  - the dashboard split by kind and by activity;
  - profit by shop with services;
  - no stationery block on a retail dashboard;
  - material use, with reverted sales left out;
  - the material-use report refused to a seller;
  - the weekly and monthly report figures with services.

  The existing dashboard, report, P&L and SMS-summary tests passed apart from the 3 known dev-database failures, and the full suite's only failures were the 9 known ones.
- **Frontend:** `StationeryReports.test.tsx` passed 5 of 5. `npx vitest run` passed 106 files: 505 tests passed the first time, and one wizard test timed out after 5 seconds while the backend suite was running alongside it. Run alone, that file passed 11 of 11, twice. `npm run build` is clean.
