# Vehicle V1 — Vehicle business type, fleet plans, vehicles, drivers, guarantors, assignments

**Date:** 2026-12-10 · **Status:** awaiting approval · **Source:** `Documentations/BIASHARA-KIDIGIT_Vehicle_SRS.docx` (FR-01–05, pricing section) · **Platform spec:** [2026-11-26-multi-tenant-saas-design.md](2026-11-26-multi-tenant-saas-design.md)

## Intent

Biashara Kidigit gains a second **kind of business: Vehicle**, beside today's shops (Retail). The first vehicle owners rent **Motorcycles, Bajaj and Coasters** to drivers who pay **rent every week** (owner). Rent-to-own and direct operation come later.

The SRS is split into sub-projects, each designed, built, reviewed and deployed in turn (owner agreed):

| # | Sub-project |
|---|---|
| **V1 (this doc)** | Business type, vehicle plans, vehicles, drivers, guarantors, assignments |
| V2 | Rental agreements with weekly dues, arrears |
| V3 | Payments, receipts, payment SMS |
| V4 | Suspensions, replacement vehicle, reconciliation |
| V5 | Expenses, incidents, maintenance, insurance/licence expiry alerts |
| V6 | Dashboard and reports (PDF/Excel); rent-to-own + ownership transfer when wanted |
| V7 | Driver self-service portal (web) |

V1 is useful on its own: an owner records the fleet, the drivers and their guarantors, and who drives what — with history.

## Goals

- The Super Admin creates a business as **Retail** or **Vehicle** (owner: approach A). The type is fixed after creation.
- A Vehicle business has **no store, no shops, no products, no POS, no stock**; it sees only vehicle screens plus the shared ones (users, roles, settings, subscription).
- **Separate vehicle plans**, limited by **number of vehicles** (owner: option A). The SRS tiers are seeded; the Super Admin can edit them.
- **One driver per vehicle at a time** (owner); assignment history is kept.
- Vehicle types start as Motorcycle, Bajaj, Coaster; the owner can add more.

## Non-goals (V1)

- Money: rent, dues, payments, arrears, receipts (V2–V3). No purchase-price balances or ownership transfer.
- Several vehicle businesses under one login / combined owner dashboard (owner: later).
- Driver login or portal (V7). Drivers are records, not users, in V1.
- Mobile app, mobile-money integration, Redis/Kubernetes (SRS architecture) — not used.
- SMS for vehicle businesses (summaries are sales-based; payment SMS arrives in V3). The SMS screens are hidden for Vehicle businesses in V1.
- Kiswahili screens (the app is English today; Kiswahili stays in SMS text only).
- Insurance/road-licence expiry tracking (V5).
- Importing existing fleet or driver data (owner: vehicles and drivers are entered by hand through the forms).

## Anti-goals

- One business seeing another's vehicles, drivers, guarantors or documents. Every new table carries `business_id` + the `business_isolation` RLS policy + composite FKs; `TenantSchemaGuardTest` must pass.
- Driver ID copies and licences reachable by a public URL. Documents are served only to signed-in staff of that business.
- Retail behaviour changing for any existing business. Hair & Beauty and all current businesses become `retail` and see no difference.
- Hiding retail screens in the UI but leaving the API open: the server refuses retail endpoints for a vehicle business, and vehicle endpoints for a retail business.

## Approaches considered

| | Approach | Trade-off | Result |
|---|---|---|---|
| **A** | A fixed **business type** on the business; one app; sidebar, routes and API gated by type | Retail routes gain a type check; login, Super Admin, plans, roles, SMS and reports stay shared | **Chosen by owner** |
| B | Vehicle as one more Super Admin module toggle | Least code, but a business could mix shops and vehicles; fleet-size plans don't fit | Rejected |
| C | Separate app and database | Clean, but duplicates login, plans, Super Admin, SMS, reports | Rejected |

## Design

### 1. Business type

- New column `businesses.business_type` — `retail | vehicle`, not null, default `retail` (CHECK constraint). Existing rows become `retail`. The free-text `industry` stays as a description.
- Set in the Super Admin new-business wizard (a Retail / Vehicle choice first). **Not editable afterwards**: the update request refuses it.
- Vehicle business creation: no store/shop fields, no `Location` rows; built-in roles and payment methods are seeded as today (*Claude's call:* payment methods are needed in V3); the three starter vehicle types are seeded; the first Administrator is created as today (`location_id` null).
- The business's type is returned wherever the frontend reads the business today (the current user / entitlements payload, the Super Admin business payloads).

### 2. Vehicle plans

- `plans.business_type` — `retail | vehicle`, default `retail`; `plans.max_vehicles` — integer, null for retail plans, required ≥ 1 for vehicle plans (CHECK).
- Seeded vehicle plans (SRS; annual = 10 × monthly; `max_shops` 0, `max_products` null, `features` []):

| code | name | vehicles | monthly TZS | annual TZS | SMS/month | users |
|---|---|---|---|---|---|---|
| veh_micro | Micro | 2 | 5,000 | 50,000 | 60 | 1 |
| veh_starter | Starter | 5 | 10,000 | 100,000 | 150 | 3 |
| veh_standard | Standard | 10 | 20,000 | 200,000 | 300 | 5 |
| veh_professional | Professional | 30 | 45,000 | 450,000 | 900 | 30 |
| veh_business | Business | 50 | 75,000 | 750,000 | 1,500 | 50 |
| veh_enterprise | Enterprise | 100 | 130,000 | 1,300,000 | 3,000 | 100 |

- A business may only be put on a plan of its own type (wizard, plan change, subscription entries). The "no plan → cheapest active plan" fallback picks the cheapest active plan **of the business's type**.
- Super Admin plans page: type column/filter; `max_vehicles` editable on vehicle plans; retail-only fields hidden on vehicle plans.
- **Vehicle limit:** `Entitlements` gains limit `vehicles` (plan `max_vehicles`, no add-on in V1 — upgrade the plan instead, *Claude's call*). Vehicles that **count**: every status except `stolen` and `disposed` (*Claude's call*: SRS counts active, suspended and maintenance; a stolen or disposed vehicle earns nothing). Adding a vehicle, or moving one back from stolen/disposed, beyond the limit is refused with the existing limit message pattern; the Fleet page shows the usage badge (`UsageBadge`).
- The `users` limit applies as today. **Plan changes** follow the existing retail rule for shops/users/products (*Claude's call*): a downgrade below current usage is not reversed — nothing is deleted or switched off; the business simply can't add more vehicles or users until usage is under the new limit.
- Users of a vehicle business are like today's Administrators (`location_id` null, already supported), so no shop context is needed. Trial: the existing 30-day trial applies; the Super Admin picks the plan in the wizard, which sets the trial's limits (*Claude's call*; the SRS's "trial = 5 vehicles, 30 SMS" is met by picking Starter).

### 3. Gating by type

- Backend: a route middleware `business.type:<type>`. Every existing tenant retail route group gets `retail`; the new vehicle routes get `vehicle`. Shared (no type check): auth/me, users, roles, business settings (name, logo, contact), subscription view. Wrong type → **403** `{ message: "This feature isn't available for this type of business." }`. Super Admin and platform routes are unaffected.
- Retail-only module toggles (`Business::MODULES`) are hidden and refused for vehicle businesses.
- **Roles and permissions:** new permission group **Fleet** with keys `fleet.view` (see vehicles, drivers, guarantors, assignments, documents), `fleet.manage` (add/edit vehicles and vehicle types, change status), `drivers.manage` (add/edit drivers and guarantors), `assignments.manage` (assign / end assignment). All `allowed_bases` = admin only; all in `DEFAULTS['admin']`. Permissions gain a business-type tag: the role editor of a vehicle business shows only Fleet + shared keys (users, roles, settings); a retail business never sees Fleet keys. In a vehicle business every user has base role `admin` (RLS is business-wide; vehicle data has no shop scope) and custom roles narrow what they can do — e.g. a "Collection Officer" role with only `fleet.view`. The user form of a vehicle business offers no shop and no Store Keeper/Seller base. A role save that includes keys not of the business's type is **refused** (422), like other unknown keys (*Claude's call*).
- Frontend: the sidebar and routes are chosen by `business_type`. Vehicle sidebar: **Fleet, Drivers, Assignments, Users, Roles, Settings, Subscription**. Login lands on Fleet. A small Fleet summary (count per status, vehicles without a driver) sits at the top of the Fleet page; the retail dashboard is not shown.

### 4. Data (all tenant tables: `business_id`, RLS, composite FKs, timestamps)

**vehicle_types** — name (unique per business, case-insensitive), is_active. Seeded per vehicle business: Motorcycle, Bajaj, Coaster. Rename and deactivate allowed; delete only if unused.

**vehicles**
- vehicle_type_id, **plate_number** (required; stored upper-case with spaces removed), make, model, year (nullable), colour, chassis_number and engine_number (nullable) — uniqueness rules under drivers below, purchase_date and purchase_cost (numeric(18,2), nullable), notes.
- **status**: `available | assigned | maintenance | accident | stolen | disposed` (V1 set; later sub-projects add statuses as they need them).
  - `assigned` is set and cleared only by assignments.
  - Manual changes between the others need `fleet.manage`. A vehicle with an open assignment can't be set to `available`; setting it to `stolen` or `disposed` ends the open assignment (end reason = the new status).
  - **`maintenance` / `accident` with a driver** (*Claude's call*): the assignment **stays open** (same driver, short repair). When the vehicle leaves maintenance/accident it goes back to `assigned` if an assignment is open, otherwise `available`. Ending an assignment while the vehicle is in maintenance/accident leaves that status alone. "Has a driver" is always read from the open assignment, never from the status. Whether rent pauses during repairs is decided in V2/V4.
- Every status change writes a row in **vehicle_status_changes** (vehicle_id, from, to, reason, changed_by, changed_at).
- A vehicle that has ever been assigned is never deleted, only `disposed`. Never-assigned vehicles may be deleted.

**drivers**
- full_name, **phone** (required, normalised with the existing `PhoneNumber` helper, unique per business), national_id (NIDA; unique per business when present), licence_number, licence_class, licence_expiry (date; shown, no alerts until V5), date_of_birth, address, emergency_contact_name, emergency_contact_phone, notes.
- **status** `active | inactive | blacklisted`; only `active` drivers can be assigned. A driver with an open assignment can't be set to `inactive`/`blacklisted` — end the assignment first (*Claude's call*). Never deleted once assigned.
- **Uniqueness** (*Claude's call*): driver phone and NIDA are unique across **all** drivers of the business — a returning driver is reactivated, not re-created (the duplicate error links to the existing record). Vehicle plate, chassis and engine numbers are unique among vehicles that are **not `disposed`** (partial indexes), so a re-acquired vehicle can be added again.

**guarantors**
- driver_id, full_name, phone (required, normalised), national_id, relationship, address, occupation, notes. Zero or more per driver. Deletable.

**vehicle_assignments**
- vehicle_id, driver_id, starts_on (date), ends_on (date, null while open), end_reason (text), assigned_by, ended_by.
- **At most one open assignment per vehicle and per driver** (partial unique indexes on `ends_on IS NULL`). One driver per vehicle (owner) and one vehicle per driver (*Claude's call*: a driver renting two vehicles at once is not a V1 case).
- Assigning needs a vehicle in `available` and an `active` driver; it sets the vehicle to `assigned`. Ending it sets `ends_on` and returns the vehicle to `available`, unless the end came from a stolen/disposed change. `starts_on` can't be in the future; `ends_on` ≥ `starts_on`. Assignments are never deleted.
- History is shown on the vehicle and on the driver.

**documents**
- owner_type `vehicle | driver | guarantor`, owner_id, kind:
  - vehicle: `photo`, `registration_card`, `insurance`
  - driver and guarantor: `licence`, `national_id`, `photo`
  - any owner: `other`
- Also: original_name, mime, size_bytes, path, uploaded_by.
- Files: JPG, PNG, WebP or PDF, ≤ 5 MB each, ≤ 20 per record.
- **Storage:** on the existing Railway volume, in a folder **outside** the publicly served `storage/app/public` tree, or inside it in a folder the web server refuses. The builder chooses whichever the current Railway/volume setup allows, and records it in the runbook.
  - Files are served only by an authenticated endpoint that checks the business (RLS) and `fleet.view`.
  - File names are random; the original name is kept in the row.
  - Deleting a document deletes its file.

### 5. Screens (vehicle business)

- **Fleet:**
  - list (plate, type, make/model, status, current driver) with search and filters by type and status, and the usage badge
  - add/edit form
  - vehicle detail: info, status change with reason, documents, assignment history, status history
  - vehicle types managed from a small dialog on the Fleet page
- **Drivers:**
  - list (name, phone, status, current vehicle) with search
  - add/edit form
  - driver detail: info, guarantors (add/edit/remove), documents, assignment history
- **Assignments:**
  - current assignments list
  - **Assign** (pick an available vehicle and an active driver, start date)
  - **End** (date, reason)
  - full history with filters
- **Super Admin:**
  - wizard type choice
  - type column and filter on Businesses
  - plan type and max vehicles on Plans
  - business detail shows vehicle usage instead of shops/products for vehicle businesses

### 6. Rollout

- One migration set adds the columns with defaults, the new tables, the RLS policies and grants, and seeds the six vehicle plans. Existing data is untouched apart from the new `retail` defaults.
- Same deploy runbook pattern as earlier projects (`ops/runbooks/`), including the documents-storage check.
- Tests: TenantSchemaGuardTest; RLS isolation for each new table; type gating both ways; plan/type matching; vehicle limit; assignment rules (one open per vehicle/driver, status transitions); document access (other business → 404, no permission → 403, no public URL).

## Left to the builder

Exact route names and controller split, page layout details within the existing design system, the document storage location (within the rule above), index choices beyond the unique ones named, and test file layout.
