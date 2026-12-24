# Deploy: stationery Phase 3, stage P3-1 (order ready and debt reminder SMS)

For: the person deploying to Railway. Spec: `docs/superpowers/specs/2026-12-24-stationery-phase3-design.md`, section P3-1. Stationery Phase 2 (customer orders) must already be deployed.

## What changes

| Area | Change |
|---|---|
| Migration `2026_12_24_090000_stationery_order_sms` | **sms_messages** gets the kinds `order_ready` and `debt_reminder`, and `customer_order_id`, which holds each order's SMS history. **customer_orders** gets `ready_sms_at` and `ready_sms_error`. Additive. One transaction, with a 10-second `lock_timeout`. |
| Order ready SMS | When an order is **completed**, the customer gets one SMS: *"{Business}: your order #N is ready for collection at {shop}. Balance to pay: TZS X."*, or *Paid in full.* It is sent after the completion is saved, so an SMS problem never undoes the completion. Possible problems are no phone, SMS off, nothing left, or the provider refusing. The order then shows *Ready SMS not sent: {reason}*. |
| Automatic debt reminders | A new scheduled job, `orders:send-debt-reminders`, runs daily at **09:00 Africa/Dar_es_Salaam** through the existing scheduler loop. For each completed or delivered order that still owes: <br>• a reminder on its **collection deadline**, or **3 days after completion** if it has none; <br>• then **every 7 days**, at most **3**, and never twice in one day. <br>The text: *"{Business}: a balance of TZS X is due on order #N. Please pay at {shop}. Thank you."* It stops once the order is paid. |
| Reminder by hand | Owner only (*Cancel orders…*). **Send debt reminder SMS** on an owing order, and **Remind** on the debt report, which reminds that customer for each order they owe on. Not twice a day for the same order. |
| History and settings | Each order lists its SMS: ready SMS and debt reminders (automatic or by hand) and their status. **Business Settings → Customer order SMS** (stationery) has two switches, both on by default: *Text the customer when an order is ready* and *Send automatic debt reminders*. |
| SMS allowance | Every order SMS uses the plan's allowance, then SMS packs, like customer SMS. With SMS off or nothing left, nothing is sent, and the reason is recorded or shown. |
| Other business types | Unchanged. The settings are refused for non-stationery businesses. |

## Follow-up fix (migration `2026_12_24_100000_debt_reminder_unique`)

A unique index, `sms_messages_debt_reminder_unique`, allows one live debt reminder per order and key (`auto:` or `manual:` plus the order and the date). Two reminder requests at the same moment, such as a double click or two owners, can no longer both send and be charged. The second is refused as *already sent today*. The migration stops before any change if duplicates already exist.

Verify: `SELECT indexname FROM pg_indexes WHERE indexname = 'sms_messages_debt_reminder_unique';` returns one row.

## Steps

1. **Back up** the database, as in Step 1 of the V1 runbook.
2. **Push**, then in the deploy logs look for `2026_12_24_090000_stationery_order_sms ... DONE`.
3. **Verify (owner connection).** Expected: one row, then a check that includes `order_ready` and `debt_reminder`, then two columns.

   ```sql
   SELECT migration FROM migrations WHERE migration = '2026_12_24_090000_stationery_order_sms';
   SELECT pg_get_constraintdef(oid) FROM pg_constraint WHERE conname = 'sms_messages_kind_check';
   SELECT column_name FROM information_schema.columns WHERE table_name = 'customer_orders' AND column_name IN ('ready_sms_at', 'ready_sms_error');
   ```

4. **Check the schedule (Railway shell).** `php artisan schedule:list` lists `orders:send-debt-reminders` at 09:00.
5. **Smoke test** in a stationery test business with SMS available, the Customers module, and a client with **your own phone**:
   1. Complete an order with a balance. You receive the ready SMS, and the order lists *Ready SMS · sent*.
   2. Deliver it, then press **Send debt reminder SMS**. You receive the reminder; a second press the same day is refused.
   3. Optional: in the Railway shell, `php artisan orders:send-debt-reminders --date=YYYY-MM-DD` (a date on or after the deadline) sends the automatic reminder once.

## If it must be undone

Redeploying the previous version is safe. Completing orders works as before without the SMS, and the new columns are ignored. Do not run `migrate:rollback` once order SMS exist; its down step refuses.

## Test results (local, dev DB)

- **Backend:** `StationeryOrderSmsTest` passed 5 of 5, using a fake SMS provider. It covers:
  - the ready SMS sent once on completion, with the balance or *Paid in full*;
  - no valid phone: the order still completes and records why;
  - the ready setting off;
  - automatic reminders: none before the deadline, the 1st on the deadline (not twice that day), the next after 7 days, at most 3, and none once paid;
  - the manual reminder once a day, and the owner only;
  - the debt report's order ids;
  - the reminder setting off, and the settings refused for other business types.

  The migration's down and up were run in a rolled-back transaction. Full suite: 1,374 passed, and the only failures were the 9 known dev-database ones.
- **Frontend:** `StationeryOrderSms.test.tsx` passed 4 of 4. It covers the order showing why the ready SMS wasn't sent and its SMS history, the owner's reminder button (none for a seller), **Remind** from the debt report sending one per owed order, and the two settings switches. `npx vitest run` passed 114 files and 550 tests, and `npm run build` is clean.
