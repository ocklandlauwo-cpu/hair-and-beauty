# Deploy: contract versions and owner approval

For: the person deploying to Railway.

## What changes

| Area | Change |
|---|---|
| Migration `2026_12_17_120000_rental_contracts` | New tenant table `rental_contracts` (admin only, like the other rent tables; versions are never deleted). It holds each issued contract version with a frozen snapshot of what its PDF shows, and its approval. `fleet_documents` may also belong to a version (owner type `contract`). Additive. One transaction with a 10-second `lock_timeout`. |
| Contract section | On each rent agreement: a status badge (not issued, awaiting signed copy, awaiting approval, approved), **Preview PDF** (marked RASIMU / DRAFT), **Issue contract** / **Issue new version**, the latest version with its **PDF**, signed-copy upload and **Approve**, and the earlier versions. The header shows the same status. |
| Versions | Issuing freezes today's details, rent and terms as v1, v2…. A version's PDF never changes afterwards. A new version marks earlier ones superseded. Not possible once ownership is transferred. |
| Approval | New permission **Approve signed rental contracts** (`contracts.approve`). Built-in Administrators hold it; it can be given to admin-based custom roles. It needs the latest version, with its signed copy uploaded. **Rent is not held back**: rent still starts on the agreement's start date. |
| Permissions to see and issue | Reading versions needs `rent.view`. Issuing and opening version PDFs also need `fleet.view` (they show driver IDs and guarantors). Signed copies: upload with `rent.manage`; open with `fleet.view` and `rent.view`. A version's documents are frozen once it is approved or superseded (no upload, no delete). |
| Earlier panel | "Signed contract" is now **Other agreement documents**. Files already uploaded there stay. |
| Railway variables | None new. |

## Steps

1. **Back up** the database, as in Step 1 of the V1 runbook.
2. **Push:**

   ```bash
   git fetch origin
   git status -sb   # ahead N, NOT "ahead N, behind M"
   git push origin feature/multi-tenant-foundation
   ```

   In the deploy logs, look for `2026_12_17_120000_rental_contracts ... DONE`.
3. **Verify (owner connection).** Expected: one row; then the policies `business_isolation` and `rental_contracts_admin`.

   ```sql
   SELECT migration FROM migrations WHERE migration = '2026_12_17_120000_rental_contracts';
   SELECT policyname FROM pg_policies WHERE tablename = 'rental_contracts' ORDER BY policyname;
   ```

4. **Smoke test** in the test business `ZZ Test Fleet`, on a rent agreement:
   1. **Preview PDF**: it opens and is marked RASIMU / DRAFT.
   2. **Issue contract**: version 1 appears, "awaiting signed copy". Its **PDF** shows "Version 1", without the draft mark.
   3. **Approve** is greyed out. Upload a signed copy: **Approve** becomes available. Approve: the badge reads "Contract v1 approved".
   4. Change a contract term in Business Settings, then **Issue new version**: version 2 shows the new term, and v1 is listed as superseded. v1's PDF still shows the old term.

## If it must be undone

**Before any version is issued**, redeploying the previous version is safe. Do not run `migrate:rollback`.

**After versions exist**, the previous code ignores them (nothing is lost, but they are not shown). **Roll forward instead:** send the error to the developer.

## Test results (local, dev DB)

- **Backend:** `RentContractTest` passed 13 of 13. The five new tests cover: a version's documents frozen once approved or superseded; versions freeze the contract and supersede; approval needs the latest issued version with a signed copy, once; permissions for issue, PDF, approve and signed-copy reading; no new version after transfer. The pinned permission and document-owner lists include the new keys.
- **Frontend:** `npx vitest run` passed 101 files and 468 tests, and `npm run build` is clean.
