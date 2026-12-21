# Deploy: stationery Phase 2, stage P2-4 (customer orders and debt)

For: the person deploying to Railway. Spec: `docs/superpowers/specs/2026-12-18-stationery-phase2-design.md`, section P2-4. P2-3 must already be deployed.

## What changes

| Area | Change |
|---|---|
| Migration `2026_12_21_090000_stationery_customer_orders` | Three new tables: **customer_orders** (customer, shop, status, deadline, employee, total, and the sale once completed), **customer_order_lines** (product, base or pack, or service, at the quoted price) and **order_payments** (deposits, part payments and refunds, with method and date; voided, never deleted). **sales** gets `customer_order_id`. **Data step:** the built-in Seller of every existing stationery business gets `orders.manage`; forced row-level security on `roles` is lifted for that statement only, then restored. One transaction, with a 10-second `lock_timeout`. |
| Sale writing (all business types) | The code that writes a sale moved from the sales controller into a shared service (`RecordSale`), with the same rules, so customer orders can use it. Every existing sales test passes unchanged (165 tests that record sales). |
| Customer Orders page (stationery, Customers module) | **Customer Orders** in the menu for admins and sellers. <br>• **Quotation:** customer, deadline, notes, and products (single or pack) and services (with duplex), priced now and printable. It can be changed while it is a quotation. <br>• **Confirm**, take a **deposit**, **Start work** (assign an employee), then **Complete**: the order becomes a sale, the stock and service materials leave the shop then, and revenue counts that day, **at the quoted prices** even if prices changed since. <br>• **Mark delivered**; delivery with a balance owing is allowed, and that balance is customer debt. Orders past their deadline show *Overdue*. |
| Payments and money in | A payment can never be more than the balance. An order's payments are the money in, on the day each is paid, by method: in the **sales report**, the **payment-method split** and **bank deposit verification**. The sale an order creates is marked and **not counted again**. That sale can't be reverted from Sales. For other business types nothing changes: they have no orders. |
| Cancel, refund and void | Owner only. **Cancel** before completion, with a reason. A **refund** can be all or part of what was paid; the rest stays as a kept deposit. **Void** a wrong payment with a reason: it stays on record, crossed out. |
| Report and dashboard | A **Report** tab for the owner: customer debt by customer (with the overdue part), orders by status, and payments received by method. The dashboard shows **Open Orders**, **Orders Due or Late** and **Customer Debt**. |
| Safeguards | An order's customer must be a client of the order's shop. An edit locks the order and re-checks its status inside the transaction, so a quotation confirmed at the same moment can't have its lines changed. |
| Permissions | New: **Take and progress customer orders, and take their payments** (`orders.manage`) for admins and sellers; a seller sees only their shop's orders. **Cancel customer orders, refund and void payments** (`orders.cancel`) for admins only. |

**Before use:** customer orders need the **Customers** module. In **Platform → Businesses → Edit**, the super admin switches on Customers for the stationery business.

## Steps

1. **Back up** the database, as in Step 1 of the V1 runbook.
2. **Push**, then in the deploy logs look for `2026_12_21_090000_stationery_customer_orders ... DONE`.
3. **Verify (owner connection).** Expected:
   - one row;
   - three tables with RLS on;
   - one column;
   - every stationery built-in Seller listed with `t`;
   - `roles` still with forced RLS (`t`).

   ```sql
   SELECT migration FROM migrations WHERE migration = '2026_12_21_090000_stationery_customer_orders';
   SELECT tablename, rowsecurity FROM pg_tables WHERE tablename IN ('customer_orders', 'customer_order_lines', 'order_payments');
   SELECT column_name FROM information_schema.columns WHERE table_name = 'sales' AND column_name = 'customer_order_id';
   SELECT r.business_id, r.permissions @> '["orders.manage"]'::jsonb AS has_orders
     FROM roles r JOIN businesses b ON b.id = r.business_id
    WHERE b.business_type = 'stationery' AND r.is_builtin AND r.base_role = 'seller';
   SELECT relforcerowsecurity FROM pg_class WHERE relname = 'roles';
   ```

4. **Smoke test** in a stationery test business with the Customers module on and a client:
   1. **New order** for that client: 10 pens and 20 bindings. **Save quotation**: stock is unchanged.
   2. **Confirm order**, record a **15,000** cash deposit, **Start work**.
   3. **Complete**: stock of pens and spirals goes down; the order shows *Completed* and its balance.
   4. **Mark delivered** with the balance unpaid. The dashboard shows it in *Customer Debt*, and the Report tab lists the client.
   5. **Sales report** for today: the money for that shop is the 15,000 deposit, not the order total on top.
   6. Pay the balance: the debt goes to 0.

## If it must be undone

Before any order exists, redeploying the previous version is safe. Once orders exist, the previous code would count an order's sale as money in again and would let it be reverted. Roll forward instead: send the error to the developer. Do not run `migrate:rollback`; its down step refuses once orders exist.

## Test results (local, dev DB)

- **Backend:** `StationeryOrdersTest` passed 6 of 6. It covers:
  - the full flow from quotation to delivery;
  - no stock taken before completion, and stock and materials taken on completion;
  - a quotation edit re-priced, and lines locked after confirming;
  - payments limited to the balance, and no payment on a quotation;
  - money in equal to the payments only, while the P&L revenue counts the sale;
  - the order's sale can't be reverted;
  - quoted prices kept after a price change;
  - cancel with a partial refund, and a refund above what was paid refused;
  - void by the owner only, with a reason;
  - debt by customer with the overdue part, and the dashboard figures;
  - a seller limited to their own shop, and an order's customer required to be a client of that shop (on create and edit);
  - the Customers module required, stationery only, and the permissions by business type;
  - at least one line, and an activity that is off refused.

  Two tests that pin routes were updated: the plan-gating sweep now skips stationery-only routes, as the access matrix does. The migration's down and up were run in a rolled-back transaction. Full suite: 1,358 passed, and the only failures were the 9 known dev-database ones.
- **Frontend:** `StationeryOrders.test.tsx` passed 5 of 5. It covers saving a quotation with product and service lines, taking a payment and completing (with no cancel for a seller), the owner cancelling with a reason and refund, the dashboard cards, and the menu only with the Customers module in a stationery business. `npx vitest run` passed 111 files and 535 tests, and `npm run build` is clean.
