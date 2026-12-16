# Purchase Corrections: follow-ups

Reviewers deferred these items. None of them blocks the deploy.

## Bug found that was already there (report to owner)

- ~~`ChartController@purchasesByMonth` sums `purchases.total_amount`, but that column does not exist.~~ Fixed 2026-12-08 (9abb587). The purchases-by-month chart endpoint was already failing in production before this change. The fix is to sum `purchase_items.quantity * unit_cost` per month, excluding deleted purchases.

## Hardening

- ~~Sales and distributions don't take the per-product advisory lock that corrections use.~~ **Done 2026-12-16** (f1fc166): shared lock for writers, exclusive for corrections and stock adjustments (`App\Support\StockLock`).
- When a correction takes stock back from a shop, the take-back row carries the purchase line's batch. Per-batch stock at a shop can therefore go negative, although totals stay right. No report uses per-batch stock at a location today.
- ~~Inactive shops are counted as available stock and can be chosen in a take-back.~~ **Done 2026-12-16** (919b584).
- Adding a line can't pick an existing batch (`batch_id`), and it allows inactive products. ~~Inactive products~~ **refused since 2026-12-16** (919b584); picking an existing batch is still open.
- An audit row for an `edit_line` quantity increase has null allocations, so it doesn't record the store and the +N.
- `MultiTenantMigrationChecks::USER_FKS` doesn't list the new user FKs (`purchases_deleted_by_foreign`, `purchase_adjustments_performed_by_foreign`). This only matters if Project 1 migration 090210 is ever rolled back.

## Tidiness

- Move the generic dialog, field and button pieces from `components/platform/platformUi.tsx` to `components/ui/`.
- Rename the global Pest helper `insertAdjustment`.
- Add a test for deleting a purchase that has two lines of the same product. The code was traced by hand and is correct.
- Add a dedicated test for the delete-purchase dialog refetching availability after a stale-stock error.
