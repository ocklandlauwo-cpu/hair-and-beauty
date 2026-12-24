# Deploy: stationery Phase 3, stage P3-2 (material purchase forecast)

For: the person deploying to Railway. Spec: `docs/superpowers/specs/2026-12-24-stationery-phase3-design.md`, section P3-2.

## What changes

| Area | Change |
|---|---|
| Migration | None. No database change. |
| Purchases → Forecast (stationery) | **Daily use** counts what the shop uses up, not only what it sells. Over the last 90 days at that shop, it adds: <br>• units sold (the same blend as before: the 90-day average with last year's same month); <br>• materials used by services (`service_use`, less reverted sales); <br>• approved wastage (less reversals). Pending wastage is not counted. <br>The screen shows **Used per Day** with its parts (*sold · services · wasted*) and **Days Left**, in red under 7. |
| How much to buy | Covers the chosen number of months, as before. For a product with a pack, the amount is **rounded up to whole packs**, shown as *1 Ream (500)*. |
| Other business types | Hair & Beauty and Wholesale & Retail get exactly the same forecast as before: same columns and same numbers. |
| Plan and permission | Unchanged: the *Purchase forecast* plan feature and the purchases permission. |

The spec mentioned "days to cover". The forecast already asks for **months** (2–12), so that choice was kept rather than adding a second one.

## Steps

1. **Push.** There is no database step.
2. **Smoke test** in a stationery business with recent print jobs: **Purchases → Forecast**, choose the shop. Paper shows *Used per Day* with a *services* part, *Days Left*, and the amount to buy in reams.

## If it must be undone

Redeploying the previous version is safe; nothing in the database changed.

## Test results (local, dev DB)

- **Backend:** `StationeryForecastTest` passed 2 of 2. With 90 sheets sold, 180 used by printing (a further 30 reverted) and 90 wasted (a further 20 pending), daily use is 1 + 2 + 1 = 4. With 40 sheets in stock that is 10 days left, a 2-month need of 240, so 200 more, rounded up to 1 ream (500 sheets). The retail forecast keeps exactly its old columns. The existing forecast tests (blend, rounding, permissions, months) still pass. Full suite: 1,377 passed, and the only failures were the 9 known dev-database ones.
- **Frontend:** `StationeryForecast.test.tsx` passed 2 of 2. It covers the stationery columns, parts, days left in red and the amount in packs, and the retail view unchanged. `PurchasesPage.test.tsx` passed 3 of 3. `npx vitest run` passed 115 files and 552 tests, and `npm run build` is clean.
