# Deploy: suppliers (Settings) used on the purchase form

For: the person deploying to Railway. Applies to Hair & Beauty, Wholesale & Retail and Stationery businesses: every business that records purchases.

## What changes

| Area | Change |
|---|---|
| Migration `2026_12_19_090000_create_suppliers` | A new table **suppliers** (name, contact number, location, active), with one name per business whatever the letter case. Row-level security: every role reads it, and only the admin base writes. **purchases** gets an optional `supplier_id`. Purchases still keep `supplier_name`, now filled from the chosen supplier, so old purchases, the purchases list and the reports are unchanged. Additive. One transaction, with a 10-second `lock_timeout`. |
| Settings → Suppliers | List, add, edit and delete suppliers: **name of supplier**, **contact no.** and **location**. A supplier can be marked inactive. A supplier already used on purchases can't be deleted; the message says to deactivate it instead. |
| Record purchase | The **Supplier** field is now a dropdown of active suppliers. **Other (type a name)** keeps a one-off name, and **No supplier** is allowed as before. An inactive supplier is refused. |
| Permissions | New: **Add, edit and delete suppliers** (`suppliers.manage`, admin base; Purchases group). Administrators have it. Anyone who records purchases sees the dropdown. |

## Steps

1. **Back up** the database, as in Step 1 of the V1 runbook.
2. **Push**, then in the deploy logs look for `2026_12_19_090000_create_suppliers ... DONE`.
3. **Verify (owner connection).** Expected: one row, then `suppliers` with RLS on, then one column.

   ```sql
   SELECT migration FROM migrations WHERE migration = '2026_12_19_090000_create_suppliers';
   SELECT tablename, rowsecurity FROM pg_tables WHERE tablename = 'suppliers';
   SELECT column_name FROM information_schema.columns WHERE table_name = 'purchases' AND column_name = 'supplier_id';
   ```

4. **Smoke test** in a Hair & Beauty business:
   1. **Settings → Suppliers → Add supplier:** a name, contact number and location.
   2. **Purchases → New:** pick it under **Supplier** and record a purchase. The purchases list shows the supplier's name, and Suppliers shows *Purchases: 1*.
   3. **Delete** that supplier: it is refused, with *Deactivate it instead*. Edit it and untick **Active**: it no longer appears in the purchase dropdown.
   4. **Other (type a name)** still records a one-off name.

## One-off: turn the supplier names already typed on purchases into suppliers

The Hair & Beauty shop has supplier names typed on past purchases: *Wawa cosmetics*, *HAWA HAIR COLLECTION*, *Cosmetics point*, *My supplier*, and *Kwayu cosmetics*, which was also typed as *Daniel kwayu cosmetics*. The command `suppliers:from-purchases` turns them into suppliers and links those purchases:

- names are grouped ignoring letter case and extra spaces;
- `--merge` folds *Daniel kwayu cosmetics* into **Kwayu cosmetics**;
- each supplier takes the spelling used most often, or on a tie the one typed first;
- linked purchases show the supplier's name;
- only purchases without a supplier are touched, so running it again changes nothing.

It is a **dry run** unless `--commit` is given.

1. Find the business slug (owner connection):

   ```sql
   SELECT slug, name FROM businesses WHERE business_type = 'retail' ORDER BY id;
   ```

2. Run the dry run in the Railway shell, and check the table it prints (supplier, *new* or *existing*, typed as, purchases):

   ```bash
   php artisan suppliers:from-purchases --business=<slug> --merge="Daniel kwayu cosmetics=Kwayu cosmetics"
   ```

   If another spelling of a name shows up as its own supplier, add another `--merge="That spelling=Name to keep"`.

3. When the table is right, apply it:

   ```bash
   php artisan suppliers:from-purchases --business=<slug> --merge="Daniel kwayu cosmetics=Kwayu cosmetics" --commit
   ```

4. Check **Settings → Suppliers**: there are 5 suppliers, each with its purchase count. Add their contact numbers and locations there.

## If it must be undone

Redeploying the previous version is safe: it ignores the new table and column, and purchases keep their `supplier_name`. Do not run `migrate:rollback` once suppliers are in use: it would drop the table and the purchase links.

## Test results (local, dev DB)

- **Backend:** `SuppliersTest` passed 4 of 4. It covers:
  - add, list, edit and delete;
  - names unique whatever the letter case, and trimmed;
  - an invalid contact number refused;
  - the active-only list;
  - writes refused without `suppliers.manage`, while the list stays open to a seller;
  - a purchase from a supplier keeps its name, and a typed name still works;
  - a used supplier can't be deleted, and an inactive one can't be picked;
  - another business's supplier is not visible.

  The access matrix now includes the supplier routes: everyone reads, only the admin writes. The migration's down and up were run in a rolled-back transaction.
- **Command:** `SuppliersFromPurchasesTest` passed 2 of 2. With the shop's names, including other letter cases and spaces, it produces 5 suppliers and links 8 purchases, with *Kwayu* merged (3 purchases). The dry run writes nothing, a second run changes nothing, an existing supplier is reused, and a merge with no matching purchases is reported.

  Full backend suite: 1,350 passed, and the only failures were the 9 known dev-database ones. That run was before the command was added; the supplier tests, including the command's, passed 6 of 6 afterwards.
- **Frontend:** `Suppliers.test.tsx` passed 6 of 6. It covers the list and adding with validation, editing and the refused delete, the purchase dropdown sending the supplier, *Other* sending a typed name, and the Settings link only for `suppliers.manage`. `npx vitest run` passed 110 files and 530 tests, and `npm run build` is clean.
