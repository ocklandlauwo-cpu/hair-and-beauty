# Deploy: product migration (import existing products and their stock)

For: the person deploying to Railway. Applies to Hair & Beauty, Wholesale & Retail and Stationery businesses.

## What changes

| Area | Change |
|---|---|
| Migration | None. No database change. |
| Products page | The first sub-tab is renamed **New Product** (the existing list and form). A new sub-tab, **Migration of Products**, appears for users who can add products, set prices and adjust stock (administrators). |
| Import from Excel | **Download sample file** gives an Excel sheet with these columns: *Product name, Category, Stock current Quantity, Purchasing price, Selling price (Wholesale), Selling price (Retail), Quantity Wholesale*. The filled sheet is read **in the browser**; the server receives only the rows. Columns are found by their heading, so the order and letter case don't matter. |
| Enter manually | The same fields as a table of lines, with **Add line**. |
| Check, then import | **Check** shows a preview line by line: *New*, *Skipped* or *Error* with the reason, plus warnings and the new categories, and writes nothing. **Import** saves all the new products in one go, or nothing. The rules: <br>• Empty stock quantity and prices are saved as **0**; a 0 selling price gets a warning. <br>• An empty or 0 **Quantity Wholesale** uses the business default, because 0 would sell every unit at the wholesale price. <br>• A **category** is matched by name, ignoring letter case, or created. <br>• A product name that **already exists** is skipped and listed; the existing product is not touched. A name twice in the sheet is an error. <br>• Stock quantities must be whole numbers, and numbers can't be negative (thousands commas are accepted). |
| Stock and cost | **Stock is in** picks the store or shop (no choice when there is only one place). Each quantity is added as an opening stock adjustment there, noted *Opening stock (product migration)*. The purchasing price becomes the product's cost: the latest cost, and the average cost for stationery. |
| Limits and permissions | The import must fit the plan's product limit. It needs *Add, edit and delete products*, *Set product prices* and *Adjust stock counts*. No new permission. |
| New library | `exceljs` 4.4.0, loaded only when the Migration tab is used. `npm audit` lists findings through it in `unzipper` (Zip Slip, which writes files outside a folder when extracting to disk) and `uuid` (a buffer check in v3/v5/v6). Neither can be reached here: the sheet is read and written in memory in the browser, and nothing is extracted to disk. |

## Steps

1. **Push.** No migration, so there is no database step beyond the usual backup.
2. **Smoke test** in a test business:
   1. **Products → Migration of Products → Download sample file.** Fill three rows in Excel: one with all fields, one with only a name and category, and one whose name already exists.
   2. **Choose Excel file**, choose **Stock is in**, then **Check**. You should see 2 *New* (one with a *selling price is 0* warning) and 1 *Skipped*.
   3. **Import.** Both products appear under **New Product**, the stock page shows their quantities at that place, and the existing product is unchanged.
   4. **Enter manually**, add one line, **Check**, then **Import**.

## If it must be undone

Redeploying the previous version is safe: nothing in the database changed. Imported products stay; edit or deactivate them as usual.

## Test results (local, dev DB)

- **Backend:** `ProductMigrationTest` passed 5 of 5. It covers:
  - the preview writes nothing;
  - empty numbers become 0, and an empty wholesale quantity becomes the default;
  - commas in numbers;
  - categories matched ignoring case, or created;
  - stock placed as an opening adjustment at the purchase price, with costs set;
  - an existing name skipped, without extra stock;
  - a name twice in the sheet refused, with nothing written;
  - empty names and categories, fractional quantities, non-numbers and negative numbers refused;
  - the three permissions, and the place required when there are several.

  The access matrix now includes the route: admin allowed; store keeper and seller refused. Full suite: 1,369 passed, and the only failures were the 9 known dev-database ones.
- **Frontend:**
  - `ProductMigration.test.tsx` passed 4 of 4. It covers a real round trip of the sample file through `exceljs`, headings in any order and case, a missing heading named, the manual flow (place required, preview with warnings and new categories, import), and an uploaded file with errors blocking the import.
  - `ProductsPage.test.tsx` passed 7 of 7, including the new sub-tabs and that Migration is hidden without the stock permission.
  - The sub-tabs are now proper tabs (`role="tab"`), so the **New Product** tab and the **New Product** add button are distinct for screen readers and tests.
  - `npx vitest run` passed 113 files and 546 tests, and `npm run build` is clean. `exceljs` is a separate chunk (937 kB, 271 kB gzipped), downloaded only when the Migration tab is used.
