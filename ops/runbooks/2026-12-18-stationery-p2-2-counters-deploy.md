# Deploy: stationery Phase 2, stage P2-2 (machine counter reconciliation)

For: the person deploying to Railway. Spec: `docs/superpowers/specs/2026-12-18-stationery-phase2-design.md`, section P2-2. P2-1 (equipment) must already be deployed.

## What changes

| Area | Change |
|---|---|
| Migration `2026_12_18_140000_stationery_machine_counters` | **services** get an optional machine, counter (black-and-white or colour) and clicks per unit. A new table **machine_readings** holds one row per machine, counter and day: opening, closing, internal use, a note, and the review with frozen figures. A second new table, **machine_reading_edits**, is an append-only history of every correction: who changed it, when, and the values before and after. Every base role may now *read* asset rows, so a seller can see their shop's machines; writes stay admin only, and the app never sends costs to sellers. **Data step:** the built-in Seller role of every existing stationery business gets `counters.record`; for that one statement, forced row-level security on `roles` is lifted and then restored. One transaction, with a 10-second `lock_timeout`. |
| Services page | A **Machine counter** box: the machine, its counter, and clicks per unit (normally 1). It appears for users who can manage equipment. A counter the machine doesn't have is refused. |
| Machine Counters page (stationery) | A daily sheet per machine and counter. The **opening is filled in from the last closing**; a different opening needs a note, and so does a meter reset. The closing can be added later in the day and can't be below the opening. The figures shown are: **printed**, **paid** (that day's service pages on that machine at its shop, with reverted sales left out and duplex counted per side), **internal use**, **unaccounted**, and the **potential value** at the machine's cheapest page price on that counter. |
| Safeguards | **Sellers record today's readings only**; past days are corrected by the owner (`counters.review`). **Internal-use pages need a note.** Every correction after the first save is kept and marked *Edited N×* on the sheet; the owner can open the history. |
| Review | A gap larger than the **tolerance** (10 pages by default, editable on the page) shows *Needs review*, and so does **internal use above the tolerance**, even when the totals balance (internal use closes a gap). The owner marks it reviewed with a note. That freezes the figures, and the reading can no longer be changed. The page and the dashboard say a gap is *not* proof of theft. |
| Report | The page's **Report** tab, for reviewers: readings in a period with totals. |
| Dashboard | For reviewers: **unaccounted pages today**, their potential value, and the number of **readings to review** (last 60 days). |
| Permissions | New: **Record machine counter readings** (`counters.record`) for admins and sellers; a seller only for the machines of their own shop. **Review machine counter discrepancies** (`counters.review`) for admins only. New stationery businesses' built-in Sellers get `counters.record`; retail Sellers don't. |
| Not yet | Wastage pages (P2-3) will count as accounted. The figure is 0 until then. |

## Steps

1. **Back up** the database, as in Step 1 of the V1 runbook.
2. **Push**, then in the deploy logs look for `2026_12_18_140000_stationery_machine_counters ... DONE`.
3. **Verify (owner connection).** Expected:
   - one row;
   - `machine_readings` and `machine_reading_edits` with RLS on;
   - the new assets policy;
   - every stationery built-in Seller listed with `t`;
   - `roles` still with forced RLS (`t`).

   ```sql
   SELECT migration FROM migrations WHERE migration = '2026_12_18_140000_stationery_machine_counters';
   SELECT tablename, rowsecurity FROM pg_tables WHERE tablename IN ('machine_readings', 'machine_reading_edits');
   SELECT policyname FROM pg_policies WHERE tablename = 'assets' AND policyname = 'assets_select_any_base';
   SELECT r.business_id, r.permissions @> '["counters.record"]'::jsonb AS has_counters
     FROM roles r JOIN businesses b ON b.id = r.business_id
    WHERE b.business_type = 'stationery' AND r.is_builtin AND r.base_role = 'seller';
   SELECT relforcerowsecurity FROM pg_class WHERE relname = 'roles';
   ```

4. **Smoke test** in a stationery test business with a photocopier that has a B/W counter (from P2-1):
   1. **Services:** link *Print A4 B/W* (200 a page) to the copier's B/W counter.
   2. **Machine Counters:** today, opening 1000. Then sell 100 pages of *Print A4 B/W* and enter closing 1140. The figures should be: printed 140, paid 100, unaccounted 40, value 8,000, *Needs review*.
   3. **Mark reviewed** with a note. The reading locks, and the dashboard's *Readings to Review* goes down.
   4. Sign in as that shop's seller: *Machine Counters* is in the menu, with no Report tab and no review. The day is fixed to today, and internal use without a note is refused.
   5. As the seller, change today's closing and save. The reading shows *Edited 1×*, and the owner can open the before and after values.

## If it must be undone

Redeploying the previous version is safe: it ignores the new columns and table, and the extra key on Seller roles is unused. Do not run `migrate:rollback` once readings exist. Its down step refuses, and it would also remove the key from roles.

## Test results (local, dev DB)

- **Backend:** `StationeryCountersTest` passed 9 of 9. It covers:
  - the example from the requirements: 650 printed, 600 paid (with a duplex job and a reverted sale), 20 internal, 30 unaccounted at 200 a page;
  - the tolerance;
  - the opening pre-fill, and the notes it requires;
  - a closing below the opening refused;
  - review: owner only, note required, figures frozen after a later revert, and the reading locked;
  - a seller limited to their own shop's machines;
  - a service linked only to a counter the machine has;
  - the dashboard figures and the report totals;
  - retail businesses refused;
  - the built-in Seller's permission by business type;
  - a seller limited to today, every correction kept (including a lowered closing), the history for reviewers only, and internal use above the tolerance sent for review even when balanced.

  The migration's up and down were also run from scratch in a rolled-back transaction. Full suite: 1,340 passed, and the only failures were the 9 known dev-database ones.
- **Frontend:** `StationeryCounters.test.tsx` passed 7 of 7. `npx vitest run` passed 108 files and 519 tests, and `npm run build` is clean. Two older tests that type through long forms (the services form and the new-business wizard's payment step) sometimes hit the 5-second limit under a full run, so they were given 15 seconds.
