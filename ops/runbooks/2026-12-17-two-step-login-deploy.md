# Deploy: two-step login for admins

For: the person deploying to Railway.

## What changes

| Area | Change |
|---|---|
| Migration `2026_12_17_100000_add_two_factor_to_users` | `users` gains four empty columns: the encrypted authenticator secret, the encrypted recovery-code hashes, when it was turned on, and the last code step used. Additive; everyone starts with two-step login **off**. One transaction with a 10-second `lock_timeout`. |
| Sign-in | Unchanged for everyone who has not turned it on. For those who have: after the password, the app asks for the 6-digit code from their authenticator app, or a recovery code. |
| New page | **Two-step login** (shield button in the header), for admins and super admins: turn on with a QR code, get 10 recovery codes, make new codes, turn off. Turning off and new codes need the password. |
| Frontend dependency | `qrcode` (draws the QR code in the browser). |
| Limits | A sign-in challenge lasts 5 minutes and allows 5 answers. One account may give 10 wrong codes in 15 minutes, across challenges; after that even a right code is refused until the 15 minutes end. Counted atomically before each check. |
| Reset | `php artisan auth:reset-two-factor <email>` turns it off for someone who lost both their phone and their recovery codes. |
| Permissions and Railway variables | None new. |

**Two settings it relies on (already true; check, don't change):**

- `APP_KEY` on the backend service must stay the same. The secret is encrypted with it; a new key would make every enabled account unable to pass the code step until reset.
- `CACHE_STORE` must not be `array` or `file`. The sign-in challenge lives 5 minutes in the cache; the default `database` store is right (see the SMS runbook, "Cache store").

## Steps

1. **Back up** the database, as in Step 1 of the V1 runbook.
2. **Push:**

   ```bash
   git fetch origin
   git status -sb   # ahead N, NOT "ahead N, behind M"
   git push origin feature/multi-tenant-foundation
   ```

   In the deploy logs, look for `2026_12_17_100000_add_two_factor_to_users ... DONE`, and that the frontend build installed `qrcode`.
3. **Verify (owner connection).** Expected: one row; then `0`.

   ```sql
   SELECT migration FROM migrations WHERE migration = '2026_12_17_100000_add_two_factor_to_users';
   SELECT count(*) FROM users WHERE two_factor_confirmed_at IS NOT NULL;
   ```

4. **Smoke test** with a test admin (not your only super admin):
   1. Sign in, open the shield button → **Two-step login**, enter the password, **Turn on**.
   2. Scan the QR code with an authenticator app, enter the code. Ten recovery codes appear; download them.
   3. Sign out and sign in again: after the password, the code step appears. Enter the newest code: you are in.
   4. Sign out, sign in with **Use a recovery code** and one of the codes: you are in. The same code is refused next time.
   5. Turn it off with the password. Sign out and in: no code step.

## If someone is locked out

Run in the Railway backend service shell:

```bash
php artisan auth:reset-two-factor person@example.com
```

## If it must be undone

Redeploying the previous version is safe at any time: the old code ignores the new columns, so everyone signs in with the password only. Do not run `migrate:rollback`.

## Test results (local, dev DB)

- **Backend:** `TotpTest` passed 9 of 9, including the RFC 6238 test vectors. `TwoFactorTest` passed 8 of 8: set-up needs the password and an admin; confirm returns 10 codes; login then needs the code; a wrong or reused code is refused; a recovery code works once; the challenge stops after 5 wrong answers and after 5 minutes; the account locks after 10 wrong codes across challenges for 15 minutes; new codes and turning off need the password; a seller cannot set it up; the reset command works. The access-matrix, tenancy and impersonation tests pass.
- **Frontend:** `npx vitest run` passed 100 files and 462 tests, and `npm run build` is clean.
