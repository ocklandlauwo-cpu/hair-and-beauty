# Vehicle V1 — Fleet Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** The Super Admin can create a **Vehicle** business on a vehicle plan; its users record vehicles, drivers, guarantors, documents and one-driver-per-vehicle assignments, and never see or reach retail features (and vice versa).

**Architecture:** A fixed `businesses.business_type` (`retail|vehicle`) plus `plans.business_type`/`max_vehicles`. A `business-type:{type}` route middleware splits the API into shared, retail and vehicle groups. Six new tenant tables follow the SMS-tables RLS pattern; documents live on the Railway volume in a folder the public storage link no longer exposes. The frontend picks sidebar and routes by `business.business_type`.

**Tech Stack:** Laravel 11 / PHP 8.4 (Pest), PostgreSQL with RLS, React + TypeScript + TanStack Query + react-hook-form/zod (Vitest).

**Spec:** [docs/superpowers/specs/2026-12-10-vehicle-v1-fleet-design.md](../specs/2026-12-10-vehicle-v1-fleet-design.md)

## Global Constraints

- PHP: `/c/Laragon/bin/php/php-8.4.12-nts-Win32-vs17-x64/php.exe`. Never `migrate:fresh|refresh`, `db:seed`. Backend baseline: 9 known failures (DashboardSaloonTest, PurchasingTest, SaloonCenterRlsTest ×2, SendReportCommandTest ×2, ReferenceTablesTest, UatSeederTest, UserModelTest).
- Frontend type check is `npx tsc -b` (`tsc --noEmit` is a no-op here).
- Types: `Business::TYPES = ['retail', 'vehicle']`; existing businesses and plans become `retail`. `business_type` is set at creation and never changes.
- Migrations: `protected $connection = 'pgsql_owner'`, one transaction, `SET LOCAL lock_timeout = '10s'`, preflight checks, model = `2026_12_09_090000_create_sms_tables.php`.
- Every new table: `business_id bigint NOT NULL DEFAULT NULLIF(current_setting('app.business_id', true), '')::bigint`, `UNIQUE (id, business_id)`, composite FKs `(x_id, business_id)`, ENABLE + FORCE RLS, RESTRICTIVE `business_isolation` policy, permissive `{table}_admin` policy (`app.role = 'admin'`), grants to the app role. `TenantSchemaGuardTest` must pass.
- Vehicle statuses: `available | assigned | maintenance | accident | stolen | disposed`. Counted against the plan: all except `stolen`, `disposed`. Driver statuses: `active | inactive | blacklisted`.
- Seeded vehicle types per vehicle business: `Motorcycle`, `Bajaj`, `Coaster`.
- Vehicle plans (code, name, max_vehicles, monthly, annual, sms_per_month, max_users): `veh_micro` Micro 2 5000 50000 60 1 · `veh_starter` Starter 5 10000 100000 150 3 · `veh_standard` Standard 10 20000 200000 300 5 · `veh_professional` Professional 30 45000 450000 900 30 · `veh_business` Business 50 75000 750000 1500 50 · `veh_enterprise` Enterprise 100 130000 1300000 3000 100. All: `max_shops` 0, `max_products` null, `features` [].
- Permission keys (group `Fleet`, allowed bases admin only, in `DEFAULTS['admin']`): `fleet.view` "View vehicles, drivers and assignments", `fleet.manage` "Add and edit vehicles and vehicle types", `drivers.manage` "Add and edit drivers and guarantors", `assignments.manage` "Assign drivers to vehicles".
- Wrong business type → 403 `{code: "business_type_mismatch", message: "This feature isn't available for this type of business."}`.
- Vehicle limit message uses the existing `plan_limit_reached` shape: `Your plan allows {max} vehicles. Contact Biashara Kidigit to add more.`
- Documents: JPG, PNG, WebP, PDF; ≤ 5 MB (5120 KB); ≤ 20 per owner record; disk `fleet_docs` at `storage/app/public/fleet-docs` (on the volume) and **never** under a public URL.
- Plate numbers: upper-case, all whitespace removed (`mc 123 abc` → `MC123ABC`). Phones via existing `App\Support\PhoneNumber` normalisation.
- UI copy is English. Commits end with `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`. Never push (push = production deploy).

## Review Focus

1. **A vehicle business hitting a retail endpoint** (old bookmark, header bell polling `/stock/alerts/low` or `/distributions/pending`) gets a clean 403, and the vehicle UI never calls those endpoints. (Tests: Task 4 route sweep; Task 10 AppLayout test that no retail bell renders/queries for a vehicle business.)
2. **Two admins adding the last allowed vehicle at the same time** — only one succeeds. (Test: Task 6 — create under `lockAndAssertCanAdd`; second create at the limit → 422.)
3. **Plate typed differently** (`mc 123 abc`, `MC123ABC`, `Mc 123ABC`) is one vehicle; a disposed vehicle's plate can be re-added. (Test: Task 6 dataset.)
4. **Two assignments raced for the same vehicle or driver** — the partial unique index wins and the API answers 422, not 500. (Test: Task 8 — insert directly then call API → 422 with field error.)
5. **Another business's document id / file path guessed** → 404, and `/storage/fleet-docs/...` is not served. (Test: Task 9.)

---

### Task 1: Business type and vehicle plans (schema)

**Files:**
- Create: `backend/database/migrations/2026_12_10_090000_add_business_type_and_vehicle_plans.php`
- Modify: `backend/app/Models/Business.php` (`TYPES`, fillable `business_type`, `isVehicle(): bool`), `backend/app/Models/Plan.php` (`TYPES`, fillable `business_type`, `max_vehicles`, cast int)
- Test: `backend/tests/Feature/Vehicle/BusinessTypeSchemaTest.php`

**Interfaces — Produces:** `businesses.business_type varchar(20) NOT NULL DEFAULT 'retail'` CHECK in TYPES; `plans.business_type` same; `plans.max_vehicles integer NULL` with CHECK `(business_type = 'retail' AND max_vehicles IS NULL) OR (business_type = 'vehicle' AND max_vehicles >= 1)`; six seeded vehicle plans (Global Constraints), inserted only if their code is absent. `Business::isVehicle()`.

- [ ] Step 1: Tests — existing businesses/plans read `retail`; the six vehicle plans exist with exact values; inserting `business_type='truck'` fails; a vehicle plan with null `max_vehicles` fails; a retail plan with `max_vehicles = 5` fails.
- [ ] Step 2: RED. Step 3: migration + models. Step 4: GREEN (`php artisan test tests/Feature/Vehicle tests/Feature/Plans`).
- [ ] Step 5: Commit `feat(vehicle): business type and vehicle plans`.

### Task 2: Fleet tables and models

**Files:**
- Create: `backend/database/migrations/2026_12_10_090100_create_fleet_tables.php`; models `backend/app/Models/{VehicleType,Vehicle,VehicleStatusChange,Driver,Guarantor,VehicleAssignment,FleetDocument}.php` (all use the existing `BelongsToBusiness` trait)
- Test: `backend/tests/Feature/Vehicle/FleetSchemaTest.php`

**Interfaces — Produces (tables; all have timestamps unless noted):**
- `vehicle_types`: name varchar(60), is_active bool default true. Unique `(business_id, lower(name))`.
- `vehicles`: vehicle_type_id (composite FK, RESTRICT), plate_number varchar(20), make, model varchar(60) null, year smallint null, colour varchar(30) null, chassis_number, engine_number varchar(60) null, purchase_date date null, purchase_cost numeric(18,2) null CHECK ≥ 0, status varchar(20) default `available` CHECK, notes text null, created_by (user, SET NULL). Partial uniques `WHERE status <> 'disposed'`: `(business_id, plate_number)`, `(business_id, chassis_number) WHERE chassis_number IS NOT NULL AND status <> 'disposed'`, same for engine_number.
- `vehicle_status_changes` (created_at only): vehicle_id (CASCADE never used; RESTRICT), from_status null, to_status, reason text null, changed_by (user, SET NULL).
- `drivers`: full_name varchar(150), phone varchar(20), national_id varchar(30) null, licence_number varchar(40) null, licence_class varchar(20) null, licence_expiry date null, date_of_birth date null, address varchar(255) null, emergency_contact_name varchar(150) null, emergency_contact_phone varchar(20) null, status varchar(20) default `active` CHECK, notes text null. Uniques `(business_id, phone)`, `(business_id, national_id) WHERE national_id IS NOT NULL`.
- `guarantors`: driver_id (composite FK, CASCADE), full_name, phone, national_id null, relationship varchar(60) null, address null, occupation varchar(100) null, notes null.
- `vehicle_assignments`: vehicle_id, driver_id (RESTRICT), starts_on date, ends_on date null, end_reason varchar(255) null, assigned_by, ended_by (users, SET NULL). CHECK `ends_on IS NULL OR ends_on >= starts_on`. Partial uniques `(business_id, vehicle_id) WHERE ends_on IS NULL` and `(business_id, driver_id) WHERE ends_on IS NULL`.
- `fleet_documents`: owner_type varchar(20) CHECK `vehicle|driver|guarantor`, owner_id bigint (no FK — polymorphic; cleanup in Task 9), kind varchar(30) CHECK `photo|registration_card|insurance|licence|national_id|other`, original_name varchar(255), mime varchar(100), size_bytes integer CHECK > 0, path varchar(255) unique, uploaded_by (user, SET NULL). Index `(business_id, owner_type, owner_id)`.
- Model constants: `Vehicle::STATUSES`, `Vehicle::COUNTED` (statuses minus stolen/disposed), `Driver::STATUSES`, `FleetDocument::OWNER_TYPES`, `FleetDocument::KINDS_FOR = ['vehicle' => ['photo','registration_card','insurance','other'], 'driver' => ['licence','national_id','photo','other'], 'guarantor' => ['licence','national_id','photo','other']]`. Relations: Vehicle `type()`, `assignments()`, `openAssignment()` (hasOne where ends_on null), `statusChanges()`; Driver `guarantors()`, `assignments()`, `openAssignment()`.

- [ ] Step 1: Tests — each table isolated between two businesses (`BusinessContext::run`); second open assignment for the same vehicle → QueryException; same for driver; ended + new open → ok; plate unique among non-disposed but allowed again once the first is disposed; `ends_on < starts_on` fails; unknown status/kind fails; `TenantSchemaGuardTest` passes.
- [ ] Step 2: RED. Step 3: migration + models. Step 4: GREEN (`tests/Feature/Vehicle`, `tests/Feature/Tenancy`).
- [ ] Step 5: Commit `feat(vehicle): fleet tables`.

### Task 3: Entitlements by type, `/auth/me`

**Files:**
- Modify: `backend/app/Support/Subscription/Entitlements.php`, `backend/app/Http/Controllers/Api/V1/Auth/MeController.php`
- Test: `backend/tests/Feature/Vehicle/VehicleEntitlementsTest.php`

**Interfaces — Produces:**
- `Entitlements::limitsFor(string $businessType): list<string>` → retail `['shops','users','products']`, vehicle `['vehicles','users']`; `limits()` and `toArray()['limits']` use it. `PLAN_COLUMN['vehicles'] = 'max_vehicles'`; no add-on for vehicles. `usage()` also counts `vehicles WHERE status IN Vehicle::COUNTED`.
- No-plan fallback = cheapest active plan **of the business's type**; `requiredPlanFor()` only looks at plans of that type.
- Me payload `business.business_type`.

- [ ] Step 1: Tests — vehicle business on `veh_micro` with 2 available + 1 stolen + 1 disposed → `limit('vehicles') = {max: 2, used: 2}`, `canAdd('vehicles')` false; retail business limits keys unchanged; vehicle business with `plan_id` null → plan `veh_micro`; retail with null → cheapest retail plan (unchanged); `/auth/me` returns `business_type`.
- [ ] Step 2: RED. Step 3: implement. Step 4: GREEN + `tests/Feature/Plans tests/Feature/Subscription`.
- [ ] Step 5: Commit `feat(vehicle): entitlements by business type`.

### Task 4: Type gate, Fleet permissions, users and roles by type

**Files:**
- Create: `backend/app/Http/Middleware/RequireBusinessType.php` (alias `business-type` in `backend/bootstrap/app.php`)
- Modify: `backend/routes/api.php`, `backend/app/Support/Permissions.php`, `backend/app/Support/BusinessDefaults.php`, `backend/app/Http/Requests/Api/V1/{StoreRoleRequest,UpdateRoleRequest}.php`, the user store/update requests used by `UserController`, `RoleController::permissions`
- Test: `backend/tests/Feature/Vehicle/BusinessTypeGateTest.php`, extend `tests/Feature/Roles/*`

**Interfaces — Produces:**
- `business-type:{type}` middleware: users without a business pass; otherwise mismatch → 403 copy from Global Constraints.
- `routes/api.php` inside the `auth:sanctum, business-access` group: **shared** (no type) = `/business/subscription`, `/business/settings`, `/business/logo` (POST/DELETE), `/users`, `/permissions`, `/roles*`, `/payment-methods*`; every other existing route moves into `Route::middleware('business-type:retail')`; new `Route::middleware('business-type:vehicle')` group (filled by Tasks 6–9).
- `Permissions::ALL` entries gain `'types' => ['retail']` for every existing key except the shared ones (`users.manage`, `roles.manage`, `settings.manage`), which get `['retail','vehicle']`; the four Fleet keys get `['vehicle']`. `Permissions::GROUPS` adds `Fleet`. New `Permissions::keysForType(string $type): list<string>`; `Permissions::for($user)` and `catalogue()` filter by the user's business type; `GET /permissions` returns only that type's keys.
- Role writes: keys outside `keysForType` → 422 on `permissions` (same shape as unknown keys); in a vehicle business `base_role` must be `admin` (422 otherwise).
- User writes in a vehicle business: role must have base `admin`, `location_id` must be null (422 otherwise).
- `BusinessDefaults::seed(string $type = 'retail')`: vehicle seeds only the built-in Administrator role (plus payment methods as today) and the three vehicle types.

- [ ] Step 1: Tests — sweep: for every route in the retail group, a vehicle admin gets 403 `business_type_mismatch` (iterate `Route::getRoutes()` filtered by middleware, call with route params `1`); a retail admin on a vehicle route → 403; shared routes work for both; vehicle admin `/auth/me` permissions = Fleet + shared keys only; role create with `sales.record` in a vehicle business → 422; role with base `seller` in a vehicle business → 422; user create with a store_keeper role in a vehicle business → 422; retail roles/permissions tests unchanged (Review Focus #1).
- [ ] Step 2: RED. Step 3: implement. Step 4: GREEN; full backend suite (baseline only).
- [ ] Step 5: Commit `feat(vehicle): business-type gate and Fleet permissions`.

### Task 5: Super Admin backend by type

**Files:**
- Modify: `backend/app/Services/Platform/CreateBusiness.php`, `backend/app/Http/Requests/Api/V1/Platform/{StoreBusinessRequest,UpdateBusinessRequest,StoreSubscriptionEntryRequest}.php`, `backend/app/Http/Controllers/Api/V1/Platform/{BusinessController,BusinessLocationController,PlanController}.php`
- Test: `backend/tests/Feature/Vehicle/PlatformVehicleBusinessTest.php`

**Interfaces — Produces:**
- `POST /platform/businesses` accepts `business_type` (required, in TYPES). `plan_id` must be an active plan of that type. For `vehicle`: `store_name`/`shops` are excluded (not required, ignored); no `Location` rows; `BusinessDefaults::seed('vehicle')`.
- `PUT /platform/businesses/{id}` with a different `business_type` → 422 `business_type` "The business type can't be changed."
- `PATCH …/modules` and `POST/PATCH …/locations` on a vehicle business → 422 `business_type_mismatch`.
- Subscription entries with a `plan_id` of the other type → 422 on `plan_id`.
- `GET /platform/plans` returns `business_type`, `max_vehicles`; `?type=` filter. `PUT /platform/plans/{id}`: `max_vehicles` required ≥ 1 for vehicle plans, prohibited for retail; `business_type` not editable.
- Businesses index/show return `business_type`; index accepts `?type=`; show returns `limits` from `Entitlements::for($b)->limits()` (vehicles+users for vehicle businesses).

- [ ] Step 1: Tests — create vehicle business on `veh_starter` with trial → 201, 0 locations, 1 role (Administrator), 3 vehicle types, admin logs in and `/auth/me` shows vehicle; vehicle business with a retail plan → 422; retail creation unchanged (existing tests green); type change → 422; modules/locations on vehicle → 422; plan list filter; vehicle plan update without `max_vehicles` → 422.
- [ ] Step 2: RED. Step 3: implement. Step 4: GREEN + `tests/Feature/Platform`.
- [ ] Step 5: Commit `feat(vehicle): Super Admin creates vehicle businesses`.

### Task 6: Vehicles and vehicle types API

**Files:**
- Create: `backend/app/Http/Controllers/Api/V1/Fleet/{VehicleTypeController,VehicleController,VehicleStatusController}.php`, requests under `backend/app/Http/Requests/Api/V1/Fleet/`, `backend/app/Services/Fleet/VehicleStatusService.php`, `backend/app/Support/PlateNumber.php`
- Modify: `backend/routes/api.php` (vehicle group)
- Test: `backend/tests/Feature/Vehicle/VehicleApiTest.php`, `backend/tests/Feature/Vehicle/VehicleStatusTest.php`

**Interfaces — Produces (all in the `business-type:vehicle` group; reads need `fleet.view`, writes `fleet.manage`):**
- `GET/POST /vehicle-types`, `PUT /vehicle-types/{id}` (name, is_active), `DELETE /vehicle-types/{id}` (422 `vehicle_type_in_use` when any vehicle uses it).
- `GET /vehicles?search=&type_id=&status=&page=` → rows `{id, plate_number, type:{id,name}, make, model, status, current_driver:{id,full_name}|null}`; `GET /vehicles/{id}` adds all fields, `status_changes[]`, `assignments[]` (latest first, with driver name); `GET /vehicles/summary` → `{by_status: {status: count}, without_driver: int, limit: {max, used}}`.
- `POST /vehicles` (no-dups): inside a transaction `Entitlements::lockAndAssertCanAdd('vehicles')`; writes a status change `null → available`. `PUT /vehicles/{id}` edits fields (not status). Duplicate plate/chassis/engine → 422 on that field "A vehicle with this plate number already exists." (resp. chassis/engine).
- `DELETE /vehicles/{id}` → 422 `vehicle_has_history` if any assignment exists; else deletes its documents (Task 9 service if present, otherwise rows+files) and the vehicle.
- `POST /vehicles/{id}/status {status, reason?}` → `VehicleStatusService::change(Vehicle $v, string $to, ?string $reason, User $by): Vehicle` rules: `assigned` not settable manually (422); to `available` with an open assignment → 422 "End the driver's assignment first."; to `stolen|disposed` ends the open assignment (`ends_on` today, `end_reason` = status, `ended_by`); leaving `maintenance|accident` to `available` while an assignment is open → becomes `assigned`; moving from `stolen|disposed` back into a counted status → `lockAndAssertCanAdd('vehicles')`; every change writes `vehicle_status_changes`.
- `PlateNumber::normalize(string $raw): string`.

- [ ] Step 1: Tests — plate dataset `mc 123 abc` / `MC123ABC` / `Mc 123ABC` → second create 422 (Review Focus #3); disposed then re-add same plate → 201; limit: Micro with 2 counted → third create 422 `plan_limit_reached` with exact copy (Review Focus #2: also run two creates where the first holds `lock()` in another connection → second waits then 422); stolen vehicle back to available at the limit → 422; status rules table above; status history rows; no `fleet.manage` custom role → 403 on writes, 200 on reads; delete with history → 422; summary counts.
- [ ] Step 2: RED. Step 3: implement. Step 4: GREEN.
- [ ] Step 5: Commit `feat(vehicle): vehicles and vehicle types API`.

### Task 7: Drivers and guarantors API

**Files:**
- Create: `backend/app/Http/Controllers/Api/V1/Fleet/{DriverController,GuarantorController}.php`, requests under `Requests/Api/V1/Fleet/`
- Modify: `backend/routes/api.php`
- Test: `backend/tests/Feature/Vehicle/DriverApiTest.php`

**Interfaces — Produces (reads `fleet.view`, writes `drivers.manage`):**
- `GET /drivers?search=&status=&page=` → `{id, full_name, phone, status, current_vehicle:{id,plate_number}|null}`; `GET /drivers/{id}` adds all fields, `guarantors[]`, `assignments[]`.
- `POST /drivers` (no-dups), `PUT /drivers/{id}`: phone required and normalised (invalid → 422); duplicate phone/NIDA → 422 with `existing_driver_id` in the error payload and message "A driver with this phone number already exists." (resp. "…this NIDA number…"); status → `inactive|blacklisted` with an open assignment → 422 "End the driver's assignment first."
- `DELETE /drivers/{id}` → 422 `driver_has_history` if any assignment; else deletes guarantors, documents and the driver.
- `POST /drivers/{id}/guarantors`, `PUT /guarantors/{id}`, `DELETE /guarantors/{id}` (deletes its documents).

- [ ] Step 1: Tests — create/edit; phone `0758 997 097` and `+255758997097` collide; NIDA collision; reactivating an inactive driver works; status change blocked while assigned; guarantor CRUD; other business's driver id → 404; permission matrix.
- [ ] Step 2: RED. Step 3: implement. Step 4: GREEN.
- [ ] Step 5: Commit `feat(vehicle): drivers and guarantors API`.

### Task 8: Assignments API

**Files:**
- Create: `backend/app/Http/Controllers/Api/V1/Fleet/AssignmentController.php`, `backend/app/Services/Fleet/AssignmentService.php`, requests
- Modify: `backend/routes/api.php`
- Test: `backend/tests/Feature/Vehicle/AssignmentApiTest.php`

**Interfaces — Produces (reads `fleet.view`, writes `assignments.manage`):**
- `GET /assignments?open=1|0&vehicle_id=&driver_id=&page=` → `{id, vehicle:{id,plate_number}, driver:{id,full_name}, starts_on, ends_on, end_reason}` latest first.
- `POST /assignments {vehicle_id, driver_id, starts_on}` (no-dups) → `AssignmentService::assign(Vehicle, Driver, Carbon $startsOn, User $by)`: locks the vehicle and driver rows (`FOR UPDATE`); vehicle must be `available` and driver `active` without an open assignment (422 on the field otherwise: "This vehicle is not available." / "This driver already has a vehicle." / "This driver is not active."); `starts_on` ≤ today (Africa/Dar_es_Salaam); sets vehicle `assigned` + status change row. A unique-violation (23505) from a race → 422 with the same messages, never 500.
- `POST /assignments/{id}/end {ends_on, reason}` → `AssignmentService::end(VehicleAssignment, Carbon $endsOn, string $reason, User $by)`: `ends_on` ≥ `starts_on` and ≤ today; already ended → 422; vehicle `assigned` → `available` (+ status change); vehicle in `maintenance|accident` keeps its status.

- [ ] Step 1: Tests — assign/end happy path with status changes; future start → 422; vehicle in maintenance → 422; inactive driver → 422; driver already assigned → 422; race simulated by inserting an open assignment directly before the call → 422 not 500 (Review Focus #4); ending while vehicle in maintenance keeps maintenance; then status → available goes to `available`; history filters.
- [ ] Step 2: RED. Step 3: implement. Step 4: GREEN.
- [ ] Step 5: Commit `feat(vehicle): assignments API`.

### Task 9: Fleet documents (private storage)

**Files:**
- Create: `backend/app/Http/Controllers/Api/V1/Fleet/FleetDocumentController.php`, `backend/app/Services/Fleet/FleetDocuments.php`
- Modify: `backend/config/filesystems.php` (disk `fleet_docs` root `storage_path('app/public/fleet-docs')`, visibility private, no url; `links` becomes `[public_path('storage/logos') => storage_path('app/public/logos')]`), `backend/docker-start.sh` (create `${PUBLIC_STORAGE}/fleet-docs` in the existing loop; `mkdir -p public/storage` before `storage:link`; remove a stale `public/storage` symlink first), `backend/app/Models/Business.php::logoUrl()` only if the URL changes (it must stay `/storage/logos/...`), `routes/api.php`, Tasks 6/7 delete paths to call `FleetDocuments::deleteFor(string $ownerType, int $ownerId)`
- Test: `backend/tests/Feature/Vehicle/FleetDocumentTest.php`

**Interfaces — Produces:**
- `GET /fleet-documents?owner_type=&owner_id=` (`fleet.view`) → `{id, kind, original_name, mime, size_bytes, created_at}`.
- `POST /fleet-documents` multipart `{owner_type, owner_id, kind, file}` (`fleet.manage` for vehicles, `drivers.manage` for drivers/guarantors): owner must exist in this business (else 422); kind must be in `KINDS_FOR[owner_type]`; mimes `jpg,jpeg,png,webp,pdf`, max 5120 KB; 21st file → 422 "A record can have at most 20 documents."; stored as `{business_id}/{uuid}.{ext}` on `fleet_docs`.
- `GET /fleet-documents/{id}/file` (`fleet.view`) → streamed with stored mime, `Content-Disposition: inline; filename="<original_name>"`, `X-Content-Type-Options: nosniff`, `Cache-Control: private, no-store`.
- `DELETE /fleet-documents/{id}` (same write permission as upload) deletes row and file.
- `FleetDocuments::deleteFor(string $ownerType, int $ownerId): void`.

- [ ] Step 1: Tests (`Storage::fake('fleet_docs')`) — upload/list/download/delete; kind not allowed for owner → 422; 6 MB → 422; `.exe` → 422; 21st → 422; other business's document id → 404 (Review Focus #5); owner of another business → 422; `config('filesystems.links')` has no key `public_path('storage')` and its targets don't include `fleet-docs`; `sh -n backend/docker-start.sh` (or `bash -n`) passes; logo URL still `/storage/logos/…` (existing logo tests green).
- [ ] Step 2: RED. Step 3: implement. Step 4: GREEN; full backend suite (baseline only).
- [ ] Step 5: Commit `feat(vehicle): private fleet documents`.

### Task 10: Frontend foundation by business type

**Files:**
- Modify: `frontend/src/types/*` (`BusinessType = 'retail' | 'vehicle'`, `business_type` on the auth business, new `PermissionKey`s, limit `vehicles`), `frontend/src/lib/permissions.ts`, `frontend/src/hooks/useEntitlements.ts` (expose `businessType`), `frontend/src/components/layout/{Sidebar,AppLayout,Header}.tsx`, `frontend/src/router.tsx`, `frontend/src/pages/{UsersPage,RolesPage,BusinessSettingsPage}.tsx`, `frontend/src/components/UsageBadge.tsx`
- Create: `frontend/src/components/BusinessTypeRoute.tsx`, `frontend/src/api/fleet.ts` (typed client for Tasks 6–9 endpoints)
- Test: `frontend/src/components/layout/Sidebar.vehicle.test.tsx`, `frontend/src/components/BusinessTypeRoute.test.tsx`, `frontend/src/components/layout/AppLayout.vehicle.test.tsx`

**Interfaces — Produces:**
- `<BusinessTypeRoute type="retail|vehicle" />`: wrong type → `<Navigate to="/" />` (index shows the right home).
- Router: index `/` renders `DashboardPage` for retail and `<Navigate to="/fleet" />` for vehicle; all existing retail routes wrapped in `BusinessTypeRoute type="retail"`; vehicle routes `/fleet`, `/fleet/new`, `/fleet/:id`, `/fleet/:id/edit`, `/drivers`, `/drivers/new`, `/drivers/:id`, `/drivers/:id/edit`, `/assignments` under `BusinessTypeRoute type="vehicle"` + `PermissionRoute perm="fleet.view"` (pages from Tasks 11–12; placeholders allowed until then).
- Vehicle sidebar exactly: Fleet, Drivers, Assignments, Users (`users.manage`), Roles (`roles.manage`), Settings, Subscription (`settings.manage`).
- Header/AppLayout for vehicle: no LowStockBell, no PendingDistributionsBell, no retail queries.
- Users page (vehicle): no shop field; role picker lists only admin-base roles. Roles page (vehicle): base role fixed to Administrator base, permission list from `/permissions` (already filtered). Settings page (vehicle): only branding and business details cards (no SMS, wholesale, payment-method, purchase-role cards). UsageBadge renders `vehicles`.
- `fleetApi` functions named after endpoints: `listVehicles`, `getVehicle`, `vehicleSummary`, `createVehicle`, `updateVehicle`, `deleteVehicle`, `changeVehicleStatus`, `listVehicleTypes`, `createVehicleType`, `updateVehicleType`, `deleteVehicleType`, `listDrivers`, `getDriver`, `createDriver`, `updateDriver`, `deleteDriver`, `createGuarantor`, `updateGuarantor`, `deleteGuarantor`, `listAssignments`, `assign`, `endAssignment`, `listDocuments`, `uploadDocument`, `documentFileUrl(id)` (fetched with auth as a blob, not a bare link), `deleteDocument`.

- [ ] Step 1: Tests — vehicle admin sidebar shows exactly the seven items, retail sidebar unchanged (existing Sidebar tests green); vehicle user visiting `/stock` lands on `/fleet`; retail user visiting `/fleet` lands on `/`; AppLayout for vehicle renders no bell and makes no `/stock/alerts/low` or `/distributions/pending` request (Review Focus #1); Users page vehicle has no shop select.
- [ ] Step 2: RED. Step 3: implement. Step 4: `npx vitest run`, `npx tsc -b` → green.
- [ ] Step 5: Commit `feat(frontend): vehicle business shell`.

### Task 11: Frontend Fleet pages

**Files:**
- Create: `frontend/src/pages/fleet/{FleetPage,VehicleFormPage,VehicleDetailPage,VehicleTypesDialog,VehicleStatusDialog}.tsx`, `frontend/src/components/fleet/{DocumentsPanel,StatusBadge}.tsx`, tests beside them
- Modify: `frontend/src/router.tsx` (replace placeholders)

**Interfaces:** Consumes `fleetApi` (Task 10). Produces `DocumentsPanel({ownerType, ownerId, canEdit})` reused by Task 12.

- FleetPage: summary strip (count per status, "Without driver: N"), `UsageBadge` for vehicles, table (Plate, Type, Make/Model, Status, Driver), search, type and status filters, "Add vehicle" (`fleet.manage`; disabled with the limit message when `canAdd` is false), "Vehicle types" button opens the dialog.
- VehicleFormPage: fields from Task 6; plate shown normalised on blur; server field errors shown on the field.
- VehicleDetailPage: details, "Change status" (dialog; `assigned` not offered; reason textarea), current driver with link, assignment history, status history, DocumentsPanel (kind select limited per owner type; image preview / PDF open via authenticated blob URL; delete with confirm).

- [ ] Step 1: Tests — list renders rows and filters call the API with params; limit reached disables Add with `Your plan allows 2 vehicles. Contact Biashara Kidigit to add more.`; form shows server 422 on plate; status dialog has no `assigned` option and shows server error "End the driver's assignment first."; DocumentsPanel uploads with FormData and lists the result; read-only role (only `fleet.view`) sees no Add/Edit/Change status/Upload buttons.
- [ ] Step 2: RED. Step 3: implement. Step 4: `npx vitest run`, `npx tsc -b` → green.
- [ ] Step 5: Commit `feat(frontend): fleet pages`.

### Task 12: Frontend Drivers and Assignments pages

**Files:**
- Create: `frontend/src/pages/drivers/{DriversPage,DriverFormPage,DriverDetailPage,GuarantorDialog}.tsx`, `frontend/src/pages/assignments/{AssignmentsPage,AssignDialog,EndAssignmentDialog}.tsx`, tests beside them
- Modify: `frontend/src/router.tsx`

**Interfaces:** Consumes `fleetApi`, `DocumentsPanel`.

- DriversPage: table (Name, Phone, Status, Vehicle), search, status filter, "Add driver" (`drivers.manage`).
- DriverFormPage: fields from Task 7; on duplicate phone/NIDA show the message with a link "Open existing driver" to `/drivers/{existing_driver_id}`.
- DriverDetailPage: details, status select (server error shown), guarantors list with add/edit/delete dialog, DocumentsPanel for the driver and per guarantor, assignment history.
- AssignmentsPage: tabs Current / History; "Assign driver" (`assignments.manage`) dialog lists only `available` vehicles and `active` drivers without a vehicle, start date defaults to today and can't be in the future; "End" dialog with date (default today) and required reason.

- [ ] Step 1: Tests — duplicate phone shows the link to the existing driver; guarantor add appears in the list; assign dialog only offers available vehicles and free active drivers; ending requires a reason; server 422 "This vehicle is not available." shown in the dialog; read-only role sees no write buttons.
- [ ] Step 2: RED. Step 3: implement. Step 4: `npx vitest run`, `npx tsc -b` → green.
- [ ] Step 5: Commit `feat(frontend): drivers and assignments pages`.

### Task 13: Frontend Super Admin by type

**Files:**
- Modify: `frontend/src/api/platform.ts`, `frontend/src/pages/platform/{NewBusinessPage,BusinessesPage,BusinessDetailPage,PlansPage}.tsx`, `frontend/src/components/platform/BusinessDetailsCard.tsx`, their tests

**Interfaces:** Consumes Task 5 endpoints.

- NewBusinessPage: first field "Business type" (Retail / Vehicle radio, default Retail); plan list filtered by type; Vehicle hides store name and shops.
- BusinessesPage: "Type" column and type filter.
- BusinessDetailPage: type shown read-only; vehicle business shows Vehicles and Users usage, hides modules and shops sections.
- PlansPage: Type column and filter; vehicle plans show and edit "Max vehicles", hide shops/products fields.

- [ ] Step 1: Tests — wizard posts `business_type: 'vehicle'` without `shops`/`store_name`; switching type clears the selected plan; businesses list shows Type; detail of a vehicle business has no Modules/Shops sections and shows `Vehicles 3 / 5`; plans edit for a vehicle plan sends `max_vehicles`.
- [ ] Step 2: RED. Step 3: implement. Step 4: `npx vitest run`, `npx tsc -b`, `npm run build` → green.
- [ ] Step 5: Commit `feat(frontend): Super Admin vehicle businesses and plans`.

### Task 14: Runbook and verification

**Files:**
- Create: `ops/runbooks/2026-12-10-vehicle-v1-deploy.md`

- [ ] Step 1: Runbook (model: `ops/runbooks/2026-12-09-sms-deploy.md`): backup; deploy; start-log checks (`fleet-docs` created, `storage:link` created `public/storage/logos`); smoke tests — existing Hair & Beauty logo still loads at `/storage/logos/…`; Hair & Beauty sidebar unchanged; Super Admin sees six vehicle plans; create a test vehicle business on Starter (trial), log in as its admin, add a vehicle type, a vehicle, a driver with a guarantor, upload a licence photo, open it, assign, end; `GET https://<backend>/storage/fleet-docs/<business_id>/` returns 404; a retail URL (`/api/v1/stock`) as the vehicle admin → 403; deactivate the test business afterwards. Rollback note: code rollback is safe while no vehicle business exists; after that, keep the tables (additive) and roll forward.
- [ ] Step 2: Full backend suite (9 baseline only), full `npx vitest run`, `npx tsc -b`, `npm run build`.
- [ ] Step 3: Commit `chore(ops): vehicle V1 deploy runbook`.
