# Biashara Kidigit — Project 4: Custom Roles & Permissions, Business Settings, Branded Login

**Date:** 2026-12-02
**Status:** Approved 2026-12-02
**Builds on:** Projects 1–3 (live). `businesses.settings` jsonb already exists, holding `direct_purchase_roles` from Project 3.

## Intent

Each business gets:
- **its own roles**, with the permissions it chooses
- **its own payment methods**
- **its own logo and name**, shown on its own login page, in the app header, and on its PDF and emailed reports

Database data protection must stay exactly as strong as it is today.

## Decisions (agreed)

1. **Custom roles are built on a base role.**
   - The three base roles are **Administrator** (whole business), **Store Keeper** (store and distributions) and **Seller** (own shop only).
   - The base role decides *what data the user can see*, through the existing database rules, which stay unchanged.
   - The business admin then ticks or unticks *actions* (permissions) within that base role.
2. **About 30 permissions**, grouped by area (list below).
3. **Only the business admin** manages roles. The built-in **Administrator** role always has every permission and can't be edited or deleted, so nobody can lock themselves out.
4. **Currency:** TZS for every business. No setting.
5. **Timezone:** East Africa (UTC+3) for every business. No setting.
6. **Payment methods.**
   - Each business has its own list. Every method has a **type**: `mobile_money`, `bank` or `cash`.
   - The admin can add, rename, reorder and switch methods off.
   - Each business starts with NMB (bank), Airtel / Vodacom / Tigo (mobile money) and Cash. These are today's five methods, with today's codes.
   - Past sales keep their method.
   - Reports can total by type.

   Cash is kept as the third type because existing sales use it.
7. **Branded login (option A).**
   - Each business gets its own login address, `/biashara-kidigit/{slug}`, showing its logo and name with "powered by Biashara Kidigit" underneath.
   - The plain `/biashara-kidigit` stays as the general login.
   - A business's own page signs in **only that business's staff**.
8. **Logo:**
   - stored on a **Railway volume**
   - uploaded by the business admin (Business Settings) or the Super Admin (business page)
   - shown on the branded login, the app header, PDF reports and emailed reports
9. **Default wholesale threshold** per business, initially 12. It applies to new products as their default; products can still override it.

## Approaches considered

| Approach | Trade-off | Decision |
|---|---|---|
| **A. Own `roles` table per business, on top of the three base roles.** Users keep `users.role` (base role, used by RLS) and gain `role_id`. App checks become permission checks, with built-in roles seeded with exactly today's behaviour. | Moderate work across many screens. Simple, and it keeps the database layer untouched. | **Chosen** |
| B. The installed `spatie/laravel-permission` package in teams mode | Less of our own code, but its tables need reshaping, and users would still need the base role for RLS, so two systems would run side by side. | Rejected |
| C. Make RLS policies read permissions | Rewrites about 60 data-protection policies for no gain. | Rejected |

## Design

### Permissions (catalogue)

There is one constant list, `App\Support\Permissions::ALL`. Each permission has a key, a label, a group, and the base roles it may be granted to (`allowed_bases`). A Seller-based role can never be granted an action that needs whole-business data.

| Group | Keys |
|---|---|
| Sales | `sales.record`, `sales.discount`, `sales.price_override`, `sales.revert`, `sales.view_all` |
| Purchases | `purchases.record`, `purchases.correct`, `purchases.view` |
| Stock | `stock.view`, `stock.adjust`, `stock.move`, `distributions.create`, `distributions.confirm`, `distributions.revert` |
| Products | `products.manage`, `products.set_prices`, `categories.manage`, `providers.manage` |
| Customers | `clients.manage` |
| Money | `expenses.record`, `expenses.view_all`, `reconciliations.submit`, `reconciliations.verify`, `bank.manage` |
| Reports | `reports.pnl`, `reports.sales`, `reports.download`, `dashboard.business` |
| People | `users.manage`, `roles.manage`, `attendance.clock`, `attendance.view_all` |
| Business | `settings.manage`, `news.manage`, `saloon.record`, `saloon.manage` |

The builder finalises the exact list from the real role checks, and each key is mapped to the existing checks it replaces. **Defaults:** each built-in role's permissions equal exactly what that base role can do today. A test proves this route by route.

### Data

- **`roles`** (tenant table: `business_id`, RLS, composite FKs)
  - `id`, `name`, `base_role` (`admin` | `store_keeper` | `seller`), `permissions` jsonb (keys), `is_builtin` bool, timestamps
  - unique `(business_id, lower(name))`
  - The migration seeds three built-ins per business (Administrator, Store Keeper, Seller), with the default permissions.
- **`users.role_id`**
  - NOT NULL for business users; NULL for the super admin
  - composite FK to `roles(id, business_id)`
  - the migration sets each existing user to the built-in role matching their `users.role`
  - DB CHECK: the user's `users.role` equals the role's `base_role`. Enforce this with a trigger, or keep it in the application layer and test it.
- **`payment_methods`** (tenant table)
  - `id`, `code` (stable, unique per business), `name`, `type` (`mobile_money` | `bank` | `cash`), `is_active`, `sort_order`
  - seeded per business with today's five, with today's codes
  - the `sales_payment_method_check` CHECK is replaced: `sales.payment_method` must be an active method code of the same business, checked in validation. Past codes are kept even if a method is later switched off.
  - The same applies wherever the fixed list is used today: bank deposit `channel`, reconciliation, Sales Report grouping. The builder lists every place.
- **`businesses.settings`** keys: `default_wholesale_threshold` (int, default 12) and `logo_path` (string).
- **Logo files** live on the Railway volume mounted at `storage/app/public` (path `logos/{business_id}-{hash}.{ext}`) and are served through the existing `storage:link`. Rules: PNG, JPG, WebP or SVG; at most 1 MB; resized or capped to 512 px. Uploading a new logo deletes the old file.

### Enforcement

- `User::can(permission)`, backed by `Permissions::for($user)`, memoised per request. The Administrator built-in always returns true.
- A middleware alias, `permission:{key}`, for routes. In-controller `authorize` checks are used where a route serves several roles.
- **Replace the hard-coded role checks** in controllers, FormRequests and Policies with permission checks. Keep `users.role` checks only where the meaning is about *data scope*, i.e. what RLS also enforces, such as a seller being limited to their own shop. Each replaced check is listed.
- **Plan features and modules (Project 3) still apply first.** A permission never unlocks a locked feature or a disabled module.
- **Roles management** (`roles.manage`, Administrator only by default):
  - CRUD custom roles
  - a role can't be deleted while users have it
  - built-in Administrator is read-only; built-in Store Keeper and Seller can have their permissions edited but not their base
  - permissions outside a role's `allowed_bases` are rejected

### Branded login

- `GET /api/v1/public/businesses/{slug}` (no auth) returns `{name, logo_url}` for **active** businesses only, and 404 otherwise. Rate-limited.
- `POST /auth/login` accepts an optional `business_slug`. When given, a user of another business gets the same "credentials are incorrect" error, so the page doesn't reveal that the account exists elsewhere.
- Frontend:
  - route `/biashara-kidigit/:slug` uses the same login form with the business logo and name, and "powered by Biashara Kidigit"
  - an unknown slug shows "Business not found" with a link to the general login
  - after logout, the user returns to their business's page (slug remembered locally)
- The Super Admin business page shows each business's login link with a "Copy link" button.

### Settings & logo

- **Business Settings page** (admin; `settings.manage`) gains:
  - logo upload / remove
  - business display name (the Super Admin still owns the legal and owner details)
  - default wholesale threshold
  - payment methods manager (add, rename, type, reorder, on/off)
- **The app header** shows the business logo and name.
- **PDF and emailed reports** show the business name and logo in place of the fixed "Hair & Beauty" branding. This closes a Project 2 follow-up.

### Hair & Beauty

The migration seeds Hair & Beauty's built-in roles with today's permissions and its five payment methods with today's codes. Nothing changes for its users until the admin edits roles or methods.

## Testing

- **Defaults equal today:** for each built-in role, every route that the base role can call today still succeeds, and every route it can't is still refused.
- **Custom roles:**
  - a Seller-based role with `sales.revert` can revert
  - one without `sales.discount` is refused a discount
  - permissions outside `allowed_bases` are rejected
  - Administrator is immutable
  - deleting a role in use → 422
  - another business's role is invisible (RLS)
- **Base role still scopes data:** a Seller-based custom role still sees only its own shop.
- **Payment methods:**
  - per-business list
  - a sale with an inactive or another business's method → 422
  - past sales keep switched-off methods
  - report totals by type
- **Branded login:**
  - public endpoint (active only; no data leak beyond name and logo)
  - login with slug refuses other businesses' users with the generic error
  - general login unchanged
- **Logo:** upload validation, old file deleted, served URL, PDF uses it.
- **Migration:**
  - run on a scratch database (production state)
  - every user gets the matching built-in role
  - five methods per business
  - Project 1–3 tenant guard passes for the new tables

## Rollout

Same runbook pattern. One extra step: **add a Railway volume** to the backend service, mounted at `/var/www/html/storage/app/public`, before deploying. Without the volume, logos are lost on the next deploy.

## Non-goals

- Receipts, multiple currencies, multiple timezones, multiple languages.
- Per-user permission overrides (permissions come from the role only).

## Left to the builder

- The exact permission keys, after mapping every existing role check.
- Image resizing approach.
- Header layout details.
