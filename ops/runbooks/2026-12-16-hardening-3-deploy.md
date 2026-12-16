# Deploy runbook: hardening batch 3 (2026-12-16)

**For:** the project owner, deploying branch `feature/multi-tenant-foundation` to Railway. This deploy contains code-only fixes: **no migration and no new settings.**

**Before:** hardening batch 2 is live (origin head 398dff5).

## What changes

| Area | Change |
|---|---|
| **Purchase corrections** | "Add line" can use an **existing batch** of the product, which must belong to that product. When a line's quantity goes up, the correction history now records "store +N". |
| **Purchases** | A **switched-off store** receives nothing. When no location is chosen, the purchase goes to the first active store. Choosing a switched-off store is refused. When no source is chosen, a distribution starts from an active store. A switched-off store can still be named as the source, to move its stock out. |
| **Users and the new-business wizard** | Two people saving the same email or phone at the same moment get "The … has already been taken." instead of a server error. The wizard retries once if two businesses with the same name are created at the same moment. |
| **Internal** | Each per-request database setting (business, role, shop) is restored on its own after a request. |

## Steps

1. **Push.** This deploys both services; there is no migration. Wait for both services to show Active.
2. **Smoke test.**
   - Record a purchase with no location chosen: it goes to the store as before.
   - On a correction, add a line using an existing batch.
   - Add a user, and check that duplicate email and phone numbers are still refused.

## If it must be undone

Redeploy the previous deployment of both services. Nothing in the database changed.

## Test results (local)

- **Backend:** 1202 passed, 9 failed. The 9 failures are the known baseline that was failing before these changes.
- **New tests:** the history entry for a correction increase; adding a correction line from an existing batch; a purchase into a switched-off store; a duplicate email arriving from two requests at once.
