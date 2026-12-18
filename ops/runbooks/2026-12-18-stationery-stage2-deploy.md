# Deploy: stationery stage 2 (packs and weighted average cost)

For: the person deploying to Railway. Spec: `docs/superpowers/specs/2026-12-18-stationery-business-design.md`. Stage 1 must already be deployed.

## What changes

| Area | Change |
|---|---|
| Migration `2026_12_18_110000_stationery_packs_and_average_cost` | Adds these product columns: `pack_name`, `pack_size`, `pack_price`, `brand`, `specification`, `size`, `usage` (default `both`) and `avg_cost`. It also adds two checks: a pack's name, size and price are set together, and `pack_size` is at least 2. It sets `avg_cost = latest_cost` on every existing product. It then adds the trigger `trg_update_avg_cost` on `purchase_items`, which keeps the weighted average cost for **stationery businesses only**. Additive. One transaction, with a 10-second `lock_timeout`. |
| Product form (stationery only) | A **Stationery details** box: brand, size, specification, **Used for** (selling / services / both), and an optional **pack**: name, units per pack and pack price, e.g. a ream of 500 sheets at 12,000. The pack price must divide into a whole-cent price per unit; if it does not, the error suggests the nearest exact prices. Stock is always kept in single units. |
| Purchases (stationery) | A product with a pack gets **Buy by: Single / Pack**. Buying 2 reams at 10,000 adds 1,000 sheets at 20 each. |
| Sales (stationery) | A product with a pack gets **Sell by: Single / Pack**. A pack sells at the pack price (never the wholesale tier), and the stock taken is packs × size. A changed price is per pack and needs the usual price-override permission. |
| Profit (stationery) | The cost of a sale is the weighted average cost, or the last cost while no average exists yet. Retail, Wholesale & Retail and Vehicle businesses are unchanged: they still use the last cost, and the trigger skips them. |
| Permissions and Railway variables | None new. |

**Known limit:** a pack cost that does not divide evenly is stored per unit to 2 decimals. For example, 10,000 for 3 units is stored as 3,333.33 each, so the purchase total shows 9,999.99.

## Steps

1. **Back up** the database, as in Step 1 of the V1 runbook.
2. **Push**, then in the deploy logs look for `2026_12_18_110000_stationery_packs_and_average_cost ... DONE`.
3. **Verify (owner connection).** Expected: one row, then one trigger, then 0.

   ```sql
   SELECT migration FROM migrations WHERE migration = '2026_12_18_110000_stationery_packs_and_average_cost';
   SELECT tgname FROM pg_trigger WHERE tgname = 'trg_update_avg_cost';
   SELECT count(*) FROM products WHERE avg_cost <> latest_cost;
   ```

4. **Smoke test** in a stationery test business:
   1. Create **A4 Paper**: retail price 25, pack **Ream**, 500 units, pack price 12,000.
   2. **Purchase:** 2 reams at 10,000 each. Stock shows 1,000.
   3. **Sale:** 1 ream plus 10 single sheets. The total is 12,250, and stock goes down to 490.
   4. Open a **Hair & Beauty** or **Wholesale & Retail** product form: it has no stationery box.

## If it must be undone

Redeploying the previous version is safe: it ignores the new columns, and the trigger only touches stationery products. Do not run `migrate:rollback` after packs have been used, because that would delete the pack data. Roll forward instead.

## Test results (local, dev DB)

- **Backend:** `StationeryPacksTest` passed 6 of 6, and the stationery tests together passed 13 of 13. They cover:
  - the pack fields and the exact-price rule;
  - stationery fields refused for retail;
  - buying in packs, with the weighted average going from 25 to 27;
  - selling a mix of packs and singles;
  - a pack sale refused for a product without a pack;
  - a pack changed or removed only as a whole (name, size and price together).

  All pack fields count as price fields, so changing them needs `products.set_prices`.

  Full suite: 1312 passed, and the failures were only the 9 known dev-database ones.
- **Frontend:** `StationeryPacks.test.tsx` passed 6 of 6 (product form, purchase by pack, sale by pack). `npx vitest run` passed 104 files and 495 tests, and `npm run build` is clean.
