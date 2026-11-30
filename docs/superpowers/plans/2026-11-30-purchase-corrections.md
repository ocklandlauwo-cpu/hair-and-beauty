# Purchase Corrections — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development. Steps use checkbox (`- [ ]`) syntax.

**Goal:** Admins can edit or delete purchase lines, add lines, and delete whole purchases within 30 days. Stock is corrected through new `purchase_correction` ledger rows, from the store first and then from shops the admin chooses, and every change is audited.

**Architecture:**
- A `PurchaseCorrection` service does all four operations inside one transaction. It locks the purchase row, takes an advisory lock per product, checks availability, writes correction movements, recomputes `latest_cost` and writes an audit row.
- Thin controllers and FormRequests sit in front of it.
- React dialogs on the purchase history, with an allocation step fed by an availability endpoint.

**Tech Stack:** Laravel 12 / PHP 8.4, PostgreSQL 17 (RLS), Pest 4; React 19 + TS + TanStack Query 5 + RHF 7 + Zod 4; Vitest 4.

**Spec:** `docs/superpowers/specs/2026-11-30-purchase-corrections-design.md`

## Global Constraints

- PHP binary `"/c/laragon/bin/php/php-8.4.12-nts-Win32-vs17-x64/php"` ($PHP).
- Never run `migrate:fresh` / `refresh` / `reset` / `db:seed` on the dev DB `hairbeauty`. Apply with `migrate --database=pgsql_owner`. Only `--step` round-trip your own new migration.
- Preflight-before-change, one transaction per migration, faithful `down()`.
- Backend baseline: 9 known failures by name — DashboardSaloon, Purchasing, SaloonCenterRls ×2, SendReportCommand ×2, ReferenceTables LocationSeeder, UatSeeder, UserModel token. No new failures. Frontend green and `npx tsc -b` clean.
- Tests expecting DB errors use nested `DB::transaction` savepoints.
- Git:
  - stage only your files
  - commit trailer `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`
  - **never push** (Railway deploys this branch)
- Some files use CRLF; verify edits landed.
- Exact values:
  - movement type `purchase_correction`
  - window **30** days, `purchase_date >= today(EAT) − 30`
  - audit actions `edit_line`, `add_line`, `delete_line`, `delete_purchase`
  - error codes `correction_window_closed`, `insufficient_stock_for_correction` (with `removable`, `required`), `allocation_mismatch`
  - reason required, max 500 characters
- Admin only (`role === 'admin'`), inside the `business-access` route group.

## Review Focus

1. **Sold stock.** A removal larger than store + shop stock must be refused with `removable` reported, and must never write a partial correction. Pinned in Task 2.
2. **Concurrency.** Two reductions racing for the same store stock: only one succeeds. Pinned in Task 2.
3. **Whole-purchase delete is atomic** across lines and products. Pinned in Task 2.
4. **`latest_cost`** must follow the most recent *remaining* line after edits and deletes, and must survive a purchase where the only line is deleted. Pinned in Task 2.
5. **Isolation.** Allocations naming another business's shop, or the store, are rejected. The new tenant table passes the schema guard. Pinned in Tasks 1 and 2.

---

### Task 1: Schema

**Files:**
- Create: `backend/database/migrations/2026_11_30_090000_purchase_corrections_schema.php`
- Create: `backend/app/Models/PurchaseAdjustment.php` (BelongsToBusiness; casts `old`/`new`/`allocations` array)
- Modify: `backend/app/Models/Purchase.php` (`deleted_at` cast, `deletedBy()`, `adjustments()`; a scope `notDeleted()` rather than SoftDeletes, so existing queries are explicit)
- Test: `backend/tests/Feature/Purchases/PurchaseCorrectionSchemaTest.php`

**Produces:**
- `stock_movements_movement_type_check` includes `purchase_correction`. Rebuild the check from the existing list in `2026_07_08_090000`; `down()` restores that list. The preflight aborts if any `purchase_correction` rows exist on down.
- `purchases.deleted_at` timestamptz NULL, `deleted_by` bigint NULL (composite FK `(deleted_by, business_id)` → `users(id, business_id)`), `delete_reason` text NULL.
- RLS policy `purchase_items_delete` FOR DELETE USING `current_setting('app.role', true) = 'admin'`.
- Table `purchase_adjustments`:
  - id
  - `business_id` (tenant pattern: GUC default, NOT NULL, FK, index, RESTRICTIVE `business_isolation`, ENABLE + FORCE RLS)
  - `purchase_id` (composite FK to `purchases(id, business_id)`, cascade on delete)
  - `purchase_item_id` bigint NULL (no FK — the line may be deleted)
  - `action` varchar CHECK in the 4 actions
  - `old` jsonb NULL, `new` jsonb NULL, `allocations` jsonb NULL, `reason` text NOT NULL
  - `performed_by` (composite FK to users)
  - timestamps
  - permissive policies: SELECT/INSERT for `app.role = 'admin'`
  - grants as the other tenant tables (`db:bootstrap` also covers them)

- [ ] Step 1: Write the tests:
  - the check accepts a `purchase_correction` movement
  - an admin can delete a `purchase_items` row; a store_keeper deletes 0 rows
  - a `purchase_adjustments` row defaults its `business_id`, is invisible from business B, and a seller can't select it
  - the TenantSchemaGuardTest still passes
- [ ] Step 2: Run them → FAIL.
- [ ] Step 3: Implement and migrate. Do one `--step=1` round trip and confirm counts are unchanged.
- [ ] Step 4: Run the tests, `--filter=Tenancy` and the full suite (baseline).
- [ ] Step 5: Commit `feat(purchases): schema for purchase corrections`

### Task 2: Correction service + API

**Files:**
- Create: `backend/app/Services/Purchases/PurchaseCorrection.php`
- Create: `backend/app/Http/Controllers/Api/V1/PurchaseCorrectionController.php`
- Create: FormRequests under `backend/app/Http/Requests/Api/V1/Purchases/`
- Modify: `backend/routes/api.php` (inside the business-access group); `PurchaseController` index/show/forecast exclude deleted purchases unless `?include_deleted=1` (admin)
- Test: `backend/tests/Feature/Purchases/PurchaseCorrectionTest.php`

**Interfaces:**
- `PurchaseCorrection`:
  - `availability(PurchaseItem $item, int $remove): array` → `{store: {location_id, name, stock}, shops: [{location_id, name, stock}], removable, required, needs_allocation}`
  - `editLine(PurchaseItem, ?int $quantity, ?string $unitCost, string $reason, array $allocations, User): PurchaseItem`
  - `addLine(Purchase, array $data, string $reason, User): PurchaseItem` — creates the batch as `PurchaseController@store` does, then writes the stock movement at the store with type `purchase` and the audit row
  - `deleteLine(PurchaseItem, string $reason, array $allocations, User): void`
  - `deletePurchase(Purchase, string $reason, array $allocationsByProduct, User): void`
- Routes and shapes are exactly those in the spec "Endpoints" list. Errors:
  - 422 `correction_window_closed`
  - 422 `insufficient_stock_for_correction {removable, required}`
  - 422 `allocation_mismatch` with details
  - 403 non-admin
  - 404 deleted purchase or another business's purchase
- **Stock read:** the sum of `stock_movements.quantity` per `location_id` for the product, under RLS, after `pg_advisory_xact_lock(hashtext('purchase_correction'), product_id)` plus `SELECT … FOR UPDATE` on the purchase.
- **latest_cost:** recompute after each operation, as described in the spec. Update `products.latest_cost` with an app-level update (admin role is set).

- [ ] Step 1: Write the tests:
  - increase → +N at the store
  - reduce within store stock → −N at the store only
  - reduce beyond store stock → requires allocations, and the right rows are written at each shop
  - allocation mismatch → 422
  - an allocation over a shop's stock → 422
  - another business's location or the store in the allocations → 422
  - stock sold so that removal is impossible → 422 with `removable`, and no rows written (Review Focus 1)
  - unit cost edit updates `latest_cost` when it's the latest line, and not when an older line is edited
  - delete line → `latest_cost` from the next most recent line; deleting the only line leaves it unchanged (Review Focus 4)
  - delete purchase atomic: the second product's allocation is invalid → nothing changes (Review Focus 3)
  - purchase dated 31 days ago → `correction_window_closed`
  - store_keeper and seller → 403; read-only business → 403 `subscription_read_only`
  - audit rows with old/new/allocations
  - a soft-deleted purchase is hidden from index unless `include_deleted=1`; show 404 for non-admin
  - **concurrency** (Review Focus 2): open two DB connections, or simulate by holding the advisory lock in one owner-connection transaction while asserting the second request blocks or fails. If a true parallel test isn't feasible in Pest, test that the lock is taken (query `pg_locks` within the transaction) and document it.
  - `availability` endpoint shape
- [ ] Step 2: Run them → FAIL.
- [ ] Step 3: Implement.
- [ ] Step 4: Run the tests and the full suite (baseline).
- [ ] Step 5: Commit `feat(purchases): edit, add, delete lines and delete purchase with stock corrections`

### Task 3: Frontend

**Files:**
- Modify: `frontend/src/pages/PurchasesPage.tsx` (history list), `frontend/src/api/purchases.ts` (or the existing purchases API module)
- Create: `frontend/src/components/purchases/EditPurchaseLineDialog.tsx`, `AddPurchaseLineDialog.tsx`, `DeletePurchaseDialog.tsx`, `StockTakeBackStep.tsx`, `PurchaseCorrectionsHistory.tsx`
- Tests next to them

**Rules:**
- Edit and delete icons per line, plus "Add line" and "Delete purchase", only for admins and only when `purchase_date` is within 30 days, computed in EAT. The server still enforces it.
- Every dialog has a required "Reason" field.
- When a reduction is involved, call `availability`. If `needs_allocation`, show `StockTakeBackStep`:
  - the store row (automatic)
  - shop rows with current stock and number inputs (max = stock)
  - a live total that must equal the remainder; Confirm is disabled until it does
  - if `removable < required`, show "Only {removable} can be removed — {required − removable} have already been sold" and block
- Delete purchase does the same per product, with one take-back section per product that needs one.
- A "Show deleted" toggle (admin): deleted purchases are greyed out, read-only, and show the deletion reason.
- An expandable "Corrections" history per purchase: who, when, action, old → new, reason, shops.
- After success, invalidate purchases, stock and product queries.

- [ ] Step 1: Write the tests:
  - icons hidden for non-admins and for purchases over 30 days old
  - reason required
  - the take-back step total validation, and the over-stock input clamp
  - the insufficient-stock message
  - the delete-purchase payload shape
  - the history renders
- [ ] Step 2: Run → FAIL. Step 3: Implement. Step 4: `npx vitest run` + `npx tsc -b`.
- [ ] Step 5: Commit `feat(frontend): purchase corrections with stock take-back`

### Task 4: Scratch DB proof + runbook

- [ ] Scratch DB (Project 1/2 method, `hairbeauty_scratch_*`, never `hairbeauty`): apply the migration on a copy of the current state. Confirm it completes and that `down()` restores the check list. Drop the scratch DB.
- [ ] Runbook `ops/runbooks/2026-11-30-purchase-corrections-deploy.md`:
  - backup
  - deploy
  - verification SQL: the check contains `purchase_correction`; the `purchase_adjustments` policies exist
  - smoke test: edit a recent purchase line +1 and then −1; delete a test line with take-back; check stock on the Stock page
- [ ] Final runs: full backend (baseline by name), vitest, tsc.
- [ ] Commit `docs(ops): purchase corrections runbook`
