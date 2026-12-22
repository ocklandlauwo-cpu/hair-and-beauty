# Deploy: stationery Phase 2, stage P2-5 (bulk and customer prices)

For: the person deploying to Railway. Spec: `docs/superpowers/specs/2026-12-18-stationery-phase2-design.md`, section P2-5. P2-4 must already be deployed. This completes stationery Phase 2.

## What changes

| Area | Change |
|---|---|
| Migration `2026_12_22_090000_stationery_price_tiers` | Two new tables. **service_price_tiers** holds a service's price from a quantity up. **customer_prices** holds a client's agreed price on a service, or on a product per single unit. Row-level security: every role reads (sellers sell at these prices), and only the admin base writes. Additive. One transaction, with a 10-second `lock_timeout`. |
| The price rule | A stationery sale or order line uses the **lowest** of: <br>• the normal price; <br>• the bulk tier the quantity reaches; <br>• the client's agreed price. A product's agreed price is per single unit, so a pack costs that × the pack size. <br>The rule is in one place on the server (`PriceBook`), used by **sales** and **customer orders**. The sale screen shows the same price, with a label: *bulk 100+* or *customer price*. A price typed by hand (with *Change the price on a sale*) still wins. Quoted orders keep their quoted prices. |
| Services → Edit | **Bulk prices**, e.g. 100+ at 150, 500+ at 120. Each quantity is 2 or more, listed once. The list shows the tiers next to the price. Needs *Manage services*. |
| Clients → Prices (stationery) | A client's **agreed prices**. Service prices need *Manage services*; product prices need *Set product prices*. A seller sees and sells at their own shop's clients' prices, but can't change them. |
| Other business types | Unchanged. The rule only applies to stationery businesses. |
| Permissions and Railway variables | None new. |

## Steps

1. **Back up** the database, as in Step 1 of the V1 runbook.
2. **Push**, then in the deploy logs look for `2026_12_22_090000_stationery_price_tiers ... DONE`.
3. **Verify (owner connection).** Expected: one row, then two tables with RLS on.

   ```sql
   SELECT migration FROM migrations WHERE migration = '2026_12_22_090000_stationery_price_tiers';
   SELECT tablename, rowsecurity FROM pg_tables WHERE tablename IN ('service_price_tiers', 'customer_prices');
   ```

4. **Smoke test** in a stationery test business with the Customers module and a client:
   1. **Services → Edit** *Print A4* (200): add bulk prices 100+ at 150 and 500+ at 120.
   2. **New sale:** 99 pages cost 19,800, and 100 pages cost 15,000 with *bulk 100+*.
   3. **Clients → Prices** for the client: *Print A4* at 130. On a new sale, choose that client: 50 pages cost 6,500 with *customer price*; 500 pages cost 60,000 because *bulk 500+* is lower.
   4. **Customer order** for that client: lines are quoted at the same prices.

## If it must be undone

Redeploying the previous version is safe: it ignores the new tables, and every line goes back to the normal price. Do not run `migrate:rollback` once prices are set; it would delete them.

## Test results (local, dev DB)

- **Backend:** `StationeryPricesTest` passed 5 of 5, and the stationery tests together passed 57 of 57. They cover:
  - the bulk tier reached (99, 100 and 600 pages);
  - a client's price on a service and on a product, single and pack, with the lower bulk tier winning;
  - changing and removing a client's price;
  - orders quoted at the same prices;
  - the permission for each kind of price;
  - a seller reading but not changing prices;
  - a product and a service in one price refused;
  - tiers replaced, and repeated or too-small quantities refused.

  Every existing sales test still passes: the shared sale code only applies these prices to stationery. The migration's down and up were run in a rolled-back transaction. Full suite: 1,363 passed, and the only failures were the 9 known dev-database ones.
- **Frontend:** `StationeryPrices.test.tsx` passed 5 of 5. It covers the price rule, a product at the client's price (single and pack), the sale screen re-pricing when the client is chosen and when the quantity reaches a tier, the service form's bulk prices, and the client prices dialog offering only what the role may price. `npx vitest run` passed 112 files and 540 tests, and `npm run build` is clean.
