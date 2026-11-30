# Purchase Corrections — Design (short)

**Date:** 2026-11-30
**Status:** Approved by the user, 2026-11-30
**Context:** Requested before Project 3. Stock is pooled per product and location, not per purchase. `stock_movements` is an append-only ledger with an immutability trigger.

## Intent

Admins mistype purchases: wrong quantity, wrong cost, a line entered twice, or a whole purchase entered twice. They need to fix them, and the correction must also fix stock in the store and, if the stock was already distributed, in the shops. Stock history must stay trustworthy.

## Decisions (agreed)

1. **Operations:**
   - edit a line's quantity or unit cost
   - add a line to an existing purchase
   - delete a line
   - delete a whole purchase

   A wrong product is fixed by deleting the line and adding the right one.
2. **Admin only.** Allowed only if the purchase date is within the last **30 days** (EAT): `purchase_date >= today − 30`. Blocked while the business is read-only, through the existing middleware. Every operation needs a **reason**.
3. **Reductions (option A).**
   - The amount to remove comes from the **store first**, up to the store's current stock of that product.
   - The remainder must be given as **allocations from shops the admin chooses**: `[{location_id, quantity}]`.
     - Each allocation can be at most that shop's current stock.
     - The allocations must add up exactly to the remainder.
   - If the store plus all shops together hold less than the amount to remove (stock already sold), the operation is refused with 422 `{code: "insufficient_stock_for_correction", removable, required}`.
4. **Increases and added lines** go into the store, as a normal purchase does.
5. **Cost.**
   - Editing a unit cost updates the line.
   - After any edit or delete, the product's `latest_cost` is recomputed from its most recent remaining purchase line (by `purchase_date` desc, then `purchase_items.id` desc).
   - If no lines remain, `latest_cost` is left as it is.
6. **Ledger.** Nothing in `stock_movements` is changed. Each correction writes new rows with the new movement type `purchase_correction`:
   - positive at the store for increases
   - negative at the store and at each allocated shop for reductions
   - `reference_type = 'purchase'`, `reference_id = purchase id`
   - the line's `batch_id` and `unit_cost`
7. **Deleting a whole purchase** runs every line's reduction in **one transaction**, so either all of it succeeds or nothing changes. Allocations are given per product. The purchase is **soft-deleted** (`deleted_at`, `deleted_by`, `delete_reason`): it's hidden from the list by default, and "Show deleted" brings it back read-only.
8. **Audit.** A `purchase_adjustments` record is written for every operation:
   - action: `edit_line`, `add_line`, `delete_line`, `delete_purchase`
   - `old` / `new` JSON
   - reason, allocations JSON, user, time

   The audit history is shown under the purchase.

## Approach

There is one sensible way: correct the purchase lines and record every stock change as new correction rows in the ledger. The alternatives don't fit:
- Editing the original movements is blocked by the immutability trigger, on purpose.
- Void and re-enter loses the purchase's identity and still needs the shop take-back step.

## Design notes for the builder

- **Migration** (pgsql_owner, preflight-before-change, one transaction, faithful `down()`):
  - add `purchase_correction` to the `stock_movements_movement_type_check` list
  - add `deleted_at`, `deleted_by` (composite FK to users within the business, like the other user FKs) and `delete_reason` to `purchases`
  - add an RLS **DELETE** policy on `purchase_items` for `app.role = 'admin'`. There is none today, so a delete would silently affect 0 rows.
  - add tenant table `purchase_adjustments`, with:
    - `business_id`, the GUC default and the RESTRICTIVE `business_isolation` policy
    - permissive admin policies
    - composite FKs to `purchases` and `users`
    - grants

    It must satisfy `TenantSchemaGuardTest`.
- **Concurrency.** Lock the purchase row `FOR UPDATE`, and take a transaction-level advisory lock per `(business_id, product_id)` while reading stock and writing corrections. Then two corrections, or a correction racing a sale, can't both use the same stock.
- **Current stock** per location comes from `v_current_stock` (or summing `stock_movements`) for the product. Corrections are by product: include all batches when checking availability, and write the correction with the line's `batch_id`.
- **Purchase totals** stay computed from the lines.
- **Scope.** Purchases list, show and forecast exclude soft-deleted purchases. Their stock is already reversed by the corrections, so stock views stay right.
- **Endpoints**, admin only, under the business-access group:
  - `PATCH /purchases/{purchase}/items/{item}` `{quantity?, unit_cost?, reason, allocations?}`
  - `POST /purchases/{purchase}/items` `{product_id, quantity, unit_cost, batch_number?, expiry_date?, reason}`
  - `DELETE /purchases/{purchase}/items/{item}` `{reason, allocations?}`
  - `DELETE /purchases/{purchase}` `{reason, allocations?: {product_id: [{location_id, quantity}]}}`
  - `GET /purchases/{purchase}/adjustments`
  - `GET /purchases/{purchase}/items/{item}/availability?remove=N` → store stock, each shop's stock, removable total, whether allocations are needed. The take-back screen uses it.
  - An outside-30-days request → 422 `{code: "correction_window_closed"}`.
- **Frontend.** On the purchase history:
  - icons per line (edit, delete)
  - "Add line" and "Delete purchase" buttons
  - all of them only for admins and only within 30 days
  - dialogs with a required reason
  - the take-back step when the store isn't enough: shop rows with current stock and number inputs, plus a live total
  - the corrections history under the purchase
  - a "Show deleted" toggle

## Testing

- each operation's stock effect at the store and the allocated shops
- an increase goes to the store
- refusal when sold stock makes the removal impossible (`removable` reported)
- allocation validation: wrong total, over a shop's stock, shop from another business, store id in the allocations
- the 30-day window
- admin only; read-only business blocked
- `latest_cost` recomputed after a cost edit and after a delete
- whole-purchase delete is atomic: a failing line rolls back all of them
- soft-deleted purchase hidden by default and shown with the toggle
- audit rows written
- the tenant schema guard passes
- a concurrency test: two reductions against the same stock, and only the valid one succeeds
- frontend dialogs and the allocation step
