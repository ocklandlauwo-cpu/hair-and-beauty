# Vehicle: contract versions and owner approval

Owner: "continue Requirement FR-06" (17 Dec 2026). Completes FR-06 ("Bilingual PDF generation, signed copy upload, version history and owner approval") after the contract PDF and signed copy (9fa69ef..549b14f). Defaults chosen by the builder.

## Why

A contract that was signed must stay exactly as signed, even when the rent, the driver's details or the business's terms change later. And the owner wants to approve each contract before it counts as the agreement's contract.

## Goals

- **Issue a contract version.** "Issue contract" freezes everything the PDF shows (business, driver, guarantors, vehicle, agreement, current rent, rent-to-own amounts, terms text) as version 1, 2, 3… of that agreement. A version's PDF always shows the frozen facts.
- **Preview.** The live "Contract PDF" is a preview, marked **RASIMU / DRAFT**.
- **Signed copy per version.** Each version takes its own signed copy (fleet documents, owner type `contract`).
- **Owner approval.** A new permission **contracts.approve** (admin base; built-in Administrators hold it). Approving needs the version to be the latest and to have a signed copy. It records who approved and when.
- **History.** All versions stay listed. Issuing a new version marks the earlier ones **superseded**.
- **Contract status on the agreement:** not issued, awaiting signed copy, awaiting approval, or approved (version N).

## Non-goals

- Holding back rent until approval. Rent starts on the agreement's start date, as today.
- Editing or deleting an issued version, or un-approving one (issue a new version instead).
- Electronic signatures.

## Design

**Table `rental_contracts`** (tenant, admin only like the other rent tables): `rental_agreement_id`, `version` (unique per agreement), `snapshot` jsonb, `status` (`issued`, `approved`, `superseded`), `issued_by`, `issued_at`, `approved_by`, `approved_at`. A version is approved only from `issued`. Versions are never deleted.

**Snapshot.** `RentContract::snapshot($agreement)` builds plain values (no models). The PDF view renders a snapshot, plus the business logo of today. The preview renders a fresh snapshot with the draft mark.

**Routes:**

| Route | Permission | Does |
|---|---|---|
| `GET /rental-agreements/{a}/contracts` | rent.view | Versions, newest first, with signed copies and approval. |
| `POST /rental-agreements/{a}/contracts` | rent.manage + fleet.view | Issues the next version; earlier issued or approved versions become superseded. Refused for a completed agreement. |
| `GET /rental-contracts/{c}/pdf` | rent.view + fleet.view | The version's PDF. |
| `POST /rental-contracts/{c}/approve` | contracts.approve | Approves the latest issued version that has a signed copy. |

Signed copies: `POST /fleet-documents` with `owner_type=contract` (write: rent.manage; read: rent.view besides fleet.view, as for agreements).

The agreement detail gains `contract_version` (`contract` already holds the rent-to-own amounts): `{ version, status, signed, approved_at, approved_by }` of the latest version, or null.

**Screens.** On the agreement page, a **Contract** section: status badge, **Preview PDF**, **Issue contract**, and the versions table. Each version has its PDF, a signed-copy upload, and **Approve**. The earlier "Signed contract" panel becomes "Other agreement documents".

## Tests

- Issuing creates v1, then v2, and supersedes v1. The snapshot keeps the old rent and terms after they change. Completed agreements are refused. Needs rent.manage and fleet.view.
- A version's PDF renders its snapshot. The preview shows the draft mark.
- Approve needs contracts.approve, a signed copy, and the latest issued version. It refuses superseded versions or approving twice, and records who and when.
- The agreement detail shows the contract status.
- The permission catalogue has contracts.approve. Built-in Administrators hold it. Custom admin-based roles can be given it.
- Frontend: issue, upload a signed copy, approve; the status badge.
