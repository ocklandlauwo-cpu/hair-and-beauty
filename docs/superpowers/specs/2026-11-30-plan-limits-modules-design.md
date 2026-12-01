# Biashara Kidigit — Project 3: Plan Limits, Plan Features, Modules & Direct-to-Shop Purchases

**Date:** 2026-11-30
**Status:** Approved 2026-12-01
**Builds on:**
- Project 1 (business isolation)
- Project 2 (plans, subscription entries, add-ons, `AccessStatus`, `EnsureBusinessAccess`, Super Admin screens)

Both are live. Railway deploys from `feature/multi-tenant-foundation`.

## Intent

Make each business get exactly what it pays for. That means:
- plan limits on shops, users and products, raised by paid add-ons
- plan features locked below their plan, shown with a lock so the business can see what an upgrade gives
- optional modules that only appear when the Super Admin ticks them for that business

Also add **buying straight into a shop**, so a business doesn't have to route every purchase through a central store.

## Goals

1. **Limits.** Shops, users and products are capped by plan plus active add-ons. Over the limit, adding more is blocked and everything that already exists keeps working.
2. **Plan features.** Locked routes are refused by the server. Locked menu items show a lock and "Available on {Plan} plan — contact Biashara Kidigit".
3. **Modules.** Six optional modules per business, which the Super Admin ticks on the business detail page. An unticked module disappears from the business's screens and its routes are refused.
4. **Direct-to-shop purchases.** A purchase can be received into the store or into a shop, on every plan. Which roles may buy straight into a shop is a business setting.
5. **Visibility.** Business admins see their usage, e.g. "2 of 3 shops". The Super Admin sees each business's usage on its detail page.

## Non-goals

- Custom roles and permissions (Project 4). The "who can buy into a shop" setting is a stop-gap that Project 4 will absorb.
- SMS quotas (Project 6).
- Removing or deactivating data when a business goes over its limit.

## Anti-goals

- Gating that exists only on screen, so a locked feature is still reachable through the API.
- A limit that two simultaneous requests can both slip past.
- Hair & Beauty losing anything it uses today.

## Agreed decisions

### Plan features

| Feature key | Plan | Locks |
|---|---|---|
| `bank_cash` | Business | Bank deposits/withdrawals, bank summary, bank sales report |
| `purchase_forecast` | Business | Purchase forecast |
| `branch_transfers` | Business | Shop-to-shop moves (a distribution whose source is a shop) and suggested movements. **Store→shop distribution works on every plan.** |
| `attendance` | Business | Attendance. The Attendance module must also be ticked. |
| `consolidated_dashboard` | Professional | The admin dashboard's "All shops" combined view. Lower plans see **one shop at a time** with a shop picker. |
| `branch_comparison` | Professional | Graphical View |
| `excel_pdf_reports` | Professional | Weekly and monthly PDF report downloads, the scheduled weekly/monthly emailed reports, and any Excel/CSV export. On-screen reports stay on every plan. |
| `priority_support` | Professional | No screen |
| **`ai_reports`** (new) | Professional | AI reports: slow products, fastest products, top clients |
| **`asked_products`** (new) | Professional | Most-asked products |

These stay on **every plan**:
- News
- Daily reconciliation
- P&L, gross and net profit
- Expenses
- Sales, purchases, stock, expiry, products, categories, providers

### Modules

The Super Admin ticks these per business. **They are all unticked for a new business, and all ticked for Hair & Beauty.**

| Module key | When unticked |
|---|---|
| `customers` | Clients page and routes hidden/refused. The client field disappears from the sale form, and any `client_id` sent is rejected. Top-clients report hidden. |
| `saloon_center` | Saloon Center, Saloon Services and Saloon Tools pages and routes hidden/refused. Saloon lines are excluded from the Sales Report and dashboard (they would be empty anyway). |
| `attendance` | Attendance hidden/refused, whatever the plan. |
| `distribution` | All distribution screens and routes refused: create, confirm, revert, cancel, pending, suggested movements. Purchases must go straight into a shop, so the store option is hidden on the purchase form. |
| `expiry_tracking` | Batch expiry fields hidden (expiry becomes optional and is ignored), and expiry alerts hidden/refused. |
| `wholesale_tier` | The POS always uses the retail price. Wholesale price and threshold fields are hidden on the product form, and any wholesale price sent is ignored on sale. |

### Limits

| Limit | Counts | Allowed |
|---|---|---|
| shops | active locations of type `shop`; the store doesn't count | `plan.max_shops` + active `branch` add-on quantity |
| users | active users of the business | `plan.max_users` + active `user` add-on quantity |
| products | all products of the business | `plan.max_products`; NULL means unlimited |

An add-on is **active** while today falls inside its `period_start..period_end` and it isn't voided.

Enforced on:
- **create:** shop (business side and Super Admin side), user, product
- **reactivation** (`is_active` false → true): shop, user

Existing over-limit items keep working.

The **Super Admin is not limited.** When the Super Admin adds a shop beyond the limit, the request succeeds and the response carries a warning. Selling add-ons is the Super Admin's job.

### Direct-to-shop purchases

- The purchase form gets **"Receive into"**: Central store (default; only when the `distribution` module is ticked) or a shop.
- **Into the store:** admin and store keeper, as today.
- **Into a shop:** roles listed in the business setting `direct_purchase_roles`. The default is `["admin", "store_keeper"]`. The business admin edits it on a new **Settings** page.
  - A seller may only receive into their own shop.
  - Stock is sellable immediately, with no confirmation step.
  - The stock movement and latest-cost update work exactly as for store purchases, at the chosen location.

## Approaches considered

| Approach | Trade-off | Decision |
|---|---|---|
| **A. One `Entitlements` service computed per request** (plan + active add-ons + modules + settings), enforced by route middleware and create-time limit checks, and exposed to the frontend with login | One source of truth, like `AccessStatus`. Plan, add-on and module changes, and add-ons expiring on their own date, take effect immediately. A few small queries per request. | **Chosen** |
| B. Store effective entitlements on each business, recomputed on change | Cheaper reads, but drifts. The worst case is add-on expiry, which happens with no event. | Rejected |
| C. Hide on screen only | The API stays reachable, which breaks the anti-goal. | Rejected |

## Design

### Data

- **`plans.features`:** add `ai_reports` and `asked_products` to `Plan::FEATURES`. A migration appends both keys to the **professional** plan's features if they're missing. Other plans are untouched; the Super Admin can edit them later.
- **`businesses.modules`:** jsonb array of module keys, NOT NULL, default `[]`. Business 1 is set to all six.
- **`businesses.settings`:** jsonb object, NOT NULL, default `{}`. Project 4 will grow this. Key `direct_purchase_roles`: array of `admin`, `store_keeper`, `seller`; when the key is absent, it means `["admin","store_keeper"]`.
- `App\Models\Business::MODULES` holds the 6 keys.
- Migrations follow the preflight convention: check before change, one transaction, faithful `down()`.

### `Entitlements` service

`App\Support\Subscription\Entitlements::for(Business): Entitlements`

| Method / property | Returns |
|---|---|
| `features` | string[] — from the plan; empty if no plan |
| `modules` | string[] |
| `hasFeature(key)` | bool |
| `hasModule(key)` | bool |
| `requiredPlanFor(feature)` | Plan name — the cheapest **active** plan that includes the feature, e.g. "Business"; null if none |
| `limit(name)` | `{max: ?int, used: int}` for `shops`, `users`, `products` |
| `canAdd(name, n = 1)` | bool |
| `directPurchaseRoles` | string[] |
| `toArray()` | sent to the frontend |

It's memoised per request: a request attribute, like `business_access`.

### Enforcement

- **Route middleware `feature:{key}`** → 403 `{code: "plan_feature_locked", feature, required_plan, message: "Available on {Plan} plan — contact Biashara Kidigit."}`.
- **Route middleware `module:{key}`** → 403 `{code: "module_disabled", module, message: "This module is not enabled for your business."}`.
- Applied to the route groups listed in the tables above. Super Admin routes are unaffected.
- **Cases inside a shared endpoint**, checked in the controller or request with the same error bodies:
  - shop-source distribution needs `branch_transfers`
  - a sale with `client_id` needs `customers`
  - wholesale pricing on sale needs `wholesale_tier`
  - the dashboard's "All shops" view needs `consolidated_dashboard`
  - purchase into the store needs `distribution`
- **Limits.** The create/reactivate paths call `Entitlements::assertCanAdd(name)` inside the transaction, **after `SELECT … FOR NO KEY UPDATE` on the business row** (not `FOR UPDATE`: it still serialises concurrent limited creates, because it conflicts with itself, but it does not block the `FOR KEY SHARE` locks every FK insert for the business takes), so two concurrent creates can't both pass. Over the limit → 422 `{code: "plan_limit_reached", limit, max, used, message: "Your plan allows {max} {limit}. Contact Biashara Kidigit to add more."}`.
- **Scheduled emailed reports** (`RunsPerBusiness`) skip businesses without `excel_pdf_reports`.
- **Dashboard.** `GET /dashboard` accepts `location_id`. Without `consolidated_dashboard`, an admin request without `location_id` returns the first active shop's data, plus the list of shops for the picker. "All shops" is refused.

### API additions

- `/auth/me` and login add `business.entitlements`:
  ```
  {
    plan: {code, name},
    features: [],
    modules: [],
    limits: {shops: {max, used}, users: {...}, products: {...}},
    direct_purchase_roles: [],
    locked: {feature_key: required_plan_name}   // for the lock labels
  }
  ```
- `PUT /api/v1/business/settings {direct_purchase_roles: string[]}` — admin only, read-only rules apply.
- `PATCH /api/v1/platform/businesses/{id}/modules {modules: string[]}` — Super Admin.
- The platform business detail adds `modules` and `limits` (with usage).
- `POST /purchases` accepts `location_id` (store or shop of the business). It defaults to the store when `distribution` is ticked; otherwise it's required. Role rules as above.

### Frontend

- **Navigation** items carry `feature` and/or `module` tags:
  - module unticked → hidden
  - feature locked → shown with a lock icon and a tooltip with the "Available on … plan" text
  - a locked route renders an upgrade page with the same text instead of the screen
- **Sale form:** the client field shows only with `customers`; wholesale pricing shows only with `wholesale_tier`.
- **Product form:** expiry fields hidden without `expiry_tracking`; wholesale fields hidden without `wholesale_tier`.
- **Purchase form:**
  - "Receive into" selector
  - a seller sees only their own shop
  - hidden entirely for roles not allowed into a shop and not allowed into the store
- **Dashboard:** a shop picker for admins without `consolidated_dashboard`, plus an "All shops" option when they have it.
- **Usage badges:**
  - Users page: "Users: 7 of 10"
  - Subscription page Shops section: "Shops: 2 of 3"
  - Products page: "Products: 1,240 of 2,000", or "unlimited"
  - The add buttons are disabled with the limit message when full, and the server is still the guarantee.
- **New admin Settings page:** "Who can receive purchases directly into a shop" checkboxes.
- **Super Admin business detail:** a Modules card with six checkboxes, and a usage card.
- **403 handling:** `plan_feature_locked` and `module_disabled` show a toast with the message. `plan_limit_reached` surfaces as a form error.

### Hair & Beauty

Migration values:
- `modules` = all six
- `settings` = `{}`

Professional gains the two new feature keys, so Hair & Beauty keeps every screen it uses today.

Current usage on dev is 1 store and 3 shops, 6 users, and fewer than 10,000 products, all within Professional.

## Testing

- **Entitlements:**
  - features from the plan
  - modules
  - active vs expired vs voided add-ons raise or don't raise limits
  - limits with NULL `max_products`
  - `requiredPlanFor` picks the cheapest active plan
- **Middleware:**
  - a locked feature route → 403 `plan_feature_locked` with `required_plan`
  - an unticked module route → 403 `module_disabled`
  - Super Admin unaffected
- **Each gated case in shared endpoints:**
  - shop-source distribution
  - client on sale
  - wholesale price on sale
  - "All shops" dashboard
  - store purchase with distribution off
- **Limits:**
  - at limit → 422 `plan_limit_reached` for shop, user and product create, and for shop/user reactivation
  - an add-on lifts the limit; its expiry restores it
  - existing over-limit records still work
  - **two concurrent shop creates at the limit → only one succeeds**
- **Direct-to-shop purchase:**
  - an allowed role can buy into a shop
  - a disallowed role → 403
  - a seller can buy into their own shop and is refused for another shop
  - the stock movement lands at the shop, and the latest cost updates
- **Scheduled reports** skip businesses without the feature.
- **Migration:** run on a scratch database (Project 1/2 method). Hair & Beauty ends up with all modules and Professional with the 2 new features.
- **Frontend:**
  - nav lock/hidden matrix
  - upgrade page
  - usage badges
  - forms hide module fields
  - Settings page
  - Super Admin modules card

## Rollout

Same runbook pattern as Project 2: backup, push to the deploy branch, verification SQL, smoke test. The smoke test is:
1. As Hair & Beauty, everything is unchanged.
2. Create a Starter test business. Bank, forecast, AI reports and Graphical View show locks. Customers and Saloon are hidden. A second shop is refused.

## Left to the builder

- Exact middleware placement per route.
- Icon and tooltip styling.
- How the shop picker persists, e.g. in the URL query.

## Addendum: interaction with Purchase Corrections (deployed 2026-11-30)

- Corrections already treat the "store" as the location where the purchase was received (taken from its original `purchase` movement). For a direct-to-shop purchase, reductions therefore come from that shop first, then from other shops the admin chooses. The receiving shop must not appear twice in allocations.
- Corrections on direct-to-shop purchases follow the same 30-day, admin-only rules. Increases (and added lines) go to the receiving location.
- `addLine` must write its stock movement to the purchase's receiving location, not always the store. Fix this in the direct-to-shop task.
