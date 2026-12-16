<?php

namespace App\Http\Controllers\Api\V1\Fleet;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\Driver;
use App\Models\PaymentMethod;
use App\Models\RentalAgreement;
use App\Models\RentPayment;
use App\Models\Vehicle;
use App\Models\VehicleExpense;
use App\Services\BusinessLogo;
use App\Services\Fleet\FleetFinance;
use App\Services\Rent\RentLedger;
use App\Support\BusinessContext;
use App\Support\Permissions;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Vehicle reports (V6, SRS FR-18): one generic shape {title, subtitle, columns, rows, totals} per report,
 * returned as JSON, CSV (UTF-8 with BOM, opens in Excel) or PDF. Column types: text | date | money | int.
 */
class VehicleReportController extends Controller
{
    public const REPORTS = ['collections', 'arrears', 'expenses', 'profitability', 'driver-statement', 'rent-to-own'];

    /** report => permissions it needs (all of them) */
    private const PERMISSIONS = [
        'collections' => ['rent.view'],
        'arrears' => ['rent.view'],
        'expenses' => ['fleet.view'],
        'profitability' => ['rent.view', 'fleet.view'],
        'driver-statement' => ['rent.view'],
        'rent-to-own' => ['rent.view'],
    ];

    public function show(Request $request, string $report): Response
    {
        if (! in_array($report, self::REPORTS, true)) {
            abort(404);
        }
        foreach (self::PERMISSIONS[$report] as $perm) {
            if (! $request->user()->hasPermission($perm)) {
                return Permissions::deniedResponse($perm);
            }
        }
        $f = $request->validate([
            'vehicle_id' => ['nullable', 'integer'],
            'driver_id' => ['nullable', 'integer'],
            'format' => ['nullable', Rule::in(['json', 'csv', 'pdf'])],
        ]);
        ['from' => $from, 'to' => $to] = VehicleDashboardController::period($request);
        $vehicleId = isset($f['vehicle_id']) ? (int) $f['vehicle_id'] : null;
        $driverId = isset($f['driver_id']) ? (int) $f['driver_id'] : null;

        $data = match ($report) {
            'collections' => $this->collections($from, $to, $vehicleId, $driverId),
            'arrears' => $this->arrears($vehicleId, $driverId),
            'expenses' => $this->expenses($from, $to, $vehicleId),
            'profitability' => $this->profitability($from, $to, $vehicleId),
            'driver-statement' => $this->driverStatement($from, $to, $driverId),
            'rent-to-own' => $this->rentToOwn($vehicleId, $driverId),
        };
        $data['period'] = ['from' => $from, 'to' => $to];

        return match ($f['format'] ?? 'json') {
            'csv' => $this->csv($data, "{$report}-{$from}-{$to}.csv"),
            'pdf' => $this->pdf($data, "{$report}-{$from}-{$to}.pdf"),
            default => response()->json(['data' => $data]),
        };
    }

    private static function col(string $key, string $label, string $type = 'text'): array
    {
        return ['key' => $key, 'label' => $label, 'type' => $type];
    }

    private function collections(string $from, string $to, ?int $vehicleId, ?int $driverId): array
    {
        $payments = RentPayment::counted()->with(['driver:id,full_name'])
            ->whereBetween('paid_on', [$from, $to])
            ->when($driverId, fn ($q, $v) => $q->where('driver_id', $v))
            ->orderBy('paid_on')->orderBy('id')->get();
        $agreements = RentalAgreement::whereIn('id', $payments->pluck('rental_agreement_id')->unique()->all())->get();
        $segments = RentLedger::vehicleSegments($agreements, FleetFinance::today());
        $plates = Vehicle::pluck('plate_number', 'id');
        $methods = PaymentMethod::pluck('name', 'code');

        $rows = [];
        foreach ($payments as $p) {
            $vid = FleetFinance::vehicleOn($segments[$p->rental_agreement_id] ?? [], $p->paid_on->toDateString());
            if ($vehicleId !== null && $vid !== $vehicleId) {
                continue;
            }
            $rows[] = [
                'date' => $p->paid_on->toDateString(), 'receipt' => $p->receipt_no, 'driver' => $p->driver?->full_name,
                'vehicle' => $vid ? ($plates[$vid] ?? null) : null, 'method' => $methods[$p->payment_method] ?? $p->payment_method,
                'reference' => $p->reference, 'amount' => (float) $p->amount,
            ];
        }

        return [
            'title' => 'Rent collections',
            'subtitle' => 'Approved payments received in the period (voided payments excluded).',
            'columns' => [
                self::col('date', 'Date', 'date'), self::col('receipt', 'Receipt'), self::col('driver', 'Driver'),
                self::col('vehicle', 'Vehicle'), self::col('method', 'Method'), self::col('reference', 'Reference'),
                self::col('amount', 'Amount', 'money'),
            ],
            'rows' => $rows,
            'totals' => ['amount' => round(array_sum(array_column($rows, 'amount')), 2)],
        ];
    }

    private function arrears(?int $vehicleId, ?int $driverId): array
    {
        $rows = array_map(fn ($r) => [
            'driver' => $r['driver']['full_name'] ?? null, 'phone' => $r['driver']['phone'] ?? null,
            'vehicle' => $r['vehicle']['plate_number'] ?? null, 'status' => $r['status'] === 'ended' ? 'Ended' : 'Active',
            'b1' => $r['buckets']['1-7'], 'b2' => $r['buckets']['8-30'], 'b3' => $r['buckets']['31-60'], 'b4' => $r['buckets']['60+'],
            'total' => $r['total'], 'oldest' => $r['oldest_due_on'],
        ], FleetFinance::aging($vehicleId, $driverId));

        $sum = fn (string $k) => round(array_sum(array_column($rows, $k)), 2);

        return [
            'title' => 'Arrears aging',
            'subtitle' => 'Rent owed today, by how many days it has been overdue (the period dates do not apply).',
            'columns' => [
                self::col('driver', 'Driver'), self::col('phone', 'Phone'), self::col('vehicle', 'Vehicle'), self::col('status', 'Agreement'),
                self::col('b1', '1–7 days', 'money'), self::col('b2', '8–30 days', 'money'), self::col('b3', '31–60 days', 'money'),
                self::col('b4', 'Over 60 days', 'money'), self::col('total', 'Total owed', 'money'), self::col('oldest', 'Oldest due', 'date'),
            ],
            'rows' => $rows,
            'totals' => ['b1' => $sum('b1'), 'b2' => $sum('b2'), 'b3' => $sum('b3'), 'b4' => $sum('b4'), 'total' => $sum('total')],
        ];
    }

    private function expenses(string $from, string $to, ?int $vehicleId): array
    {
        $labels = ['accident_recovery' => 'Accident recovery'];
        $methods = PaymentMethod::pluck('name', 'code');
        $rows = VehicleExpense::with(['vehicle:id,plate_number', 'driver:id,full_name'])->whereNull('voided_at')
            ->whereBetween('spent_on', [$from, $to])
            ->when($vehicleId, fn ($q, $v) => $q->where('vehicle_id', $v))
            ->orderBy('spent_on')->orderBy('id')->get()
            ->map(fn (VehicleExpense $e) => [
                'date' => $e->spent_on->toDateString(),
                'vehicle' => $e->vehicle?->plate_number ?? 'Whole business',
                'category' => $labels[$e->category] ?? ucfirst($e->category),
                'description' => $e->description,
                'paid_by' => $e->borne_by === 'driver' ? 'Driver'.($e->driver ? " ({$e->driver->full_name})" : '') : 'Business',
                'method' => $e->payment_method ? ($methods[$e->payment_method] ?? $e->payment_method) : null,
                'reference' => $e->reference,
                'amount' => (float) $e->amount,
                'business_amount' => $e->borne_by === 'business' ? (float) $e->amount : 0.0,
            ])->all();

        return [
            'title' => 'Vehicle expenses',
            'subtitle' => 'Expenses in the period (voided ones excluded). "Paid by business" is what counts against profit.',
            'columns' => [
                self::col('date', 'Date', 'date'), self::col('vehicle', 'Vehicle'), self::col('category', 'Category'),
                self::col('description', 'Description'), self::col('paid_by', 'Paid for by'), self::col('method', 'Method'),
                self::col('reference', 'Reference'), self::col('amount', 'Amount', 'money'), self::col('business_amount', 'Paid by business', 'money'),
            ],
            'rows' => $rows,
            'totals' => [
                'amount' => round(array_sum(array_column($rows, 'amount')), 2),
                'business_amount' => round(array_sum(array_column($rows, 'business_amount')), 2),
            ],
        ];
    }

    private function profitability(string $from, string $to, ?int $vehicleId): array
    {
        $rows = array_map(fn ($r) => [
            'vehicle' => $r['vehicle']['plate_number'] ?? 'Whole business (no vehicle)',
            'collected' => $r['collected'], 'expenses' => $r['expenses'], 'net' => $r['net'], 'arrears' => $r['arrears'],
        ], FleetFinance::performance($from, $to, $vehicleId));
        $sum = fn (string $k) => round(array_sum(array_column($rows, $k)), 2);

        return [
            'title' => 'Vehicle profitability',
            'subtitle' => 'Rent collected minus expenses paid by the business, per vehicle. Arrears are as of today.',
            'columns' => [
                self::col('vehicle', 'Vehicle'), self::col('collected', 'Rent collected', 'money'), self::col('expenses', 'Expenses', 'money'),
                self::col('net', 'Net', 'money'), self::col('arrears', 'Arrears today', 'money'),
            ],
            'rows' => $rows,
            'totals' => ['collected' => $sum('collected'), 'expenses' => $sum('expenses'), 'net' => $sum('net'), 'arrears' => $sum('arrears')],
        ];
    }

    /**
     * One driver's rent dues and payments in the period with a running balance (due minus paid), starting
     * from the balance carried in from before the period.
     */
    private function driverStatement(string $from, string $to, ?int $driverId): array
    {
        if ($driverId === null) {
            throw ValidationException::withMessages(['driver_id' => 'Choose the driver.']);
        }
        $driver = Driver::find($driverId);
        if ($driver === null) {
            throw ValidationException::withMessages(['driver_id' => 'The selected driver is invalid.']);
        }

        $agreements = RentalAgreement::with(['terms', 'vehicle:id,plate_number'])->where('driver_id', $driver->id)->get();
        $ledgers = RentLedger::forMany($agreements);
        $events = [];
        $opening = 0.0;
        foreach ($agreements as $a) {
            foreach ($ledgers[$a->id]['periods'] as $p) {
                if ($p['due_on'] > FleetFinance::today() || $p['due'] <= 0) {
                    continue; // the current (not yet due) period and fully paused ones
                }
                if ($p['due_on'] < $from) {
                    $opening += $p['due'];
                } elseif ($p['due_on'] <= $to) {
                    $label = $p['start'] === $p['end'] ? $p['start'] : "{$p['start']} – {$p['end']}";
                    $events[] = ['date' => $p['due_on'], 'order' => 0, 'description' => "Rent {$label}".($a->vehicle ? " ({$a->vehicle->plate_number})" : '').($p['paused_days'] > 0 ? ", {$p['paused_days']} day(s) paused" : ''), 'due' => $p['due'], 'paid' => 0.0];
                }
            }
        }
        $methods = PaymentMethod::pluck('name', 'code');
        $payments = RentPayment::counted()->whereIn('rental_agreement_id', $agreements->pluck('id')->all())->where('paid_on', '<=', $to)->get();
        foreach ($payments as $pay) {
            $date = $pay->paid_on->toDateString();
            if ($date < $from) {
                $opening -= (float) $pay->amount;
            } else {
                $events[] = ['date' => $date, 'order' => 1, 'description' => 'Payment '.$pay->receipt_no.' · '.($methods[$pay->payment_method] ?? $pay->payment_method).($pay->reference ? " · {$pay->reference}" : ''), 'due' => 0.0, 'paid' => (float) $pay->amount];
            }
        }
        usort($events, fn ($x, $y) => [$x['date'], $x['order']] <=> [$y['date'], $y['order']]);

        $balance = round($opening, 2);
        $rows = [['date' => $from, 'description' => 'Balance brought forward', 'due' => null, 'paid' => null, 'balance' => $balance]];
        foreach ($events as $e) {
            $balance = round($balance + $e['due'] - $e['paid'], 2);
            $rows[] = ['date' => $e['date'], 'description' => $e['description'], 'due' => $e['due'] ?: null, 'paid' => $e['paid'] ?: null, 'balance' => $balance];
        }

        $totals = $ledgers === [] ? ['arrears' => 0, 'credit' => 0] : [
            'arrears' => round(array_sum(array_map(fn ($l) => $l['totals']['arrears'], $ledgers)), 2),
            'credit' => round(array_sum(array_map(fn ($l) => $l['totals']['credit'], $ledgers)), 2),
        ];

        return [
            'title' => 'Driver statement: '.$driver->full_name,
            'subtitle' => 'Rent due and approved payments; balance = due minus paid (negative = paid ahead). Today the driver owes '
                .number_format($totals['arrears']).' past grace and is '.number_format($totals['credit']).' ahead.',
            'columns' => [
                self::col('date', 'Date', 'date'), self::col('description', 'Description'), self::col('due', 'Due', 'money'),
                self::col('paid', 'Paid', 'money'), self::col('balance', 'Balance', 'money'),
            ],
            'rows' => $rows,
            'totals' => [
                'due' => round(array_sum(array_column($events, 'due')), 2),
                'paid' => round(array_sum(array_column($events, 'paid')), 2),
                'balance' => $balance,
            ],
        ];
    }

    /** Every rent-to-own contract with its progress today (the period dates do not apply). */
    private function rentToOwn(?int $vehicleId, ?int $driverId): array
    {
        $agreements = RentalAgreement::with(['terms', 'driver:id,full_name', 'vehicle:id,plate_number'])
            ->where('kind', 'rent_to_own')
            ->when($vehicleId, fn ($q, $v) => $q->where('vehicle_id', $v))
            ->when($driverId, fn ($q, $v) => $q->where('driver_id', $v))
            ->orderByRaw("CASE status WHEN 'active' THEN 0 WHEN 'completed' THEN 1 ELSE 2 END")->orderBy('starts_on')->get();
        $ledgers = RentLedger::forMany($agreements);
        $label = ['active' => 'Active', 'ended' => 'Ended', 'completed' => 'Transferred'];

        $rows = $agreements->map(function (RentalAgreement $a) use ($ledgers, $label) {
            $t = $ledgers[$a->id]['totals'];

            return [
                'driver' => $a->driver?->full_name, 'vehicle' => $a->vehicle?->plate_number, 'starts_on' => $a->starts_on->toDateString(),
                'total' => (float) $a->contract_total, 'deposit' => (float) $a->purchase_deposit, 'paid' => $t['paid'],
                'remaining' => $t['remaining'], 'arrears' => $t['arrears'], 'expected' => $t['expected_payoff_on'],
                'status' => $label[$a->status] ?? $a->status,
            ];
        })->all();
        $sum = fn (string $k) => round(array_sum(array_column($rows, $k)), 2);

        return [
            'title' => 'Rent-to-own contracts',
            'subtitle' => 'Each contract today: total, paid (approved payments), remaining to own, arrears and the expected payoff date at the current instalment.',
            'columns' => [
                self::col('driver', 'Driver'), self::col('vehicle', 'Vehicle'), self::col('starts_on', 'Started', 'date'),
                self::col('total', 'Contract total', 'money'), self::col('deposit', 'Purchase deposit', 'money'), self::col('paid', 'Paid', 'money'),
                self::col('remaining', 'Remaining', 'money'), self::col('arrears', 'Arrears', 'money'), self::col('expected', 'Expected payoff', 'date'),
                self::col('status', 'Status'),
            ],
            'rows' => $rows,
            'totals' => ['total' => $sum('total'), 'deposit' => $sum('deposit'), 'paid' => $sum('paid'), 'remaining' => $sum('remaining'), 'arrears' => $sum('arrears')],
        ];
    }

    private function csv(array $data, string $filename): Response
    {
        $out = fopen('php://temp', 'r+');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, array_column($data['columns'], 'label'));
        foreach ($data['rows'] as $row) {
            fputcsv($out, array_map(fn ($c) => self::plain($row[$c['key']] ?? null), $data['columns']));
        }
        if ($data['totals'] !== []) {
            fputcsv($out, array_map(fn ($c, $i) => $i === 0 ? 'Total' : self::plain($data['totals'][$c['key']] ?? null), $data['columns'], array_keys($data['columns'])));
        }
        rewind($out);
        $body = stream_get_contents($out);
        fclose($out);

        return response($body, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
    }

    /** CSV cell: numbers plain (no separators), text as is; a leading =,+,-,@ is quoted against formula injection. */
    private static function plain(mixed $v): string
    {
        if ($v === null) {
            return '';
        }
        if (is_float($v) || is_int($v)) {
            return rtrim(rtrim(number_format((float) $v, 2, '.', ''), '0'), '.');
        }
        $s = (string) $v;

        return preg_match('/^[=+\-@\t\r]/', $s) ? "'".$s : $s;
    }

    private function pdf(array $data, string $filename): Response
    {
        $business = Business::findOrFail(BusinessContext::id());
        $view = [
            'report' => $data,
            'brandName' => $business->displayName(),
            'brandLogo' => BusinessLogo::pdfDataUri($business),
            'printedAt' => Carbon::now('Africa/Dar_es_Salaam')->format('d/m/Y H:i'),
        ];
        $render = fn (array $d) => Pdf::loadView('reports.fleet', $d)->setPaper('a4', 'landscape')->output();
        try {
            $bytes = $render($view);
        } catch (\Throwable $e) {
            if (empty($view['brandLogo'])) {
                throw $e;
            }
            report($e);
            $bytes = $render(['brandLogo' => null] + $view);
        }

        return response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
    }

}
