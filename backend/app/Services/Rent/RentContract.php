<?php

namespace App\Services\Rent;

use App\Models\Business;
use App\Models\RentalAgreement;
use App\Services\BusinessLogo;
use App\Services\Fleet\VehicleStatusService;
use App\Support\BusinessContext;
use Carbon\Carbon;

/**
 * The data of a printable rental contract: only facts the system holds (business, driver, guarantors,
 * vehicle, agreement and its current rent) and the terms the business wrote itself. The system adds
 * no legal text of its own.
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

    public static function data(RentalAgreement $a): array
    {
        $a->loadMissing(['driver.guarantors', 'vehicle.type', 'terms']);
        $business = Business::findOrFail(BusinessContext::id());
        $today = Carbon::now(VehicleStatusService::TIMEZONE)->toDateString();
        $term = RentOverview::currentTerm($a, $today);
        $rto = $a->kind === 'rent_to_own';

        $due = match ($term?->frequency) {
            'weekly' => self::WEEKDAYS[(int) $term->due_weekday] ?? null,
            'monthly' => ["Tarehe {$term->due_day} ya kila mwezi (au siku ya mwisho ya mwezi)", "Day {$term->due_day} of each month (or the month's last day)"],
            default => null,
        };

        return [
            'a' => $a,
            'business' => $business,
            'brandName' => $business->displayName(),
            'brandLogo' => BusinessLogo::pdfDataUri($business),
            'term' => $term,
            'frequency' => $term ? (self::FREQUENCY[$term->frequency] ?? [$term->frequency, $term->frequency]) : null,
            'due' => $due,
            'rto' => $rto,
            'instalments' => $rto ? (float) $a->contract_total - (float) ($a->purchase_deposit ?? 0) : null,
            'termsSw' => $business->settings['contract_terms_sw'] ?? null,
            'termsEn' => $business->settings['contract_terms_en'] ?? null,
            'printedAt' => Carbon::now(VehicleStatusService::TIMEZONE)->format('d/m/Y H:i'),
        ];
    }

    public static function money(float|string|null $v): string
    {
        return $v === null ? '—' : 'TZS '.number_format((float) $v, 0, '.', ',');
    }
}
