# Import legacy sales (tbl_sell_products) into Hair & Beauty

For: the owner, running the import against the live Railway database from this computer.

## What it does

The command `sales:import-legacy` copies the old system's sales lines into Hair & Beauty as **sales history**.

| Rule | Value |
|---|---|
| Lines imported | Legacy `shop_id` 3, `seller_id` 4, 6 or 7, status `ON`, quantity above 0. In the file: **5,075 of 6,060** lines (27 May 2025 to 5 Jul 2026). |
| Shops | seller 4 → GOBA, seller 6 → MAWASILIANO, seller 7 → KEKO. Each name must match exactly one active shop (full name, or part of it: `GOBA` matches `SHOP GOBA`). |
| Products | Matched by name, ignoring upper/lower case and extra spaces. Unmatched lines are **skipped and listed**. |
| Price | Unit price = legacy cost + profit ÷ quantity, rounded to 2 decimals. Unit cost = legacy cost. Sale total = quantity × unit price. |
| Sales | One sale per legacy line, paid by **cash**, retail tier, dated with the legacy date. Recorded as sold by the shop's only active seller, otherwise the first active admin. |
| Stock | **Not changed.** No stock movement is written. |
| Existing sales | **Not deleted.** Nothing existing is changed. |
| Run twice | Refused. A finished import is recorded in the business settings. |

**Imported sales cannot be removed later.** Sale lines are protected from deletion by the database. A wrong import could only be hidden by reverting each sale. So always read the dry-run report before adding `--commit`.

## Steps

1. **Back up** the database, as in Step 1 of the V1 runbook.
2. **Get the connection details** from Railway:
   - Postgres service → Variables → `DATABASE_PUBLIC_URL`. The part after `@` is `<host>:<port>/<database>`.
   - Backend service → Variables → `DB_USERNAME` and `DB_PASSWORD` (the app user).

   The details in `.ReadMe` were refused on 17 Dec 2026, so take fresh ones.
3. **Dry run** (Git Bash, from the `backend` folder). This writes nothing:

   ```bash
   export DB_HOST='<host>' DB_PORT='<port>' DB_DATABASE='<database>' DB_USERNAME='<app user>' DB_PASSWORD='<app password>'
   /c/Laragon/bin/php/php-8.4.12-nts-Win32-vs17-x64/php.exe artisan sales:import-legacy \
     --business=hair-beauty \
     --file="../Documentations/tbl_sell_products.sql" \
     --items-file="../Documentations/sonestat_smartdatabase.sql" \
     --legacy-shop=3 --map="4=GOBA" --map="6=MAWASILIANO" --map="7=KEKO"
   ```

   Check the report:
   - **Shops:** each legacy seller shows the right shop, and the right "Recorded as sold by" person.
   - **Lines to import** and **Revenue** per shop look right.
   - **Unmatched items:** rename products in the app (or note which ones to drop), then run the dry run again until the list is what you accept.

   If a shop name stops the run ("matches 0 active shops"), use the shop's name as the report lists it, for example `--map="4=SHOP GOBA"`.
4. **Import:** run the same command with `--commit` added. Expected: `Imported N sales for Hair & Beauty Intelligence. Stock was not changed.`
5. **Clear the variables** so later commands use the local database again:

   ```bash
   unset DB_HOST DB_PORT DB_DATABASE DB_USERNAME DB_PASSWORD
   ```

6. **Check in the app:** Report → Product Sale Rate, from 27 May 2025 to 5 Jul 2026, shows the imported sales per shop. Current stock on the Stock page is unchanged.

## Test results (local)

- `ImportLegacySalesTest` passed 4 of 4: dry run writes nothing; the import sets prices, shops and sellers; no stock movement; a second run is refused; an unknown shop stops the run before any write.
- A dry run of the real file on the local database read all 6,060 lines and kept 5,075, matching a separate count.
