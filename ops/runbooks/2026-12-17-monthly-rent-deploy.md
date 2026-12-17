# Deploy: monthly rent schedules

For: the person deploying to Railway.

## What changes

| Area | Change |
|---|---|
| Migration `2026_12_17_090000_monthly_rent` | `rental_terms` gets `due_day` (day of the month, 1–31) and the frequency `monthly`. One check ties the fields to the frequency: daily has neither day, weekly has a weekday, monthly has a day of the month. Existing daily and weekly terms already meet it. Additive. One transaction with a 10-second `lock_timeout`. |
| Rent maths | A monthly period ends on the due day each month, or on the month's last day when the month is shorter (due day 31 falls on 30 April and 28 February). The amount is one full month. A part month (first, last, around a rent change) or paused days are pro-rated by the days of that month. Daily and weekly rent is calculated exactly as before. |
| Screens | Rent forms (assign, new agreement, change rent, correct rent) offer **Monthly** with **Due day of month**. Rent shows as "300,000 / month (day 15)". Rent-to-own estimates count months. Driver portal: "kwa mwezi" / "per month". |
| Permissions and Railway variables | None new. |

## Steps

1. **Back up** the database, as in Step 1 of the V1 runbook.
2. **Push:**

   ```bash
   git fetch origin
   git status -sb   # ahead N, NOT "ahead N, behind M"
   git push origin feature/multi-tenant-foundation
   ```

   In the deploy logs, look for `2026_12_17_090000_monthly_rent ... DONE`.
3. **Verify (owner connection).** Expected: one row; then every existing term listed as daily or weekly, with no `due_day`.

   ```sql
   SELECT migration FROM migrations WHERE migration = '2026_12_17_090000_monthly_rent';
   SELECT frequency, count(*), count(due_day) AS with_due_day FROM rental_terms GROUP BY frequency;
   ```

4. **Smoke test** in the test business `ZZ Test Fleet`:
   1. Assign a driver to an available vehicle with rent **Monthly**, 300,000, due day 15, starting today. The agreement shows "300,000 / month (day 15)".
   2. The schedule shows one period ending on the next 15th, pro-rated if today is not the 16th.
   3. **Change rent** from a date in the middle of the month: the start moves to the day after the next due date.
   4. Open the driver portal for that driver: the rent reads "kwa mwezi".
   5. **Clean up:** end the assignment and deactivate the test business. Nothing is deleted by hand.

## If it must be undone

**Before any monthly term exists**, redeploying the previous version is safe; the empty column is harmless. Do not run `migrate:rollback`.

**After monthly terms exist**, the previous code does not know monthly rent and would calculate it as daily rent. **Roll forward instead:** send the error to the developer.

## Test results (local, dev DB)

- **Backend:** `RentScheduleTest` passed 22 of 22, 7 of them monthly: a full month, a first part month, due day 31 in short months and a leap February, paused days, a mid-month end, grace and arrears, and a daily-to-monthly change. The vehicle suite passed 332 tests, including the new API tests for creating, changing and correcting monthly rent and the rent-to-own payoff in months.
- **Frontend:** `npx vitest run` passed 98 files and 457 tests, and `npm run build` is clean.
