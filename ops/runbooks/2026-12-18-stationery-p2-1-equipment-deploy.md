# Deploy: stationery Phase 2, stage P2-1 (equipment register)

For: the person deploying to Railway. Spec: `docs/superpowers/specs/2026-12-18-stationery-phase2-design.md`, section P2-1. Stationery Phase 1 must already be deployed.

## What changes

| Area | Change |
|---|---|
| Migration `2026_12_18_130000_stationery_equipment` | Two new tables. **assets** holds code, name, kind, shop, purchase date and cost, residual value, useful life, warranty, status, and which counters a printer has. **asset_maintenance** is the maintenance log; an entry cannot be changed once written. Expenses may now have the category **maintenance**, and get a unique key on `(id, business_id)`. That key is already unique, because `id` is the primary key; it lets the maintenance log link to its expense within the business. Building the index is quick. Row-level security, admin base only. Additive. One transaction, with a 10-second `lock_timeout`. |
| Equipment page (admin, stationery) | **Equipment** in the menu. It lists assets with cost, **book value** and status, and the next maintenance date, shown in red when due within 7 days or past. Add and edit assets. A photocopier or printer can be marked with a black-and-white and a colour counter, for stage P2-2. |
| Depreciation | Straight line, by full months, down to the residual value. A retired asset stops on its retirement date and drops out of the total. Report: `GET /reports/depreciation?from=&to=`. |
| Maintenance | Each entry has a date, kind, description, cost and next due date. A cost is **also recorded as an expense** (category *Maintenance*) at the asset's shop. The P&L and expense totals therefore count it once. The most recent entry sets the next due date. |
| Dashboard (stationery) | **Equipment Value** and a **Maintenance due** list, following the shop picker. |
| Permissions | New: **Manage equipment and its maintenance** (`equipment.manage`, admin base). Administrators have it. Sellers and store keepers do not see equipment or its costs. |

## Steps

1. **Back up** the database, as in Step 1 of the V1 runbook.
2. **Push**, then in the deploy logs look for `2026_12_18_130000_stationery_equipment ... DONE`.
3. **Verify (owner connection).** Expected: one row; then two tables with RLS on; then a check that includes `maintenance` and `UNIQUE (id, business_id)`.

   ```sql
   SELECT migration FROM migrations WHERE migration = '2026_12_18_130000_stationery_equipment';
   SELECT tablename, rowsecurity FROM pg_tables WHERE tablename IN ('assets', 'asset_maintenance');
   SELECT pg_get_constraintdef(oid) FROM pg_constraint WHERE conname IN ('expenses_category_check', 'expenses_id_business_id_unique');
   ```

4. **Smoke test** in a stationery test business:
   1. **Equipment → Add asset:** a photocopier bought 10 months ago, cost 1,200,000, residual 200,000, life 50 months. The book value shows 1,000,000.
   2. **Maintenance:** record a service with cost 45,000 and next due in 5 days. **Expenses** lists a 45,000 *maintenance* expense, and the dashboard shows the copier under *Maintenance due*.
   3. A Hair & Beauty business has no Equipment menu.

## If it must be undone

Redeploying the previous version is safe; it ignores the new tables. One thing to know: the previous Expenses screen shows a *maintenance* expense with its raw category name, which is cosmetic. Do not run `migrate:rollback`. Its down step refuses to run once assets or maintenance expenses exist.

## Test results (local, dev DB)

- **Backend:** `StationeryEquipmentTest` passed 5 of 5. It covers:
  - depreciation for part of the life, the residual floor, retirement and un-retiring;
  - a residual value above the cost refused, and a duplicate code refused;
  - a maintenance cost becoming one expense at the right shop and counted in the P&L, and no expense without a cost;
  - the dashboard value and due list, with the latest entry clearing the due date;
  - the depreciation report;
  - the seller and retail businesses refused.

  Full suite: 1,329 passed and 10 failed. Nine were the known dev-database failures. The tenth was the tenant guard: it caught a link to expenses without `business_id`. That link was made composite. After the fix, the tenancy and stationery tests passed 93 of 93. The edited migration was also re-run from scratch in a rolled-back transaction, to prove it applies cleanly.
- **Frontend:** `StationeryEquipment.test.tsx` passed 6 of 6. It covers the list and due marking, adding a photocopier with counters, recording maintenance, the dashboard card, and the menu link for stationery only. `npx vitest run` passed 107 files and 512 tests, and `npm run build` is clean.
