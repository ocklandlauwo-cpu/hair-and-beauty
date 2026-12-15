# Vehicle V3: payment approval, receipts and payment SMS

Date: 2026-12-15. Follows Vehicle V2 (rent), pushed at d61feef. Source: `Documentations/BIASHARA-KIDIGIT_Vehicle_SRS.docx`, FR-07, BR-04–09 and FR-16.

The owner asked for sensible defaults instead of a design discussion. Every decision below is **Claude's call** unless it comes from the SRS.

## Why

V2 counts a payment the moment anyone records it. The SRS asks for three more things:
- payments that wait for the owner's approval before they reduce what the driver owes;
- a numbered receipt for each confirmed payment;
- an SMS to the driver when the payment is confirmed.

Together these protect the owner from money recorded but never handed over, and they give the driver proof of payment.

## Goals

1. **Approval (FR-07, BR-05).**
   - A rent payment is `pending`, `approved` or `rejected`.
   - Only approved payments that are not voided reduce arrears.
   - Pending and rejected payments are shown but count for nothing.
2. **Receipts (FR-07).**
   - Each approved payment gets a receipt number, unique within the business.
   - The receipt can be downloaded as a PDF.
3. **Payment SMS (FR-07, FR-16).**
   - When a payment is approved, the driver gets an SMS in Swahili, as in the SRS sample.
   - The SMS comes out of the business's existing SMS allowance or top-ups.
4. **Reversal (BR-08–09).**
   - An approved payment is never deleted.
   - V2's void remains the reversal. It needs `payments.void`, records who did it and why, and the receipt stays, marked *REVERSED*.

## Non-goals

These are left for later:
- payment gateway or provider integration (SRS §5);
- automatic reconciliation against statements (V4);
- reminder or arrears SMS, and SMS when a payment is reversed;
- a driver portal (V7);
- Swahili/English choice per driver;
- rent-to-own balances.

## Anti-goals

Each of these would make the feature a failure even if everything else works:
- A pending or rejected payment lowering arrears.
- A failed or unaffordable SMS blocking or rolling back the approval. SMS is best-effort, after commit.
- A receipt number reused, or changed after it is issued.
- Old V2 payments losing their place in arrears. They all become `approved` in the migration.

## Approaches considered

| | Approach | Trade-off |
|---|---|---|
| **A (chosen)** | **Approval by permission.** A new permission `payments.approve`. Recording a payment as a user who holds it approves it at once; recording as a user without it leaves it pending. | No new setting. "Approval is configurable" (FR-07) becomes a role choice: the owner gives a cashier role `payments.record` without `payments.approve`. Built-in Administrators keep today's behaviour, so V2 businesses see no change. |
| B | A business setting "payments need approval", on or off | Even the owner's own payments would wait, or there would be two rules to explain. Duplicates what roles already express. |
| C | Every payment pending, always | Extra clicks for one-person businesses, which are the first clients. |

## Design

### Data (one migration, owner connection, follows the V2 rent migration)

**New columns on `rent_payments`:**
- `status varchar(10) NOT NULL DEFAULT 'approved'`, with a CHECK for `pending`, `approved` or `rejected`.
- `approved_by` and `approved_at`: who approved the payment and when. Each is set exactly when the status is approved.
- `rejected_by`, `rejected_at` and `reject_reason`: who rejected it, when and why. Each is set exactly when the status is rejected.
- `receipt_no varchar(20) NULL`:
  - set exactly when the payment has been approved;
  - unique per business through `(business_id, receipt_no)`;
  - never cleared, including by a void.
- `arrears_after numeric(18,2)` and `credit_after numeric(18,2)`:
  - a snapshot taken at approval;
  - the receipt and the SMS show these numbers, so a reprint matches what the driver received.
- User foreign keys are composite with `business_id`, `ON DELETE SET NULL (col)`, as in V2.

**Rows that already exist:**
- Status becomes `approved`, with `approved_by = recorded_by` and `approved_at = created_at`.
- Receipt numbers are filled in id order per business.
- `arrears_after` and `credit_after` stay null. The receipt then shows no balance line.

**Rule changes:**
- The void rule is unchanged, but a rejected payment cannot be voided (422 "A rejected payment cannot be voided.").
- The unique reference index is recreated as `WHERE reference IS NOT NULL AND voided_at IS NULL AND status <> 'rejected'`, so a rejected payment frees its reference for a corrected re-entry.

**New table `rent_receipt_counters (business_id PK, last_no bigint)`:**
- It is a tenant table, with RLS and admin policy as in V2.
- The next number is taken with `INSERT … ON CONFLICT (business_id) DO UPDATE SET last_no = last_no + 1 RETURNING last_no` inside the approval transaction, so no number is reused and two approvals cannot collide.
- Format: `RC-` followed by the number zero-padded to 6 digits (`RC-000001`). Longer numbers just grow.
- The backfill sets each business's counter to its number of existing payments.

**SMS:**
- `sms_messages` gains `rent_payment_id bigint NULL`, with a composite FK and `ON DELETE SET NULL`.
- `SmsMessage::KINDS` gains `rent_payment`.

### Permissions

- New `payments.approve`: "Approve or reject rent payments", group Rent, admin only, vehicle type. It is added to the admin defaults.
- The built-in Administrator role gets it automatically (`forRole`). Custom roles do not get it, so custom roles that record payments start producing pending payments. The runbook says so.
- `frontend/src/lib/permissions.ts` and the test entitlements gain the key.

### Approving: `RentPayments::approve($payment, $user)` service

Inside a transaction, with the agreement row locked:
1. Set the status, `approved_by` and `approved_at`.
2. Take the next receipt number.
3. Compute `RentLedger::for($agreement)`, which now includes this payment, and store its `arrears_after` and `credit_after`.

After commit, `RentPaymentSms::send($payment)` runs:
- It is skipped when the business setting `rent_payment_sms` is false. The default is true.
- The payment always stays approved. A driver without a valid phone gets a `skipped` row and Beem refusing gives a `failed` row, both through the normal `SmsSender` path. SMS disabled or not enough left (`SmsException`) writes nothing. In every case where nothing went out, the reason comes back to the screen as `sms_notice`.
- It calls `SmsSender::send($business, 'rent_payment', $text, [recipient], $user, link: ['rent_payment_id' => …])`; `SmsSender` stores the link on the rows it creates.

**SMS text** (Swahili, follows the SRS sample, one segment when the numbers are ordinary):
`{NAME}: Tumepokea TZS {amount} kwa {plate} tarehe {dd/mm/yyyy}. Risiti {receipt_no}. {balance} Asante.`
- `{NAME}` is the business display name or name, at most 20 characters.
- `{balance}` is one of:
  - `Deni TZS {arrears}.` when there are arrears;
  - `Salio la mbele TZS {credit}.` when there is credit;
  - `Hakuna deni.` otherwise.
- Amounts are whole shillings with thousands separators.

### API (vehicle routes, as in V2)

**`POST /rent-payments`:**
- If the user holds `payments.approve`, the payment is created and approved in one go, so it gets a receipt and the SMS goes out.
- Otherwise it is created as `pending`.
- The response row gains `status`, `receipt_no`, `approved_by`, `approved_at`, `rejected_by`, `rejected_at`, `reject_reason`, `arrears_after`, `credit_after` and `sms` (the latest linked SMS: `{status, error}` or null). The create response also carries `sms_notice`, a short message when the SMS was not sent.

**New endpoints:**

| Endpoint | Permission | Behaviour |
|---|---|---|
| `POST /rent-payments/{id}/approve` | `payments.approve`, no-dups | Pending only, else 422 "Only a pending payment can be approved." Same flow as above. |
| `POST /rent-payments/{id}/reject` | `payments.approve` | `{reason}` is required, at most 500 characters. Pending only, else 422 "Only a pending payment can be rejected." |
| `POST /rent-payments/{id}/sms` | `payments.approve` | Resend the payment SMS. Approved, not voided, and the setting on, else 422. Uses the stored snapshot. |
| `GET /rent-payments/{id}/receipt` | `rent.view` | PDF (dompdf, already installed), A5 portrait. Approved payments only, else 404. |

The receipt PDF shows:
- the business name and logo if any;
- "RENT RECEIPT", the receipt number and the paid-on date;
- the driver, the vehicle plate, the amount in figures, the payment method and the reference;
- who recorded the payment and who approved it;
- the arrears and credit snapshot when present;
- a large *REVERSED* mark with the reason when the payment has been voided.

**Changes to existing endpoints:**
- `GET /rent-payments` adds filter `status` (`pending|approved|rejected`), so the Rent page can show the approval queue.
- `GET /rent-payments` and `GET /rental-agreements/{id}` return the new fields. Rejected and pending payments are listed. `include_voided` keeps its meaning.
- **Arrears:** `RentLedger` counts `status = 'approved' AND voided_at IS NULL`, through the `RentPayment::scopeCounted()` scope.
- **Summaries:** `RentOverview::list` adds `pending_count` and `pending_amount` to its totals, plus per-row `pending` and `pending_count`. The fleet summary card is unchanged (*built that way*: it keeps its V2 shape).
- **`/auth/me`** returns `business.rent_payment_sms`, so the settings switch shows the stored value.
- **SMS usage:** `GET /sms/usage` moves to the shared route group. Allowed with `dashboard.business` (retail) or `rent.view` (vehicle). The other SMS routes stay retail-only.

**Business setting `rent_payment_sms`:**
- A boolean, default true when missing.
- It is accepted by `PUT /business-settings` only for vehicle businesses. A retail business sending it gets 422 "This setting is for vehicle businesses."

### Frontend

**Record payment dialog:**
- For a user without `payments.approve`, it shows the note "This payment will wait for approval before it counts."
- After saving, the success toast reports the receipt number. A `sms_notice` is shown as a warning toast.

**Rent page:**
- A "Waiting for approval (N · TZS X)" panel appears when there are pending payments and the user can approve.
- Each panel row has Approve, and Reject (a dialog with a required reason).
- The header shows "SMS left: N" (from `/sms/usage`).

**Agreement detail, payments table:**
- A status chip: Pending (amber), Approved (green), Rejected (grey, with the reason in a tooltip) or Reversed (as V2's void).
- The receipt number links to the PDF; it opens in a new tab through an authenticated blob fetch.
- SMS status: Sent, Failed or Not sent, plus a "Resend SMS" action for approvers.
- Void remains available, but not for rejected payments.

**Settings:** the Business Settings page for vehicle businesses gets a "Send payment SMS to drivers" toggle.

### Tests

**Backend Pest:**
- the migration and backfill (statuses, receipt numbers, counter);
- the permission matrix;
- recording with and without approve;
- approve and reject state rules;
- pending and rejected payments not counted in arrears or summaries;
- concurrent approvals giving distinct receipt numbers;
- SMS: sent, disabled, not enough left, no phone, setting off, and resend;
- the receipt PDF returning `application/pdf`, plus the reversed case;
- reference reuse after a rejection;
- RLS isolation of the counter.

**Vitest:** the pending panel, the approve and reject flows, the status chips, the receipt link, the dialog note, and the settings toggle.

### Left to the builder

- Exact visual layout of the PDF and the panel. Match the V2 rent UI and the existing dompdf views if there are any.
- Where `RentPaymentSms` and `RentPayments` live: `app/Services/Rent/`.
