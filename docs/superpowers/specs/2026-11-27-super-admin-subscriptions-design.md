# Biashara Kidigit — Project 2: Super Admin, Plans & Subscriptions

**Date:** 2026-11-27
**Status:** Draft for approval
**Builds on:** `2026-11-26-multi-tenant-saas-design.md` (Part A decisions) and Project 1. Project 1 is live, and Railway deploys from `feature/multi-tenant-foundation`.

## Intent

The Super Administrator needs to run the platform from screens instead of the server shell. That means:
- create businesses, with their owner, first admin, store and shops
- sell them a plan
- record what they paid
- extend them
- support them by logging in as them

A business that stops paying should lose the ability to change data, but must never lose the data itself.

## Goals

1. **Create businesses** from a form:
   - required: name, industry, phone, owner name
   - optional: email, address, TIN
   - plan, first administrator, central store and initial shops
   - start with a 30-day trial or with a recorded first payment
2. **Plans:** Starter, Business and Professional, seeded from the price sheet. The Super Admin can edit prices and limits.
3. **Subscription history** per business, entered by hand:
   - paid periods (monthly or annual)
   - add-ons (extra branch, user or SMS)
   - "add days" extensions
   - each entry records amount, payment method, reference and date
4. **Access lifecycle:** trial or active → **grace (7 days)** → **read-only until paid**. A business that is switched off is blocked completely, including staff who are already logged in.
5. **Warnings:**
   - business admins see a banner from 7 days before the end date
   - every staff member sees a notice once the business is read-only, so they know why saving fails
6. **"Log in as":** the Super Admin opens a business as one of its admins. Full access, a permanent banner, an audit log, a time limit.
7. **Revenue view:** payments per month and year, a payment list, and businesses expiring soon.
8. **Shops:** the business admin can add shops. Plan limits on shop count arrive in Project 3.

## Non-goals (this project)

- Enforcing plan limits (users, products, shops) or hiding plan-gated features. That is Project 3, which reads the plan data stored here.
- Per-business settings, custom roles and branding (Project 4).
- SMS or email expiry reminders (Project 6 SMS; email possibly later).
- Payment gateway or self-signup (excluded in Part A).
- Deleting businesses. They are switched off instead.

## Anti-goals

- Any subscription state that loses, hides or corrupts a business's data. Read-only means view and export still work.
- A recorded payment that doesn't unlock the business straight away.
- "Log in as" that leaves no trace, or a forgotten impersonation token that keeps working.

## Approaches considered

| Approach | Trade-off | Decision |
|---|---|---|
| **A. Derive status from the subscription history on every request** | Always exactly right; recording a payment takes effect on the next request. Costs one small indexed query per request. | **Chosen** |
| B. Stored status column, updated by a nightly job | Cheaper per request, but a payment recorded mid-day doesn't unlock until the job runs, unless every write also recalculates. Two sources of truth. | Rejected |
| C. Enforce read-only in database RLS policies | Strongest guarantee, but adds write policies on every table for something the app can block cleanly. | Rejected |

Two decisions follow from A, and the user confirmed both:
- "Add days" is a subscription entry with amount 0 and a reason, so there is one history of everything that moved the end date.
- "Log in as" signs in **as the business's admin user**. Project 1's composite foreign keys mean a business's rows can never reference the Super Admin.

## Design

### Data

All of these are **platform tables**. They are not tenant-isolated, so they go on the schema-guard allowlist (`TenantSchemaGuardTest`). Only Super Admin endpoints write them. Business users read only their own business's subscription summary, through a dedicated endpoint.

**`plans`**

| column | notes |
|---|---|
| id, code (unique: `starter`, `business`, `professional`), name | |
| monthly_price, annual_price | decimal TZS. Annual defaults to 11.5 × monthly in the seed; editable. |
| max_shops, max_users | int. Shops only — the central store doesn't count (Part A). |
| max_products | int, nullable = unlimited |
| sms_per_month | int, 0 = none |
| features | jsonb list of feature keys, e.g. `bank_cash`, `purchase_forecast`, `branch_transfers`, `attendance`, `consolidated_dashboard`, `branch_comparison`, `excel_pdf_reports`, `priority_support`. Project 3 enforces these. |
| is_active | inactive plans can't be chosen for new subscriptions |

Seed values from the price sheet:

| | Starter | Business | Professional |
|---|---|---|---|
| Monthly price (TZS) | 25,000 | 40,000 | 75,000 |
| Shops | 1 | 3 | 6 |
| Users | 3 | 10 | 30 |
| Products | 2,000 | 10,000 | 10,000 |
| SMS / month | 0 | 40 | 200 |

Features are cumulative across the plans, as on the sheet.

**`businesses` — new columns:** `owner_name` (required for new businesses; backfilled for Hair & Beauty), `address`, `tin` (both nullable), `plan_id` (FK plans; the current plan), `trial_ends_at` (date, nullable).

**`subscription_entries`**

| column | notes |
|---|---|
| business_id | FK |
| type | `subscription`, `addon` or `extension` |
| plan_id, billing_cycle | for `subscription`; cycle is `monthly` or `annual` |
| addon_type, addon_quantity | for `addon`; type is `branch`, `user` or `sms` |
| period_start, period_end | date. For `addon`, the add-on's validity, which defaults to the same as the current period. |
| amount | decimal TZS; 0 allowed (extensions, complimentary) |
| payment_method | `cash`, `bank`, `mpesa`, `tigo_pesa`, `airtel_money`, `halopesa` or `other`. Nullable when amount is 0. |
| payment_reference, paid_at | nullable when amount is 0 |
| note | required for `extension` (the reason) |
| created_by | super admin user id |
| voided_at, voided_by, void_reason | Entries are never edited or deleted. A mistake is voided with a reason and re-entered. |

**`impersonation_logs`:** `super_admin_id`, `business_id`, `user_id` (the admin impersonated), `token_id`, `started_at`, `ended_at`, `ip`, `user_agent`.

### Access end date and status

`access_ends_at(business)` is the greatest of:
- `trial_ends_at`
- the `period_end` of non-voided `subscription` and `extension` entries

Add-ons don't extend access.

When the Super Admin records something:
- **New subscription:** `period_start` defaults to the later of today and (current `access_ends_at` + 1 day), so renewals stack. `period_end` = start + 1 month − 1 day (monthly) or + 12 months − 1 day (annual). Both dates are editable before saving.
- **Extension ("add days N"):** `period_start` = current `access_ends_at` + 1 day and `period_end` = `access_ends_at` + N.
- **Changing plan:** recording a `subscription` with a different plan sets `businesses.plan_id` to it.

Status, evaluated in the business's timezone (EAT for now):

| Status | Condition |
|---|---|
| `inactive` | `is_active = false`. Overrides everything. |
| `trial` | today ≤ `trial_ends_at`, and there is no non-voided paid subscription |
| `active` | today ≤ `access_ends_at` |
| `grace` | `access_ends_at` < today ≤ `access_ends_at` + 7 days |
| `read_only` | today > `access_ends_at` + 7 days |

There is one implementation: `App\Support\Subscription\AccessStatus::for(Business): AccessStatus`, returning the status, `ends_at`, `grace_ends_at` and `days_left`. Middleware, API and tests all use it.

### Enforcement (per request)

A new middleware, `EnsureBusinessAccess`, runs after `SetDbSessionContext` on all authenticated business routes. Super Admin routes skip it.

- **`inactive`** → 403 `{ code: "business_inactive", message: "This business account is not active." }` on every request. This closes the Project 1 follow-up where existing tokens of a switched-off business kept working.
- **`read_only`** → every non-GET/HEAD request returns 403 `{ code: "subscription_read_only", message: "Your subscription has expired. You can view and export data. Contact Biashara Kidigit to renew." }`.
  - Allowed: `POST /auth/logout`.
  - Allowed: export and report endpoints that are POST but don't write. Each such route is put on an explicit allowlist; the builder lists them.
- **`trial`, `active` or `grace`** → no restriction.

The status is attached to `/auth/me` and the login response as `user.business.access`:

```
{ status, ends_at, grace_ends_at, days_left }
```

### Frontend (business side)

- **Admins:**
  - a banner from 7 days before the end date ("Your subscription ends in N days")
  - a stronger banner during grace ("Your subscription ended on D. Access becomes read-only on G.")
- **All staff:** a read-only notice while the business is read-only. Save and submit actions don't need to be hidden one by one: the API's 403 `subscription_read_only` shows a single toast with the message.
- **On `business_inactive`:** log the user out and show the message on the login page.
- **"My subscription" page (admins):** plan, status, end date, entry history without voided entries, and add-ons. Read-only, served by `GET /api/v1/business/subscription`.
- **Shops:** admins can add shops through a new `POST /api/v1/locations`, which creates type `shop` only. Stores stay Super Admin-only. Project 3 adds the plan's shop limit.

### Frontend (Super Admin area)

1. **Businesses list:** name, industry, owner, plan, status badge, end date, days left. Filters: status, expiring within 30 days. Plus a "New business" button.
2. **New business wizard**, one page in sections:
   - details: name, industry, phone, owner name required; email, address, TIN optional
   - plan
   - start: "30-day free trial" (default) or "Record first payment" (opens the payment fields)
   - first administrator: name, email or phone, password
   - central store name (default "Main Store")
   - shops: one or more names
   - all created in one transaction, inside `BusinessContext::run(new business)`
3. **Business detail:**
   - details (editable), activate/deactivate with confirmation, current status and end date
   - users, read-only (name, role, active)
   - shops and store, with add, rename and switch active
   - subscription history with void
   - actions:
     - **Record payment** (plan, cycle, dates, amount pre-filled from the plan's price and editable, method, reference, paid date)
     - **Add add-on** (type, quantity, amount, method)
     - **Add days** (N, reason)
     - **Log in as** (choose which active admin)
4. **Plans:** a table with editable prices, limits, features and active flag. Changing a price doesn't change past entries.
5. **Revenue:**
   - totals this month, last month and this year
   - payments by month for the last 12 months (a simple bar chart or table)
   - a payment list filtered by date range and business
   - businesses expiring in the next 30 days
   - voided entries are excluded

### "Log in as"

`POST /api/v1/platform/businesses/{id}/impersonate { user_id }`:
- refused if the business is inactive (reactivate first)
- the target must be an active admin of that business
- creates a Sanctum token **for that admin** with:
  - name `impersonation`
  - expiry **2 hours**
  - an ability flag
- writes `impersonation_logs`
- returns `{ token, user, business }`

The frontend:
- keeps the Super Admin's own token aside
- switches to the impersonation token
- shows a fixed banner: "Viewing <Business> as <Admin> — Exit"

Exit calls `POST /api/v1/auth/impersonation/end`, which revokes the token and sets `ended_at`, then restores the Super Admin token and returns to the business detail page. An expired token behaves like a normal expired session and returns to the Super Admin login.

While impersonating, the read-only and grace rules apply exactly as for the real admin. This keeps behaviour honest; to fix a read-only business, extend it first.

### Hair & Beauty data migration

The migration (additive) sets:
- plan **Professional**
- `owner_name` from a value the user provides before deploy (placeholder until then: `Hair & Beauty Owner`)
- one `subscription` entry:
  - annual, period 2026-11-26 to 2027-11-25
  - amount 862,500 (the annual price)
  - method `other`
  - note "Migrated: paid 12 months at platform launch"
- `trial_ends_at` NULL

### Follow-ups from Project 1 included here

- DB CHECK: a `super_admin` user always has `location_id` NULL.
- The inactive-business check on every request (covered by the enforcement middleware above).

## Testing

- **`AccessStatus` boundaries** for every transition:
  - trial with and without a payment
  - active on the last day
  - grace on day 1 and day 7
  - read-only on day 8
  - stacked renewals
  - extension after expiry
  - voided entries ignored
  - add-ons not extending access
- **Middleware:**
  - read-only blocks POST, PUT, PATCH and DELETE with the right code, and allows GET, logout and the export allowlist
  - inactive blocks everything, including tokens issued before deactivation
- **Recording a payment on a read-only business** unlocks the very next request.
- **Wizard:**
  - creates the business, its store, shops and admin inside the new business only (isolation preserved)
  - a failure at any step leaves nothing behind
- **Impersonation:**
  - only super admin, only active admins of active businesses
  - logged
  - token expires
  - end revokes it
  - an impersonated admin cannot reach `/platform/*`
- **Business-side subscription endpoint:** shows only the caller's own business.
- **Schema guard allowlist** updated for the 3 platform tables.
- **Frontend:**
  - wizard validation
  - banners per status and role
  - 403 toast
  - impersonation banner and exit
- **Migration:** run the full chain on a scratch database (Project 1 method), plus the preflight convention: every abort check runs before anything commits.

## Rollout

Same runbook pattern as Project 1:
1. backup
2. push to the deploy branch
3. verification SQL (Hair & Beauty has plan Professional, its status is `active`, and it ends 2027-11-25)
4. smoke test as admin and as Super Admin

## Left to the builder

- Exact route names and controller split under `Api/V1/Platform`.
- Chart vs table for revenue by month, within the design system.
- Which POST endpoints are pure exports (the read-only allowlist), with the list recorded in the plan.
