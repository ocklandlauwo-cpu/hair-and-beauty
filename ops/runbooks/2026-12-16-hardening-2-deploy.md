# Deploy runbook: hardening batch 2 (2026-12-16)

**For:** the project owner, deploying branch `feature/multi-tenant-foundation` to Railway. Code-only safety fixes for retail and Super Admin. **No migration, no new settings.**

**Before:** hardening batch 1 is live (origin head e062c7c).

## What changes

| Area | Change |
|---|---|
| Stock (retail) | Sales, sale reverts and distributions no longer run at the same moment as a purchase correction or a stock adjustment on the same product. One waits for the other, a fraction of a second. A correction now never takes back stock that a sale is changing at that moment. Sales of the same product never wait for each other. |
| Purchase corrections | Stock in a **switched-off shop** is no longer offered or accepted for a take-back. **Inactive products** can't be added as a new purchase line. |
| Super Admin | A business's **only active store** can't be switched off. The answer is "Add or switch on another store first." |
| Super Admin | A business's **contact phone** is saved in the `255…` format, like other phones. Existing values are not changed. |
| Super Admin, Revenue | The payments list shows 100 per page, with **Previous** and **Next**. An unknown business filter is refused. |

## Steps

1. **Push.** Pushing deploys both services (no migration). Wait until both show Active.
2. **Smoke test.** Use the test business and Super Admin.
   - **Retail:** record a sale, then make a purchase correction that takes stock back. Both work as before.
   - **Purchase corrections:** switch a test shop off. A take-back no longer lists it.
   - **Super Admin, stores:** on a business with one store, switching that store off is refused.
   - **Super Admin, Revenue:** the page opens; Previous and Next appear only when there are more than 100 payments.

## If it must be undone

Redeploy the previous deployment of both services. Nothing in the database changed.

## Test results (local)

- **Backend:** 1198 passed and 9 failed. The 9 are the known failures that already failed before these changes.
- **New tests:** stock lock across two database sessions (2), inactive shop and product (2), last store (1), revenue paging (1). The contact-phone test was updated.
- **Frontend:** 95 test files and 432 tests passed; `npm run build` is clean.
