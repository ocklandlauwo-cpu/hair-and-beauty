# Deploy: stationery business type, stage 1 (type, plans, wizard, shared screens)

For: the person deploying to Railway. Spec: `docs/superpowers/specs/2026-12-18-stationery-business-design.md`.

## What changes

| Area | Change |
|---|---|
| Migration `2026_12_18_100000_stationery_business_type` | Businesses and plans may be of type `stationery`. Three plans are added, **stat_starter**, **stat_business** and **stat_professional**, as copies of the retail Starter, Business and Professional plans (same prices, limits and features). Adjust them on the Plans page. Additive. One transaction with a 10-second `lock_timeout`. |
| New business wizard | **Stationery** next to Retail, Wholesale & Retail and Vehicle. It shows stationery plans only, and has a **Single shop — buy directly into the shop** box. Ticked: one shop, no store, distribution off, and no second shop can be added later (by the super admin or the business). Not ticked: a store and shops with distribution on, as retail. |
| Shared screens | Every retail screen and API (products, categories, stock, purchases, distributions, sales, clients, expenses, reconciliations, bank, reports, attendance, SMS, AI reports) also works for stationery, with the same roles (admin, store keeper, seller) and permissions. Vehicle screens stay closed to stationery. Hair & Beauty, Wholesale & Retail and Vehicle businesses are unchanged. |
| Not yet | Packs, services, recipes and the stationery dashboard come in stages 2–4. |
| Permissions and Railway variables | None new. |

## Steps

1. **Back up** the database, as in Step 1 of the V1 runbook.
2. **Push**, then in the deploy logs look for `2026_12_18_100000_stationery_business_type ... DONE`.
3. **Verify (owner connection).** Expected: one row; then the three stationery plans.

   ```sql
   SELECT migration FROM migrations WHERE migration = '2026_12_18_100000_stationery_business_type';
   SELECT code, name, monthly_price, max_shops FROM plans WHERE business_type = 'stationery' ORDER BY monthly_price;
   ```

4. **Smoke test:**
   1. **New business → Stationery**, tick **Single shop**, and create it. Sign in as its admin: the menu is the retail one. Products, Purchases, Sales and Stock open. **Subscription → Add shop** is refused.
   2. Create a second stationery business **without** Single shop. It has a store and shops, and distributions work.
   3. Deactivate both test businesses afterwards.

## If it must be undone

**Before any stationery business exists**, redeploying the previous version is safe. Do not run `migrate:rollback`. **After stationery businesses exist**, the previous code would refuse them as an unknown type. **Roll forward instead:** send the error to the developer.

## Test results (local, dev DB)

- **Backend:** `StationeryTypeTest` passed 7 of 7:
  - the plans are copied;
  - the wizard works with a store and shops, and as a single shop;
  - a second shop is refused, from both places;
  - stationery plans only;
  - retail screens open and vehicle screens are closed;
  - permissions and limits.

  Full suite: 1306 passed. The failures were the 9 known dev-database ones, plus one flaky vehicle test whose order of results varies. That test is now made order-independent and passes 4 times out of 4.
- **Frontend:** `npx vitest run` passed 103 files and 489 tests, and `npm run build` is clean.
