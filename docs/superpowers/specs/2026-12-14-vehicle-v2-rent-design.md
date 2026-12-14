# Vehicle V2 — Rental agreements, dues, basic payments, arrears

**Date:** 2026-12-14 · **Status:** awaiting approval · **Source:** `Documentations/BIASHARA-KIDIGIT_Vehicle_SRS.docx` (FR-06 rental terms, BR-01–06, BR-10, BR-13, rental example) · **Builds on:** [2026-12-10-vehicle-v1-fleet-design.md](2026-12-10-vehicle-v1-fleet-design.md)

## Intent

Vehicle owners rent motorcycles, Bajaj and Coasters to drivers who pay rent on a fixed schedule. V1 records who drives what. V2 records **what each driver owes and what they paid**, so the owner can see at a glance **who is behind and by how much**.

Owner decisions in this conversation:

- **Rent pauses while the vehicle is in `maintenance` or `accident`** (answers the question V1 left open).
- **V2 includes basic payment recording** (moved forward from V3) so arrears are real from day one. Receipts, payment approval, payment SMS and formal reversals stay in V3.
- **Approach B:** a rental agreement is its own record, linked to an assignment, with dated terms.

## Goals

- When assigning a driver, the owner enters the rent terms; an agreement is created with the assignment.
- Existing open V1 assignments can be given an agreement afterwards.
- The system works out the dues per period from the terms, the pauses and the agreement's dates — nobody enters dues by hand.
- Staff record payments (amount, date, method, reference). Payments pay the **oldest unpaid period first** (SRS BR-04).
- A **Rent** page lists every agreement with its arrears, and the owner can filter to "behind only".
- A rent change starts new terms from a chosen date; past periods keep their old amount.

## Non-goals (V2)

- Rent-to-own, contract totals, purchase deposits, ownership transfer (V6).
- Contract PDF generation, bilingual contracts, signatures, owner approval workflow, contract versions beyond the dated terms (later; the signed copy can be uploaded as a document).
- Receipts, payment approval, payment SMS, reversals with approver (V3).
- Suspensions requested/approved by people, back-dated pauses, replacement vehicles, reconciliation (V4). In V2 a pause comes **only** from the vehicle's live status.
- Penalties or late fees — never automatic (SRS BR-10–12).
- Monthly or custom-day schedules (later).
- Security-deposit refunds or using the deposit against arrears.
- Reports/exports and dashboard charts (V6).

## Anti-goals

- One business seeing another's agreements or payments: every new table carries `business_id`, the `business_isolation` RLS policy and composite FKs; `TenantSchemaGuardTest` must pass.
- One driver's payment or credit reducing another driver's arrears (SRS). Payments belong to one agreement.
- Changing rent silently rewriting history: closed periods never change amount because of a later term change. The **only** way past dues change is an explicit, logged correction (§1, owner decision).
- A payment disappearing without trace: payments are never hard-deleted.
- Retail businesses seeing or reaching any of this (V1 gating applies: `business.type:vehicle` on all routes).

## Approaches considered

| | Approach | Trade-off | Result |
|---|---|---|---|
| A | Rent terms stored on the assignment | Simplest, but a rent change overwrites the old terms and past dues | Rejected |
| **B** | **Agreement record linked to the assignment, with dated terms; deposit separate; signed copy via documents** | A little more structure; keeps history right; PDF/approval can be added later without rework | **Chosen by owner** |
| C | Full SRS contract workflow (draft → PDF → sign → approve → activate, many statuses) | Much bigger; mainly needed for rent-to-own | Rejected for V2 |

Dues computed on the fly vs stored instalment rows: *Claude's call* — **computed on the fly** (see §3). The inputs (terms, status history, payments) are all stored and never rewritten, so the result is always the same; nothing goes stale when a vehicle goes into or out of the garage, and no scheduled job is needed.

## Design

### 1. Data (all tenant tables: `business_id`, RLS `business_isolation`, composite FKs `(x_id, business_id)`, timestamps — same pattern as `create_fleet_tables`)

**rental_agreements**
- `vehicle_assignment_id` (unique — one agreement per assignment), `vehicle_id`, `driver_id` (copied from the assignment for querying), `starts_on` (date, ≥ assignment `starts_on`, ≤ today), `ends_on` (date, null while open), `deposit_amount` numeric(18,2) ≥ 0 default 0, `notes`, `created_by`, `ended_by`.
- **status** `active | ended` (derived from `ends_on`, stored for filtering; CHECK).
- Ends automatically when its assignment ends: `ends_on` = assignment `ends_on`, in the same transaction (`AssignmentService::end` and the stolen/disposed path in `VehicleStatusService`). Not ended any other way in V2 (*Claude's call*: ending rent without ending the assignment is a V4 suspension case).
- Never deleted.

**rental_terms** (dated terms; first row created with the agreement)
- `rental_agreement_id`, `effective_from` (date), `frequency` `daily | weekly` (CHECK), `amount` numeric(18,2) > 0 (rent per period), `due_weekday` smallint 1–7 ISO (required for weekly, null for daily; CHECK), `grace_days` smallint 0–30 default 0, `created_by`.
- Unique `(rental_agreement_id, effective_from)`.
- First row: `effective_from` = agreement `starts_on`.
- A **rent change** adds a row. The chosen date must be ≥ today and > the latest row's `effective_from`; it is **snapped forward to the start of the next period** under the current terms (the period that contains the chosen date keeps the old terms) (*Claude's call*: keeps every period under one set of terms; no split periods). The UI shows the snapped date before saving. Only a future-effective row (not yet started) may be deleted, to undo a mistake.

**Corrections (owner decision: correct any time, with a record)**
- A user with `rent.manage` can correct, at any time and on active or ended agreements:
  - the agreement's `starts_on` (still ≥ assignment `starts_on`, ≤ today, ≤ `ends_on`; the first term's `effective_from` moves with it);
  - any term row's `amount`, `frequency`, `due_weekday` and `grace_days`, including terms already in the past.
- A **reason is required**. Dues, arrears and the schedule are recomputed from the corrected values (nothing is stored, so nothing else changes).
- Each correction writes one row per changed field to **rental_corrections**: `rental_agreement_id`, `rental_term_id` (nullable), `field`, `old_value`, `new_value` (text), `reason`, `corrected_by`, `created_at`. Never edited or deleted. Shown on the agreement detail as "Correction history".
- A correction is distinct from a **rent change** (below): a change is a new price from a future date; a correction says the recorded value was wrong.
- Not correctable in V2 (*Claude's call*): a later term's `effective_from` (delete-if-future covers mistakes there), `ends_on` (follows the assignment), payments (void and re-record instead).

**rent_payments**
- `rental_agreement_id`, `driver_id` (copied), `amount` numeric(18,2) > 0, `paid_on` (date, ≤ today, ≥ agreement `starts_on`), `payment_method` (code of an **active** `PaymentMethod` of the business — the V1 seeded methods), `reference` (nullable; **unique per business when present**, case-insensitive, among non-voided payments — SRS BR-07), `notes`, `recorded_by`.
- **Void** instead of delete: `voided_at`, `voided_by`, `void_reason` (required). A voided payment stays visible (struck through) and counts for nothing (*Claude's call*: V2's stand-in for V3 reversals; V3 adds approval on top).
- Payments may be recorded against an **ended** agreement (a driver settling old arrears).

Money: TZS, stored numeric(18,2); every computed period amount is **rounded half-up to whole shillings** (*Claude's call*; TZS has no cents in practice).

### 2. Schedule — periods

Time zone for every date: `VehicleStatusService::TIMEZONE` (Africa/Dar_es_Salaam). Rent is paid **at the end of the period it covers** (*Claude's call*: drivers pay after working the days).

- **Daily:** each calendar day is a period; its due date is that day.
- **Weekly:** periods end on `due_weekday`. Each period covers the 7 days ending on the due date. The **first period** runs from `starts_on` to the first `due_weekday` on/after `starts_on` and is pro-rated by days (e.g. start Wednesday, due Saturday → 4 days → 4/7 of the rent).
- **Agreement end:** the last period stops at `ends_on` (inclusive) and is pro-rated; its due date is `ends_on`.
- **Term change:** the old terms' last period ends the day before the new `effective_from`; the new schedule starts on `effective_from` (a weekly first period is pro-rated as above).
- Periods are generated up to and including the period that contains today. A period is **due on its due date** — a period whose due date is today counts as due today (so daily rent is always due the same day). The only "current" (accruing, not yet due) period is a weekly one whose due date is after today (*Claude's call*). In the SRS example, day 30 is today and counts.

### 3. Dues, pauses, payments, arrears

- **Paused day:** a calendar day on which the vehicle was in `maintenance` or `accident` for **any part of the day**, read from `vehicle_status_changes` (`created_at` converted to the business time zone) (*Claude's call*: favours the driver; the day the bike enters the garage and the day it comes back are both free). Days before the agreement's `starts_on` don't matter.
- **Period due** = `round(amount × (unpaused days in period ÷ period length))`, where period length is 1 (daily) or 7 (weekly). A fully paused period is due 0 and shown as "paused". Example (owner-approved): weekly 70,000, 2 paused days → 50,000.
- **Allocation (BR-04–06):** non-voided payments, summed, pay periods oldest-due-first. Each period shows *paid / partly paid / unpaid / paused / current*. Not stored — computed (no allocation table in V2; V3 may add one for receipts).
- **Totals per agreement:**
  - **Due to date** = sum of dues of periods whose due date ≤ today.
  - **Paid** = sum of non-voided payments.
  - **Arrears** = max(0, sum of dues of periods whose due date + `grace_days` < today − Paid). *Grace uses the terms the period was created under.*
  - **Credit** (advance) = max(0, Paid − Due to date) — shown as "ahead by".
  - **Days overdue** = days since the **due date** (not since grace ended) of the oldest period not fully paid; shown only once that period is past grace, otherwise 0 (*Claude's call*: matches how owners talk — "he's 10 days late").
- Deposit is shown on the agreement only; it never counts as rent (SRS BR-13).
- Example check (SRS rental example): daily 15,000 × 30 days = 450,000 due; 400,000 paid → arrears 50,000.

Calculation lives in one service (e.g. `RentLedger`) used by every endpoint and covered by unit tests on the examples above, pauses, pro-rating, term changes, grace and voids.

### 4. Permissions (new keys in `Permissions`, group **Rent**, `allowed_bases` admin only, `types` vehicle, all in `DEFAULTS['admin']`)

- `rent.view` — see agreements, schedules, payments, the Rent page and arrears.
- `rent.manage` — create agreements, change rent, correct terms and start date, set deposit/notes.
- `payments.record` — record payments.
- `payments.void` — void a payment.

*Claude's call:* separate keys so a "Collection Officer" role can view and record but not void or change rent. Existing custom roles get none of these until edited; built-in admin gets all (same migration pattern as `seed_builtin_role_permissions`).

### 5. Behaviour around V1

- **Assign dialog** gains rent fields: frequency, amount, due weekday (weekly), grace days, deposit, agreement start (defaults to the assignment start). Rent fields are **required** when the user has `rent.manage`; a user without it assigns as in V1 and the agreement is added later (*Claude's call*). Assignment and agreement are created in one transaction.
- **Open assignment without an agreement** (all V1 data): flagged "No rent agreement" on the Rent page, vehicle and driver pages, with an **Add agreement** action (start ≥ assignment start, ≤ today; past periods are computed from that start).
- **Ending an assignment** ends its agreement on the same date; outstanding arrears remain and are still shown.
- **Status `stolen`/`disposed`** ends the assignment (V1) and therefore the agreement.
- Assignments still can't be deleted; agreements neither.

### 6. Screens (vehicle business)

- **Sidebar:** **Rent** added after Assignments (needs `rent.view`).
- **Rent page:**
  - Table per agreement: driver, phone, vehicle plate, rent (amount / frequency), due to date, paid, **arrears**, ahead by, days overdue, status. Default sort: arrears descending.
  - Filters: active/ended, "behind only", search by driver or plate. Totals row: total arrears, total ahead.
  - **Record payment** button (row and page level): pick agreement (search by driver/plate), amount, date (default today), method, reference, notes.
  - Banner listing open assignments without an agreement.
- **Agreement detail:** terms history (with **Change rent** and **Correct** per term / on the start date, reason required), correction history, deposit, schedule table (period dates, due, paused days, paid, status), payments list (with **Void**, reason required), totals; link to the signed copy uploaded as a driver/vehicle document (kind `other`) (*Claude's call*: no new document kind).
- **Driver detail / vehicle detail:** a Rent card — current agreement, arrears, ahead by, link to the agreement; past agreements listed.
- **Fleet summary:** add "Total arrears" and "Drivers behind" counts.
- **Ended agreements in the headline figures** (*Claude's call*): Total arrears, Drivers behind and the "behind only" filter **include** ended agreements that still have arrears — money is owed either way. The Rent page shows ended rows with an "Ended" badge, and the Fleet summary splits the total as "of which from ended agreements".

### 7. Rollout

- One migration: the four tables (agreements, terms, corrections, payments), RLS policies and grants (as `create_fleet_tables`), permission seeding for built-in admin. No data backfill (V1 assignments stay without agreements until added).
- Runbook in `ops/runbooks/` following the V1 vehicle runbook.
- Tests: TenantSchemaGuardTest; RLS isolation per table; type gating (retail → 403); permission gating per key; `RentLedger` unit cases (pro-rated first/last week, pauses incl. same-day enter/leave, term change snapping, grace, advance, void, ended agreement, SRS rental example); assignment end/stolen ending the agreement; duplicate reference refused; corrections recompute dues and write one audit row per changed field, need `rent.manage` and a reason; payment against another business's agreement → 404.

## Left to the builder

Exact route names and controller split, the `RentLedger` internal shape, page layout within the existing design system, index choices beyond the unique ones named, test file layout, and whether the Rent list computes per request or caches within a request (it must stay correct — no stored balances).
