# Products Sold by Measure Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Let a business sell some products by kg, litre or metre in any amount (up to 3 decimals), while piece products and Hair & Beauty behave exactly as today.

**Architecture:** Quantity columns become exact `numeric(12,3)`; a new `products.measure` decides whether decimals are allowed. One shared validation rule enforces "whole for piece, ≤ 3 decimals for measures". PHP quantity math moves to bcmath strings. The API returns quantities as Postgres gives them (numeric strings such as `"3.000"`); the frontend parses and formats them through one helper module.

**Tech Stack:** Laravel 11 / PHP 8.4 (Pest), PostgreSQL with RLS, React + TypeScript + TanStack Query (Vitest).

**Spec:** [docs/superpowers/specs/2026-12-08-measured-products-design.md](../specs/2026-12-08-measured-products-design.md)

## Global Constraints

- PHP: always `/c/Laragon/bin/php/php-8.4.12-nts-Win32-vs17-x64/php.exe` (bare `php` is 7.4). Never run `migrate:fresh`, `migrate:refresh` or `db:seed` on the dev DB.
- Backend suite baseline: 9 known failures from dev-DB data (DashboardSaloonTest, PurchasingTest, SaloonCenterRlsTest ×2, SendReportCommandTest ×2, ReferenceTablesTest, UatSeederTest, UserModelTest). Anything else failing is a regression.
- Measures: exactly `piece`, `kg`, `litre`, `metre`; default `piece`. Display suffixes: none for piece, `kg`, `L`, `m`.
- Quantity type everywhere: `numeric(12,3)`. Never PHP floats for quantity or money math; bcmath strings (scale 3 for quantities, money rounded half-up to 2).
- Module key: `measured_products` (label "Products sold by measure"). Not switched on for business 1.
- New/changed tenant tables keep `business_id` + `business_isolation`; `TenantSchemaGuardTest` must pass.
- Error code for a refused measure change: `measure_locked` (HTTP 422).
- Portion buttons: `⅛ ¼ ½ 1` → 0.125, 0.25, 0.5, 1.
- Sanity prompt copy: `Sell {qty} {suffix}? The shop has {stock} {suffix}.`
- Measure-change confirmation copy: `Existing quantities of this product will be read as {suffix}.`
- Commits end with `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`. Do not push (pushing `feature/multi-tenant-foundation` deploys production).

## Review Focus

1. **Hair & Beauty quantities shown as `3.000`.** Every place the UI renders a quantity must go through `formatQty`; a piece quantity must render `3`, not `3.000`. (Test: Task 7 `formatQty` cases + Task 9 render test on StockPage.)
2. **Stock that never reaches zero.** 10 kg sold as ½ + ¼ + ⅛ + 9.125 must leave exactly `0.000` in `v_current_stock`. (Test: Task 1 schema test and Task 4 sale test.)
3. **A decimal sneaking into a piece product** through a request that was missed (e.g. purchase correction, distribution confirm, stock adjust, saloon sale). (Test: Task 3 dataset test hits every endpoint with `1.5` on a piece product.)
4. **Wholesale tier with a decimal quantity** — 11.999 kg vs threshold 12 must stay retail; 12.000 must be wholesale, in PHP and in the POS preview. (Tests: Task 4, Task 8.)
5. **Switching kg → piece after a fractional sale** must be refused even if current stock happens to be whole (history has 0.5). (Test: Task 2.)

---

### Task 1: Schema — measure column, decimal quantities, views, module key

**Files:**
- Create: `backend/database/migrations/2026_12_08_090000_measured_products_schema.php`
- Modify: `backend/app/Models/Business.php:12` (append `'measured_products'` to `MODULES`)
- Modify: `backend/app/Models/Product.php` (fillable `measure`; casts `wholesale_threshold => 'decimal:3'`)
- Modify: `backend/tests/Feature/Plans/ModulesSchemaTest.php`, `backend/tests/Feature/Plans/EntitlementsTest.php:100,293` (business 1 modules = `MODULES` without `measured_products`)
- Test: `backend/tests/Feature/Schema/MeasuredProductsSchemaTest.php`

**Interfaces:**
- Produces: `products.measure` (`piece|kg|litre|metre`), all quantity columns `numeric(12,3)`, `v_current_stock.measure`, `v_current_stock.current_stock numeric`, `fn_get_stock(bigint,bigint) RETURNS numeric`, `Business::MODULES` containing `measured_products`.

- [ ] **Step 1: Write the failing test** `MeasuredProductsSchemaTest.php`:
  - `it('stores quantities as numeric(12,3)')`: for each of `purchase_items.quantity`, `stock_movements.quantity`, `distribution_items.quantity_sent`, `distribution_items.quantity_received`, `sale_items.quantity`, `saloon_sales.product_quantity`, `products.wholesale_threshold` → `information_schema.columns` gives `data_type = 'numeric'`, `numeric_precision = 12`, `numeric_scale = 3`.
  - `it('defaults products to piece and rejects unknown measures')`: insert a product without `measure` → `piece`; insert with `'gram'` → `QueryException`.
  - `it('sums fractional movements to exactly zero')`: product `measure='kg'`, movements `+10`, `-0.5`, `-0.25`, `-0.125`, `-9.125` at one location → `v_current_stock.current_stock` is `'0.000'` and `fn_get_stock(...)` is `'0.000'`; `v_current_stock.measure` is `'kg'`.
  - `it('keeps the views security_invoker')`: `pg_class.reloptions` for the three views contains `security_invoker=true`.
  - `it('does not switch measured_products on for business 1')`.
- [ ] **Step 2: Run** `php artisan test tests/Feature/Schema/MeasuredProductsSchemaTest.php` → FAIL (column/measure missing).
- [ ] **Step 3: Write the migration** (connection `pgsql_owner`, one transaction). Read the live definitions with `pg_get_viewdef` before writing, and recreate `v_current_stock`, `v_expiry_alerts`, `v_low_stock_alerts` identical except: `current_stock` = `COALESCE(SUM(sm.quantity), 0)::numeric(12,3)` and `v_current_stock` adds `p.measure` (select list + GROUP BY). Order: drop the 3 views and `fn_get_stock` → add `products.measure varchar(10) NOT NULL DEFAULT 'piece'` + CHECK `products_measure_check` → `ALTER COLUMN ... TYPE numeric(12,3)` on the 7 columns → recreate function (`RETURNS numeric`) and views `WITH (security_invoker = true)`. `down()`: refuse with `RuntimeException('Cannot restore integer quantities: <table.column> has decimal values.')` if any of the 7 columns has `value <> trunc(value)`; otherwise reverse (views/function back to `::INTEGER`, drop `measure`). Re-grant whatever the old views had (check `information_schema.role_table_grants` for `v_current_stock` before dropping and replay them).
- [ ] **Step 4: Update `Business::MODULES`, `Product`, and the two module tests.**
- [ ] **Step 5: Run** the new test, `tests/Feature/Plans`, `tests/Feature/Tenancy`, `tests/Feature/Schema` → PASS (except baseline `ReferenceTablesTest`).
- [ ] **Step 6: Commit** `feat(schema): decimal quantities and product measure`.

### Task 2: Product measure in the API (create, update, change rules)

**Files:**
- Modify: `backend/app/Models/Product.php` (add methods), `backend/app/Http/Requests/Api/V1/StoreProductRequest.php`, `UpdateProductRequest.php`, `backend/app/Http/Controllers/Api/V1/ProductController.php` (`update`)
- Test: `backend/tests/Feature/Api/ProductMeasureTest.php`

**Interfaces:**
- Consumes: Task 1 schema.
- Produces: `Product::MEASURES = ['piece','kg','litre','metre']`; `Product::isMeasured(): bool` (measure ≠ piece); `Product::hasFractionalHistory(): bool` (any row in stock_movements, purchase_items, distribution_items (sent or received), sale_items, saloon_sales.product_quantity for this product with `x <> trunc(x)`); product JSON includes `measure`.

- [ ] **Step 1: Write failing tests** in `ProductMeasureTest.php` (use a business with `measured_products` on — set `businesses.modules` like `PaymentMethodsTest.php:26` does — unless the test says otherwise):
  - `it('creates a kg product with a decimal wholesale threshold')`: POST `measure: 'kg', wholesale_threshold: 2.5` → 201, `data.measure` `kg`.
  - `it('refuses a measure when the module is off')`: business 1 (module off), POST `measure: 'kg'` → 422 on `measure`; POST `measure: 'piece'` → 201.
  - `it('refuses a decimal threshold on a piece product')`: `wholesale_threshold: 2.5`, measure piece → 422.
  - `it('switches piece to kg even with stock history')`: piece product with a `+10` movement → PATCH `measure: 'kg'` → 200.
  - `it('switches kg back to piece while all quantities are whole')`: kg product with `+10` → PATCH `piece` → 200.
  - `it('refuses kg to piece after a fractional sale even when stock is whole')`: kg product, movements `+10`, `-0.5`, `+0.5` → PATCH `piece` → 422, `code` = `measure_locked`.
- [ ] **Step 2: Run** → FAIL.
- [ ] **Step 3: Implement.** Requests: `measure` → `['sometimes', Rule::in(Product::MEASURES)]`, and when the value ≠ piece **and differs from the product's current measure** require `Entitlements::forUser($this->user())?->hasModule('measured_products')` (so a kg product keeps saving after the module is switched off — add `it('keeps editing a kg product after the module is switched off')` → PATCH name with `measure: 'kg'` unchanged → 200) (fail message "Products sold by measure are not switched on for this business."). `wholesale_threshold` → `['nullable','numeric','gt:0', new Quantity(fn () => <measure from input or the bound product>)]` (rule from Task 3; if you do Task 2 first, use `decimal:0,3` + integer check inline and swap to `Quantity` in Task 3). `ProductController::update`: if measure changes to `piece` and `$product->hasFractionalHistory()` → `response()->json(['message' => 'This product has quantities with decimals, so it cannot go back to pieces.', 'code' => 'measure_locked'], 422)`.
- [ ] **Step 4: Run** the test + `tests/Feature/Api/ProductsTest*` → PASS.
- [ ] **Step 5: Commit** `feat(products): measure field with change rules`.

### Task 3: One quantity rule on every endpoint

**Files:**
- Create: `backend/app/Rules/Quantity.php`
- Modify: `StorePurchaseRequest.php:51`, `Purchases/StorePurchaseItemRequest.php:15`, `Purchases/UpdatePurchaseItemRequest.php:10`, `Purchases/PurchaseCorrectionRequest.php:27`, `StoreDistributionRequest.php:30`, `ConfirmDistributionRequest.php:22`, `StoreSaleRequest.php:27`, `StoreSaloonSaleRequest.php:27`, `StockController.php:140` (all under `backend/app/Http/Requests/Api/V1/` except the controller)
- Test: `backend/tests/Feature/Api/QuantityRuleTest.php`, `backend/tests/Unit/QuantityRuleTest.php`

**Interfaces:**
- Produces: `final class Quantity implements ValidationRule` — `__construct(\Closure|string|null $measure, bool $allowZero = false)`; the closure receives `(string $attribute)` and returns the product's measure (`'piece'` if the product is unknown — the `exists` rule reports that). Passes when the value is numeric, `> 0` (or `>= 0` with `$allowZero`), has at most 3 decimals, and is whole when measure is `piece`. Messages: `"{$name}: whole numbers only."` / `"{$name}: up to 3 decimals."` where `$name` is the product name when known.
- Helper: `Quantity::forItems(string $productIdKey = 'product_id')` builds the closure that maps `items.3.quantity` → `items.3.product_id` → measure (one query for all product ids, memoised per request). Distribution confirm maps `distribution_item_id` → its product.

- [ ] **Step 1: Unit tests**: `'1.5'` piece fails, `'1'`/`'1.000'` piece passes, `'0.125'` kg passes, `'0.1234'` kg fails, `'0'` fails unless `allowZero`, `'-1'` fails, `'abc'` fails.
- [ ] **Step 2: Feature test** `it('refuses 1.5 of a piece product on every endpoint')` with a Pest dataset over: create purchase, add purchase line, edit purchase line, purchase correction allocations, create distribution, confirm distribution (`1.5` received), stock adjust `new_quantity`, sale, saloon sale `product_quantity` → each 422 naming the field. Second dataset `it('accepts 0.125 of a kg product on every endpoint')` → each 2xx (module on).
- [ ] **Step 3: Run** → FAIL.
- [ ] **Step 4: Implement** the rule and replace `'integer', 'min:1'` / `'integer', 'min:0'` with `'numeric'` + `new Quantity(...)` (allowZero for distribution confirm and stock adjust).
- [ ] **Step 5: Run** both tests → PASS. (Some endpoints will still 500 on decimals until Tasks 4–6; mark those dataset rows `->skip('Task N')` and un-skip in that task.)
- [ ] **Step 6: Commit** `feat(validation): shared quantity rule`.

### Task 4: Sales and pricing with decimal quantities

**Files:**
- Modify: `backend/app/Models/Product.php` (`priceTierFor`, `priceFor`), `backend/app/Http/Controllers/Api/V1/SaleController.php` (lines ~86, 142, 173–211), saloon sale controller (wherever `product_quantity` writes the `-qty` movement)
- Create: `backend/app/Support/Money.php`
- Test: `backend/tests/Feature/Api/MeasuredSalesTest.php`, `backend/tests/Unit/MoneyTest.php`

**Interfaces:**
- Produces: `Money::lineTotal(string $unitPrice, string $quantity): string` — `price × qty` rounded half-up to 2 decimals (bcmath at scale 5, then round). `Product::priceTierFor(string $quantity): string` and `priceFor(string $quantity): string` compare with `bccomp($quantity, (string) $this->wholesale_threshold, 3)`.

- [ ] **Step 1: Tests.** Unit: `lineTotal('3000.00','0.125') === '375.00'`, `lineTotal('333.33','0.333') === '111.00'` (110.998… rounds up), `lineTotal('10.00','3') === '30.00'`. Feature (module on, kg rice retail 3000, wholesale 2500, threshold 12, shop stock +10 kg): sell 0.5, 0.25, 0.125, 9.125 in four sales → each `data.total_amount` correct (`1500.00`, `750.00`, `375.00`, `27375.00`) and `v_current_stock` = `0.000`; sale of `11.999` → `price_tier` retail, `12` → wholesale; `quantity_sold` in the sales summary returns `'0.875'`-style decimals (no `(int)` cast). Existing `SalesTest` still passes (piece totals unchanged).
- [ ] **Step 2: Run** → FAIL.
- [ ] **Step 3: Implement**: use `Money::lineTotal` for every line total (replaces truncating `bcmul(...,2)`), pass quantities as strings, drop the `(int)` on `quantity_sold`, write the negative movement as `bcmul($qty, '-1', 3)`. Same for the saloon sale product movement.
- [ ] **Step 4: Run** new tests + `tests/Feature/Api/SalesTest.php`, `PermissionChecksTest.php` → PASS; un-skip Task 3 sale rows.
- [ ] **Step 5: Commit** `feat(sales): decimal quantities and half-up line totals`.

### Task 5: Purchases and purchase corrections

**Files:**
- Modify: `backend/app/Services/Purchases/PurchaseCorrection.php` (all `int $quantity|$remove|$removable` params, `(int)` casts at lines 109, 174, 278, 322, 370, 447, `@param`/`@return` shapes), `PurchaseCorrectionException.php:21`, `PurchaseCorrectionController.php:34`, `PurchaseController.php` (store: stock movement quantities, `total_amount` mapping)
- Test: `backend/tests/Feature/Purchases/MeasuredPurchaseCorrectionTest.php`

**Interfaces:**
- Produces: quantity parameters in `PurchaseCorrection` are `string` (numeric, scale 3); `insufficientStock(string $removable, string $required, ?int $productId)`. Comparisons via `bccomp(..., 3)`; sums via `bcadd(..., 3)`.

- [ ] **Step 1: Tests** (kg product, module on): purchase 10 kg at 2000 → store stock `10.000`; edit line to `7.5` with store allocation → stock `7.500`, audit `new.quantity` `'7.5'`/`'7.500'`; after selling 7 kg from a shop the removal of 2.5 raises `insufficient_stock_for_correction` with message "Only 0.5 of the 2.5 units are still in stock; the rest has been sold." (trim trailing zeros in the message); delete purchase with fractional allocations works. Existing `tests/Feature/Purchases` all pass.
- [ ] **Step 2: Run** → FAIL. **Step 3: Implement.** **Step 4: Run** `tests/Feature/Purchases` + new test → PASS; un-skip Task 3 purchase rows.
- [ ] **Step 5: Commit** `feat(purchases): decimal quantities in purchases and corrections`.

### Task 6: Distributions, stock adjust, forecasts, fastest products

**Files:**
- Modify: `DistributionController.php:115,141,180-186` (stock check + suggested movements), `StockController.php:144` (adjust), `PurchaseController.php:89-90` (forecast), `FastestProductsController.php:30,54`, `ConfirmDistributionRequest` consumers in DistributionController (received/sent difference movements)
- Test: `backend/tests/Feature/Api/MeasuredStockFlowsTest.php`

**Interfaces:**
- Consumes: `Quantity` rule (Task 3).
- Produces: suggested quantities (`suggested_qty`, `suggested_purchase_qty`, `projected_need`) are whole numbers rounded **up** (`CEIL`) for all measures; `units_sold` returned as numeric (no `::integer`).

- [ ] **Step 1: Tests** (kg product, store 10 kg): distribution of `2.75` to a shop → store `7.250`; confirm received `2.5` → shop `2.500` and the 0.25 difference handled exactly as piece products are today; distribution of `8` refused with the existing insufficient-stock 422 showing `have 7.25`; stock adjust shop to `1.125` → `1.125`; forecast with avg daily 0.3 kg over 30 days → `projected_need` `9` (8.999… → CEIL 9); suggested movement qty is whole; fastest products `units_sold` `'0.875'`. Existing `PurchaseForecastTest`, `SuggestedMovementsTest`, `FastestProductsTest`, distribution tests pass.
- [ ] **Step 2: Run** → FAIL. **Step 3: Implement** (replace `(int)` with numeric strings + `bccomp`; forecast/suggestion `ROUND(...)::integer` → `CEIL(...)::integer`; check that changing ROUND→CEIL keeps the existing forecast tests' expectations, update them only where the spec's round-up rule changes the value and note it in the commit). **Step 4: Run** → PASS; un-skip remaining Task 3 rows.
- [ ] **Step 5: Commit** `feat(stock): decimal quantities in distributions, adjust and forecasts`.

### Task 7: Frontend foundation — quantity helpers, types, module, product form

**Files:**
- Create: `frontend/src/lib/quantity.ts`, `frontend/src/lib/quantity.test.ts`
- Modify: `frontend/src/types/index.ts:21` (`BusinessModule` + `'measured_products'`; `Product.measure: Measure`; `wholesale_threshold: number | string`), `frontend/src/api/platform.ts:104` (`{ key: 'measured_products', label: 'Products sold by measure' }`), quantity fields in `frontend/src/api/{stock,purchases,sales,distributions,saloonSales,aiReports}.ts` → `Qty`, `frontend/src/pages/products/ProductFormPage.tsx`
- Test: `frontend/src/pages/products/ProductFormPage.test.tsx` (create if absent)

**Interfaces:**
- Produces (`lib/quantity.ts`):
  - `type Measure = 'piece' | 'kg' | 'litre' | 'metre'`; `type Qty = number | string`
  - `parseQty(v: Qty | null | undefined): number` (NaN-safe → 0)
  - `formatQty(v: Qty | null | undefined, measure?: Measure): string` — trims trailing zeros, thousands separators like `toLocaleString('en-US')`, suffix ` kg` / ` L` / ` m`, none for piece/undefined
  - `measureSuffix(m?: Measure): string`
  - `isValidQty(v: string, measure: Measure, allowZero?: boolean): boolean` (mirrors the server rule)
  - `PORTIONS = [{ label: '⅛', value: 0.125 }, { label: '¼', value: 0.25 }, { label: '½', value: 0.5 }, { label: '1', value: 1 }]`
  - `qtyInputProps(measure: Measure): { step: string; min: string; inputMode: 'numeric' | 'decimal' }` → piece `{step:'1',min:'1',inputMode:'numeric'}`, measured `{step:'0.001',min:'0.001',inputMode:'decimal'}`

- [ ] **Step 1: Tests** `quantity.test.ts`: `formatQty('3.000') === '3'`, `formatQty('1250.000') === '1,250'`, `formatQty('0.250','kg') === '0.25 kg'`, `formatQty('1.500','litre') === '1.5 L'`, `formatQty(2,'metre') === '2 m'`, `formatQty(null) === '0'`; `isValidQty('1.5','piece') === false`, `isValidQty('0.125','kg') === true`, `isValidQty('0.1234','kg') === false`, `isValidQty('0','kg') === false`, `isValidQty('0','kg',true) === true`. Product form tests: "Sold by" hidden when `hasModule('measured_products')` is false; shown otherwise; changing measure on a product with `has_stock_history` shows the confirmation copy and only submits after confirm; "Piece" option disabled with note when the API reports `has_fractional_history`.
- [ ] **Step 2: Run** `npx vitest run src/lib/quantity.test.ts src/pages/products` → FAIL.
- [ ] **Step 3: Implement.** Backend support needed by the form: add `has_stock_history` and `has_fractional_history` booleans to `ProductController::show` only (one `exists` query each) — include that in this task with a one-line assertion added to `ProductMeasureTest`.
- [ ] **Step 4: Run** vitest + `npx tsc --noEmit` → PASS / clean.
- [ ] **Step 5: Commit** `feat(frontend): quantity helpers and product measure field`.

### Task 8: POS — decimal quantities, portion buttons, sanity prompt

**Files:**
- Modify: `frontend/src/pages/sales/NewSalePage.tsx` (`LineItem.quantity`, `computeItem`, `updateQty`, quantity input ~225)
- Test: `frontend/src/pages/sales/NewSalePage.test.tsx` (create or extend)

**Interfaces:**
- Consumes: `PORTIONS`, `qtyInputProps`, `isValidQty`, `parseQty`, `formatQty`, `measureSuffix` (Task 7); `stockAtLocation` map (already in the page).

- [ ] **Step 1: Tests**: for a kg product, tapping `½` sets the line to 0.5 and the line total to `price × 0.5` rounded to 2 decimals; typing `0.125` keeps 0.125; `computeItem(kgProduct, 11.999)` → retail, `12` → wholesale; adding a line of `35` kg when the shop has `10` shows `Sell 35 kg? The shop has 10 kg.` and the line is only kept after confirming; piece products show no portion buttons and keep integer stepping; submit is disabled while any line fails `isValidQty`.
- [ ] **Step 2: Run** → FAIL. **Step 3: Implement** (quantity state per line as the typed string so `0.` and `0.1` can be typed; numeric value via `parseQty` for totals). **Step 4: Run** vitest + tsc → PASS.
- [ ] **Step 5: Commit** `feat(pos): sell by measure with portion buttons`.

### Task 9: Frontend sweep — every other quantity input and display

**Files (inputs):** `pages/purchases/NewPurchasePage.tsx:226`, `components/purchases/AddPurchaseLineDialog.tsx:48,91`, `EditPurchaseLineDialog.tsx:32-59,112`, `StockTakeBackStep.tsx:34` (drop `Math.floor` for measured products), `pages/distributions/CreateDistributionPage.tsx:88`, `ConfirmDistributionPage.tsx:84`, `pages/StockPage.tsx:94-160,307-324` (transfer + adjust), `pages/SaloonCenterPage.tsx:80,147` (replace `Number.isInteger` check with `isValidQty`).
**Files (display):** every render of `current_stock`, `quantity`, `quantity_sent`, `quantity_received`, `quantity_sold`, `units_sold`, `suggested_qty`, `suggested_purchase_qty`, `projected_need` — find them with `grep -rnE "current_stock|quantity(_sent|_received|_sold)?|units_sold|suggested_(purchase_)?qty|projected_need" frontend/src --include=*.tsx` (≈25 sites incl. `PurchaseCorrectionsHistory.tsx:55`, stock movement history, forecast and suggested-movement tabs, dashboard widgets).
- Test: extend `StockPage`/`PurchasesPage`/`DistributionsPage` tests.

**Interfaces:** Consumes Task 7 helpers. API rows need the product's measure: `v_current_stock` rows already carry `measure` (Task 1); for purchase lines, distribution items, sale items and movement history, add `measure` to the existing backend SELECTs/eager loads (`products.measure`) in this task.

- [ ] **Step 1: Tests**: StockPage renders a piece row with `current_stock: '3.000'` as `3` and a kg row `'2.500'` as `2.5 kg`; purchase line dialog accepts `7.5` for kg and rejects it for piece (inline error, no request); confirm-distribution accepts `2.5` received for kg; saloon center accepts `0.25` for a kg product.
- [ ] **Step 2: Run** → FAIL. **Step 3: Implement** (inputs via `qtyInputProps`/`isValidQty`; displays via `formatQty(value, row.measure)`; arithmetic via `parseQty`). **Step 4: Run** full `npx vitest run`, `npx tsc --noEmit`, `npm run build` → PASS / clean.
- [ ] **Step 5: Commit** `feat(frontend): measured quantities across purchases, distributions, stock and saloon`.

### Task 10: Verification and deploy notes

**Files:**
- Create: `ops/runbooks/2026-12-08-measured-products-deploy.md`
- Modify: `.superpowers/sdd/progress.md`

- [ ] **Step 1:** Full backend suite → only the 9 baseline failures. Full frontend `npx vitest run` + `npm run build` → clean.
- [ ] **Step 2:** Runbook, following `ops/runbooks/2026-12-02-roles-settings-deploy.md`: backup; push backend + frontend together (old frontend shows `3.000` against the new backend, so no split deploy); quiet window (the `stock_movements` rewrite locks it briefly); smoke tests — Hair & Beauty stock page and a sale look unchanged (no `.000`), Super Admin switches the module on for a test business, buy 10 kg rice, sell ½ + ¼ + ⅛ + 9.125 kg, stock shows `0 kg`; rollback = restore backup (down() refuses once decimals exist).
- [ ] **Step 3: Commit** `docs(ops): measured products deploy runbook`.
