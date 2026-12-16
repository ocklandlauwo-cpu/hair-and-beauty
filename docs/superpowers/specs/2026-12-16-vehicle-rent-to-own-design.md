# Vehicle: rent-to-own contracts and ownership transfer

**Date:** 2026-12-16. **Follows:** Vehicle V7 and hardening batch 3 (pushed at de83d00).

**Source:** `Documentations/BIASHARA-KIDIGIT_Vehicle_SRS.docx`:
- business model "Rent-to-own: periodic payments toward a fixed contractual amount; legal ownership transfer follows clearance and approval";
- contract terms (§2): cash value, total contract amount, optional deposit;
- BR-13–15: purchase deposits reduce the balance, security deposits stay separate, any excess is held for refund;
- FR-08: rent-to-own schedules extend during suspensions without increasing the amount;
- FR-14: ownership transfer;
- the worked example.

The owner chose rent-to-own as the next project, with sensible defaults as before. Every decision below is **Claude's call** unless the SRS is cited.

## Why

Some owners sell vehicles to drivers in instalments rather than renting them forever. The driver pays a fixed total (for example TZS 2,400,000 for a motorcycle that cost 1,200,000), daily or weekly. When the total is paid, the vehicle becomes the driver's. Today the system only knows open-ended rent, so the owner cannot see:
- how much of the contract is left;
- when it will be paid off;
- when to hand over the vehicle.

## Goals

1. **A rent-to-own agreement.** It is a rent agreement with `kind = rent_to_own` and three extra amounts:
   - **contract total** (required, the price the driver pays in full);
   - **purchase deposit** (optional, paid up front, counts toward the total; SRS);
   - **cash value** (optional, what the vehicle is worth today; used only for the owner's margin).

   The existing **security deposit** (`deposit_amount`) stays separate and refundable (SRS).
2. **Instalments stop at the total.**
   - The instalments are the usual rent terms (daily or weekly amount, due day, grace).
   - Dues are scheduled until the sum of instalments reaches **contract total − purchase deposit**. The last instalment is only what is left. Nothing is due after that.
   - Paused days (vehicle repairs, approved suspensions) push the schedule later without raising the total (FR-08), because only scheduled days carry dues.
3. **Balances.** The **remaining balance** is contract total − purchase deposit − approved payments, never below 0. It is shown beside arrears, which are computed as today. Paid beyond the total = **overpaid, to refund** (SRS), shown and never counted as rent. The **expected payoff date** is projected from the current instalment and frequency, ignoring future pauses.
4. **Ownership transfer (FR-14).**
   - When the remaining balance is 0, **Transfer ownership** appears on the agreement.
   - It records the transfer date, a reference (legal document or receipt number) and notes. It ends the assignment and the agreement (status **completed**) and sets the vehicle to **transferred**.
   - A transferred vehicle is not counted against the plan's vehicle limit (SRS), cannot be assigned or have its status changed, and keeps all its history.
   - Permission: `rent.manage` plus `fleet.manage` (the owner's approval, SRS).
5. **Visibility.**
   - **Rent list and agreement page:** a "Rent-to-own" chip, the contract figures, a progress bar ("paid 60% of 2,400,000"), the remaining balance and the expected payoff date.
   - **Dashboard:** a "Remaining on rent-to-own" figure.
   - **Reports:** a new **Rent-to-own contracts** report (driver, vehicle, total, paid, remaining, arrears, expected payoff, status).
   - **Driver portal:** "Remaining to own: TZS …" in the driver's language.

## Non-goals

- Converting an existing rental into rent-to-own (create the new agreement on a new assignment instead).
- Monthly or custom payment calendars (still daily or weekly).
- Contract PDFs and signatures.
- Repossession flows (an incident type already exists).
- Interest or penalties (BR-10–12: no automatic penalties).
- Changing the contract total after payments, except by an audited correction.

## Anti-goals

- A rent-to-own driver owing more than the contract total.
- Paused days adding to the total.
- A transferred vehicle being assigned again or counting against the plan.
- Losing history at transfer.

## Approaches considered

| Decision | Chosen | Rejected and why |
|---|---|---|
| Data model | **A `kind` column on `rental_agreements` plus the contract amounts.** Terms, payments, suspensions, replacements, reconciliation, receipts and SMS all work unchanged. | A separate contracts table: every V2–V7 feature would need a second path. |
| Cap | **In `RentSchedule::build`, cut the dues when they reach the cap.** The last period carries only the remainder, and no periods follow. | Computing "remaining" only for display: arrears would keep growing after the total was reached. |
| Transfer | **An action on the agreement** that ends the assignment and agreement and sets vehicle status `transferred`, using the V1/V2 rules inside one transaction. | A plain status change: no record of who approved it, when, or with what reference. |

## Design

### Data (one migration)

- **`rental_agreements` gains:**
  - `kind` (`rent` | `rent_to_own`, default `rent`; existing rows stay `rent`);
  - `contract_total` (numeric, required exactly for rent-to-own, > 0);
  - `purchase_deposit` (default 0, ≥ 0, below `contract_total`);
  - `cash_value` (nullable, ≥ 0);
  - `transferred_on` (date);
  - `transfer_reference`;
  - `transfer_notes`;
  - `transferred_by`.

  `status` gains `completed`. Checks: rent rows carry no contract amounts; `completed` exactly when `transferred_on` is set.
- **`vehicles.status`** gains `transferred`. `Vehicle::COUNTED` is unchanged, so `transferred` is not counted.
- **Corrections:** the correctable fields add `contract_total`, `purchase_deposit` and `cash_value`. Each is audited. The purchase deposit must stay below the total. *(Built that way: a total lowered below what was paid is allowed and shows as overpaid, to refund, rather than being refused.)* A completed (transferred) agreement cannot be corrected.

### Ledger

`RentSchedule::build(…, ?int $capCents)` cuts the dues as described. The ledger totals add:
- `contract_total`;
- `remaining` = max(0, cap − paid);
- `overpaid` = max(0, paid − cap);
- `paid_off` (bool);
- `expected_payoff_on`: the due date of the period in which the scheduled dues would reach the cap at the current instalment. It is null when the agreement is paid off, or when the agreement is rent.

For rent-to-own, `credit` (paid ahead) is still `paid − due_to_date` while not paid off; once paid off it equals `overpaid`.

### API

**Create** (`POST /rental-agreements`, and `rent` inside `POST /assignments`): optional `kind`, `contract_total`, `purchase_deposit` and `cash_value`. They are validated with `RentTermsRules`.

**Agreement rows and detail** add:
- `kind`, `contract_total`, `purchase_deposit`, `cash_value`, `remaining`, `overpaid`, `paid_off`, `expected_payoff_on`;
- transfer details on completed agreements.

**`POST /rental-agreements/{id}/transfer` `{transferred_on, reference, notes}`:**
- Permissions: `rent.manage` and `fleet.manage`.
- Refused unless the agreement is rent-to-own, active and paid off; `transferred_on` is not in the future and not before the agreement start.
- Ends the assignment on that date with reason "Ownership transferred" through `AssignmentService::end(keepRent: true)`.
- Sets the agreement to `completed` with the transfer fields, and the vehicle status to `transferred` (history row "Ownership transferred to {driver}").

**Vehicle status rules:** a transferred vehicle refuses status changes, assignment and replacement (422 "This vehicle was transferred to its driver.").

**Other endpoints:**
- `GET /vehicle-dashboard` `money` adds `remaining_to_own`.
- New report `rent-to-own` (`rent.view`).
- The portal's `overview` adds `kind`, `remaining`, `contract_total`, `expected_payoff_on`.

### Frontend

- **Rent terms fields:** an "Agreement type" choice (Rent / Rent-to-own). Rent-to-own shows Contract total, Purchase deposit and Cash value (optional), plus a live line such as "Instalments: 2,400,000 − 200,000 = 2,200,000 at 10,000 / day ≈ 220 days".
- **Rent list:** a "Rent-to-own" chip and a "Remaining" column.
- **Agreement page:** contract card, progress bar, expected payoff, overpaid warning, **Transfer ownership** dialog (when paid off), and the completed banner with the transfer details.
- **Vehicle page:** the status chip "Transferred".
- **Dashboard and reports:** the new figure and report.
- **Portal Home:** "Remaining to own".

## Tests

**Backend (Pest):**
- the cap, including the SRS example: 2,400,000 at 10,000 daily, after 30 days with 250,000 paid, gives arrears 50,000 and remaining 2,150,000;
- pauses extend the schedule without adding to the total;
- remaining, overpaid and expected payoff;
- validation and corrections;
- transfer: rules, permissions, effects and history;
- a transferred vehicle is uncounted, unassignable and has locked status;
- the dashboard figure, the report and the portal fields;
- rent agreements unchanged (the existing suite).

**Vitest:** the type choice and fields, the progress and transfer dialog, the chip and column.

## Left to the builder

- Layout.
- The exact wording of the projection line.
