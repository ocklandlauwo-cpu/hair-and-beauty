# Deploy: handover mileage and condition (FR-05)

For: the person deploying to Railway.

## What changes

| Area | Change |
|---|---|
| Migration `2026_12_17_130000_assignment_handover` | `vehicle_assignments` gains four optional columns: mileage and condition at handover (start) and at return (end). A check keeps readings at 0 or more and the return reading at or above the handover reading. Existing assignments are unchanged (empty). One transaction with a 10-second `lock_timeout`. |
| Assign | The **Assign** form has an optional **Handover** box: mileage (km) and condition. |
| End assignment | The **End assignment** form has an optional **Return** box: mileage (km), not below the handover reading, and condition. |
| History | Vehicle and driver pages show "Handover: 12,500 km · Good — Return: 13,800 km · Front tyre worn" under each assignment. The Assignments list has a **Mileage (km)** column. |
| Contract | Contract PDFs, preview and newly issued versions, show a **Makabidhiano / Handover** section when a handover reading exists. Versions issued earlier keep what they froze. |
| Permissions and Railway variables | None new. |

## Steps

1. **Back up** the database, as in Step 1 of the V1 runbook.
2. **Push:**

   ```bash
   git fetch origin
   git status -sb   # ahead N, NOT "ahead N, behind M"
   git push origin feature/multi-tenant-foundation
   ```

   In the deploy logs, look for `2026_12_17_130000_assignment_handover ... DONE`.
3. **Verify (owner connection).** Expected: one row; then `0`.

   ```sql
   SELECT migration FROM migrations WHERE migration = '2026_12_17_130000_assignment_handover';
   SELECT count(*) FROM vehicle_assignments WHERE start_mileage IS NOT NULL OR end_mileage IS NOT NULL;
   ```

4. **Smoke test** in the test business `ZZ Test Fleet`:
   1. Assign a driver to an available vehicle with handover mileage 12,500 and a condition note.
   2. On the vehicle page, the assignment shows the handover reading. **Preview PDF** on its agreement shows the Handover section.
   3. End the assignment with 12,000 km: it is refused. Enter 13,800 km and a note: it ends, and the history shows both readings.
   4. Clean up: deactivate the test business. Nothing is deleted by hand.

## If it must be undone

**Before any reading is recorded**, redeploying the previous version is safe. Do not run `migrate:rollback`.

**After readings exist**, the previous code ignores them (nothing is lost, they are just not shown). **Roll forward instead:** send the error to the developer.

## Test results (local, dev DB)

- **Backend:** `AssignmentApiTest` passed 20 of 20, including the handover and return readings, optional fields, validation, and a return below the handover refused. `RentContractTest` includes the handover section on the contract. The vehicle suite passed 326 tests.
- **Frontend:** `npx vitest run` passed 101 files and 470 tests, and `npm run build` is clean.
