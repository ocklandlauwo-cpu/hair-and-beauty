# Vehicle V4: rent suspensions, vehicle replacement and collection reconciliation

Date: 2026-12-15. Follows Vehicle V3 (payments), pushed at 2580290. Source: `Documentations/BIASHARA-KIDIGIT_Vehicle_SRS.docx`, FR-08 (suspension), FR-09 (replacement), FR-10 (reconciliation) and BR-10–12.

The owner asked for sensible defaults instead of a design discussion. Every decision below is **Claude's call** unless it is credited to the SRS. The three parts are independent and ship as three commits, in the order below.

## Why

Three gaps remain in V2/V3:
- **Rent cannot pause for a driver's reason.** Since V2, rent pauses only when the vehicle is in maintenance or accident status, which covers a breakdown but not a sick driver.
- **A vehicle swap throws away the agreement.** Swapping a driver's vehicle means ending the agreement and starting a new one, which splits the driver's arrears across two agreements.
- **Nothing checks the money.** The owner has no way to check what came in against what should have come in, or to lock a checked period.

## Goals, non-goals and anti-goals

**Goals:**
1. **Suspensions (FR-08):**
   - A dated, reasoned pause of rent on one agreement, approved by someone allowed to approve.
   - Approved suspension days pay no rent, like V2's paused vehicle days.
   - Arrears from before the suspension remain (SRS).
2. **Replacement (FR-09):**
   - The driver moves to another vehicle under the **same agreement**. The terms, balance and payments carry on (SRS: "preserve balance").
   - The original vehicle, the new vehicle, the date and the reason are kept.
3. **Reconciliation (FR-10):**
   - For any date range: rent expected, approved collections per payment method, and pending and voided payments.
   - The owner enters the amounts actually counted or shown on statements per method. The differences are shown, and the owner **closes** the period.
   - Payments dated inside a closed period can no longer change until it is reopened, with a reason.

**Non-goals (later):**
- line-by-line statement import and matching;
- suspension evidence file upload (the driver's documents can be uploaded today);
- rent-to-own schedule extension;
- SMS about suspensions;
- driver self-service requests (V7).

**Anti-goals:**
- A pending or rejected suspension changing dues.
- A replacement losing or splitting the driver's arrears.
- A payment dated in a closed period being recorded, approved, rejected or voided silently.

## Approaches considered

| Part | Chosen | Rejected and why |
|---|---|---|
| Suspension approval | **Same pattern as V3.** A new permission `suspensions.approve`. A holder's request is approved at once; anyone else with `rent.manage` creates a pending request. | A business-wide "suspensions need approval" setting duplicates what roles express (V3 reasoning). |
| Vehicle pause (V2) | **Kept automatic.** Maintenance and accident still pause rent with no approval, and suspensions add the driver's reasons. | Requiring approval for vehicle pauses too (SRS BR-10 read strictly) would change V2 behaviour the owner already deployed and adds clicks for the common breakdown case. |
| Replacement | **Same agreement, new assignment.** The old assignment ends and a new one starts for the new vehicle. The agreement is re-pointed to the new assignment and vehicle, and a `rental_vehicle_changes` row keeps the history. Paused days follow whichever vehicle the driver had on each day. | (a) End and create a new agreement: splits the arrears, which is the anti-goal. (b) Let one assignment change vehicle: breaks V1's one-assignment-per-vehicle history. |
| Reconciliation | **Period summary plus counted amounts plus close lock** | Statement import and matching is a much larger project; the owner just hid the retail reconciliation tab, so V4 stays small. |

## Design

### Part 1: Suspensions

**Table `rent_suspensions`** (a tenant table with RLS and the admin policy, as in V2):

| Column | Meaning |
|---|---|
| `rental_agreement_id` | The agreement paused. |
| `reason` | `illness`, `accident`, `breakdown` or `other`. |
| `starts_on`, `ends_on` | Dates, both inclusive. |
| `notes` | Free text, at most 500 characters. Evidence is described here. |
| `status` | `pending`, `approved`, `rejected` or `cancelled`. |
| `requested_by` | Who asked for the suspension. |
| `decided_by`, `decided_at`, `decision_note` | Who approved or rejected it, when, and any note. A note is required when rejecting. |
| `cancelled_by`, `cancelled_at`, `cancel_reason` | Who cancelled an approved suspension, when and why. A reason is required. |

**Rules:**
- `starts_on` must not be before the agreement starts.
- `ends_on` must not be before `starts_on`, must be at most 90 days after it, and must not be after the agreement's end if the agreement has ended.
- No overlap with another pending or approved suspension of the same agreement. The error is 422 "This overlaps another suspension ({from}–{to})."
- Past and future dates are allowed. Future days take effect as they arrive.
- An ended agreement takes no new suspensions.

**Ledger.** Paused days for an agreement are the union of:
- the vehicle's maintenance and accident days (V2);
- the days of approved suspensions that have not been cancelled.

A day counts once. Period statuses are unchanged: a fully paused period shows **Paused**.

**Permission `suspensions.approve`:** "Approve or reject rent suspensions". Admin base only, vehicle businesses only, and in the admin defaults.

**API:**

| Endpoint | Permission | Behaviour |
|---|---|---|
| `POST /rental-agreements/{id}/suspensions` | `rent.manage`, no-dups | Creates a suspension, approved at once when the user holds `suspensions.approve`. |
| `POST /rent-suspensions/{id}/approve` | `suspensions.approve` | Pending only, else 422 "Only a pending suspension can be approved." Overlap is checked again. |
| `POST /rent-suspensions/{id}/reject` | `suspensions.approve` | `{note}` is required. Pending only. |
| `POST /rent-suspensions/{id}/cancel` | `suspensions.approve` | `{reason}` is required. Approved only. |

`GET /rental-agreements/{id}` adds `suspensions` (newest first, with names). `GET /rental-agreements` totals add `pending_suspensions`.

**UI:**
- The agreement page gets a **Pause rent** button and a **Suspensions** table showing status chips and Approve, Reject and Cancel actions.
- The Rent page shows "Suspensions waiting: N" when any are pending and the user can approve.

### Part 2: Vehicle replacement

**Table `rental_vehicle_changes`** (a tenant table) records:
- `rental_agreement_id`;
- `from_assignment_id` and `to_assignment_id`;
- `from_vehicle_id` and `to_vehicle_id`;
- `changed_on` (date);
- `reason` (required, at most 500 characters);
- `changed_by`.

**Service `RentalAgreements::replaceVehicle(agreement, newVehicle, date, reason, user)`** runs in one transaction:
1. Lock the agreement.
2. Check that the agreement is active and has an open assignment. The new vehicle must be `available`, with no open assignment, and different from the current one.
3. The `date` is not in the future. It is on or after the current assignment's start, and after the previous vehicle change (no two changes on one day).
4. End the old assignment on `date`, with reason "Replaced by {plate}: {reason}", **without ending the agreement**. `AssignmentService::end` gains a `keepRent` flag.
   - The old vehicle goes `assigned → available`.
   - Maintenance and accident statuses stay, as in V1.
5. Assign the driver to the new vehicle from `date` (`AssignmentService::assign`).
6. Re-point the agreement: `vehicle_assignment_id` and `vehicle_id` take the new values.
7. Insert the `rental_vehicle_changes` row.

**Ledger.** The agreement's vehicle timeline is:
- the first `from_vehicle_id` from the agreement start;
- each `to_vehicle_id` from its `changed_on` onward.

Vehicle paused days are taken from the vehicle in use on each day; `changed_on` belongs to the new vehicle. Without changes, the timeline is the agreement's single vehicle (V2 behaviour).

**API:** `POST /rental-agreements/{id}/replace-vehicle` with `{vehicle_id, changed_on, reason}`. It needs `rent.manage` and `assignments.manage`, and is in the no-dups group. `GET /rental-agreements/{id}` adds `vehicle_changes`.

**UI:**
- The agreement page gets a **Replace vehicle** button, which opens a dialog listing available vehicles, a date (default today) and a reason.
- A **Vehicle history** table shows the changes.

**Known limit:** the rent card on the old vehicle's page no longer shows the agreement, because it follows the current vehicle. The old vehicle's assignment history still shows the driver.

### Part 3: Collection reconciliation

**Report:** `GET /rent-reconciliation?from=&to=` needs `rent.view`. The range is at most 366 days, and `to` must not be after today. It returns:
- **`expected`**: the sum of `due` over ledger periods with `due_on` in the range, across all agreements. This is rent that fell due in the period.
- **`collected`**: approved, not voided payments with `paid_on` in the range, as per-method rows `{method, name, count, amount}` plus a total.
- **`pending`**: the count and amount of pending payments in the range.
- **`voided`**: the count and amount of voided payments in the range.
- **`difference`**: `collected - expected`. A positive number means advances or older arrears were collected; a negative number means a shortfall.
- **`closed`**: the closed reconciliation covering the whole range exactly, if there is one, else null.
- **`overlaps`**: the closed reconciliations that overlap the range.

**Table `rent_reconciliations`** (a tenant table) records:
- `from_date` and `to_date`;
- a snapshot: `expected`, `collected` and the per-method JSON;
- `counted` as JSON per method code, where the amount is entered by the owner and may be null;
- `notes`;
- `closed_by` and `closed_at`;
- `reopened_by`, `reopened_at` and `reopen_reason`.

A reconciliation is closed while `reopened_at` is null. Closed ranges may not overlap; the error is 422 "This period overlaps a closed reconciliation ({from}–{to}).".

**Permission `rent.reconcile`:** "Close and reopen rent reconciliations". Admin base only, vehicle businesses only, and in the admin defaults.

**API:**

| Endpoint | Permission | Behaviour |
|---|---|---|
| `POST /rent-reconciliations` | `rent.reconcile`, no-dups | Body `{from, to, counted: {code: amount|null}, notes}`. Snapshots the report. |
| `POST /rent-reconciliations/{id}/reopen` | `rent.reconcile` | `{reason}` is required. |
| `GET /rent-reconciliations` | `rent.view` | Lists them, newest first. |

**Lock.** These actions on a payment whose `paid_on` falls in a closed range are refused with 422 on `paid_on` or `payment`: "{date} is in a closed reconciliation ({from}–{to}). Reopen it first.":
- recording a payment;
- approving, rejecting or voiding one.

Resending an SMS and printing a receipt stay allowed. Agreement corrections and suspensions are not locked: they change dues, not collections. This is a known limit; the closed snapshot keeps what was expected at closing.

**UI:**
- A new page `/rent/reconciliation`, linked from the Rent page header as "Reconcile", shows:
  - presets Today, This week, This month, Last month and Custom;
  - the figures;
  - a per-method table (Collected, Counted input, Difference);
  - notes, and **Close period**;
  - closed periods listed below with Reopen.
- A closed range shows its snapshot and a "Closed by X on DATE" banner.

## Tests

**Backend (Pest):**
- Suspensions: the permission matrix, approval states, overlap rules, ledger effects (including a union with vehicle pauses), and cancellation restoring dues.
- Replacement: the happy path, refusals (unavailable vehicle, same vehicle, future date, date before the assignment, ended agreement), vehicle statuses, the timeline pause, and arrears unchanged across the swap.
- Reconciliation: the figures, method grouping, close and overlap rules, the lock on record, approve, reject and void, reopen releasing the lock, and RLS isolation.

**Vitest:**
- the dialogs and tables;
- the Reconciliation page figures and close and reopen;
- buttons hidden by permission.

## Left to the builder

- Exact layouts. Match V2/V3.
- Where the services live: `app/Services/Rent/`.
