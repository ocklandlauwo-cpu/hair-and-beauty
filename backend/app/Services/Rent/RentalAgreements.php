<?php

namespace App\Services\Rent;

use App\Models\RentalAgreement;
use App\Models\RentalCorrection;
use App\Models\RentalTerm;
use App\Models\RentPayment;
use App\Models\User;
use App\Models\VehicleAssignment;
use App\Services\Fleet\VehicleStatusService;
use Carbon\Carbon;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Creating a rent agreement for an assignment and ending it with the assignment. */
class RentalAgreements
{
    public const EXISTS = 'This assignment already has a rent agreement.';

    public const ENDED = 'This agreement has ended.';

    public const NOTHING_TO_CORRECT = 'Nothing to correct.';

    /**
     * @param  array{frequency: string, amount: numeric, due_weekday?: ?int, due_day?: ?int, grace_days?: ?int}  $terms
     * @param  array{kind?: string, contract_total?: numeric, purchase_deposit?: numeric, cash_value?: ?numeric}  $contract  rent-to-own amounts (RentTermsRules::contract)
     */
    public function create(VehicleAssignment $a, array $terms, string $startsOn, float $deposit, ?string $notes, User $by, array $contract = []): RentalAgreement
    {
        try {
            return DB::transaction(function () use ($a, $terms, $startsOn, $deposit, $notes, $by, $contract) {
                /** @var VehicleAssignment|null $locked */
                $locked = VehicleAssignment::whereKey($a->id)->lockForUpdate()->first();
                if ($locked === null || $locked->ends_on !== null) {
                    throw ValidationException::withMessages(['vehicle_assignment_id' => 'This assignment is not open.']);
                }
                if (RentalAgreement::where('vehicle_assignment_id', $locked->id)->exists()) {
                    throw ValidationException::withMessages(['vehicle_assignment_id' => self::EXISTS]);
                }
                if ($startsOn < $locked->starts_on->toDateString()) {
                    throw ValidationException::withMessages(['starts_on' => 'The rent start cannot be before the assignment start.']);
                }
                if ($startsOn > Carbon::now(VehicleStatusService::TIMEZONE)->toDateString()) {
                    throw ValidationException::withMessages(['starts_on' => 'The rent start cannot be in the future.']);
                }

                $agreement = RentalAgreement::create([
                    'vehicle_assignment_id' => $locked->id, 'vehicle_id' => $locked->vehicle_id, 'driver_id' => $locked->driver_id,
                    'starts_on' => $startsOn, 'status' => 'active', 'deposit_amount' => $deposit,
                    'notes' => $notes, 'created_by' => $by->id,
                ] + ($contract === [] ? ['kind' => 'rent'] : $contract));
                $agreement->terms()->create([
                    'effective_from' => $startsOn, 'frequency' => $terms['frequency'], 'amount' => $terms['amount'],
                    ...RentalTerm::scheduleFields($terms),
                    'grace_days' => (int) ($terms['grace_days'] ?? 0), 'created_by' => $by->id,
                ]);

                return $agreement;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['vehicle_assignment_id' => self::EXISTS]);
        }
    }

    private static function today(): string
    {
        return Carbon::now(VehicleStatusService::TIMEZONE)->toDateString();
    }

    /**
     * When a change chosen for $date can start under the latest term: daily on $date; weekly and monthly
     * on the day after a due date, so a period is never split (a date that is already the day after a due
     * date stays).
     */
    public function snapEffectiveFrom(RentalAgreement $a, string $date): string
    {
        $latest = $a->terms()->get()->last();
        if ($latest !== null && $latest->frequency === 'monthly') {
            $d = Carbon::createFromFormat('!Y-m-d', $date);
            $dueDay = (int) $latest->due_day;
            // The previous day is a due date: keep $date. Otherwise start after the next due date.
            $prev = $d->copy()->subDay();
            if (RentSchedule::dueInMonth($prev->year, $prev->month, $dueDay) === $prev->toDateString()) {
                return $date;
            }
            $due = RentSchedule::dueInMonth($d->year, $d->month, $dueDay);
            if ($due < $date) {
                $next = $d->copy()->startOfMonth()->addMonthNoOverflow();
                $due = RentSchedule::dueInMonth($next->year, $next->month, $dueDay);
            }

            return Carbon::createFromFormat('!Y-m-d', $due)->addDay()->toDateString();
        }
        if ($latest === null || $latest->frequency !== 'weekly') {
            return $date;
        }
        $due = (int) $latest->due_weekday;
        $d = Carbon::createFromFormat('!Y-m-d', $date);
        if ($d->copy()->subDay()->dayOfWeekIso === $due) {
            return $date;
        }

        return $d->addDays(($due - $d->dayOfWeekIso + 7) % 7 + 1)->toDateString();
    }

    /** @param  array{effective_from: string, frequency: string, amount: numeric, due_weekday?: ?int, due_day?: ?int, grace_days?: ?int}  $v */
    public function addTerm(RentalAgreement $a, array $v, User $by): RentalAgreement
    {
        return DB::transaction(function () use ($a, $v, $by) {
            $locked = RentalAgreement::whereKey($a->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'active') {
                throw ValidationException::withMessages(['agreement' => self::ENDED]);
            }
            if ($v['effective_from'] < self::today()) {
                throw ValidationException::withMessages(['effective_from' => 'A rent change cannot start in the past. Use a correction to fix past rent.']);
            }
            $from = $this->snapEffectiveFrom($locked, $v['effective_from']);
            $latestFrom = $locked->terms()->max('effective_from');
            if ($latestFrom !== null && $from <= Carbon::parse($latestFrom)->toDateString()) {
                throw ValidationException::withMessages(['effective_from' => 'A rent change must start after the latest change ('.Carbon::parse($latestFrom)->toDateString().').']);
            }

            $locked->terms()->create([
                'effective_from' => $from, 'frequency' => $v['frequency'], 'amount' => $v['amount'],
                ...RentalTerm::scheduleFields($v),
                'grace_days' => (int) ($v['grace_days'] ?? 0), 'created_by' => $by->id,
            ]);

            return $locked->fresh();
        });
    }

    /** Removes a rent change that has not started yet; the first term can never be removed. */
    public function deleteTerm(RentalAgreement $a, RentalTerm $term): RentalAgreement
    {
        return DB::transaction(function () use ($a, $term) {
            $locked = RentalAgreement::whereKey($a->id)->lockForUpdate()->firstOrFail();
            $firstId = $locked->terms()->value('id'); // earliest effective_from
            if ($term->id === $firstId || $term->effective_from->toDateString() <= self::today()) {
                throw ValidationException::withMessages(['term' => 'Only a rent change that has not started yet can be removed.']);
            }
            $term->delete();

            return $locked->fresh();
        });
    }

    /**
     * Corrects past terms with an audit row per changed field. `$terms` items hold only the keys to change;
     * a present `due_weekday` key (even null) sets it, and switching to daily clears it.
     *
     * @param  list<array{id: int, amount?: numeric, frequency?: string, due_weekday?: ?int, grace_days?: int}>  $terms
     */
    public function correct(RentalAgreement $a, string $reason, ?string $startsOn, array $terms, User $by, array $contract = []): RentalAgreement
    {
        return DB::transaction(function () use ($a, $reason, $startsOn, $terms, $by, $contract) {
            $locked = RentalAgreement::whereKey($a->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === 'completed') {
                throw ValidationException::withMessages(['correction' => 'A completed (transferred) agreement cannot be corrected.']);
            }
            $existing = $locked->terms()->get();
            $byId = $existing->keyBy('id');
            $changes = []; // [term id|null, field, old, new]
            $termUpdates = [];

            $oldStart = $locked->starts_on->toDateString();
            if ($startsOn !== null && $startsOn !== $oldStart) {
                $assignmentStart = $locked->assignment()->value('starts_on');
                $second = $existing->get(1)?->effective_from?->toDateString();
                $error = match (true) {
                    $startsOn < Carbon::parse($assignmentStart)->toDateString() => 'The rent start cannot be before the assignment start.',
                    $startsOn > self::today() => 'The rent start cannot be in the future.',
                    $locked->ends_on !== null && $startsOn > $locked->ends_on->toDateString() => 'The rent start cannot be after the agreement end.',
                    $second !== null && $startsOn >= $second => "The rent start must be before the next rent change ({$second}).",
                    default => null,
                };
                if ($error !== null) {
                    throw ValidationException::withMessages(['starts_on' => $error]);
                }
                $changes[] = [null, 'starts_on', $oldStart, $startsOn];
            }

            foreach ($terms as $i => $in) {
                $t = $byId->get($in['id']);
                if ($t === null) {
                    throw ValidationException::withMessages(["terms.{$i}.id" => 'The selected term is invalid.']);
                }
                $old = [
                    'amount' => number_format((float) $t->amount, 2, '.', ''),
                    'frequency' => $t->frequency,
                    'due_weekday' => $t->due_weekday,
                    'due_day' => $t->due_day,
                    'grace_days' => $t->grace_days,
                ];
                $new = $old;
                if (array_key_exists('amount', $in)) {
                    $new['amount'] = number_format((float) $in['amount'], 2, '.', '');
                }
                if (array_key_exists('frequency', $in)) {
                    $new['frequency'] = $in['frequency'];
                }
                // A present key (even null) sets the field; otherwise a frequency without it clears it.
                foreach (['due_weekday' => 'weekly', 'due_day' => 'monthly'] as $field => $frequency) {
                    if (array_key_exists($field, $in)) {
                        $new[$field] = $in[$field] === null ? null : (int) $in[$field];
                    } elseif ($new['frequency'] !== $frequency) {
                        $new[$field] = null;
                    }
                }
                if (array_key_exists('grace_days', $in)) {
                    $new['grace_days'] = (int) $in['grace_days'];
                }
                if ($new['frequency'] === 'weekly' && $new['due_weekday'] === null) {
                    throw ValidationException::withMessages(["terms.{$i}.due_weekday" => 'Weekly rent needs a due weekday.']);
                }
                if ($new['frequency'] !== 'weekly' && $new['due_weekday'] !== null) {
                    throw ValidationException::withMessages(["terms.{$i}.due_weekday" => 'Only weekly rent has a due weekday.']);
                }
                if ($new['frequency'] === 'monthly' && $new['due_day'] === null) {
                    throw ValidationException::withMessages(["terms.{$i}.due_day" => 'Monthly rent needs a due day of the month.']);
                }
                if ($new['frequency'] !== 'monthly' && $new['due_day'] !== null) {
                    throw ValidationException::withMessages(["terms.{$i}.due_day" => 'Only monthly rent has a due day of the month.']);
                }

                foreach ($new as $field => $value) {
                    if ($value !== $old[$field]) {
                        $changes[] = [$t->id, $field, $old[$field], $value];
                        $termUpdates[$t->id][$field] = $value;
                    }
                }
            }

            // Rent-to-own contract amounts: audited like the terms; the deposit stays below the total.
            $contractUpdates = [];
            if ($contract !== []) {
                if ($locked->kind !== 'rent_to_own') {
                    throw ValidationException::withMessages(['contract_total' => 'Only a rent-to-own agreement has contract amounts.']);
                }
                $money = fn ($v) => $v === null ? null : number_format((float) $v, 2, '.', '');
                foreach (['contract_total', 'purchase_deposit', 'cash_value'] as $field) {
                    if (array_key_exists($field, $contract) && $money($contract[$field]) !== $money($locked->{$field})) {
                        $changes[] = [null, $field, $money($locked->{$field}), $money($contract[$field])];
                        $contractUpdates[$field] = $contract[$field];
                    }
                }
                $total = (float) ($contractUpdates['contract_total'] ?? $locked->contract_total);
                $deposit = (float) ($contractUpdates['purchase_deposit'] ?? $locked->purchase_deposit);
                if ($deposit >= $total) {
                    throw ValidationException::withMessages(['purchase_deposit' => 'The purchase deposit must be less than the contract total.']);
                }
            }

            if ($changes === []) {
                throw ValidationException::withMessages(['correction' => self::NOTHING_TO_CORRECT]);
            }
            if ($contractUpdates !== []) {
                $locked->update($contractUpdates);
            }

            if ($startsOn !== null && $startsOn !== $oldStart) {
                $locked->update(['starts_on' => $startsOn]);
                $termUpdates[$existing->first()->id]['effective_from'] = $startsOn;
            }
            foreach ($termUpdates as $id => $fields) {
                $byId[$id]->update($fields);
            }
            foreach ($changes as [$termId, $field, $oldValue, $newValue]) {
                RentalCorrection::create([
                    'rental_agreement_id' => $locked->id, 'rental_term_id' => $termId, 'field' => $field,
                    'old_value' => $oldValue === null ? null : (string) $oldValue,
                    'new_value' => $newValue === null ? null : (string) $newValue,
                    'reason' => $reason, 'corrected_by' => $by->id,
                ]);
            }

            return $locked->fresh();
        });
    }

    /** Ends the assignment's active agreement on the assignment's end date. Call after `ends_on` is set. */
    public function endFor(VehicleAssignment $a, User $by): void
    {
        RentalAgreement::where('vehicle_assignment_id', $a->id)->where('status', 'active')->lockForUpdate()->first()
            ?->update(['ends_on' => $a->ends_on->toDateString(), 'status' => 'ended', 'ended_by' => $by->id]);
    }

    /**
     * Cancels an agreement entered by mistake: it then counts nowhere. Its payments must be voided or
     * rejected first (it keeps no money), and a transferred agreement cannot be cancelled.
     */
    public function cancel(RentalAgreement $a, string $reason, User $by): RentalAgreement
    {
        return DB::transaction(function () use ($a, $reason, $by) {
            $locked = RentalAgreement::anyStatus()->whereKey($a->id)->lockForUpdate()->firstOrFail();
            $error = match (true) {
                $locked->status === 'cancelled' => 'This agreement is already cancelled.',
                $locked->status === 'completed' => 'A transferred agreement cannot be cancelled.',
                RentPayment::where('rental_agreement_id', $locked->id)->whereNull('voided_at')->whereIn('status', ['approved', 'pending'])->exists() => 'Void or reject its payments first: a cancelled agreement keeps no money.',
                default => null,
            };
            if ($error !== null) {
                throw ValidationException::withMessages(['agreement' => $error]);
            }
            $locked->forceFill(['status' => 'cancelled', 'cancelled_at' => now(), 'cancelled_by' => $by->id, 'cancel_reason' => trim($reason)])->save();

            return $locked->fresh() ?? $locked;
        });
    }
}
