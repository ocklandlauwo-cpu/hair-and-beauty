# Stationery Phase 2: equipment, machine counters, wastage, customer orders, prices

For: the owner (approval) and the builder. Source: `Documentations/BIASHARA-KIDIGIT_Stationery_Requirements.docx` sections 8–11 and 14–18. Phase 1 (live): `2026-12-18-stationery-business-design.md`.

## Owner decisions (18 Dec 2026)

| # | Decision |
|---|---|
| 1 | Build loss control first. The order is: **equipment register → machine counters → wastage → customer orders and debt → bulk and customer prices**. |
| 2 | Counters are read **daily per machine**, with an opening and a closing reading, and a **colour counter** as well as the black-and-white one where the machine has one. |
| 3 | Wastage leaves stock **only when the owner approves it**. A rejected entry never touches stock. |
| 4 | Credit (pay later) happens **only through customer orders**. Ordinary sales stay paid in full. |

Unchanged from the requirements: a counter discrepancy needs the owner's review, and *a variance is not proof of theft*. Nothing completed is silently deleted. Approvals, reversals and stock movements leave an audit trail.

**Not changed:** Hair & Beauty, Wholesale & Retail and Vehicle businesses, and the Phase 1 stationery screens, except where a section below says so.

---

## Stage P2-1: Equipment register

**What the owner gets:** one list of machines and other assets, with their value going down over time, a maintenance history, and the next service date.

- **Asset:** an asset code (e.g. *PC-01*), name, kind, shop, purchase date, cost, serial number, warranty expiry, useful life in months, residual value, and status (*in use*, *under repair*, *retired*).
  - **Kinds:** photocopier, printer, binding machine, laminator, scanner, camera, computer, UPS, paper cutter, other.
  - **Counters:** a photocopier or printer is marked as having a **black-and-white counter**, a **colour counter**, or both. These are used in P2-2.
- **Depreciation:** straight line, monthly. Book value = cost − (cost − residual) × min(months in use ÷ useful life, 1). It never goes below the residual value. A retired asset keeps its last book value and drops out of totals.
- **Maintenance log:** date, kind (*service*, *repair*, *part replaced*, *battery*), description, cost, and next due date.
  - A maintenance entry with a cost **also records an expense** (category *Maintenance*, at the asset's shop), linked to the entry. The cost is therefore counted once, in expenses and in the P&L.
- **Dashboard (admin):**
  - **asset value**, the sum of book values, shown next to the existing stock value;
  - a **maintenance due** list: assets whose next due date is within 7 days or past.
- **Reports:** the asset register with book values, and depreciation for a period.
- **Permission:** **Manage equipment** (`equipment.manage`, admin base). Store keepers and sellers do not see costs.

## Stage P2-2: Machine counter reconciliation

**What the owner gets:** each day, pages the machine printed compared with pages that were paid for. The gap is shown in pages and in shillings.

- **Linking services to machines:** a printing or photocopy service names its **machine** and **counter** (black-and-white or colour), plus **clicks per unit** (default 1: one charged page is one click).
  - A duplex line counts its sides, because a counter clicks per side.
  - Services with no machine (binding and so on) are not part of the reconciliation.
- **Daily reading**, per machine per day:
  - **Opening and closing** for each counter the machine has.
  - The opening is **pre-filled with the last closing**. Changing it needs a note, because it hints at pages printed off the record.
  - The closing must not be below the opening. If the machine's counter was replaced or reset, tick **meter reset** and give a note.
- **The reconciliation, per counter:**
  - **Actual** = closing − opening.
  - **Accounted** = paid clicks (that day's non-reverted service lines on that machine and counter) + approved wastage pages on that machine (P2-3) + recorded internal use.
  - **Unaccounted** = actual − accounted.
  - **Value** = unaccounted × the machine's **page price**: the lowest price among its linked services on that counter. It is shown as *potential* revenue, not as a loss.
- **Review:** a reading with unaccounted pages above the business's **tolerance** (setting, default 10 pages) waits for **owner review**. The owner marks it *reviewed* with a note (e.g. *test prints after repair*). A reviewed reading is locked.
- **Who can do what:**
  - **Record counter readings** (`counters.record`): admin and seller bases.
  - **Review counter discrepancies** (`counters.review`): admin base.
- **Dashboard:** today's unaccounted pages and their value, and the number of readings waiting for review.
- **Report:** counter reconciliation by machine and day for a period, with totals.
- **Not in P2-2:** toner and ink stay as expenses, as in Phase 1. Counters are not linked to toner.

## Stage P2-3: Wastage

**What the owner gets:** spoiled materials recorded with a reason and a person, deducted once, and only after approval.

- **Entry:**
  - date, shop, who recorded it, and optionally the **employee responsible**;
  - a **reason**: printing error, paper jam, colour error, damaged spiral, damaged pouch, test print, cancelled job, internal use, other;
  - a note;
  - **lines**: product and quantity;
  - optionally the **machine and pages**, so the pages count as accounted in P2-2.
- **Status:**
  - *pending* → *approved* or *rejected*. Only the owner approves.
  - **On approval**, the materials leave stock once, through stock movement `wastage`, at average cost.
  - A rejected entry is kept, with the rejection note, and never touches stock.
  - An approved entry cannot be edited. A mistake is reversed by an owner-only **reverse**, which gives the stock back (`wastage_revert`) and keeps both records.
- **Cost and profit:** the wasted materials' cost appears in the P&L as its own line, **Wastage (materials)**. Net profit is reduced by it. Gross profit from sales is unchanged.
- **Who can do what:**
  - **Record wastage** (`wastage.record`): every base.
  - **Approve wastage** (`wastage.approve`): admin base.
- **Dashboard:** pending wastage entries, and this month's wastage cost.
- **Report:** wastage by reason, material, employee and machine for a period.

## Stage P2-4: Customer orders and debt

**What the owner gets:** jobs taken in advance, with a quotation, a deposit, a deadline and who is working on them. The balance is collected later, so customer debt is always known.

- **Order:**
  - a **customer** (from Clients: name and phone), the shop, and an optional **collection deadline**;
  - **lines**: the same products and services as a sale, at the same prices (bulk and customer prices from P2-5 once built);
  - notes and an **assigned employee**.
- **Status:**

  | Status | What happens |
  |---|---|
  | Quotation | The total is shown and can be printed for the customer. Nothing is reserved. |
  | Confirmed | The customer accepted. A **deposit** can be taken (any amount, optional). |
  | In progress | Assigned and being worked on. |
  | Completed | **The order becomes a sale at this point.** Stock and service materials leave the shop. Revenue and profit are counted on the completion date, at the full order total. |
  | Delivered | Handed to the customer with a receipt. Delivery with a balance still owed is allowed (credit), and the balance stays as debt. |
  | Cancelled | Allowed before *Completed*. Payments received are **refunded** (all or part); any part kept is reported as a kept deposit. |

- **Payments:** deposit, part payments and the balance, each with an amount, a payment method (cash, mobile money, bank, from the business's methods), a date and who received it.
  - They can never be more than the amount still owed.
  - A wrong payment is **voided** by the owner, with a reason. It is not deleted.
- **Money in vs revenue:** order payments count as **money in** on the day they are received, by method. This feeds the daily reconciliation, bank deposit verification and the SMS summary.
  - The sale an order creates on completion is marked as **from an order**, so it is **not counted again** as money in.
  - Revenue and profit come from that sale, as for any sale.
- **Debt:**
  - **Customer debt** = completed or delivered orders' totals − their payments.
  - An order past its collection deadline with a balance is **overdue**.
- **Who can do what:**
  - **Take and progress orders** (`orders.manage`), including taking payments: admin and seller bases.
  - **Cancel orders, refund and void payments** (`orders.cancel`): admin base.
- **Needs** the Customers module, which the super admin switches on for the business.
- **Dashboard:** pending orders (confirmed or in progress), orders due today or overdue, and total customer debt.
- **Reports:** orders by status and period, customer debt by customer (with overdue amounts), and payments received.
- **Phase 3:** SMS when an order is ready, and debt reminders.

## Stage P2-5: Bulk and customer prices

**What the owner gets:** cheaper prices for large jobs and agreed prices for regular customers, applied automatically.

- **Bulk tiers (services):** a service can have tiers, for example *Print A4 B/W*: 1+ at 200, 100+ at 150, 500+ at 120. A sale or order line uses the tier for its quantity.
- **Customer prices:** a fixed price for one customer on a service or a product, e.g. a school pays 120 a page.
  - When a sale or order names that customer, the customer price applies.
  - If the bulk tier is lower, the lower price wins.
  - Customer prices need the Customers module.
- **Who can do what:**
  - Service tiers and customer service prices need **Manage services** (`services.manage`).
  - Customer product prices need **Set product prices** (`products.set_prices`).
  - Sellers cannot change prices at the till: Phase 1's fixed service price rule stays, except for tiers and customer prices.
- **Sale screen:** the line shows which price was used (*bulk 100+* or *customer price*).

---

## Rules across Phase 2

- Every new table is business-scoped with row-level security, like Phase 1.
- Stock moves only through stock movements:
  - `wastage` and `wastage_revert` (P2-3);
  - for orders, the existing `sale` and `service_use` when the order completes (P2-4).
- Costs use the Phase 1 weighted average.
- Each stage ships alone, with its own migration, tests and runbook, as in Phase 1. Its screens are hidden from other business types.
- Every approval, review, void and reversal records who did it and when.

## Tests (per stage)

- **P2-1:**
  - depreciation (part-year, full life, residual floor, retired);
  - a maintenance cost becomes one expense;
  - maintenance due list;
  - permission.
- **P2-2:**
  - opening pre-filled from the last closing;
  - closing below opening refused unless meter reset;
  - accounted clicks from service lines (duplex sides, reverted sales left out) and from approved wastage;
  - value at the machine's page price;
  - tolerance and review lock;
  - permissions.
- **P2-3:**
  - pending does not touch stock;
  - approval deducts once at average cost;
  - rejection never deducts;
  - reverse gives stock back;
  - P&L wastage line;
  - permissions.
- **P2-4:**
  - each status step;
  - stock and materials leave only on completion;
  - payments limited to the balance;
  - debt and overdue;
  - money in counts payments, not the order's sale;
  - cancel and refund;
  - void;
  - permissions.
- **P2-5:**
  - tier chosen by quantity;
  - customer price, and the lower of tier and customer price;
  - permissions;
  - lines show which price was used.

## Left to the builder

Screen layouts, labels and menu order, following the Phase 1 screens. The proposed menu from the requirements is used where it fits: Equipment, Machine Counters, Wastage and Customer Orders as their own items.
