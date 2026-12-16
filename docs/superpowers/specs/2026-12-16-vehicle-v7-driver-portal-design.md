# Vehicle V7: driver portal

Date: 2026-12-16. Follows Vehicle V6, pushed at 77b232d. Source: `Documentations/BIASHARA-KIDIGIT_Vehicle_SRS.docx`, FR-15 (driver self-service).

The owner asked to continue with sensible defaults, as for V3–V6. Every decision below is **Claude's call** unless the SRS is cited.

## Why

Drivers now have to phone the office to ask what they owe, whether a payment arrived, or to report a breakdown. FR-15 asks for a self-service view:

- their own contract, payment history, arrears, balance, schedule and receipts;
- a way to submit suspension and incident requests.

This cuts disputes and calls, and the owner gets requests in writing.

## Goals

1. **Driver sign-in.** A driver signs in at `/driver/{business-slug}` with **phone number + 6-digit PIN**.
   - The owner (anyone with `drivers.manage`) sets or resets the PIN on the driver's page. The PIN is shown **once**, and is never stored in plain text.
   - The owner can turn the portal off for a driver.
2. **What the driver sees** (own data only, mobile-first):
   - **Home:** vehicle and rent; arrears or amount paid ahead; days overdue; the next due date and amount; pending payments.
   - **Schedule:** periods, each with due, paid and status, including paused ones.
   - **Payments:** status, receipt number and method; download the receipt PDF for approved ones.
   - **Requests:** suspensions and incidents they sent, with their status.
3. **What the driver can send:**
   - **Pause request** (a pending rent suspension). This reuses V4, so it always waits for approval.
   - **Incident report** on their current vehicle: accident, breakdown, theft or other. It never changes the vehicle's status.

   Both show up on the owner's screens marked "from the driver".
4. **Language.** Swahili by default, with an English switch (SMS in V3 is Swahili).

## Non-goals

These are left for later:
- a native mobile app (the web portal works on phones);
- SMS self-service commands;
- drivers recording payments or uploading files;
- PIN delivery by SMS (the owner tells the driver);
- forgot-PIN by SMS (the owner resets it);
- push notifications.

## Anti-goals

- **A driver token reaching the staff API, or one driver seeing another's data.** Every portal query is filtered by the signed-in driver's id inside that driver's business context.
- **Brute-forcing PINs.** Logins are rate-limited, and a driver locks out after repeated wrong PINs.
- **Driver requests taking effect without the owner.** Pauses always wait for approval; incidents change nothing on the vehicle.

## Approaches considered

| Decision | Chosen | Rejected and why |
|---|---|---|
| Driver identity | **A separate portal session:** table `driver_portal_tokens` (hashed bearer tokens) and middleware `driver-portal`. No Sanctum, no `users` row. | (a) Drivers as `users` with a new base role: every RLS policy, permission and screen assumes staff, and the risk is large. (b) Sanctum tokens on the Driver model: staff `auth:sanctum` routes would accept a driver token, and every staff middleware would need a guard. |
| Credentials | **Phone + 6-digit PIN set by the owner** (bcrypt hash on `drivers`). | One-time SMS codes: they cost SMS on every login and need SMS enabled. Passwords: hard for drivers, and need a reset flow. |
| Business scoping | **The login carries the business slug**, the same slug as the branded staff login. Driver phones are unique per business (V1 constraint). | A global phone lookup: one phone can drive for two businesses. |

## Design

### Data (one migration)

- **`drivers` gains:**
  - `portal_pin_hash` (nullable; null means the portal is off);
  - `portal_pin_set_at`;
  - `portal_failed_attempts` (smallint, default 0);
  - `portal_locked_until`;
  - `portal_last_login_at`.
- **`driver_portal_tokens`** (platform table, no RLS, like `personal_access_tokens`):
  - columns: `id`, `business_id` (FK businesses), `driver_id`, `token_hash` (sha256 hex, unique), `expires_at` (30 days), `last_used_at`, `created_at`;
  - composite FK `(driver_id, business_id)` → drivers, ON DELETE CASCADE.
- **`rent_suspensions`** gains `requested_by_driver_id` (composite FK to drivers, SET NULL).
- **`vehicle_incidents`** gains `reported_by_driver_id` (composite FK, SET NULL).

### Staff side

- `POST /drivers/{id}/portal-pin` (`drivers.manage`):
  - generates a random 6-digit PIN and stores its hash;
  - resets attempts and lock;
  - deletes the driver's portal tokens, so old sessions end;
  - returns `{pin, portal_url_path: "/driver/{slug}"}` once;
  - refused for a driver who is not `active`.
- `DELETE /drivers/{id}/portal-pin` (`drivers.manage`) clears the hash and deletes the tokens.
- Driver detail adds `portal: {enabled, pin_set_at, last_login_at, locked_until}`.
- Suspension and incident rows add `requested_by_driver` / `reported_by_driver` (`{id, full_name}` or null).
- **UI:**
  - A **Driver portal** card on the driver page: status, a Set or Reset PIN button (shows the PIN and the link once, with Copy), and Turn off.
  - Requests from drivers show "Driver (portal)" as requester.

### Portal API (`/api/v1/driver-portal`, no staff auth)

**`POST /login {business, phone, pin}`:**
- Throttled to 10 per minute per IP, and 5 per minute per business + phone.
- The phone is normalised the same way V1 stores it.
- Looks the business up by slug: it must be active, a vehicle business and not suspended. Then looks the driver up inside the business context.
- Any mismatch gives one generic answer: 422 "Wrong phone number or PIN."
- 5 wrong PINs from one address (IP) for one phone block that address for 15 minutes; 20 wrong PINs from all addresses within an hour lock the account for 1 hour (shown to staff; a new PIN clears it). Per-address first, so a stranger cannot lock the driver's own phone out; the account cap bounds slow guessing from many addresses. While blocked or locked, every attempt gets the generic 422 and the real PIN is not checked (a dummy bcrypt check keeps the timing), so a guess learns nothing. A phone with no portal also costs a dummy check, so neither message nor timing reveals which phones exist (found by security reviews).
- An inactive driver, or one without a PIN, gets the generic message.
- On success, returns a token (random 40 bytes; only its hash is stored), the driver's name and the business name and logo.

**Middleware `driver-portal`:**
- Reads the Bearer token and looks up its sha256 hash.
- Refuses expired tokens, a business that is not a vehicle business, and inactive drivers or drivers without a PIN (401).
- Updates `last_used_at` at most once a minute.
- Runs the request inside `BusinessContext::run(business, admin)` and sets `$request->attributes->driver`.

**Endpoints:**
- **`GET /me`:** driver, business brand, the language default `sw`.
- **`GET /overview`:** the driver's agreements, active first. For each one:
  - vehicle, current term, the totals from `RentLedger`;
  - `next_due` (the current period's due date and amount);
  - the pending payment count and amount.
- **`GET /agreements/{id}/schedule`:** the driver's own agreements only, else 404. Periods newest first.
- **`GET /payments`:** all payments of the driver's agreements, newest first, paginated 50, with status, receipt, method name and voided flag.
- **`GET /payments/{id}/receipt`:** own approved payments only; reuses V3's receipt PDF.
- **`GET /requests`:** every suspension on the driver's agreements (they change the rent) with notes, decision and cancel texts only on the driver's own requests, and only the incidents the driver reported (staff-recorded ones carry office notes; found by security reviews).
- **Writes** (refused when the business is read-only, with V2 access rules):
  - **`POST /suspensions {agreement_id, reason, starts_on, ends_on, notes}`:** goes through `RentSuspensions` with all V4 rules, but **always pending**, with `requested_by = null` and `requested_by_driver_id` set.
  - **`POST /incidents {type, occurred_on, location, description}`:**
    - `type` is accident, breakdown, theft or other;
    - the vehicle is the driver's current open assignment, else 422 "You have no vehicle assigned.";
    - `reported_by_driver_id` is set and the status is open;
    - no status change, no money fields.
- **`POST /logout`:** deletes the token.

### Portal frontend

- **Separate route tree:** `/driver/:slug` (login), plus `/driver/:slug/home`, `/schedule`, `/payments` and `/requests`.
- **Own storage:** `driver_token` / `driver_session` in localStorage, and its own axios instance, independent of the staff session.
- **Layout:** mobile-first, with a bottom tab bar and a language toggle (sw/en) from a small dictionary.
- **Behaviour:** a 401 clears the portal session and returns to the login page.

## Tests

**Backend (Pest):**
- PIN set, reset and off;
- login success, generic failure, lockout and throttle;
- token expiry and logout;
- a driver token rejected by staff routes, and a staff token rejected by the portal;
- isolation between two drivers and two businesses;
- overview figures equal the staff agreement detail;
- receipts limited to the driver's own approved payments;
- pause requests always pending, with the V4 rules;
- incidents use the current vehicle and change no status;
- writes refused when the business is read-only.

**Vitest:** login flow and error, home figures, a pause request submits, the language toggle, and the staff Driver portal card.

## Left to the builder

- The exact Swahili wording.
- Layout details.
