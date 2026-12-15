# Vehicle V5: vehicle expenses, incidents and expiry reminders

**Date:** 2026-12-15.
**Follows:** Vehicle V4, pushed at 0e33eb4.
**Source:** `Documentations/BIASHARA-KIDIGIT_Vehicle_SRS.docx`, sections FR-11 (expenses), FR-12 (incidents) and FR-13 (expiry alerts).

The owner asked for sensible defaults, as with V3 and V4. Every decision below is **Claude's call** unless it is credited to the SRS.

## Why

A vehicle owner today can see rent coming in, but nothing about money going out (repairs, insurance, fuel), what happened to a vehicle (accidents, theft), or what is about to expire (insurance, road licence, inspection). V5 records all three. V6 then builds profitability and the dashboard on top of them.

## Goals

1. **Expenses (FR-11).** Record what was spent:
   - on a vehicle or on the business as a whole;
   - by category: maintenance, repair, insurance, fuel, permit, personnel, accident recovery, transfer, other;
   - with who bears the cost: the business or the driver;
   - with method and reference.

   Expenses are voided with a reason, never edited or deleted. The list shows totals by category for any date range.
2. **Incidents (FR-12).**
   - Record each accident, theft, breakdown, repossession or other incident.
   - Each incident keeps: date, location, driver, police reference, estimated loss, insurance claim (reference, status, amount received), description, and a resolution with its date.
   - Recording one can also set the vehicle's status: accident → *accident*, theft → *stolen*, breakdown → *maintenance*. Doing so uses V1's rules, so stolen ends the assignment and rent. It needs `fleet.manage`, the permission of V1's status change (found by a security review).
   - Repossession needs authority (SRS): only `fleet.manage` holders may record it, and an authorisation reference is required.
3. **Expiry reminders (FR-13).**
   - Dated reminders on a vehicle (insurance, road licence, permit, inspection, service, other), each with a "remind me N days before" setting (default 14).
   - Drivers' licence expiry (already stored in V1) appears automatically.
   - A **Due soon** list shows what is overdue or inside its reminder window.
   - **Mark done** closes a reminder and can create the next one, for example next year's insurance.
   - The Fleet page shows how many are due.

## Non-goals

These are left for later:
- vehicle profit and loss, and the dashboard (V6);
- charging driver-borne expenses to the driver's rent;
- mileage-based reminders (no odometer is recorded yet);
- SMS or e-mail reminders (in-app only);
- file uploads attached to incidents (use the vehicle's documents);
- ownership transfer (FR-14).

## Anti-goals

- An expense changing rent figures.
- An incident silently changing a vehicle's status: the status changes only when the user ticks the option.
- Losing history: expenses are voided rather than deleted, and incidents are resolved rather than deleted.

## Approaches considered

| Part | Chosen | Rejected and why |
|---|---|---|
| Expenses | **A new `vehicle_expenses` table.** | Reusing retail `expenses`: those are tied to shops (`location_id`), have their own permissions and screens, and are retail-only. Mixing the two would leak retail rules into vehicles. |
| Incident and status | **Optional "also set vehicle status" on the incident.** It calls `VehicleStatusService`. | Changing the status automatically: a minor accident may not stop the vehicle. Never linking them: double entry for the common case. |
| Reminders | **A generic `fleet_reminders` table, plus driver licence expiry read live.** | Adding insurance and licence columns to `vehicles` covers fewer cases, and the "done → next one" history is lost. |

## Design

### Permissions (vehicle businesses only, admin base, all in the admin defaults)

| Key | Label | Group |
|---|---|---|
| `fleet.expenses` | Record and void vehicle expenses | Fleet |
| `fleet.incidents` | Record and resolve vehicle incidents | Fleet |

Reminders use the existing `fleet.manage`. Reading any of the three needs `fleet.view`.

### Part 1: Expenses

**Table `vehicle_expenses`** (tenant, RLS, admin policy):

| Column | Meaning |
|---|---|
| `vehicle_id` | Nullable; null means a business-wide expense. |
| `category` | One of the nine categories above. |
| `amount` | Greater than 0. |
| `spent_on` | Not in the future. |
| `borne_by` | `business` or `driver`. Default `business`. |
| `driver_id` | Optional. Defaults to the vehicle's current driver when borne by the driver. |
| `payment_method` | Optional; a payment method code. |
| `reference` | Optional. |
| `description` | Required, at most 500 characters. |
| `recorded_by` | Who recorded it. |
| `voided_at`, `voided_by`, `void_reason` | Set when voided. |

**API:**

| Endpoint | Permission | Notes |
|---|---|---|
| `GET /vehicle-expenses` | `fleet.view` | Filters: `vehicle_id`, `category`, `from`, `to` and `include_voided`. Paginated 50. Returns `totals: {amount, by_category: [{category, amount, count}]}` over the whole filtered set, excluding voided expenses. |
| `POST /vehicle-expenses` | `fleet.expenses` | In the no-dups group. |
| `POST /vehicle-expenses/{id}/void` | `fleet.expenses` | `{reason}` is required. |

### Part 2: Incidents

**Table `vehicle_incidents`** (tenant):

| Column | Meaning |
|---|---|
| `vehicle_id` | Required. |
| `driver_id` | Nullable. Defaults to the driver on that date's open assignment if one exists. |
| `type` | `accident`, `theft`, `breakdown`, `repossession` or `other`. |
| `occurred_on` | Not in the future. |
| `location` | Optional. |
| `description` | Required. |
| `police_reference` | Optional. |
| `authorization_reference` | Required for repossession. |
| `estimated_loss` | Optional, ≥ 0. |
| `insurance_claim_reference` | Optional. |
| `insurance_status` | `none`, `claimed`, `paid` or `rejected`. Default `none`. |
| `insurance_amount` | Optional, ≥ 0. |
| `status` | `open` or `resolved`. |
| `resolution` | Text, set on resolving. |
| `resolved_on` | Date, set on resolving. |
| `resolved_by` | Who resolved it. |
| `reported_by` | Who recorded it. |

**API:**

| Endpoint | Permission | Notes |
|---|---|---|
| `GET /vehicle-incidents` | `fleet.view` | Filters: `vehicle_id`, `status` and `type`. Newest first, paginated 50. |
| `POST /vehicle-incidents` | `fleet.incidents` | No-dups. A repossession also needs `fleet.manage`, else 403. Optional `set_vehicle_status: true` applies the mapping for accident, theft and breakdown. Repossession and other change no status. The status change goes through `VehicleStatusService` with the reason "Incident: {type}", in the same transaction; a refused transition (for example, the vehicle is already stolen) fails the whole request with V1's message. |
| `PATCH /vehicle-incidents/{id}` | `fleet.incidents` | Updates the insurance fields, police reference, location, description and estimated loss. Not allowed on a resolved incident. |
| `POST /vehicle-incidents/{id}/resolve` | `fleet.incidents` | `{resolution, resolved_on}`. Open incidents only. |

### Part 3: Reminders

**Table `fleet_reminders`** (tenant):

| Column | Meaning |
|---|---|
| `vehicle_id` | Required. |
| `kind` | `insurance`, `road_licence`, `permit`, `inspection`, `service` or `other`. |
| `title` | Optional. Defaults to the kind's label. |
| `due_on` | The date the item expires or is due. |
| `remind_days_before` | 0–180, default 14. |
| `notes` | Optional. |
| `done_at`, `done_by`, `done_note` | Set when marked done. |
| `created_by` | Who created it. |

**API:**

| Endpoint | Permission | Notes |
|---|---|---|
| `GET /fleet-reminders` | `fleet.view` | Filters: `vehicle_id`, `state` (`open` by default, `done` or `all`). Sorted by `due_on`. |
| `GET /fleet-reminders/due` | `fleet.view` | The **Due soon** list: open reminders with `due_on - remind_days_before <= today`, plus active drivers whose `licence_expiry` is within 30 days or past. Each row has `{source: reminder|licence, id, title, vehicle\|driver, due_on, days_left}`, sorted by `due_on`. |
| `POST /fleet-reminders` | `fleet.manage` | |
| `PATCH /fleet-reminders/{id}` | `fleet.manage` | Open reminders only. |
| `POST /fleet-reminders/{id}/done` | `fleet.manage` | `{note?, next_due_on?}`. With `next_due_on` (which must be after `due_on`), a new reminder is created with the same vehicle, kind, title, notes and days-before. |
| `DELETE /fleet-reminders/{id}` | `fleet.manage` | Open reminders only. A reminder entered by mistake can be deleted; it has no money attached. |

`GET /vehicles/summary` gains `reminders_due` (the count of the Due soon list).

### Frontend

**Sidebar** (vehicle businesses), after Rent:
- **Expenses** (`fleet.view`): `/vehicle-expenses` (*built that way*: retail already uses `/expenses`).
- **Incidents** (`fleet.view`): `/incidents`.
- **Reminders** (`fleet.view`): `/reminders`.

**Expenses page:**
- Filters: vehicle, category and date range (this month by default).
- Cards: total, and the top categories.
- A table, with Void for `fleet.expenses` holders.
- An **Add expense** dialog: vehicle (or "Whole business"), category, amount, date, borne by, method, reference and description.

**Incidents page:**
- Filters: status and type.
- A table with chips.
- An **Add incident** dialog. It adds a "Set the vehicle to Accident/Stolen/Maintenance" checkbox for the three mapped types, and an authorisation reference field for repossession.
- Row actions: Edit insurance and details, and Resolve.

**Reminders page:**
- **Due soon** at the top, with overdue rows in red.
- All open reminders below.
- Actions: Add reminder, Mark done (optionally with the next due date), Edit and Delete.

**Fleet page:** a banner "N reminders due" linking to `/reminders`.

**Vehicle detail page:** links to the vehicle's expenses, incidents and reminders (`?vehicle_id=`).

### Tests

**Backend (Pest):**
- permissions and business-type gating;
- expenses: validation, totals by category, voiding;
- incidents: the default driver, the status mapping (including stolen ending the agreement), repossession authority, the resolve and patch rules;
- reminders: the due window, licence expiry, done with next, delete rules;
- `summary.reminders_due`;
- RLS isolation.

**Vitest:** each page renders, each dialog submits the right body, and the action buttons are hidden by permission.

## Left to the builder

- Exact layouts, matching V1–V4.
- Category and kind labels in English.
- Where the services live: `app/Services/Fleet/`.
