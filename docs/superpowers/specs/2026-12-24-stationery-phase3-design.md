# Stationery Phase 3: order and debt SMS, material forecasting, employee performance

For: the owner (approval) and the builder. Source: `Documentations/BIASHARA-KIDIGIT_Stationery_Requirements.docx` sections 15 and 17 (Phase 3: SMS, purchase forecasting, employee performance and attendance). Phases 1 and 2 are live.

## Owner decisions (24 Dec 2026)

| # | Decision |
|---|---|
| 1 | **Order ready SMS** is sent **automatically** when an order is completed. A business setting can switch it off. |
| 2 | **Debt reminders**: **both** an automatic schedule (with a setting to switch it off) **and** a *Send reminder* button for the owner. |
| 3 | **Employee performance** is seen by the **owner only**. Staff see nothing new. |

Unchanged: every SMS uses the existing sender, the plan's SMS allowance and the 100-SMS packs. A business with SMS off, or with nothing left, sends nothing, and the order or reminder is marked *not sent* with the reason. Attendance already exists and stays as it is.

---

## Stage P3-1: Order ready and debt reminder SMS

- **Order ready (automatic):** when an order is completed and the customer has a phone, one SMS is sent:

  > *{Business}: your order #{id} is ready for collection at {shop}. Balance to pay: TZS {balance}.*

  When nothing is owed, the balance part reads *Paid in full*.
  - It is sent **once per order**. Completing never sends it twice.
  - If the SMS can't go (SMS off, no allowance, invalid phone), completing still succeeds, and the order shows *Ready SMS not sent* with the reason.
  - **Setting:** *Send "order ready" SMS* (on by default).
- **Debt reminders (automatic):** at **09:00 East Africa time**, for every completed or delivered order with a balance:
  - the 1st reminder goes on its collection deadline, or 3 days after completion if it has no deadline;
  - then **every 7 days** while it still owes;
  - **at most 3** automatic reminders per order.

  > *{Business}: a balance of TZS {balance} is due on order #{id}. Please pay at {shop}. Thank you.*

  **Setting:** *Send debt reminders* (on by default).
- **Debt reminders (by hand):** on the debt report and on an owing order, the owner presses **Send reminder**.
  - It is not limited to 3, but it can't be sent twice in one day for the same order.
  - It counts in the order's reminder history.
- **History:** each order lists its SMS (kind, date, sent or not, why not).
  - The SMS log adds the kinds **order_ready** and **debt_reminder**.
  - The cost comes from the allowance like other customer SMS.
- **Permissions:** the button needs **Cancel customer orders, refund and void payments** (`orders.cancel`, owner). The settings need *Business settings*.

## Stage P3-2: Material purchase forecast (stationery)

The existing **purchase forecast** (90 days of product sales) is extended for stationery, so it counts what the business actually uses up:

- **Daily use** = units sold + materials used by services (`service_use`, less reverts) + approved wastage, over the last 90 days, ÷ 90.
- **Days of stock left** = current stock ÷ daily use.
- **To buy** brings stock up to cover a chosen number of days (default 30, the same as today's forecast).
- **In packs:** for a product with a pack (e.g. a ream of 500), the quantity to buy is rounded **up** to whole packs and shown as "*3 reams (1,500 sheets)*".
- The breakdown shows how much came from sales, services and wastage.
- Hair & Beauty and Wholesale & Retail keep today's forecast unchanged.
- **Permission and plan:** unchanged: the same purchase forecast feature and permission.

## Stage P3-3: Employee performance (owner only)

A **Performance** report for a period and shop, one row per employee:

| Figure | From |
|---|---|
| Sales | count and value of the non-reverted sales they recorded |
| Service jobs | service lines and units on their sales |
| Orders | orders completed, and orders assigned to them that are done or late |
| Wastage | entries they were responsible for (approved), and their cost |
| Counter gaps | unaccounted pages on readings they recorded (reviewed and open) |
| Attendance | days present, and hours where clock-in and clock-out exist |

- Totals for the period; sorting by any column; an Excel/PDF export where the plan allows exports, as for other reports.
- **Permission:** *View the sales report* (`reports.sales`, admin base): the owner only.
- **Nothing is scored or ranked automatically.** The figures are for the owner's judgement; a counter gap is not proof of anything.

---

## Rules across Phase 3

- No figure changes how money, stock or prices are recorded. Phase 3 only reads, sends SMS and adds settings.
- Each stage ships alone with its tests and runbook. Other business types are unchanged.

## Tests (per stage)

- **P3-1:**
  - the ready SMS sends once on completion, with the balance or *Paid in full*;
  - no phone, SMS off or no allowance: completing still succeeds and the order is marked not sent;
  - the setting off sends nothing;
  - reminders on the deadline day and then weekly, at most 3, and none once paid;
  - the button works but not twice a day;
  - permissions.
- **P3-2:**
  - daily use includes sales, service materials (reverts left out) and approved wastage;
  - days left and the amount to buy;
  - rounding up to packs;
  - the retail forecast is unchanged.
- **P3-3:**
  - each figure on a small known data set;
  - the period and shop filters;
  - owner only.

## Left to the builder

Message wording within the limits above (one SMS segment where possible), screen layouts and labels.
