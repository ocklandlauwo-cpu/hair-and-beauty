# Two-step login for admins

Owner: "continue" (17 Dec 2026). SRS 7, Security: "MFA for privileged users". Defaults chosen by the builder; the owner can change them.

## Why

An admin password alone controls a whole business, and a super admin's controls every business.

## Goals

- Admins (any role on the admin base) and super admins can turn on two-step login for **their own** account, with any authenticator app (Google Authenticator, Microsoft Authenticator, Authy).
- Once on, signing in needs the password **and** a 6-digit code from the app, or a one-time recovery code.
- Ten recovery codes are shown once when it is turned on, and can be replaced.
- Turning it off, or replacing recovery codes, needs the password.
- Someone who lost their phone and their recovery codes can be reset by the developer with an artisan command.

## Non-goals

- Forcing two-step login on anyone (it is opt-in; a later setting could require it).
- SMS or email codes.
- Two-step login for store keepers, sellers or the driver portal.
- Remembering a device.

## Design

**Data** (`users`, a platform table without row-level security): `two_factor_secret` (encrypted), `two_factor_recovery_codes` (encrypted list of SHA-256 hashes), `two_factor_confirmed_at`, `two_factor_last_step` (the last time-step used, so a code works only once). Additive migration.

**Codes.** TOTP as in RFC 6238: SHA-1, 30-second steps, 6 digits, a 20-byte random secret in base32. A code from one step before or after is accepted, for clock drift. A step already used, or an earlier one, is refused.

**Sign-in.** `POST /auth/login` checks the password as today. For a user with two-step login on, it answers `{ two_factor_required: true, challenge }` instead of a token. `challenge` is a random token kept 5 minutes in the cache, and it allows 5 attempts. `POST /auth/two-factor/challenge` with `challenge` and either `code` or `recovery_code` returns the token and user, exactly like login. It is throttled like login. A wrong answer gives one message for every case.

**Account endpoints** (signed in, own account only):

| Route | Does |
|---|---|
| `GET /auth/two-factor` | Whether it is on, whether the user may use it, how many recovery codes are left. |
| `POST /auth/two-factor/setup` (password) | A new secret, stored but not yet active, and the `otpauth://` link. |
| `POST /auth/two-factor/confirm` (code) | Turns it on and returns the 10 recovery codes once. |
| `POST /auth/two-factor/recovery-codes` (password) | Replaces the recovery codes and returns the new ones once. |
| `DELETE /auth/two-factor` (password) | Turns it off. |

Store keepers and sellers get 403 on setup. These routes sit next to `/auth/me`, outside the business-access checks, so a super admin can use them too.

**Impersonation** ("Log in as") is unchanged: the super admin already signed in.

**Reset:** `php artisan auth:reset-two-factor {email}` turns it off for that user.

**Screens.** A **Two-step login** page, `/account/security` in the business app and `/platform/account/security` for super admins, linked from the header. Setup shows a QR code, the key for typing in, then a code box, then the recovery codes with **Copy** and **Download**. The login form asks for the code when the server says so, with a link to use a recovery code.

## Tests

- Unit: TOTP codes match the RFC 6238 SHA-1 test vectors; a code one step either side is accepted, two steps is not.
- API: setup needs the password and an admin; confirm turns it on and returns 10 codes; login then needs the challenge; the right code signs in, a wrong code does not, a reused code does not; a recovery code works once; the challenge expires and stops after 5 attempts; replacing codes and turning it off need the password; a seller gets 403; the reset command turns it off.
- Frontend: the login form shows the code step and signs in; the security page walks setup, shows recovery codes and turns it off.
