# Deploy: stationery Phase 3, stage P3-3 (employee performance)

For: the person deploying to Railway. Spec: `docs/superpowers/specs/2026-12-24-stationery-phase3-design.md`, section P3-3. This completes stationery Phase 3.

## What changes

| Area | Change |
|---|---|
| Migration | None. No database change. |
| Report → Employee Performance (stationery, owner only) | One row per employee (active ones, plus inactive ones with activity) for a period and shop. The columns: <br>• **Sales:** count and value of counter sales they recorded, not reverted. A completed order's sale is counted under orders, so nothing is counted twice. <br>• **Service jobs** and units on those sales. <br>• **Orders completed** and their value. <br>• **Assigned done:** orders assigned to them that were completed in the period. **Assigned late:** orders assigned to them that are confirmed or in progress and past their deadline right now. <br>• **Wastage:** approved entries they were responsible for, and the cost. <br>• **Readings** they recorded, and **unaccounted pages** on them (closed readings), shown in red when above 0. <br>• **Days present** (days with a clock-in) and **hours** (first clock-in to last clock-out each day, East Africa time). |
| Using it | Columns sort when their heading is clicked; a **Total** row; **Download Excel** where the plan allows exports. The page says the figures are for the owner's judgement: nothing is scored or ranked, and a counter gap is not proof of anything. |
| Permission | *View the sales report* (`reports.sales`, admin base). Staff see nothing new. **Days present** and **hours** appear only for someone who also has *View everyone's attendance* (`attendance.view_all`), in a business with the attendance module and plan feature. Otherwise those two columns are left out of the data and hidden. |
| Other business types | No change: the report and its menu item are stationery only. |

## Steps

1. **Push.** There is no database step.
2. **Smoke test** in a stationery business: **Report → Employee Performance** for this month. Each seller's sales match their sales in **Sales** for the period, and clocking in and out appears as days and hours. **Download Excel** opens a sheet with the same rows and a Total line.

## If it must be undone

Redeploying the previous version is safe; nothing in the database changed.

## Test results (local, dev DB)

- **Backend:** `StationeryPerformanceTest` passed 2 of 2. On a small known data set:
  - Asha: 2 counter sales of 3,000 (one with 10 printed pages); 1 order completed of 2,000; 1 reading with 40 unaccounted pages (50 printed, 10 paid); 1 day present for 8.5 hours.
  - Baraka: 1 assigned order done and 1 late; 1 approved wastage of 600.
  - The totals, an empty later period, a seller refused, and a retail business refused.
  - Attendance left out (null, and the columns hidden) for a role without `attendance.view_all`, and when the business has attendance off.

  Full suite: 1,379 passed, and the only failures were the 9 known dev-database ones.
- **Frontend:** `StationeryPerformance.test.tsx` passed 3 of 3. It covers the rows, the inactive mark, the totals, the red counter gap, sorting by a column, the download locked without exports, and the menu item for stationery only. `npx vitest run` passed 116 files and 555 tests, and `npm run build` is clean.
