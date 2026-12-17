# Vehicle: contract PDF and signed copy

Owner: "continue" (17 Dec 2026). SRS FR-06 "Bilingual PDF generation, signed copy upload, version history and owner approval", first part.

## Why

Owners print a rental or rent-to-own contract for the driver and the guarantor to sign, and keep the signed copy.

## Goals

- **Contract PDF** for any rental agreement, headings in Swahili and English, holding only facts the system has:
  - the business (name, address, TIN, phone);
  - the driver (name, phone, national ID, licence, address) and the guarantors on the driver's file;
  - the vehicle (plate, make, model, year, colour, chassis number);
  - the agreement (kind, start, end, deposit, current rent, frequency and due day, grace days; for rent-to-own the contract total, purchase deposit, cash value and the instalments).
- **Terms written by the business.** Settings get "Contract terms (Kiswahili)" and "Contract terms (English)", up to 10,000 characters each. The PDF prints them as written. **The system writes no legal text of its own**: when a business has none, the PDF says so.
- **Signature lines** for the owner, the driver, the guarantor and two witnesses: name, signature, date.
- **Signed copy**: on the agreement, upload the scanned signed contract (PDF or photo), using the existing private fleet documents.

## Non-goals

- Version history and an owner-approval step before a contract takes effect (later).
- Electronic signatures.
- Ready-made legal wording.

## Design

- `GET /rental-agreements/{agreement}/contract` (`rent.view`), an A4 PDF from `resources/views/rent/contract.blade.php`, with the business logo as on receipts.
- Settings keys `contract_terms_sw` and `contract_terms_en` on `PUT /business/settings` (`settings.manage`, vehicle businesses only), shown in `/auth/me` under `business.contract_terms` for vehicle businesses.
- Fleet documents gain the owner type `agreement` with kinds `signed_contract` and `other` (migration on the two checks). Writing needs `rent.manage`; reading stays `fleet.view`.
- Screens: **Contract PDF** button and a **Signed contract** documents panel on the agreement page; a **Contract terms** card in Business Settings for vehicle businesses.

## Tests

- The PDF downloads for rent and rent-to-own, needs `rent.view`, and holds the driver, vehicle, guarantor and the business's terms (checked on the rendered HTML).
- Terms save with `settings.manage`, are refused for a retail business, and are capped at 10,000 characters.
- A signed copy uploads to an agreement with `rent.manage` and is refused without it; an unknown agreement answers 422.
- Frontend: the agreement page offers the PDF and the signed copy panel; the settings card saves the terms.
