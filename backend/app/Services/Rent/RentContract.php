<?php

namespace App\Services\Rent;

use App\Models\Business;
use App\Models\FleetDocument;
use App\Models\RentalAgreement;
use App\Models\RentalContract;
use App\Models\User;
use App\Services\BusinessLogo;
use App\Services\Fleet\VehicleStatusService;
use App\Support\BusinessContext;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Rental contracts: a snapshot of the facts the system holds (business, driver, guarantors, vehicle,
 * agreement, current rent) and the terms the business wrote itself; the system adds no legal text.
 * Issued versions freeze their snapshot; the PDF of a version renders exactly that.
 */
class RentContract
{
    /** Swahili / English labels of the rent frequency. */
    public const FREQUENCY = [
        'daily' => ['Kila siku', 'Daily'],
        'weekly' => ['Kila wiki', 'Weekly'],
        'monthly' => ['Kila mwezi', 'Monthly'],
    ];

    public const WEEKDAYS = [
        1 => ['Jumatatu', 'Monday'], 2 => ['Jumanne', 'Tuesday'], 3 => ['Jumatano', 'Wednesday'],
        4 => ['Alhamisi', 'Thursday'], 5 => ['Ijumaa', 'Friday'], 6 => ['Jumamosi', 'Saturday'], 7 => ['Jumapili', 'Sunday'],
    ];

    /** Plain values (no models) of everything the contract shows, as of now. */
    public static function snapshot(RentalAgreement $a): array
    {
        $a->loadMissing(['driver.guarantors', 'vehicle.type', 'terms', 'assignment']);
        $business = Business::findOrFail(BusinessContext::id());
        $today = Carbon::now(VehicleStatusService::TIMEZONE)->toDateString();
        $term = RentOverview::currentTerm($a, $today);
        $date = fn ($d) => $d?->format('Y-m-d');
        $money = fn ($v) => $v === null ? null : number_format((float) $v, 2, '.', '');
        $d = $a->driver;
        $v = $a->vehicle;

        return [
            'business' => [
                'name' => $business->name, 'display_name' => $business->displayName(), 'owner_name' => $business->owner_name,
                'address' => $business->address, 'phone' => $business->contact_phone, 'tin' => $business->tin,
            ],
            'driver' => $d ? [
                'full_name' => $d->full_name, 'phone' => $d->phone, 'national_id' => $d->national_id, 'address' => $d->address,
                'licence_number' => $d->licence_number, 'licence_class' => $d->licence_class, 'licence_expiry' => $date($d->licence_expiry),
            ] : null,
            'guarantors' => $d ? $d->guarantors->map(fn ($g) => [
                'full_name' => $g->full_name, 'phone' => $g->phone, 'relationship' => $g->relationship,
                'national_id' => $g->national_id, 'address' => $g->address,
            ])->values()->all() : [],
            'vehicle' => $v ? [
                'plate_number' => $v->plate_number, 'type' => $v->type?->name, 'make' => $v->make, 'model' => $v->model,
                'year' => $v->year, 'colour' => $v->colour, 'chassis_number' => $v->chassis_number, 'engine_number' => $v->engine_number,
            ] : null,
            'agreement' => [
                'id' => $a->id, 'kind' => $a->kind, 'starts_on' => $date($a->starts_on), 'ends_on' => $date($a->ends_on),
                'deposit_amount' => $money($a->deposit_amount),
                'contract_total' => $money($a->contract_total), 'purchase_deposit' => $money($a->purchase_deposit ?? ($a->kind === 'rent_to_own' ? 0 : null)),
                'cash_value' => $money($a->cash_value),
            ],
            // FR-05: the vehicle's mileage and condition when the driver took it (null when not recorded).
            'handover' => $a->assignment && ($a->assignment->start_mileage !== null || $a->assignment->start_condition !== null) ? [
                'date' => $date($a->assignment->starts_on), 'mileage' => $a->assignment->start_mileage, 'condition' => $a->assignment->start_condition,
            ] : null,
            'rent' => $term ? [
                'amount' => $money($term->amount), 'frequency' => $term->frequency, 'due_weekday' => $term->due_weekday,
                'due_day' => $term->due_day, 'grace_days' => $term->grace_days,
            ] : null,
            'terms' => [
                'sw' => $business->settings['contract_terms_sw'] ?? null,
                'en' => $business->settings['contract_terms_en'] ?? null,
            ],
            // Frozen with an issued version, so its PDF keeps the logo it was signed with.
            'logo' => BusinessLogo::pdfDataUri($business),
        ];
    }

    /** The view data of a snapshot; $version is null for a draft preview. */
    public static function view(array $snapshot, ?RentalContract $version = null): array
    {
        $business = Business::findOrFail(BusinessContext::id());
        $rent = $snapshot['rent'] ?? null;
        $rto = ($snapshot['agreement']['kind'] ?? 'rent') === 'rent_to_own';
        $due = match ($rent['frequency'] ?? null) {
            'weekly' => self::WEEKDAYS[(int) $rent['due_weekday']] ?? null,
            'monthly' => ["Tarehe {$rent['due_day']} ya kila mwezi (au siku ya mwisho ya mwezi)", "Day {$rent['due_day']} of each month (or the month's last day)"],
            default => null,
        };
        $tz = VehicleStatusService::TIMEZONE;

        return [
            'c' => $snapshot,
            'brandName' => $snapshot['business']['display_name'] ?? $snapshot['business']['name'] ?? '',
            // An issued version shows its own logo (none if it had none); older snapshots without the key fall back to today's.
            'brandLogo' => array_key_exists('logo', $snapshot) ? $snapshot['logo'] : BusinessLogo::pdfDataUri($business),
            'rto' => $rto,
            'frequency' => $rent ? (self::FREQUENCY[$rent['frequency']] ?? [$rent['frequency'], $rent['frequency']]) : null,
            'due' => $due,
            'instalments' => $rto ? (float) $snapshot['agreement']['contract_total'] - (float) ($snapshot['agreement']['purchase_deposit'] ?? 0) : null,
            'draft' => $version === null,
            'version' => $version?->version,
            'issuedAt' => $version?->issued_at?->setTimezone($tz)->format('d/m/Y H:i'),
            'printedAt' => Carbon::now($tz)->format('d/m/Y H:i'),
        ];
    }

    public static function pdf(array $data): string
    {
        $render = fn (array $d) => Pdf::loadView('rent.contract', $d)->setPaper('a4', 'portrait')->output();
        try {
            return $render($data);
        } catch (\Throwable $e) {
            if (empty($data['brandLogo'])) {
                throw $e;
            }
            report($e);

            return $render(['brandLogo' => null] + $data);
        }
    }

    /** Issues the next version with a fresh snapshot; earlier issued or approved versions become superseded. */
    public static function issue(RentalAgreement $a, User $by): RentalContract
    {
        return DB::transaction(function () use ($a, $by) {
            $locked = RentalAgreement::whereKey($a->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === 'completed') {
                throw ValidationException::withMessages(['agreement' => 'A transferred agreement gets no new contract version.']);
            }
            $next = (int) RentalContract::where('rental_agreement_id', $locked->id)->max('version') + 1;
            RentalContract::where('rental_agreement_id', $locked->id)->whereIn('status', ['issued', 'approved'])->update(['status' => 'superseded']);

            return RentalContract::create([
                'rental_agreement_id' => $locked->id, 'version' => $next, 'snapshot' => self::snapshot($locked),
                'status' => 'issued', 'issued_by' => $by->id, 'issued_at' => now(),
            ]);
        });
    }

    /** Approves the latest version: it must be issued (not approved or superseded) and have a signed copy. */
    public static function approve(RentalContract $c, User $by): RentalContract
    {
        return DB::transaction(function () use ($c, $by) {
            $locked = RentalContract::whereKey($c->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'issued') {
                throw ValidationException::withMessages(['contract' => $locked->status === 'approved'
                    ? 'This version is already approved.'
                    : 'A newer version exists. Approve the latest version.']);
            }
            if (! self::signed($locked)) {
                throw ValidationException::withMessages(['contract' => 'Upload the signed copy of this version first.']);
            }
            $locked->update(['status' => 'approved', 'approved_by' => $by->id, 'approved_at' => now()]);

            return $locked->fresh();
        });
    }

    public static function signed(RentalContract $c): bool
    {
        return FleetDocument::where('owner_type', 'contract')->where('owner_id', $c->id)->where('kind', 'signed_contract')->exists();
    }

    /** The latest version's status for the agreement page, or null when none was issued. */
    public static function summary(RentalAgreement $a): ?array
    {
        $c = RentalContract::with('approvedBy:id,name')->where('rental_agreement_id', $a->id)->orderByDesc('version')->first();
        if ($c === null) {
            return null;
        }

        return [
            'id' => $c->id, 'version' => $c->version, 'status' => $c->status, 'signed' => self::signed($c),
            'approved_at' => $c->approved_at?->toIso8601String(), 'approved_by' => $c->approvedBy?->name,
        ];
    }

    public static function money(float|string|null $v): string
    {
        return $v === null ? '—' : 'TZS '.number_format((float) $v, 0, '.', ',');
    }
}
