# Deploy: approved SRS decisions 2 (trial limits) and 8 (deposit settlement)

For: the person deploying to Railway.

## What changes

| Area | Change |
|---|---|
| Trial limits (decision 2) | Until a business's **first payment** (its free trial, the grace days after it, and any extension), every limit is capped at the **cheapest active plan of its type**. On the local plans that is Starter for retail (1 shop, 3 users, 2,000 products) and Micro for vehicle (2 vehicles, 1 user). The plan's full limits apply from the first payment. The Subscription page says so. No migration. |
| Migration `2026_12_17_140000_deposit_settlement` | `rental_agreements` gains the deposit settlement: amount refunded, amount kept, reason, date, who and when. A check keeps refunded + kept equal to the deposit, and needs a reason when anything is kept. Additive; everything starts empty. One transaction with a 10-second `lock_timeout`. |
| Deposit settlement (decision 8) | On an ended or transferred agreement with a deposit, **Settle deposit** records the refund: in full, part (the rest kept, with a reason) or none (forfeited, with a reason). It is recorded once. After that the deposit amount can no longer be edited. Needs `rent.manage`. |
| Permissions and Railway variables | None new. |

## Read before deploying: who the trial cap affects at once

**Businesses that have never paid** (on a trial, in its grace days, or on an extension) on a bigger plan get the smaller limits as soon as this deploys. What they already have keeps working; they just cannot add more until they pay. A vehicle business trying the system on the Micro limits gets **1 user and 2 vehicles**.

To see who is affected (owner connection):

```sql
SELECT b.id, b.name, p.code AS plan, b.trial_ends_at
FROM businesses b JOIN plans p ON p.id = b.plan_id
WHERE NOT EXISTS (SELECT 1 FROM subscription_entries e WHERE e.business_id = b.id AND e.type = 'subscription' AND e.voided_at IS NULL);
```

To give one of them room during the trial, record its first payment, or move it to the smallest plan on purpose.

## Steps

1. **Back up** the database, as in Step 1 of the V1 runbook.
2. **Push:**

   ```bash
   git fetch origin
   git status -sb   # ahead N, NOT "ahead N, behind M"
   git push origin feature/multi-tenant-foundation
   ```

   In the deploy logs, look for `2026_12_17_140000_deposit_settlement ... DONE`.
3. **Verify (owner connection).** Expected: one row; then `0`.

   ```sql
   SELECT migration FROM migrations WHERE migration = '2026_12_17_140000_deposit_settlement';
   SELECT count(*) FROM rental_agreements WHERE deposit_settled_on IS NOT NULL;
   ```

4. **Smoke test:**
   1. **Trial:** in a business that has never paid, on a bigger plan, **Subscription** shows "Until your first payment, limits are those of the … plan", and the usage counters show the smaller maximums. A paying business is unchanged.
   2. **Deposit:** in `ZZ Test Fleet`, end an agreement that has a deposit. **Settle deposit** with a part refund and a reason: the card shows "Part refunded", with the amount kept and the reason. The deposit amount can no longer be edited.

## If it must be undone

The trial cap has no migration: redeploying the previous version removes it at once.

**Before any deposit is settled**, redeploying the previous version is safe. Do not run `migrate:rollback`. **After deposits are settled**, the previous code ignores the settlement (nothing is lost, it is just not shown). **Roll forward instead:** send the error to the developer.

## Test results (local, dev DB)

- **Backend:** `TrialLimitsTest` passed 5 of 5: vehicle and retail trials are capped, and so are never-paid businesses in grace or on an extension; a paying business is not; a trial on the smallest plan is unchanged, and the cap shows in the entitlements. `DepositSettlementTest` passed 5 of 5: full refund once, part and forfeit need a reason, only an ended agreement with a deposit, within the deposit, on a valid date, `rent.manage` only, and the deposit amount frozen after settlement. Tests about plan limits now use paying businesses.
- **Frontend:** `npx vitest run` passed 102 files and 475 tests, and `npm run build` is clean.
