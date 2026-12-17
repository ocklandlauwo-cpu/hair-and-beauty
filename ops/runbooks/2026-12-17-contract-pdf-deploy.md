# Deploy: vehicle contract PDF and signed copy

For: the person deploying to Railway.

## What changes

| Area | Change |
|---|---|
| Migration `2026_12_17_110000_agreement_documents` | `fleet_documents` may belong to a rental agreement: owner type `agreement`, kind `signed_contract`. Only the two checks change; existing rows already meet them. One transaction with a 10-second `lock_timeout`. |
| Contract PDF | **Contract PDF** button on each rent agreement: an A4 PDF with Swahili and English headings, holding the business, the driver, the driver's guarantors, the vehicle, the agreement and its current rent (rent-to-own amounts too), the business's own terms, and signature lines for owner, driver, guarantor and two witnesses. Needs `rent.view` **and** `fleet.view` (it shows driver IDs, addresses and guarantors). |
| Contract terms | **Business Settings → Contract terms** (vehicle businesses, `settings.manage`): the business writes its terms in Kiswahili and English, up to 10,000 characters each. **The system writes no legal text**; without terms, the PDF says none were written. |
| Signed copy | **Signed contract** panel on the agreement: upload the scanned or photographed signed contract (PDF, JPG, PNG, WebP, up to 5 MB) into the private fleet documents. Upload and delete need `rent.manage`; viewing needs `fleet.view` **and** `rent.view`. |
| Permissions and Railway variables | None new. |

## Steps

1. **Back up** the database, as in Step 1 of the V1 runbook.
2. **Push:**

   ```bash
   git fetch origin
   git status -sb   # ahead N, NOT "ahead N, behind M"
   git push origin feature/multi-tenant-foundation
   ```

   In the deploy logs, look for `2026_12_17_110000_agreement_documents ... DONE`.
3. **Verify (owner connection).** Expected: one row; then the check lists `agreement` and `signed_contract`.

   ```sql
   SELECT migration FROM migrations WHERE migration = '2026_12_17_110000_agreement_documents';
   SELECT pg_get_constraintdef(oid) FROM pg_constraint WHERE conname IN ('fleet_documents_owner_type_check', 'fleet_documents_kind_check');
   ```

4. **Smoke test** in the test business `ZZ Test Fleet`:
   1. **Business Settings → Contract terms:** write a line in each language and save.
   2. Open a rent agreement, click **Contract PDF**: the PDF opens with the driver, guarantor, vehicle, rent and your two lines of terms.
   3. In **Signed contract**, upload a PDF or photo; it is listed and opens.
   4. Clean up: delete the uploaded file.

## Before real use

Have the contract terms checked by a lawyer. The SRS notes that legal templates need validation before launch.

## If it must be undone

**Before any signed copy is uploaded**, redeploying the previous version is safe. Do not run `migrate:rollback`.

**After signed copies exist**, the previous code cannot list them (the files stay stored). **Roll forward instead:** send the error to the developer.

## Test results (local, dev DB)

- **Backend:** `RentContractTest` passed 8 of 8: the PDF downloads; it holds the driver, guarantor, vehicle, monthly rent and both terms; rent-to-own amounts; a note when no terms exist; terms are escaped; `rent.view`, `settings.manage` and vehicle-only checks; the 10,000-character cap; signed copy upload with `rent.manage` only; the PDF needs `fleet.view` too; reading a signed copy needs `rent.view` too.
- **Frontend:** `npx vitest run` passed 100 files and 464 tests, and `npm run build` is clean.
