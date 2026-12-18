# Deploy: stationery Phase 2, stage P2-3 (wastage)

For: the person deploying to Railway. Spec: `docs/superpowers/specs/2026-12-18-stationery-phase2-design.md`, section P2-3. P2-2 (machine counters) must already be deployed.

## What changes

| Area | Change |
|---|---|
| Migration `2026_12_18_150000_stationery_wastage` | Two new tables. **wastage_entries** holds the shop, date, reason, note, optional employee responsible, optional machine, counter and pages, the status, and who decided it. **wastage_lines** holds the product and quantity, with the unit cost fixed at approval. Two new stock movement types: `wastage` and `wastage_revert`. **Data step:** the built-in Seller and Store Keeper roles of every existing stationery business get `wastage.record`; forced row-level security on `roles` is lifted for that statement only, then restored. One transaction, with a 10-second `lock_timeout`. |
| Wastage page (stationery) | **Wastage** in the menu for admins, store keepers and sellers. Record the date, reason, note, materials and quantities, and optionally a machine with its pages. Non-admins record for their own shop only. *Other* needs a note. Pieces must be whole numbers. |
| Approval | Entries wait as **Pending** and **don't touch stock**. The owner: <br>• **approves**: the materials leave the shop's stock once, at average cost, and the entry's cost is fixed; <br>• **rejects**: a note is required, and stock is never touched; <br>• **reverses** an approval made by mistake: a note is required, the stock comes back, and both records stay. <br>Sellers don't see costs. |
| Machine counters | Approved wastage pages on a machine now count as accounted in the counter reconciliation (P2-2). Pending, rejected or reversed entries don't count. |
| Profit | The **P&L** has a **Wastage (materials)** line, and net profit = gross profit − expenses − wastage. The weekly and monthly report PDFs show the same line when there is wastage. Gross profit from sales is unchanged. Other business types have no wastage, so nothing changes for them. |
| Report and dashboard | A **Report** tab for approvers: approved wastage by reason, material, employee and machine. The dashboard shows **Wastage to Approve** and **Wastage This Month**. |
| Permissions | New: **Record wastage** (`wastage.record`) for every role; **Approve, reject and reverse wastage** (`wastage.approve`) for admins only. |

## Steps

1. **Back up** the database, as in Step 1 of the V1 runbook.
2. **Push**, then in the deploy logs look for `2026_12_18_150000_stationery_wastage ... DONE`.
3. **Verify (owner connection).** Expected:
   - one row;
   - two tables with RLS on;
   - a movement-type check that includes `wastage`;
   - every stationery built-in Seller and Store Keeper listed with `t`;
   - `roles` still with forced RLS (`t`).

   ```sql
   SELECT migration FROM migrations WHERE migration = '2026_12_18_150000_stationery_wastage';
   SELECT tablename, rowsecurity FROM pg_tables WHERE tablename IN ('wastage_entries', 'wastage_lines');
   SELECT pg_get_constraintdef(oid) FROM pg_constraint WHERE conname = 'stock_movements_movement_type_check';
   SELECT r.business_id, r.base_role, r.permissions @> '["wastage.record"]'::jsonb AS has_wastage
     FROM roles r JOIN businesses b ON b.id = r.business_id
    WHERE b.business_type = 'stationery' AND r.is_builtin AND r.base_role IN ('seller', 'store_keeper');
   SELECT relforcerowsecurity FROM pg_class WHERE relname = 'roles';
   ```

4. **Smoke test** in a stationery test business:
   1. As the seller: **Wastage → Record**: 3 A4 pouches, reason *Damaged pouch*. It shows *Pending*, and the stock of pouches has not changed.
   2. As the owner: **Approve** it. Pouch stock goes down by 3, and the P&L shows a *Wastage (materials)* line for 3 × the average cost.
   3. **Reverse** it with a note. The stock comes back, and the P&L line goes back to 0 (it is hidden at 0).
   4. Record a *Paper jam* on the copier's B/W counter with 25 pages and approve it. On **Machine Counters**, that day's *Wastage* figure shows 25.

## If it must be undone

Redeploying the previous version is safe: it ignores the new tables, and the extra key on roles is unused. One thing to know: stock that approved wastage removed stays removed. Do not run `migrate:rollback` once wastage exists. Its down step refuses.

## Test results (local, dev DB)

- **Backend:** `StationeryWastageTest` passed 6 of 6. It covers:
  - pending entries don't touch stock;
  - approval takes the stock once at average cost, and a second approval is refused;
  - the P&L line and net profit;
  - rejection needs a note and never touches stock, and a rejected entry can't be approved;
  - reversal needs a note and gives the stock back;
  - sellers are limited to their own shop and see no costs;
  - the *Other* note, whole pieces and future dates;
  - machine pages count only while approved;
  - the report groups and the dashboard figures;
  - the role permissions by business type, and retail refused.

  The migration's down and up were also run in a rolled-back transaction. Full suite: 1,346 passed, and the only failures were the 9 known dev-database ones.
- **Frontend:** `StationeryWastage.test.tsx` passed 5 of 5. It covers a seller recording with a machine and pages, the *Other* note, the owner approving and rejecting with a note, the dashboard cards, and the menu for stationery only. `npx vitest run` passed 109 files and 524 tests, and `npm run build` is clean. The new-business wizard's test file gets a 15-second limit per test, because under a full parallel run its long forms sometimes passed the default 5 seconds; alone, each test takes about 1.5 seconds.
