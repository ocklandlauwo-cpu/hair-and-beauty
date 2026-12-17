# Vehicle: monthly rent schedules

Owner choice (17 Dec 2026): build the SRS checklist item "custom daily/weekly/monthly schedules", monthly part.

## Why

Rent can only be due daily or weekly. Some owners rent vehicles by the month.

## Goals

- A rent term can be **monthly**, due on a chosen **day of the month** (1–31).
- In a month without that day (for example the 31st in April), rent is due on the **last day** of the month.
- Monthly works wherever daily and weekly work: new agreement, assignment with rent, rent change, correction, rent-to-own, the ledger, arrears, dashboard, reports and the driver portal.

## Non-goals

- Custom calendars (every 2 weeks, quarterly, a list of dates).
- Changing how existing daily or weekly agreements are calculated.

## Design

**Data.** `rental_terms` gets `due_day smallint NULL`. The frequency check allows `monthly`. One check replaces the old weekday check:

- daily: `due_weekday` and `due_day` are both empty;
- weekly: `due_weekday` is 1–7 and `due_day` is empty;
- monthly: `due_day` is 1–31 and `due_weekday` is empty.

Existing rows already meet this. The migration is additive.

**Periods** (`RentSchedule`). A monthly period runs from its start to the next due date on or after the start. The due date is `due_day` in that month, or the month's last day if `due_day` is past it. The **natural length** of a period is the number of days from the previous due date (not counted) to this due date: 28–31.

**Amount.** The term amount is the rent for one full month. A period owes `amount × (days − paused days) ÷ natural length`, rounded to whole shillings, the same way weekly periods use 7. So a full month owes the amount exactly. A first, last or term-change period that is only part of a month is pro-rated by its days.

**Rent changes** start the day after a due date, so a period is never split (as weekly does).

**Rent-to-own payoff estimate.** When instalments have not reached the contract total yet, the remaining months are counted at the latest amount and added to the last due date month by month (keeping the due day).

**Validation.** `frequency` in daily, weekly or monthly. `due_day` is required for monthly and refused for daily and weekly. `due_weekday` is required for weekly and refused for the others. Corrections follow the same rules.

**Screens.** The rent fields offer Monthly with a "Due day of month" choice (1–31; 29–31 marked "or last day"). Terms show as "Monthly on day 15". The driver portal shows the same in Swahili and English.

## Tests

- Unit (`RentScheduleTest`): a full month owes the amount; a first partial month is pro-rated; due day 31 falls on 30 April and 28/29 February; paused days reduce the period; a mid-month end is pro-rated; arrears and grace work as for weekly.
- API: create a monthly agreement; refuse monthly without a due day, and daily or weekly with one; a rent change to monthly starts the day after a due date; correction to monthly; rent-to-own payoff estimate in months.
- Frontend: the rent fields show the due-day choice only for Monthly and send `due_day`.

## Left to the builder

Labels and wording on screens, following the existing daily and weekly wording.
