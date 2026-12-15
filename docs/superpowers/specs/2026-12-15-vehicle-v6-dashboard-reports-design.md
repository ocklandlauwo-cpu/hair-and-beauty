# Vehicle V6: dashboard and reports

Date: 2026-12-15. Follows Vehicle V5, pushed at ee28d70. The source is `Documentations/BIASHARA-KIDIGIT_Vehicle_SRS.docx`, sections FR-17 (dashboard) and FR-18 (reports).

The owner asked to continue with sensible defaults, as for V3–V5. Every decision below is **Claude's call** unless it is credited to the SRS.

## Why

V2–V5 record rent, payments, expenses, incidents and reminders. The owner still has no single place to see how the fleet is doing, and no way to take numbers out of the app, for example for an accountant or for a driver who disputes what they paid. V6 adds a vehicle dashboard as the home page and five downloadable reports.

## Goals

1. **Dashboard (FR-17)**, the home page of a vehicle business. For a chosen period (this month by default) it shows:
   - **Fleet:**
     - vehicles by status;
     - active drivers;
     - vehicles without a driver.
   - **Money** (needs `rent.view`):
     - rent expected, meaning dues falling due in the period, as in V4 reconciliation;
     - rent collected (approved payments);
     - arrears now;
     - payments waiting for approval.
   - **Spending** (needs `fleet.view`): expenses the business paid in the period. Expenses the driver paid are excluded.
   - **Cash surplus:** collected minus business expenses (SRS rental example). It needs both permissions.
   - **Trend:** the last 6 calendar months, as collected vs expenses per month, in a simple bar chart.
   - **Vehicle performance:** per vehicle, rent collected in the period, business expenses in the period, net, and arrears now. Sorted by net, highest first.
   - **To do:**
     - reminders due;
     - open incidents;
     - pending payments;
     - pending suspensions.

     Each one links to its page.
2. **Reports (FR-18).** Each report is shown on screen and downloads as **Excel** or **PDF**. The filters are a date range, a vehicle and a driver.

   | Report | Content | Permission |
   |---|---|---|
   | **Collections** | Approved payments in the range: date, receipt, driver, vehicle, method, reference, amount. Voided ones are excluded. | `rent.view` |
   | **Arrears aging** | Each agreement owing money now, with the amount split by how long it has been overdue: 1–7 days, 8–30, 31–60, over 60. | `rent.view` |
   | **Expenses** | Expenses in the range that are not voided, with category, vehicle and who paid. | `fleet.view` |
   | **Vehicle profitability** | The dashboard's vehicle performance table for the range. | `rent.view` and `fleet.view` |
   | **Driver statement** | For one driver (required) and the range: each rent period (dues, paid, status) and each payment, with totals and the balance now. | `rent.view` |

## Non-goals

These are left for later:
- rent-to-own balances, asset valuation and depreciation (rent-to-own is not built);
- direct-operation trips and revenue;
- scheduled or e-mailed reports;
- the SMS usage and audit trail report (the SMS history already exists in retail settings);
- several businesses under one login;
- charts beyond the 6-month trend.

## Anti-goals

- **Different figures for the same thing.** The dashboard and the reports must agree with the Rent page and with reconciliation. They reuse `RentLedger` and the V4 expected/collected rules rather than recomputing.
- **Showing money without permission.** A user without `rent.view` sees no rent figures anywhere on the dashboard.

## Approaches considered

| Decision | Chosen | Rejected and why |
|---|---|---|
| Excel format | **CSV in UTF-8 with a byte-order mark**, which opens directly in Excel, with numbers as plain numbers. | Adding PhpSpreadsheet (a new dependency and image size for flat tables) or a frontend xlsx library (a large bundle). Real `.xlsx` files can come later without changing the report definitions. |
| Report engine | **One generic report shape** `{title, subtitle, columns: [{key, label, type}], rows, totals}`, rendered as JSON, CSV or PDF by one controller. | A Blade view per report: five times the PDF work, and the formats drift apart. |
| Rent per vehicle | **A payment counts for the vehicle the driver had on the payment date**, using the V4 vehicle timeline (`RentLedger::vehicleSegments`). Before the first segment it counts for the first vehicle; after the last, for the last. | Counting the agreement's current vehicle: after a replacement, the old vehicle's income would move to the new one. |
| Dashboard data | **One endpoint `GET /vehicle-dashboard`** that leaves out sections the user may not see. | One endpoint per card: many requests, and the permission logic gets repeated. |

## Design

### Backend

**Service `App\Services\Fleet\FleetFinance`.** All dates are Africa/Dar_es_Salaam, and money is in shillings. It provides:
- `expected(from, to)`: reuses `RentReconciliations::figures`.
- `collectedByVehicle(from, to)`: `vehicle_id => amount`, using approved, not voided payments mapped through the vehicle segments.
- `expensesByVehicle(from, to)`: business-borne, not voided expenses. A null vehicle counts as "Whole business".
- `monthlyTrend(months = 6)`: `[{month: 'YYYY-MM', collected, expenses}]`.
- `performance(from, to)`: rows of `{vehicle, collected, expenses, net, arrears}`, plus a "Whole business" row for expenses with no vehicle. A vehicle's arrears are those of the agreements whose current vehicle it is.
- `aging()`: rows per agreement with arrears, with buckets computed from the unpaid part of each due period and the days since its due date.

**Endpoint `GET /vehicle-dashboard?from=&to=`** (vehicle routes, `fleet.view` or `rent.view`, else 403):
- The default period is the first of this month to today. `to` must not be after today, and the range is at most 366 days.
- It returns `fleet`, `money|null`, `spending|null`, `surplus|null`, `trend` (whichever series the user may see), `vehicles|null` (needs both permissions) and `todo`.

**Endpoint `GET /vehicle-reports/{report}`:**
- `report` is one of `collections`, `arrears`, `expenses`, `profitability`, `driver-statement`.
- Query: `from`, `to`, `vehicle_id`, `driver_id` and `format` (`json` by default, or `csv` or `pdf`).
- Permissions are per report, as in the table above, checked in the controller.
- `driver-statement` without `driver_id` gives 422.
- CSV: `text/csv; charset=UTF-8` with a byte-order mark, a header row, then the rows, then a totals row. Money is a plain number with no thousands separator.
- PDF: dompdf, A4 landscape, a generic table view `resources/views/reports/fleet.blade.php` with the business name and logo, title, filters, table, totals and printed date.
- File name: `{report}-{from}-{to}.{ext}`.

### Frontend

- **Home.** In a vehicle business, `/` shows `VehicleDashboardPage` for users with `fleet.view` or `rent.view`. Other users keep the existing redirect behaviour. The sidebar gets **Dashboard** first and **Reports** after Reminders.
- **Dashboard page:**
  - period presets (this month, last month, this year) and custom dates;
  - stat cards;
  - the to-do list with links;
  - the trend chart, as plain CSS bars with no chart library, matching the rest of the app;
  - the vehicle performance table.
- **Reports page `/vehicle-reports`:**
  - a report picker, showing only the reports the user may open;
  - filters (date range, vehicle, driver);
  - the on-screen table;
  - **Download Excel** and **Download PDF** buttons, which fetch a blob with the session and save the file.

## Tests

- **Backend (Pest):**
  - the dashboard sections are present or null depending on permissions;
  - the figures match the Rent list and reconciliation for the same data;
  - payments are attributed to the vehicle in use on the payment date, including after a replacement;
  - the aging buckets;
  - each report's JSON, the CSV byte-order mark, header and totals, and the PDF `%PDF` signature;
  - report permissions, the driver statement needing a driver, and RLS isolation.
- **Vitest:** the dashboard renders its sections by permission; the reports page shows its table, and the downloads call the API with the right format.

## Left to the builder

- Exact layout.
- The column order of each report.
