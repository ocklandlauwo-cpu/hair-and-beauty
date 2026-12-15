# Deploy runbook: Vehicle V3, payment approval, receipts and payment SMS (2026-12-15)

For: the project owner, deploying branch `feature/multi-tenant-foundation` to Railway. This deploy adds rent payment approval (pending, approved or rejected), numbered PDF receipts, and an SMS to the driver when a payment is approved.

- **Stack:** Laravel backend (Docker image from `backend/Dockerfile`), React frontend (a separate service), PostgreSQL 17.
- **Before:** production has every migration up to and including `2026_12_14_090000_create_rent_tables` (Vehicle V2 is live, origin head d61feef).
- **Design:** `docs/superpowers/specs/2026-12-15-vehicle-v3-payments-design.md`.

## What this deploy changes

The changes apply automatically on deploy. `docker-start.sh` runs `db:bootstrap`, then `migrate --force --database=pgsql_owner`, then `db:bootstrap` again, then starts the scheduler loop and the web server.

| Change | Detail |
|---|---|
| Migration `2026_12_15_090000_rent_payment_approval_and_receipts` | **`rent_payments`** gains `status`, the approval and rejection columns, `receipt_no`, and `arrears_after` / `credit_after`. **Every existing payment becomes `approved`** with receipt numbers `RC-000001`, `RC-000002`… per business, in the order recorded. Their balance snapshot stays empty, so their receipts show no balance line. A new tenant table **`rent_receipt_counters`** has row level security. **`sms_messages`** gains `rent_payment_id` and the kind `rent_payment`. The migration runs in one transaction with a 10-second `lock_timeout`. |
| Permission `payments.approve` | "Approve or reject rent payments" (Rent group, vehicle businesses only). The built-in Administrator gets it automatically. **Custom roles do not.** A custom role that records payments (for example a cashier) now produces **pending** payments that count for nothing until an Administrator approves them. To keep the old behaviour for a custom role, tick *Approve or reject rent payments* in Roles. |
| Recording as an Administrator | Works as before, but the payment is approved at once, gets a receipt number, and the driver gets an SMS. |
| Payment SMS | Vehicle businesses use their plan's SMS allowance; vehicle plans already include SMS per month. The setting is **on by default**. It can be switched off in Business Settings under *Send payment SMS to drivers*. If SMS is not available or nothing is left, the payment is still approved and the screen says why. |
| Retail (Hair & Beauty) | Unchanged. `GET /sms/usage` moved to the shared routes but still needs `dashboard.business` for retail. |
| Railway variables | **None new.** Beem keys (`BEEM_API_KEY`, `BEEM_SECRET_KEY`, `BEEM_SENDER_ID`) are already set from the SMS deploy. Do not add or change any. |

## Rules for this deploy

- **Build:** the backend builds from the Dockerfile. Do **not** set `PORT` manually.
- **Deploy backend and frontend together:** one push, then wait until both services show Active. Ask users to reload the page afterwards.
- **Forbidden commands:** never run `migrate:fresh`, `migrate:refresh`, `migrate:reset`, `migrate:rollback` or `db:seed` on production.

## Step 1. Back up production

Do this exactly as in the V1 runbook, Step 1:
1. Run `pg_dump -Fc` with `DATABASE_PUBLIC_URL`.
2. Check the dump with `pg_restore --list`.
3. Copy the file off the computer.

## Step 2. Pre-check (owner connection)

```bash
export OWNERURL='postgresql://<DB_OWNER_USERNAME>:<DB_OWNER_PASSWORD>@<host>:<port>/<database>'
psql "$OWNERURL"
```

Expected result: `1 | 0 | 0`.

```sql
SELECT (SELECT count(*) FROM migrations WHERE migration = '2026_12_14_090000_create_rent_tables') AS previous_deploy,
       (SELECT count(*) FROM migrations WHERE migration LIKE '2026_12_15_%') AS this_deploy,
       (SELECT count(*) FROM information_schema.columns WHERE table_name = 'rent_payments' AND column_name = 'status') AS status_column;
```

Write down the number of rent payments per business. You compare against these numbers in Step 4.

```sql
SELECT business_id, count(*) FROM rent_payments GROUP BY 1 ORDER BY 1;
```

## Step 3. Deploy

```bash
git fetch origin
git status -sb                     # must say "ahead N", NOT "ahead N, behind M"
git push origin feature/multi-tenant-foundation
```

In the backend deploy logs, success looks like this:
1. `INFO  Running migrations.`
2. `2026_12_15_090000_rent_payment_approval_and_receipts ... DONE`
3. `[start] launching on port ...`

If the migration fails, its transaction rolled back and nothing changed; Railway keeps the previous backend running. If the error is a lock timeout, redeploy at a quieter moment. For any other error, send it to the developer.

## Step 4. Verify (owner connection)

Run these four queries:

```sql
SELECT migration, batch FROM migrations WHERE migration LIKE '2026_12_15_%';
SELECT business_id, status, count(*), min(receipt_no), max(receipt_no) FROM rent_payments GROUP BY 1, 2 ORDER BY 1, 2;
SELECT business_id, last_no FROM rent_receipt_counters ORDER BY 1;
SELECT relname, relrowsecurity, relforcerowsecurity FROM pg_class WHERE relname IN ('rent_payments', 'rent_receipt_counters', 'sms_messages') ORDER BY 1;
```

Expected results:
- The first query returns one row.
- In the second, every payment is `approved`, the counts match Step 2, and the receipt numbers run from `RC-000001` to the count.
- In the third, `last_no` equals each business's count.
- In the fourth, every row shows `t | t`.

## Step 5. Smoke test

Reload the frontend first. Use a private window and a **test vehicle business** (re-activate `ZZ Test Fleet`). Do not use a real customer's business. The test driver needs **your own phone number**, because it will receive the SMS.

1. **Approve on record.** Log in as the test Administrator. Record a payment for the test driver.
   - The message says "Payment recorded. Receipt RC-…".
   - Your phone receives an SMS like: *"ZZ Test Fleet: Tumepokea TZS 10,000 kwa MC 123 ABC tarehe 15/12/2026. Risiti RC-000001. Deni TZS …. Asante."*
   - On the agreement page, the payment shows **Approved**, the receipt number and SMS **Sent**.
2. **Receipt.** Click the receipt number. The PDF opens in a new tab with the driver, vehicle, amount and what is still owed.
3. **Pending.** Create a custom role "Cashier test" with only *View rent…* and *Record rent payments*. Give it to a second test user, log in as that user and record a payment.
   - The dialog shows "This payment will wait for approval before it counts."
   - The Rent page Paid column shows "+… pending", and the arrears do not change.
4. **Approve.** Log in as the Administrator again. The Rent page shows **Waiting for approval (1 · TZS …)**. Click **Approve**: a receipt number appears, you get an SMS, and the arrears drop.
5. **Reject.** Record another payment as the cashier with reference `TEST 9`. As the Administrator, click **Reject** with a reason.
   - The payment is struck through with "Rejected: …".
   - Recording `TEST 9` again is accepted, because a rejected payment frees its reference.
6. **SMS off.** In Business Settings, untick *Send payment SMS to drivers*. Record and approve a payment: no SMS arrives, and no warning appears. Tick it again.
7. **Void keeps the receipt.** Void an approved payment. Its receipt PDF now shows **REVERSED** with the reason, and the next approval gets the next number; numbers are never reused.
8. **Retail unchanged.** Log in as the Hair & Beauty Administrator. The menu and the SMS settings card are as before.
9. **Clean up.** As Super Admin, deactivate the test business, and delete the "Cashier test" role and user. Do not delete payments by hand.

## If the deploy fails or must be undone

**Code rollback** (redeploy the previous deployment of **both** services) is safe only **while every rent payment is approved**. Check with this query, run as the owner:

```sql
SELECT count(*) FROM rent_payments WHERE status <> 'approved';
```

The result must be 0. The previous code does not know about statuses: it would count pending and rejected payments as paid. Do **not** run `migrate:rollback`. The new columns stay, and the previous code ignores them. Payments it records get status `pending` in the database; tell the developer, who will approve them when V3 is back.

**Once pending or rejected payments exist**, do not roll back. Roll forward instead: send the error to the developer and ship a fix.

## Known limits (not bugs)

- **Old payments:**
  - They have receipts but no balance line.
  - They were never texted. "Send SMS" on the agreement page can text one, and it uses one SMS.
- **SMS language:** the text is in Swahili only.
- **Messages not sent:** no SMS for reversals, reminders or arrears.
- **SMS needs all three:**
  - a plan with an SMS allowance above 0;
  - a business that is not read-only;
  - the Beem keys set.
  
  Top-ups alone do not turn SMS on when the plan's allowance is 0. This rule is the same as for retail.
- **SMS length:** a business name longer than 20 characters is cut to 20 in the SMS, to keep it to one SMS.
- **Approval queue:** the queue on the Rent page shows the 50 most recent pending payments (by date paid). Above 50, it says how many there are in total.

## Test results before writing this runbook (local, dev DB)

- **Backend, full suite:** 1143 passed, 9 failed. The 9 are the known baseline failures (DashboardSaloonTest, PurchasingTest, SaloonCenterRlsTest ×2, SendReportCommandTest ×2, ReferenceTablesTest, UatSeederTest, UserModelTest). After the last backend edits, the Vehicle, Auth, SMS and Settings folders were run again: 434 passed.
- **Frontend:**
  - `npx vitest run`: 90 files, 398 tests passed;
  - `npx tsc -b`: clean;
  - `npm run build`: clean.
- **Receipt PDF:** rendered and checked by eye, including the voided case.
- **Not tested:**
  - The Railway steps were not rehearsed.
  - No real SMS was sent; Beem was faked in the tests.
