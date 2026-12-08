# Project 6 — SMS through Beem Africa (sales summaries + customer messages)

**Date:** 2026-12-08 · **Status:** awaiting approval · **Platform spec:** [2026-11-26-multi-tenant-saas-design.md](2026-11-26-multi-tenant-saas-design.md) (Part A, sub-project 6)

## Intent

Businesses on the platform get SMS, sent through the platform owner's single Beem Africa account and limited by a monthly allowance per plan. Two uses, both decided by the owner:

1. **Sales summary to the business's Administrator** — the Administrator switches it on or off and picks **daily, weekly or monthly**.
2. **Messages to selected customers** — the Administrator writes a message, ticks customers, and sends.

## Goals

- Plans: **Business (40 SMS/month) and Professional (200 SMS/month)** get both features; **Starter (0) gets neither** (owner decision).
- Every SMS — summary or customer message — **counts against the business's SMS** (owner decision).
- The **Super Admin can top up SMS for any business** (owner decision), using the existing add-on type `sms`.
- The Administrator always sees what is left; nothing is sent beyond what is left.

## Non-goals

- Automatic texts to customers after a sale (owner: no).
- Alerts to staff (owner: no).
- Delivery reports, replies/inbound SMS, scheduled one-off campaigns, per-business sender names, payment for SMS.
- Turning on the existing weekly/monthly **email** reports (they have never run in production because nothing runs the scheduler; they **stay off** — Claude's call, see Scheduler).

## Anti-goals

- One business's SMS, customers or usage visible to another (platform anti-goal). New tables carry `business_id` + `business_isolation`; TenantSchemaGuardTest must pass.
- Sending more SMS than the business has left (the platform pays Beem per SMS).
- The Beem keys in git. They live only in Railway Variables / local `.env` (never committed). Note: the keys currently sit in the tracked file `Documentations/Readme` (uncommitted change) — the owner removes them; nothing in this project reads that file.
- Double-sending a summary (e.g. after a restart).

## Approaches considered

| | Approach | Trade-off | Result |
|---|---|---|---|
| **A** | Run Laravel's scheduler inside the existing backend service (a loop in `docker-start.sh` calling `schedule:run` every minute); send to Beem directly; log every SMS in a per-business table | Nothing new on Railway; a restart at the due minute could miss a summary → covered by a catch-up rule | **Chosen by owner** |
| B | Separate Railway cron service | More robust, but a second service to create, pay for and keep in sync | Rejected |
| C | Background queue + worker | Built for thousands of messages; overkill at 40–200/month | Rejected |

## Design

### Beem gateway

- Config (`config/services.php` → `beem`): `BEEM_API_URL` (default `https://apisms.beem.africa/v1/send`), `BEEM_API_KEY`, `BEEM_SECRET_KEY`, `BEEM_SENDER_ID` (today `INVITEEY`; switching to a neutral name such as `BIASHARA` later is a variable change once Beem approves it). Missing keys → SMS sending is disabled and the UI says so.
- One service class sends one message text to N recipients in **one** Beem request (Basic auth `api_key:secret_key`, JSON `source_addr`, `encoding: 0`, `message`, `recipients[{recipient_id, dest_addr}]`). Phone numbers are normalised to `255XXXXXXXXX` with the existing `PhoneNumber` helper; invalid/missing numbers are skipped and reported, never charged.
- Tests never hit Beem (HTTP fake). A failed Beem call marks the messages `failed` and **does not count** them.

### Counting SMS

- **SMS per message** = GSM-7 segments: ≤160 chars → 1, longer → ceil(len/153). If the text has characters outside GSM-7 (e.g. emoji), 70 / 67 per segment. The compose screen shows the count live.
- **Monthly allowance** = the plan's `sms_per_month`, renewed on the 1st of each month (business timezone; Africa/Dar_es_Salaam), **no carry-over**.
- **Top-ups** = active `sms` add-on entries (existing Super Admin "Add add-on" screen). A top-up is used **only after the monthly allowance is used up**, and stays usable until it is used up or its `period_end` passes. (This gives `sms` add-ons "bundle" meaning, unlike `branch`/`user` add-ons which are capacity.) *(Claude's call.)*
- **Left** = (allowance − SMS counted this month) + Σ(top-up quantity − SMS charged to that top-up) over active top-ups.
- Every send is checked against "left" inside one DB transaction that locks the business's SMS rows, so two sends at once cannot overspend.

### Data

New tenant table `sms_messages` (business_id, kind `summary|customer`, recipient phone, recipient user_id or client_id, message text, segments, status `pending|sent|failed|skipped`, attempts, provider response id, sent_by user_id nullable, summary period key nullable (e.g. `daily:2026-12-08`), timestamps). Unique on (business_id, summary period key, recipient phone) where kind = summary and status in (pending, sent) → no double-send. Charges: see rule 4 below (`sms_charges`, also a tenant table).

Per-business settings (existing `businesses.settings` jsonb): `sms_summary_frequency` = `off|daily|weekly|monthly` (default `off`), `sms_summary_recipients` = list of Administrator user ids.

### 1. Sales summary

- Settings screen (Business Settings → "SMS"): frequency (Off / Daily / Weekly / Monthly) and which **Administrators** receive it (ticked users with a phone; default: the Administrator saving it). A note shows the cost: "Daily summaries use about 30 SMS a month per person."
- **When (Claude's call):** next morning at **07:00** for the period just ended, so late-evening sales are included — daily: yesterday; weekly: Monday for last Monday–Sunday; monthly: the 1st for last month.
- **Text (Claude's call), one SMS where possible:** `{Business}: {period} Sales TZS 1,240,000 (63 sales), profit TZS 310,000. Top shop: Kariakoo.` — sales = non-reverted sales total after discount; profit = gross profit as the dashboard computes it; top shop omitted for one-shop businesses.
- Not enough SMS left → not sent; a `skipped` row is written and the Administrator sees "Summary not sent: no SMS left this month."
- **Catch-up:** each run sends any due summary for the latest period not yet sent (period key unique), so a restart at 07:00 sends it at the next minute; never older than the latest period.
- Requires the plan to allow SMS; Starter or an inactive/read-only subscription → no summaries.

### 2. Customer messages

- New page **Customers → Send SMS** (needs the Customers module, plan with SMS, and a new permission `sms.send` "Send SMS to customers", group Customers, allowed for Administrator only by default — custom roles can be granted it).
- Choose customers (search, "select all with a phone"), write the message, see "25 customers × 1 SMS = 25 of your 160 left". Sending more than is left is refused with "You need 25 SMS but have 12 left."
- Customers without a valid phone are listed as skipped and not charged.
- The text is sent as written (no automatic business-name prefix — Claude's call; the screen suggests starting with the business name because the sender shows INVITEEY).

### Usage screens

- Administrator: "SMS this month: 28 of 40 used · 100 top-up left" on the SMS settings page, plus a list of sent messages (date, kind, recipient, SMS, status).
- Super Admin: each business's SMS used this month and top-up left on the business detail page.

### Scheduler

- `docker-start.sh` starts a background loop `while true; do php artisan schedule:run; sleep 60; done &` (as www-data) before the web server. Only the new SMS summary schedule is active; the existing `reports:send-weekly` / `reports:send-monthly` email schedules are **removed from the schedule** (kept as commands) so behaviour in production does not change. *(Claude's call.)*

### Deploy

- Add Railway Variables `BEEM_API_KEY`, `BEEM_SECRET_KEY`, `BEEM_SENDER_ID=INVITEEY` before deploying. Migration adds `sms_messages` (tenant table) and the `sms.send` permission.
- Smoke test: send one customer SMS to the owner's test phone; set daily summary and confirm it arrives at 07:00 next day; confirm usage numbers.

## Rules settled after the builder check (Claude's calls)

1. **Claim before sending.** A send first inserts its `sms_messages` rows as `pending` (inside the locked transaction that checks "left"), commits, then calls Beem, then marks rows `sent`/`failed`. A second scheduler process (if Railway ever runs two replicas) finds the summary's period key already claimed and does nothing, so Beem is never called twice. The runbook requires Railway **App Sleeping off** for the backend (a sleeping service cannot send at 07:00).
2. **Retries.** A `failed` summary is retried up to **3 times, 10 minutes apart**, then left `failed` (the Administrator sees "Summary failed to send"). Customer messages are not retried automatically; failed recipients are listed so the Administrator can resend. The no-double-send unique index covers rows that are `pending` or `sent` only.
3. **Partial success.** Charges are per recipient: only recipients Beem accepts are `sent` and charged; the rest are `failed` and free.
4. **Charging across sources.** Charges live in a small `sms_charges` table (sms_message_id, source `allowance|addon`, subscription_entry_id nullable, segments), so one 3-SMS message can take 1 from the allowance and 2 from a top-up, or span two top-ups (oldest `period_end` first). A voided top-up keeps what was already used; its unused part disappears from "left" (never negative).
5. **Summary recipients need a phone.** The settings screen lists only Administrators (built-in Administrator role) who have a phone on their user account; choosing a frequency other than Off requires at least one recipient. If a chosen recipient later loses their phone or is deactivated, they are skipped.
6. **Timezone** is fixed to **Africa/Dar_es_Salaam** for the 07:00 send and the 1st-of-month reset (no per-business timezone exists today).
7. **Plan changes mid-month.** The allowance is the business's plan `sms_per_month` **at the time of sending**; an upgrade on the 15th gives the higher allowance at once (already-used SMS still count). Starter / read-only / expired → no sending.
8. **Skipped for lack of SMS.** A `skipped` summary does not block its period: it is re-checked hourly until 23:00 the same day, so a top-up added at 09:00 still sends that morning's summary.

## Left to the builder

- Exact Beem response parsing (store the request id; treat non-2xx or `successful: false` as failed).
- Where the scheduler loop logs; how the summary job finds due businesses efficiently.
- Test layout; must cover: segment counting, allowance then top-up order, refusal when short, no double summary, failed Beem call not charged, tenant isolation of `sms_messages`, Starter refused, permission `sms.send`.
