# Vehicle V2 — Rent Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A vehicle business records a rental agreement per assignment (dated terms, deposit), records and voids rent payments, corrects mistakes with an audit trail, and sees per-driver dues, arrears and credit — computed, never stored — with rent paused while the vehicle is in `maintenance` or `accident`.

**Architecture:** Four new tenant tables (`rental_agreements`, `rental_terms`, `rental_corrections`, `rent_payments`) in the V1 fleet RLS pattern. A pure `RentSchedule` builds periods/dues/allocation from terms + paused days + paid total + today; `RentLedger` loads the inputs (batch for lists) and calls it. Assignment end and stolen/disposed status end the agreement in the same transaction. Frontend adds a Rent page, an agreement detail page, rent fields in the Assign dialog and Rent cards on vehicle/driver pages.

**Tech Stack:** Laravel 11 / PHP 8.4 (Pest), PostgreSQL with RLS, React + TypeScript + TanStack Query + react-hook-form/zod (Vitest).

**Spec:** [docs/superpowers/specs/2026-12-14-vehicle-v2-rent-design.md](../specs/2026-12-14-vehicle-v2-rent-design.md) (builds on [V1 spec](../specs/2026-12-10-vehicle-v1-fleet-design.md), [V1 plan](2026-12-10-vehicle-v1-fleet.md))

## Global Constraints

- PHP: `/c/Laragon/bin/php/php-8.4.12-nts-Win32-vs17-x64/php.exe`. Never `migrate:fresh|refresh`, `db:seed`. Backend baseline: 9 known failures (DashboardSaloonTest, PurchasingTest, SaloonCenterRlsTest ×2, SendReportCommandTest ×2, ReferenceTablesTest, UatSeederTest, UserModelTest).
- Frontend type check is `npx tsc -b`.
- Migration model: `2026_12_10_090100_create_fleet_tables.php` — `pgsql_owner`, one transaction, `SET LOCAL lock_timeout = '10s'`, `business_id … DEFAULT NULLIF(current_setting('app.business_id', true), '')::bigint`, `UNIQUE (id, business_id)`, composite FKs, ENABLE + FORCE RLS, RESTRICTIVE `business_isolation`, permissive `{table}_admin` (`app.role = 'admin'`), grants to the app role. `TenantSchemaGuardTest` must pass.
- All new routes go inside the existing `Route::middleware('business-type:vehicle')` group in `backend/routes/api.php`.
- Time zone for every date: `VehicleStatusService::TIMEZONE` (`Africa/Dar_es_Salaam`). Dates compare as `Y-m-d` strings (as `AssignmentService::today()` does). `vehicle_status_changes.created_at` is UTC; convert before taking the date.
- Paused statuses: `maintenance`, `accident`. Frequencies: `daily | weekly`. `due_weekday` ISO 1 (Mon)–7 (Sun), required iff weekly. `grace_days` 0–30. Rent `amount` > 0; `deposit_amount` ≥ 0 default 0. Money numeric(18,2); every period due rounded **half-up to whole shillings**; JSON money = numbers.
- Permission keys (group `Rent`, appended to `Permissions::GROUPS`, `allowed_bases` `ADMIN_ONLY`, `types` `VEHICLE`, appended to `DEFAULTS['admin']`; built-in admin gets them automatically via `forRole`, no data migration): `rent.view` "View rent, payments and arrears" · `rent.manage` "Set, change and correct rent agreements" · `payments.record` "Record rent payments" · `payments.void` "Void rent payments".
- Copy (exact): duplicate reference → "This reference has already been recorded." · agreement exists → "This assignment already has a rent agreement." · ended agreement change → "This agreement has ended." · correction with nothing changed → "Nothing to correct." · assignment end before agreement start → "The end date cannot be before the rent agreement's start ({date})." · rent without permission on assign → 403 `Permissions::DENIED_MESSAGE`.
- UI copy English. Commits end with `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`. Never push (push = production deploy).

## Review Focus

1. **Vehicle goes into the garage and comes back the same day, or at 23:30 Dar time** — that Dar date is free; a week wholly in the garage is due 0 and shown "paused". (Task 2 tests `same_day_enter_leave_is_paused`, `late_evening_utc_change_counts_dar_date`.)
2. **The same mobile-money reference typed twice with different case/spaces** → 422 "This reference has already been recorded."; after voiding, the reference can be recorded again; a race on the unique index → 422 not 500. (Task 5.)
3. **Assignment ended with a back-dated end before the agreement's start** → 422 with the copy above, not a 500 from the CHECK. (Task 3.)
4. **Rent change dated on the due weekday itself** (weekly, due Saturday, chosen Saturday) → effective Sunday; dated the day after a due day → effective that day. (Task 4.)
5. **A driver with arrears on an ended agreement gets a new vehicle** — two agreements; a payment on the new one never reduces the old arrears; totals and "drivers behind" count the driver once with both amounts. (Task 6.)

---

### Task 1: Rent tables, models, permissions

**Files:**
- Create: `backend/database/migrations/2026_12_14_090000_create_rent_tables.php`; models `backend/app/Models/{RentalAgreement,RentalTerm,RentalCorrection,RentPayment}.php` (`BelongsToBusiness` trait)
- Modify: `backend/app/Support/Permissions.php` (four keys, group, admin defaults), `backend/app/Models/{VehicleAssignment,Driver,Vehicle}.php` (`rentalAgreement(s)` relations), `frontend/src/types/*` `PermissionKey` union (only the type, so tsc stays green)
- Test: `backend/tests/Feature/Vehicle/RentSchemaTest.php`, extend `BusinessTypeGateTest` permission expectations

**Interfaces — Produces:**
- `rental_agreements`: vehicle_assignment_id (UNIQUE per business), vehicle_id, driver_id, starts_on date, ends_on date null, status varchar(10) CHECK `active|ended` and CHECK `(status='active') = (ends_on IS NULL)`, CHECK `ends_on IS NULL OR ends_on >= starts_on`, deposit_amount numeric(18,2) ≥ 0 default 0, notes text, created_by, ended_by (FK users SET NULL). Index (business_id, status), (driver_id), (vehicle_id).
- `rental_terms`: rental_agreement_id, effective_from date, frequency CHECK, amount numeric(18,2) CHECK > 0, due_weekday smallint null CHECK `(frequency='weekly' AND due_weekday BETWEEN 1 AND 7) OR (frequency='daily' AND due_weekday IS NULL)`, grace_days smallint NOT NULL default 0 CHECK 0–30, created_by. UNIQUE (rental_agreement_id, effective_from).
- `rental_corrections`: rental_agreement_id, rental_term_id null, field varchar(30), old_value text, new_value text, reason text NOT NULL, corrected_by, created_at only.
- `rent_payments`: rental_agreement_id, driver_id, amount numeric(18,2) CHECK > 0, paid_on date, payment_method varchar (code), reference varchar(100) null, notes text, recorded_by, voided_at timestamp null, voided_by, void_reason text, CHECK `(voided_at IS NULL) = (void_reason IS NULL)`. Partial unique index `rent_payments_reference_unique` on `(business_id, lower(reference)) WHERE reference IS NOT NULL AND voided_at IS NULL`. Index (rental_agreement_id).
- Model casts: dates as `date`, money as `decimal:2`. `RentalAgreement` hasMany `terms` (ordered effective_from), `payments`, `corrections`; belongsTo assignment, vehicle, driver.

- [ ] Step 1: Tests — tables exist with RLS forced and both policies (TenantSchemaGuardTest green); business A cannot read B's rows in each table; weekly term with null due_weekday fails; daily with due_weekday fails; grace 31 fails; second agreement for same assignment fails; two non-voided payments `ABC1`/`abc1` fail, voided + new same ref succeeds; vehicle admin `/auth/me` permissions include the four Rent keys; retail admin never sees them.
- [ ] Step 2: RED. Step 3: implement. Step 4: GREEN (`php artisan test tests/Feature/Vehicle`).
- [ ] Step 5: Commit `feat(rent): rent tables, models and permissions`.

### Task 2: `RentSchedule` and `RentLedger` (calculation)

**Files:**
- Create: `backend/app/Services/Rent/{RentSchedule,PausedDays,RentLedger}.php`
- Test: `backend/tests/Unit/Rent/RentScheduleTest.php` (pure, no DB), `backend/tests/Feature/Vehicle/RentLedgerTest.php`

**Interfaces — Produces:**
- `RentSchedule::build(array $terms, string $startsOn, ?string $endsOn, array $pausedDays, int $paidCents, string $today): array` — `$terms` = list of `['id'=>int,'effective_from'=>'Y-m-d','frequency'=>'daily'|'weekly','amount_cents'=>int,'due_weekday'=>?int,'grace_days'=>int]` ascending; `$pausedDays` = `array<'Y-m-d', true>`. Returns `['periods' => list<Period>, 'totals' => Totals]`:
  - `Period` = `['term_id','start','end','due_on','days','paused_days','due_cents','paid_cents','status' => 'paid'|'partial'|'unpaid'|'paused'|'current','grace_days']`
  - `Totals` = `['due_to_date_cents','paid_cents','arrears_cents','credit_cents','days_overdue','oldest_unpaid_due_on' => ?string]`
- `PausedDays::forVehicles(array $vehicleIds, string $from, string $to): array<int, array<string,true>>` — one query; a Dar date is paused if the vehicle's status was `maintenance|accident` at any moment of it (status at `$from` = `to_status` of the last change before it).
- `RentLedger::for(RentalAgreement $a, ?string $today = null): array` and `RentLedger::forMany(Collection $agreements, ?string $today = null): array<int $agreementId, array>` (batch: terms, non-voided payment sums, paused days — fixed query count regardless of N). Same shape as `build`, money converted to shillings (float) at this boundary.

Algorithm (the parts the tests don't pin):
- Each term covers `[effective_from, next.effective_from − 1]` (last: to `min(endsOn ?? today-period-end, …)`). Daily periods = each day. Weekly periods end on `due_weekday`; the segment's first and last periods are truncated to the segment. Generate until the period containing `today` (or `endsOn`, whichever first). The period with `endsOn` gets `due_on = endsOn`.
- `days` = calendar days in the period; `due_cents = round_half_up(amount_cents × (days − paused_days) / L)` to whole shillings (multiple of 100), `L` = 1 daily / 7 weekly.
- Status: `due_on > today` → `current`. Else `due_cents = 0` → `paused`. Else allocate `paidCents` oldest `due_on` first across non-current periods → `paid|partial|unpaid`; leftover is applied to the current period's `paid_cents` (status stays `current`).
- `due_to_date` = Σ due where `due_on ≤ today`; `arrears` = max(0, Σ due where `due_on + grace_days < today` − paid); `credit` = max(0, paid − due_to_date); `days_overdue` = `today − due_on` of the oldest non-paid, non-current period if that period is past grace, else 0.

- [ ] Step 1: Unit tests (exact values):
  - `srs_rental_example`: daily 15,000, grace 0, start = day 1, `endsOn` = day 30, paid 400,000, `today` = day 31 → due_to_date 450,000, arrears 50,000, credit 0, 30 periods.
  - `srs_example_on_day_30`: same but `endsOn` null, `today` = day 30 → due_to_date 450,000 (today counts), arrears 35,000 (today's 15,000 is due but not yet past grace).
  - `weekly_two_paused_days`: weekly 70,000 due Saturday, full week, 2 paused days → due 50,000.
  - `first_week_prorated`: start Wednesday, due Saturday → first period 4 days, due 40,000 (70,000 × 4/7).
  - `last_week_prorated_on_end`: end Tuesday after a Saturday due → last period 3 days, due 30,000, due_on = Tuesday.
  - `fully_paused_week`: 7 paused days → due 0, status `paused`.
  - `rounding_half_up`: weekly 50,000, 3 days → 21,428.57 → 21,429.
  - `due_today_counts_and_is_not_arrears`: daily, paid exactly through yesterday → due_to_date includes today, arrears 0, days_overdue 0, credit 0; paid through today → credit 0, today status `paid`.
  - `grace_delays_arrears_not_days_overdue_origin`: weekly grace 3, unpaid period due 5 days ago → arrears = that due, days_overdue 5; due 2 days ago → arrears 0, days_overdue 0.
  - `advance_payment`: paid more than due_to_date → credit = difference, leftover on the current period.
  - `term_change_segments`: 70,000 weekly until a change effective Sunday, then 84,000 → periods before keep 70,000, after use 84,000.
  - `daily_to_weekly_change`: periods switch shape at the boundary with no gap or overlap.
- [ ] Step 2: Feature tests (DB): `same_day_enter_leave_is_paused` (status changes to maintenance at 09:00 and back at 15:00 Dar the same day → that day paused); `late_evening_utc_change_counts_dar_date` (change at 20:30 UTC = 23:30 Dar on date D → D paused); `status_before_range_carries_in` (maintenance began before the agreement start → paused from start); voided payments ignored; `forMany` query count constant for 1 vs 5 agreements (`DB::enableQueryLog`).
- [ ] Step 3: RED. Step 4: implement. Step 5: GREEN.
- [ ] Step 6: Commit `feat(rent): rent schedule and ledger`.

### Task 3: Agreements — create, assign with rent, end with assignment

**Files:**
- Create: `backend/app/Services/Rent/RentalAgreements.php`, `backend/app/Http/Controllers/Api/V1/Rent/RentalAgreementController.php`, `backend/app/Http/Requests/Api/V1/Rent/{StoreRentalAgreementRequest,RentTermsRules}.php`
- Modify: `backend/app/Http/Controllers/Api/V1/Fleet/AssignmentController.php` (store), `backend/app/Http/Requests/Api/V1/Fleet/AssignmentRequest.php`, `backend/app/Services/Fleet/AssignmentService.php` (end), `backend/app/Services/Fleet/VehicleStatusService.php` (stolen/disposed path), `backend/routes/api.php`
- Test: `backend/tests/Feature/Vehicle/RentalAgreementApiTest.php`, extend `AssignmentApiTest.php`, `VehicleStatusTest.php`

**Interfaces — Produces:**
- `RentTermsRules::rules(string $prefix = ''): array` — `frequency` required in:daily,weekly; `amount` required numeric gt:0 max 2 decimals; `due_weekday` required_if weekly, prohibited if daily, int 1–7; `grace_days` nullable int 0–30 (default 0).
- `RentalAgreements::create(VehicleAssignment $a, array $terms, string $startsOn, float $deposit, ?string $notes, User $by): RentalAgreement` — locks the assignment; assignment must be open (422 `vehicle_assignment_id`); existing agreement → 422 "This assignment already has a rent agreement." (also on 23505); `starts_on` ≥ assignment `starts_on` and ≤ today; creates the agreement (status active) and first term (`effective_from = starts_on`).
- `RentalAgreements::endFor(VehicleAssignment $a, User $by): void` — if an active agreement exists: `ends_on = $a->ends_on`, status `ended`, `ended_by`.
- `POST /rental-agreements {vehicle_assignment_id, starts_on, frequency, amount, due_weekday?, grace_days?, deposit_amount?, notes?}` (`rent.manage`) → 201 agreement.
- `POST /assignments` accepts `rent: {starts_on?, frequency, amount, due_weekday?, grace_days?, deposit_amount?, notes?}`: user with `rent.manage` → `rent` required (422 `rent`); without it and `rent` present → 403. Controller wraps `AssignmentService::assign` + `RentalAgreements::create` in one `DB::transaction`; `rent.starts_on` defaults to the assignment `starts_on`. Response gains `rental_agreement_id`.
- `AssignmentService::end`: if an active agreement's `starts_on` > `$endsOn` → 422 on `ends_on` with the Global Constraints copy; then calls `endFor` inside its transaction. `VehicleStatusService::change` stolen/disposed path calls `endFor` after setting the assignment's `ends_on`.

- [ ] Step 1: Tests — create for an open assignment → 201 with one term; twice → 422 copy; for an ended assignment → 422; `starts_on` before assignment start / in future → 422; weekly without due_weekday → 422; assign with rent creates both; assign by a `rent.manage` user without rent → 422; assign by a role with `assignments.manage` only, sending rent → 403, without rent → 201 and no agreement; failure in agreement creation rolls back the assignment (vehicle still `available`); ending the assignment ends the agreement with same date; back-dated end before agreement start → 422 copy (Review Focus #3); stolen ends both; retail business → 403; no `rent.manage` → 403.
- [ ] Step 2: RED. Step 3: implement. Step 4: GREEN; `AssignmentApiTest`, `VehicleStatusTest` green.
- [ ] Step 5: Commit `feat(rent): rental agreements tied to assignments`.

### Task 4: Rent changes and corrections

**Files:**
- Modify: `backend/app/Services/Rent/RentalAgreements.php`, `RentalAgreementController.php`, `backend/routes/api.php`
- Create: requests `{ChangeRentRequest,CorrectAgreementRequest}.php`
- Test: `backend/tests/Feature/Vehicle/RentChangeCorrectionTest.php`

**Interfaces — Produces (all `rent.manage`):**
- `RentalAgreements::snapEffectiveFrom(RentalAgreement $a, string $date): string` — under the latest term: daily → `$date`; weekly → `$date` if the day before `$date` is `due_weekday`, else the day after the first `due_weekday` ≥ `$date`.
- `GET /rental-agreements/{id}/terms/preview?effective_from=` → `{effective_from}` (snapped).
- `POST /rental-agreements/{id}/terms {effective_from, frequency, amount, due_weekday?, grace_days?}` — agreement ended → 422 "This agreement has ended."; `effective_from` < today → 422; snapped date must be > latest `effective_from` (422 otherwise); stores the snapped date.
- `PATCH /rental-agreements/{id} {deposit_amount?, notes?}` — plain edit (not a correction, no audit row); deposit ≥ 0.
- `DELETE /rental-agreements/{id}/terms/{term}` — only when `effective_from` > today and it isn't the first term; else 422.
- `POST /rental-agreements/{id}/corrections {reason, starts_on?, terms?: [{id, amount?, frequency?, due_weekday?, grace_days?}]}` — reason required (≤ 500); terms must belong to the agreement; `starts_on` ≥ assignment start, ≤ today, ≤ `ends_on`, < second term's `effective_from`; moving `starts_on` also moves the first term's `effective_from`; the resulting term must still satisfy the frequency/due_weekday rule (422 otherwise); allowed on ended agreements; writes one `rental_corrections` row per changed field (`field` ∈ `starts_on|amount|frequency|due_weekday|grace_days`, old/new as text, `rental_term_id` null for `starts_on`); no field changed → 422 "Nothing to correct."; one transaction, agreement row locked.

- [ ] Step 1: Tests — snapping: due Saturday, chosen Saturday → Sunday; chosen Sunday → Sunday; chosen Wednesday → next Sunday; daily → same day (Review Focus #4); preview returns the same as store; past date → 422; ended → 422; delete future term ok, delete started/first term → 422; correction of a past amount changes the ledger's past dues and writes one row; correcting amount + grace on one term + starts_on writes three rows; unchanged values → 422 "Nothing to correct."; missing reason → 422; term of another agreement → 422; correcting a weekly term to daily without clearing due_weekday is handled (request sends `due_weekday: null`) and weekly without due_weekday → 422; user with only `rent.view` → 403.
- [ ] Step 2: RED. Step 3: implement. Step 4: GREEN.
- [ ] Step 5: Commit `feat(rent): rent changes and audited corrections`.

### Task 5: Rent payments

**Files:**
- Create: `backend/app/Http/Controllers/Api/V1/Rent/RentPaymentController.php`, requests `{StoreRentPaymentRequest,VoidRentPaymentRequest}.php`
- Modify: `backend/routes/api.php`
- Test: `backend/tests/Feature/Vehicle/RentPaymentApiTest.php`

**Interfaces — Produces:**
- `GET /rent-payments?rental_agreement_id=&driver_id=&include_voided=1` (`rent.view`) → `{id, rental_agreement_id, driver:{id,full_name}, vehicle:{id,plate_number}, amount, paid_on, payment_method, reference, notes, recorded_by:{id,name}, voided_at, void_reason}` latest `paid_on` first, paginated 50.
- `POST /rent-payments {rental_agreement_id, amount, paid_on, payment_method, reference?, notes?}` (`payments.record`): agreement must exist in this business (else 422 — RLS makes another business's id invisible); `amount` > 0, ≤ 2 decimals; `paid_on` ≤ today and ≥ agreement `starts_on`; `payment_method` via `PaymentMethod::isActiveCode`; `reference` trimmed, internal whitespace collapsed, empty → null; duplicate among non-voided (case-insensitive) → 422 copy, also on 23505 race; works on ended agreements; `driver_id` copied from the agreement.
- `POST /rent-payments/{id}/void {reason}` (`payments.void`): already voided → 422; sets `voided_at`, `voided_by`, `void_reason`.
- No update/delete routes.

- [ ] Step 1: Tests — record → 201 and ledger paid increases; `abc 123` then `ABC  123` → 422 copy; race simulated by inserting the row directly then calling → 422 not 500; void then same reference → 201 (Review Focus #2); future `paid_on` → 422; before agreement start → 422; inactive method → 422; on an ended agreement → 201; another business's agreement id → 422; void without reason → 422; void twice → 422; role with `payments.record` only → void 403; `rent.view` only → record 403.
- [ ] Step 2: RED. Step 3: implement. Step 4: GREEN.
- [ ] Step 5: Commit `feat(rent): record and void rent payments`.

### Task 6: Agreement list, detail and fleet summary

**Files:**
- Modify: `RentalAgreementController.php` (index, show), `backend/app/Http/Controllers/Api/V1/Fleet/VehicleController.php` (summary), `backend/routes/api.php`
- Test: `backend/tests/Feature/Vehicle/RentListApiTest.php`

**Interfaces — Produces (`rent.view`):**
- `GET /rental-agreements?status=active|ended|all (default all)&behind=1&search=&driver_id=&vehicle_id=` → `{data: Row[], totals: {arrears, ahead, arrears_from_ended, drivers_behind}, without_agreement: [{assignment_id, vehicle:{id,plate_number}, driver:{id,full_name}, starts_on}]}`. `Row` = `{id, status, starts_on, ends_on, driver:{id,full_name,phone}, vehicle:{id,plate_number}, current_term:{amount,frequency,due_weekday,grace_days}, due_to_date, paid, arrears, ahead, days_overdue}`. Uses `RentLedger::forMany`. Sorted arrears desc, then days_overdue desc, then driver name. `behind=1` → arrears > 0 (active and ended). Totals over the filtered rows; `drivers_behind` = distinct drivers with arrears > 0. `search` matches driver name/phone or plate (normalised like V1). No pagination (*plan call*: needs all rows to sort by computed arrears; fleets ≤ 100 vehicles). `without_agreement` = open assignments without an agreement (ignores filters except search).
- `GET /rental-agreements/{id}` → Row fields + `deposit_amount, notes, assignment:{id,starts_on,ends_on}, terms: [{id,effective_from,frequency,amount,due_weekday,grace_days,can_delete}], corrections: [{field,old_value,new_value,reason,corrected_by:{id,name},created_at,rental_term_id}], schedule: Period[] (newest first, money in shillings), payments: (as Task 5 list, incl. voided)`.
- `GET /vehicles/summary` gains `rent: {total_arrears, arrears_from_ended, drivers_behind} | null` (null when the user lacks `rent.view`).

- [ ] Step 1: Tests — list sorted by arrears; `behind=1` includes an ended agreement with arrears; driver with old ended arrears and a new active agreement: two rows, payment on new leaves old arrears unchanged, `drivers_behind` counts 1, `arrears_from_ended` = old amount (Review Focus #5); `without_agreement` lists V1 assignments only; search by plate `mc 1` finds `MC1…`; show returns terms/corrections/schedule/payments; summary `rent` present for admin, null for a `fleet.view`-only role; `fleet.view`-only role → list 403; query count constant 1 vs 5 agreements.
- [ ] Step 2: RED. Step 3: implement. Step 4: GREEN; full backend suite (9 baseline only).
- [ ] Step 5: Commit `feat(rent): rent list, agreement detail and summary`.

### Task 7: Frontend Rent page and payment recording

**Files:**
- Create: `frontend/src/api/rent.ts`, `frontend/src/pages/rent/{RentPage,RecordPaymentDialog,AddAgreementDialog,RentTermsFields}.tsx`, tests beside them
- Modify: `frontend/src/components/layout/Sidebar.tsx` (Rent after Assignments, `perm: 'rent.view'`, icon `Wallet`), `frontend/src/router.tsx` (`/rent`, `/rent/:id` under `BusinessTypeRoute type="vehicle"` + `PermissionRoute perm="rent.view"`), `frontend/src/lib/permissions.ts` if keys are listed there

**Interfaces — Produces:**
- `rentApi`: `listAgreements(params)`, `getAgreement(id)`, `createAgreement(body)`, `updateAgreement(id, {deposit_amount?, notes?})`, `previewTerms(id, effective_from)`, `changeRent(id, body)`, `deleteTerm(id, termId)`, `correctAgreement(id, body)`, `listPayments(params)`, `recordPayment(body)`, `voidPayment(id, reason)`; types `RentRow`, `RentAgreementDetail`, `RentPeriod`, `RentTotals`, `RentTermsInput` mirroring Task 6.
- `<RentTermsFields />` (react-hook-form fields: frequency, amount, due weekday shown only for weekly, grace days, deposit) reused by Tasks 8–9.
- `<RecordPaymentDialog agreementId? onDone />` — agreement picker (search driver/plate) when no id given; method select from the existing payment-methods query (active only); date default today (Dar), max today.

- RentPage: totals strip (Total arrears, of which from ended, Ahead, Drivers behind); banner "N assignments have no rent agreement" with per-row **Add agreement** (`rent.manage`, opens `AddAgreementDialog`); table columns Driver, Phone, Vehicle, Rent (`70,000 / week (Sat)` or `15,000 / day`), Due to date, Paid, Arrears (red when > 0), Ahead, Days overdue, Status (Ended badge); filters status, "Behind only", search; row click → `/rent/:id`; **Record payment** (`payments.record`) page-level and per row.

- [ ] Step 1: Tests — vehicle sidebar shows Rent after Assignments for admin, hidden without `rent.view`; table renders formatted money and Ended badge; "Behind only" calls the API with `behind=1`; banner add-agreement posts the right body; RentTermsFields hides due weekday for daily and requires it for weekly; RecordPaymentDialog posts trimmed reference and shows server 422 "This reference has already been recorded." on the field; `rent.view`-only role sees no Record/Add buttons.
- [ ] Step 2: RED. Step 3: implement. Step 4: `npx vitest run`, `npx tsc -b` → green.
- [ ] Step 5: Commit `feat(frontend): rent page and payment recording`.

### Task 8: Frontend agreement detail

**Files:**
- Create: `frontend/src/pages/rent/{AgreementDetailPage,ChangeRentDialog,CorrectAgreementDialog,VoidPaymentDialog}.tsx`, tests beside them

**Interfaces:** Consumes `rentApi`, `RentTermsFields`, `RecordPaymentDialog`.

- Header: driver (link `/drivers/:id`), vehicle (link `/fleet/:id`), status, deposit, notes (edit both inline with `rent.manage` via `updateAgreement`); totals cards (Due to date, Paid, Arrears, Ahead, Days overdue).
- Terms table with **Change rent** (`rent.manage`, active only): picking a date calls `previewTerms` and shows "Takes effect on {date}" before save; **Delete** on `can_delete` terms; **Correct** (`rent.manage`) opens `CorrectAgreementDialog` (start date + each term's amount/frequency/due weekday/grace; reason required; only changed fields sent).
- Schedule table: Period (start–end), Due on, Days, Paused, Due, Paid, Status chip (paid/partial/unpaid/paused/current).
- Payments: list with voided rows struck through plus reason; **Void** (`payments.void`) with required reason; **Record payment** preset to this agreement.
- Correction history list. Note under documents: "Upload the signed agreement on the driver's page (Documents → Other)."

- [ ] Step 1: Tests — preview date shown before saving a rent change; change hidden on ended agreement; correction sends only changed fields and requires reason; server "Nothing to correct." shown; void requires reason and the row then renders struck through; schedule shows `paused` chip; `rent.view`-only role sees no write buttons.
- [ ] Step 2: RED. Step 3: implement. Step 4: `npx vitest run`, `npx tsc -b` → green.
- [ ] Step 5: Commit `feat(frontend): rent agreement detail`.

### Task 9: Frontend rent in Assign dialog, vehicle/driver pages, fleet summary

**Files:**
- Modify: `frontend/src/pages/assignments/AssignDialog.tsx`, `frontend/src/api/fleet.ts` (`assign` body gains `rent?`), `frontend/src/pages/fleet/{VehicleDetailPage,FleetPage}.tsx`, `frontend/src/pages/drivers/DriverDetailPage.tsx`, `frontend/src/pages/assignments/EndAssignmentDialog.tsx` (show server 422 on date — existing behaviour, verify copy)
- Create: `frontend/src/components/fleet/RentCard.tsx` + test

**Interfaces:** Consumes `rentApi.listAgreements({driver_id|vehicle_id})`, `RentTermsFields`.

- AssignDialog: when the user has `rent.manage`, a "Rent" section with `RentTermsFields` + agreement start (default = assignment start), required; without it, no section and no `rent` in the body.
- `<RentCard driverId? vehicleId? />` (renders only with `rent.view`): current agreement (rent, arrears, ahead, link to `/rent/:id`), "No rent agreement" + Add (if an open assignment has none), past agreements with their arrears.
- FleetPage summary strip adds "Total arrears" and "Drivers behind" when `summary.rent` is non-null.

- [ ] Step 1: Tests — admin's assign posts `rent` with weekly fields; a role without `rent.manage` sees no Rent section and posts no `rent`; RentCard shows arrears and link, and the "No rent agreement" state; FleetPage shows the two rent figures only when `rent` is non-null; existing AssignDialog/Fleet/Driver tests green.
- [ ] Step 2: RED. Step 3: implement. Step 4: `npx vitest run`, `npx tsc -b`, `npm run build` → green.
- [ ] Step 5: Commit `feat(frontend): rent in assignments, vehicles and drivers`.

### Task 10: Runbook and verification

**Files:**
- Create: `ops/runbooks/2026-12-14-vehicle-v2-rent-deploy.md`

- [ ] Step 1: Runbook (model: `ops/runbooks/2026-12-10-vehicle-v1-deploy.md`): backup; deploy (migration is additive); smoke tests on a test vehicle business — Rent page lists existing V1 assignments under "no rent agreement"; add one weekly agreement back-dated two weeks; record a payment with a reference; same reference again refused; set the vehicle to maintenance and back, confirm that day paused; change rent and check the snapped date; correct the amount and see correction history; void the payment; end the assignment and see the agreement Ended with arrears still listed; Hair & Beauty (retail) unchanged and `/api/v1/rental-agreements` → 403. Rollback: code rollback is safe while no agreements exist; after that keep the tables and roll forward.
- [ ] Step 2: Full backend suite (9 baseline only), `npx vitest run`, `npx tsc -b`, `npm run build`.
- [ ] Step 3: Commit `chore(ops): vehicle V2 rent deploy runbook`.
