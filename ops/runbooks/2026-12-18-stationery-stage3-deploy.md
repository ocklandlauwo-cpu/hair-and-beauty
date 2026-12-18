# Deploy: stationery stage 3 (services, material recipes, mixed sales)

For: the person deploying to Railway. Spec: `docs/superpowers/specs/2026-12-18-stationery-business-design.md`. Stages 1 and 2 must already be deployed.

## What changes

| Area | Change |
|---|---|
| Migration `2026_12_18_120000_stationery_services` | Three new tables: **services** (name, activity, charging unit, price, active), **service_materials** (the recipe: the products a service uses per charged unit, with a *per sheet* flag for paper), and **sale_services** (a sale's service lines, which cannot be changed once written, like sale items). Each table has row-level security like the other business tables. It also adds two stock movement types: `service_use` and `service_use_revert`. Additive. One transaction, with a 10-second `lock_timeout`. |
| Services page (admin, stationery only) | **Settings → Services**: add and edit services with their price and materials, and switch **activities** (Printing, Photocopy, Binding and so on) on or off. Needs the new permission **Manage services, their prices and materials** (`services.manage`). Administrators have it; custom admin-based roles can be given it on the Roles page. |
| New sale (stationery) | A **Services** list next to Products. One sale can hold products and services. A service line is a whole number of charged units at the service's fixed price. When the recipe has per-sheet paper, the line has a **Duplex** tick: it is still charged per side, but uses one sheet for every two sides (5 sides = 3 sheets). The materials leave the shop's stock when the sale is recorded. |
| Revert | Reverting a sale also gives back the materials its services used. |
| Profit | The dashboard's gross profit, the SMS sales summary and the **P&L report** now count service revenue and material cost. Products are unchanged. Other business types have no service lines, so their figures do not change. |
| Sale details and stock history | Sale details list the service lines (without their cost). Stock history shows "Used by a service" and "Service revert". |
| Not yet | The dashboard split into products and services, services by activity, and the material-use report come in stage 4. |

**Phase 1 limits, as agreed:** one fixed price per service (no price changes at the till; bulk and customer prices come in Phase 2). Quantities are whole numbers. Toner and ink are recorded as expenses, not as materials.

## Steps

1. **Back up** the database, as in Step 1 of the V1 runbook.
2. **Push**, then in the deploy logs look for `2026_12_18_120000_stationery_services ... DONE`.
3. **Verify (owner connection).** Expected: one row, then three tables, then a check that includes `service_use`.

   ```sql
   SELECT migration FROM migrations WHERE migration = '2026_12_18_120000_stationery_services';
   SELECT tablename, rowsecurity FROM pg_tables WHERE tablename IN ('services', 'service_materials', 'sale_services');
   SELECT pg_get_constraintdef(oid) FROM pg_constraint WHERE conname = 'stock_movements_movement_type_check';
   ```

4. **Smoke test** in a stationery test business with A4 paper in stock:
   1. **Settings → Services → Add service:** *Print A4 B/W*, Printing, per page, 200. Add the material A4 Paper, quantity 1, ticked **per sheet**.
   2. **New sale:** add *Print A4 B/W*, 5 pages, tick **Duplex**, plus one product. The total is 1,000 plus the product. Stock of A4 paper goes down by 3.
   3. **Revert** that sale. The 3 sheets and the product come back.
   4. **Settings → Services:** untick **Printing**. *Print A4 B/W* is no longer offered on New sale. Tick it again.
   5. A Hair & Beauty business has no Services menu, and its sales work as before.

## If it must be undone

**Before any service is sold**, redeploying the previous version is safe; it ignores the new tables. **After services are sold**, the previous code would not show service lines on sales, and reverting such a sale would not give back its materials. Roll forward instead: send the error to the developer. Do not run `migrate:rollback`. Its down step refuses to run once service lines exist.

## Test results (local, dev DB)

- **Backend:** `StationeryServicesTest` passed 7 of 7, and the stationery tests together passed 20 of 20. They cover:
  - setting up a service with its recipe;
  - a seller can list services but not change them;
  - other business types are refused;
  - a mixed sale takes materials once, at average cost;
  - duplex sheets;
  - a revert gives back the products and materials, and only once;
  - an activity that is off, or an inactive service, cannot be sold;
  - profit and P&L include services.

  Two tests that pin the permission and route lists were updated for the new key and routes. Full suite: the only failures were the 9 known dev-database ones.
- **Frontend:** `StationeryServices.test.tsx` passed 6 of 6:
  - adding a service and its recipe;
  - switching an activity off;
  - selling a duplex service line;
  - no services on a retail sale;
  - the menu link for stationery only.

  `npx vitest run` passed 105 files and 501 tests, and `npm run build` is clean.
