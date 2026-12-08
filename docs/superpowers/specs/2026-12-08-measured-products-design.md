# Project 5 — Products sold by measure (kg, litre, metre)

**Date:** 2026-12-08 · **Status:** awaiting approval · **Platform spec:** [2026-11-26-multi-tenant-saas-design.md](2026-11-26-multi-tenant-saas-design.md) (Part A, sub-project 5)

## Intent

The platform spec listed sub-project 5 as "units of measure: buy in cartons, sell in pieces". The owner changed it: **pieces stay as they are; no cartons.** Instead, some products are bought and sold by **measure**. Example: a shop buys 10 kg of rice and sells ½ kg, ¼ kg, ⅛ kg, 1 kg or any other amount, and the stock goes down until the 10 kg are gone. Only some products work this way; everything else stays in whole pieces.

Target businesses are the shelf-based wholesale/retail tenants (supermarkets, hardware, pharmacy). Hair & Beauty (business 1) must see no change.

## Goals

- A product has a **measure**: `piece` (default, exactly today's behaviour), `kg`, `litre` or `metre`.
- Measured products accept **any positive quantity with up to 3 decimals** (0.125 kg exact) in purchases, distributions (sent and received), stock adjustments, sales and saloon product use. Piece products still accept only whole numbers, checked on the server.
- Prices, unit costs and the wholesale threshold of a measured product are **per measure unit** (per kg). Line total = price × quantity, rounded to 2 decimals.
- **POS (owner decision):** any amount can be typed, with **portion buttons ⅛, ¼, ½, 1** that set the line quantity for measured products.
- Stock, stock value, low-stock alerts, forecasts, suggested movements, movement history, reports and exports work for measured products and show quantities like `0.25 kg`, `10 kg`.
- Existing data is unchanged: every current quantity is a whole number and keeps its value.

## Non-goals

- Cartons, packs or any conversion between two units of the same product.
- Scale/hardware integration, barcode scanning (deferred platform-wide).
- Grams/millilitres as separate measures (0.125 kg covers it).
- Redesigning reports that add quantities across different products (e.g. "units sold" totals): they keep summing raw numbers.
- Adding a stock check to sales. Today a sale does not check stock (a shop can go negative); that stays as is.

## Anti-goals

- Any change in what Hair & Beauty sees or any change to its existing quantities.
- A rounding error that makes stock never reach exactly 0 (e.g. 0.333… left over). Quantities are stored as exact decimals, never floats.
- Any new path across businesses (every new or changed table keeps `business_id` + `business_isolation`; TenantSchemaGuardTest must pass).

## Approaches considered

| | Approach | Trade-off | Result |
|---|---|---|---|
| **A** | Change quantity columns to exact decimals `numeric(12,3)`; per-product measure decides whether decimals are allowed | One stock ledger, every report keeps working; costs a one-time migration that rebuilds the stock views and a pass over every screen that parses quantities as integers | **Chosen by owner** |
| B | Keep integers, store kg products in grams | No column change, but every screen, report, threshold and price must convert; one missed spot shows "10000" rice or per-gram prices | Rejected |
| C | Separate "loose goods" stock and sales | Duplicates purchases/POS/distributions/reports; rice missing from normal stock and profit | Rejected |

## Design

### Feature switch

- New per-business module **`measured_products`** in `Business::MODULES`, switched on by the Super Admin like the others. Off for Hair & Beauty. *(Claude's call: available on every plan; the Super Admin decides per business.)*
- When off: the product form has no measure field; all products are `piece`. If it is switched off after measured products exist, those products **keep working** with decimals everywhere (data must stay correct); only creating new measured products or changing a measure is blocked. *(Claude's call.)*

### Data

One migration on the owner connection, in a transaction:

- `products.measure varchar(10) NOT NULL DEFAULT 'piece'` with CHECK `measure IN ('piece','kg','litre','metre')`. The existing free-text `products.unit` label stays as is and is not used for logic.
- `products.wholesale_threshold` → `numeric(12,3)`.
- To `numeric(12,3)`: `purchase_items.quantity`, `stock_movements.quantity`, `distribution_items.quantity_sent`, `distribution_items.quantity_received`, `sale_items.quantity`, `saloon_sales.product_quantity`. (`saloon_tools.quantity` is tools, not products: unchanged.)
- Drop and recreate `v_low_stock_alerts`, `v_expiry_alerts`, `v_current_stock` around the type change, identical to their current definitions except `current_stock` becomes `numeric(12,3)` (no `::INTEGER`) and `v_current_stock` also exposes `p.measure`. Keep `security_invoker = true`. Read the current definitions from the database, not only from the old migration, in case a later migration changed them.
- `fn_get_stock` returns `numeric` instead of `INTEGER`.
- Existing triggers (immutability on `stock_movements` and `sale_items`, latest-cost) are kept; check that none of them casts quantity to integer. `ALTER COLUMN TYPE` does not fire row triggers.
- JSON stored in `purchase_adjustments.old/new` may now contain decimal quantities; no schema change.
- `down()` restores the integer types only when every value is whole, else refuses with a clear message.

**Measure changes (owner decision):**
- **piece → kg/litre/metre is allowed at any time**, also for products with stock history. Every existing quantity is whole, so 10 pieces reads as 10 kg and nothing is lost. The product form asks for confirmation first: "Existing quantities of this product will be read as kg." Switching between two measures (kg ↔ litre etc.) follows the same rule.
- **measure → piece** is allowed only while every quantity of that product (stock movements, purchase lines, distribution lines, sale lines, saloon product use) is a whole number; otherwise the API refuses (`422`, code `measure_locked`) and the form explains why.
- Changing the measure needs the existing product-edit permission and the `measured_products` module on.

### Validation (server)

One shared rule: a quantity is valid if it is > 0, has at most 3 decimals, and is whole when the product's measure is `piece`. Applied to: `StorePurchaseRequest`, `StorePurchaseItemRequest`, `UpdatePurchaseItemRequest`, `PurchaseCorrectionRequest`, `StoreDistributionRequest`, `ConfirmDistributionRequest` (≥ 0), `StockController` adjustment `new_quantity` (≥ 0), `StoreSaleRequest`, `StoreSaloonSaleRequest`. Error message names the product and says "whole numbers only" or "up to 3 decimals". Wholesale threshold: whole for piece products, up to 3 decimals for measured.

### Arithmetic

- All quantity math in PHP uses **strings + bcmath** (scale 3 for quantities, 2 for money), never floats. Replace `int` type hints and `(int)` casts on quantities/stock (e.g. `PurchaseCorrection`, `PurchaseCorrectionException::insufficientStock`, `DistributionController` stock check) with numeric strings.
- Wholesale tier (`Product::priceTierFor` / `priceFor`) compares the decimal quantity to the decimal threshold.
- Money is **rounded half-up** to 2 decimals (e.g. `round(price × qty, 2)` via bcmath with an extra digit), not truncated: `SaleController` uses `bcmul(..., 2)` today, which cuts decimals off; fix it for all line totals. *(Claude's call.)*
- The column default `wholesale_threshold = 12` stays; for a measured product the admin sets it in kg/L/m like any other value. *(Claude's call.)*
- Purchase forecast and suggested movement: suggested quantities are rounded **up to a whole unit** for every measure (you buy whole kg / bags). *(Claude's call.)*

### API output

PostgreSQL returns `numeric` as strings (`"3.000"`). The API should send quantities in a consistent form the frontend parses once. *(Left to the builder: either cast in the API to a trimmed number, or send strings and parse in the frontend; pick one and use it everywhere. Existing tests that assert integer quantities will need updating either way.)*

### Frontend

- **Product form:** "Sold by" select (Piece / Kilogram / Litre / Metre), shown only when the module is on; a confirmation dialog when changing the measure of a product with stock history; "Piece" disabled with a short note when the product has decimal quantities.
- **Shared helpers:** `parseQty`, `formatQty(value, measure)` → `3`, `0.25 kg`, `1.5 L`, `2 m` (trailing zeros trimmed; pieces show no suffix, as today). Replace the integer parsing in the ~7 screens that use `parseInt`/whole-number steps for quantities.
- **POS (SalesPage):** for a measured product the quantity input accepts decimals (`inputmode="decimal"`, step 0.001) and shows buttons **⅛ ¼ ½ 1** that set the quantity. A new line starts at 1, as today. The measure suffix (`kg`, `L`, `m`) is shown next to quantities; the free-text `unit` label keeps appearing only where it appears today. *(Claude's calls.)* **Sanity check (Claude's call):** if a measured line's quantity is more than the shop's current stock of that product, ask "Sell 35 kg? The shop has 10 kg." before adding it — this catches "35" typed for "0.35" without blocking sales.
- Purchases, purchase corrections, distributions (send/confirm), stock adjustment, stock page, movement history, saloon product use, forecast, suggested movement, receipts, Excel/PDF exports: show and accept quantities with `formatQty`/decimal inputs for measured products.

### Deploy

- Railway deploys from `feature/multi-tenant-foundation`; the migration runs automatically. `stock_movements` is rewritten by the type change (short lock); do it in the usual planned window.
- Follow the earlier runbook pattern (ops/runbooks/): backup first, then backend, then frontend; the old frontend must keep working against the new backend for the minutes in between (it will receive decimal-formatted quantities — verify the chosen API output format does not break it, or deploy both together).
- Smoke test: Hair & Beauty stock page and a sale unchanged; on a test business with the module on, buy 10 kg rice, sell ½ + ¼ + ⅛ + 9.125 kg, stock reaches exactly 0.

## Left to the builder

- API number format (above).
- Exact list of screens/queries to touch (search for `parseInt`, `::int`, `::INTEGER`, `(int)` near quantities).
- Test layout; must include: whole-number rule for piece products, decimal rule for measured, measure-change rules (piece→kg with history allowed, kg→piece refused once decimals exist), stock reaching exactly 0 after fractional sales, wholesale tier with decimal threshold, views returning decimals, tenant guard.
