# Deploy runbook: Vehicle V7, driver portal (2026-12-16)

For: the project owner, deploying branch `feature/multi-tenant-foundation` to Railway. This deploy adds a **driver portal** on the phone, in Swahili or English. Drivers sign in with their phone number and a 6-digit PIN, then can:
- see what they owe, their schedule, payments and receipts;
- ask to pause rent;
- report an incident.

Before: production has every migration up to and including `2026_12_15_110000_create_fleet_v5_tables` (V6 is live at origin head 77b232d; V6 has no migration).

Design: `docs/superpowers/specs/2026-12-16-vehicle-v7-driver-portal-design.md`.

## What this deploy changes

| Change | Detail |
|---|---|
| Migration `2026_12_16_090000_driver_portal` | `drivers` gains the portal PIN hash, failed attempts, lock time and last login. A new **platform** table `driver_portal_tokens` holds hashed driver sessions; it has no row level security, the same as staff login tokens, and every row carries its business. `rent_suspensions` gains `requested_by_driver_id` and `vehicle_incidents` gains `reported_by_driver_id`. The migration is additive and runs in one transaction with a 10-second `lock_timeout`. |
| Portal address | `https://<frontend>/driver/<business-slug>`, the same slug as the branded staff login. The owner sees the full link when setting a PIN. |
| Driver access | **Off for every driver until the owner sets a PIN.** On the driver's page, the new **Driver portal** card offers **Set PIN** and **Reset PIN**; the PIN is shown once. **Turn off** removes access. Setting a new PIN or turning access off signs the driver out everywhere. Only active drivers can use the portal. |
| Security | Driver sessions are separate from staff logins: a driver can never open staff screens or data. Each driver sees only their own records, and of incidents only the ones they reported (office notes are never shown). Five wrong PINs block the guessing address for 15 minutes (the driver's own phone keeps working); 20 wrong PINs within an hour from anywhere lock the account for an hour, which a new PIN clears. Login attempts are also rate-limited per address. Drivers see the dates and status of every pause on their rent, but office notes only on their own requests. |
| What drivers send | Pause requests arrive as **pending suspensions**, so the owner approves or rejects them as in V4; they show "Driver (portal)" as requester. Incident reports arrive as **open incidents** marked "From the driver"; they never change the vehicle's status. |
| Permissions | No new permissions. Setting PINs uses the existing "Add and edit drivers and guarantors" permission. |
| Railway variables | **None new.** |
| Retail | Unchanged. |

## Rules for this deploy

- Deploy backend and frontend together, wait until both services are Active, then ask staff to reload.
- Do not set `PORT` manually.
- Never run `migrate:fresh`, `migrate:refresh`, `migrate:reset`, `migrate:rollback` or `db:seed`.

## Step 1. Back up production

As in the V1 runbook, Step 1.

## Step 2. Pre-check (owner connection)

Expected result: `1 | 0 | 0`.

```sql
SELECT (SELECT count(*) FROM migrations WHERE migration = '2026_12_15_110000_create_fleet_v5_tables') AS previous_deploy,
       (SELECT count(*) FROM migrations WHERE migration = '2026_12_16_090000_driver_portal') AS this_deploy,
       (SELECT count(*) FROM pg_tables WHERE tablename = 'driver_portal_tokens') AS token_table;
```

## Step 3. Deploy

```bash
git fetch origin
git status -sb                     # ahead N, NOT "ahead N, behind M"
git push origin feature/multi-tenant-foundation
```

In the backend deploy logs, look for `2026_12_16_090000_driver_portal ... DONE`, then `[start] launching on port ...`.

## Step 4. Verify (owner connection)

Expected results:
- one row from the first query;
- `0` from the second, because no driver has a PIN yet;
- one row from the third.

```sql
SELECT migration, batch FROM migrations WHERE migration = '2026_12_16_090000_driver_portal';
SELECT count(*) FROM drivers WHERE portal_pin_hash IS NOT NULL;
SELECT column_name FROM information_schema.columns WHERE table_name = 'rent_suspensions' AND column_name = 'requested_by_driver_id';
```

## Step 5. Smoke test

Use the test business `ZZ Test Fleet` and a test driver whose phone number you control. Use a phone, or a private browser window.

1. **Set the PIN.**
   - Open the test driver's page. The **Driver portal** card says **Off**.
   - Click **Set PIN**. Note the 6 digits and the link.
2. **Sign in.**
   - Open the link on the phone and enter the driver's phone number (for example `0712 …`) and the PIN.
   - **Mwanzo** (Home) shows the vehicle, the rent, and what is owed in TZS.
   - Tap **English**: the words switch.
3. **Check the screens.**
   - **Schedule** lists the periods.
   - **Payments** lists payments; for an approved one, **Receipt RC-…** opens the PDF.
4. **Wrong PIN.**
   - Enter a wrong PIN: "Wrong phone number or PIN."
   - After 5 wrong tries, **that phone or internet address** is blocked for 15 minutes, but the driver can still sign in from another phone or network, so a stranger cannot lock them out. While blocked, every attempt, even with the correct PIN, gets "Wrong phone number or PIN.".
   - After 20 wrong tries from any mix of addresses within an hour, the **account** locks for 1 hour. The driver card shows "locked", and **Reset PIN** unlocks it at once.
   - **Reset PIN** on the driver page unlocks the driver and gives a new PIN.
5. **Requests.**
   - On **Requests**, send a pause for yesterday (Illness).
   - On the staff side, the agreement shows it as **Pending** with "Driver (portal)" as requester. Approve it; arrears drop.
   - Report a **Breakdown**. It appears on **Incidents** marked "From the driver", and the vehicle status is unchanged.
6. **Turn off.**
   - Click **Turn off** on the driver card.
   - The phone is signed out at its next action, and signing in again fails.
7. **Staff screens closed.** With the driver's session, staff addresses do not open: the API answers 401 to the driver token.
8. **Clean up.** Turn off the test driver's portal, then deactivate the test business.

## If the deploy fails or must be undone

Code rollback is safe: redeploy the previous deployment of **both** services. The new columns and table stay, and the previous code ignores them; drivers simply cannot sign in.

Requests drivers already sent stay as ordinary pending suspensions and open incidents.

Do **not** run `migrate:rollback`.

## Known limits (not bugs)

- **PIN delivery:** the owner gives the PIN to the driver. There is no SMS delivery and no "forgot PIN"; a driver who forgets it asks the office for a new one.
- **No app:** the portal is a web page, with no app store app. Drivers can add it to their home screen from the browser.
- **Read-only business:** when the business account is read-only, drivers can still look at everything, but cannot send requests.

## Test results before writing this runbook (local, dev DB)

- **Backend:** `DriverPortalTest` 11/11 passed. It covers sign-in, lockout, throttling, separate driver and staff sessions, isolation between drivers and between businesses, requests, session end and read-only. Full suite: see the hand-off message.
- **Frontend:** the portal and driver card tests passed 10/10, and `npx tsc -b` is clean.
- **Not done:** the Railway steps were not rehearsed.
