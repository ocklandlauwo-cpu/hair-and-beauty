<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Asset;
use App\Models\Business;
use App\Models\MachineReading;
use App\Models\Product;
use App\Models\Service;
use App\Support\BusinessContext;
use App\Support\Permissions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Stationery services and their material recipes. Reading needs sales.record (to sell them) or
 * services.manage; writing needs services.manage. No cost figures are returned here: a seller
 * sells services without seeing what their materials cost.
 */
class ServiceController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user->hasPermission('sales.record') && ! $user->hasPermission('services.manage')) {
            return Permissions::deniedResponse('services.manage');
        }
        $off = Service::activitiesOff($this->business());
        // for_sale: only what can be sold now (active, activity on).
        $forSale = $request->boolean('for_sale');

        $services = Service::with(['materials.product:id,name,unit,measure', 'tiers'])
            ->when($forSale, fn ($q) => $q->where('is_active', true)->whereNotIn('activity', $off))
            ->orderBy('activity')->orderBy('name')
            ->get();

        return response()->json(['data' => $services->map(fn (Service $s) => $this->present($s, $off))]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorizeManage($request);
        $data = $this->validated($request);

        $service = DB::transaction(function () use ($data) {
            $service = Service::create(collect($data)->except(['materials', 'tiers'])->all());
            $this->saveMaterials($service, $data['materials'] ?? []);
            $this->saveTiers($service, $data['tiers'] ?? []);

            return $service;
        });

        return response()->json(['data' => $this->present($service->load(['materials.product', 'tiers']), Service::activitiesOff($this->business()))], 201);
    }

    public function update(Request $request, Service $service): JsonResponse
    {
        $this->authorizeManage($request);
        $data = $this->validated($request, $service);

        DB::transaction(function () use ($service, $data) {
            $service->update(collect($data)->except(['materials', 'tiers'])->all());
            // Tiers, when sent, replace the service's bulk prices.
            if (array_key_exists('tiers', $data)) {
                $service->tiers()->delete();
                $this->saveTiers($service, $data['tiers'] ?? []);
            }
            // Materials, when sent, replace the whole recipe (past sales keep what they used).
            if (array_key_exists('materials', $data)) {
                $service->materials()->delete();
                $this->saveMaterials($service, $data['materials'] ?? []);
            }
        });

        return response()->json(['data' => $this->present($service->fresh()->load(['materials.product', 'tiers']), Service::activitiesOff($this->business()))]);
    }

    /** Every activity, whether it is on, and how many services it has. */
    public function activities(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user->hasPermission('sales.record') && ! $user->hasPermission('services.manage')) {
            return Permissions::deniedResponse('services.manage');
        }

        return response()->json(['data' => $this->activityList()]);
    }

    /** Switch activities on or off: `off` lists the activity codes that are off. */
    public function updateActivities(Request $request): JsonResponse
    {
        $this->authorizeManage($request);
        $data = $request->validate([
            'off' => ['present', 'array'],
            'off.*' => ['string', 'distinct', Rule::in(array_keys(Service::ACTIVITIES))],
        ]);

        // Platform table without RLS: always the caller's own business; one statement, so other
        // settings keys written at the same time are kept.
        DB::update(
            'UPDATE businesses SET settings = settings || ?::jsonb, updated_at = now() WHERE id = ?',
            [json_encode([Service::ACTIVITIES_OFF_SETTING => array_values($data['off'])]), BusinessContext::id()],
        );

        return response()->json(['data' => $this->activityList()]);
    }

    private function authorizeManage(Request $request): void
    {
        if (! $request->user()->hasPermission('services.manage')) {
            abort(Permissions::deniedResponse('services.manage'));
        }
    }

    private function business(): Business
    {
        return Business::findOrFail(BusinessContext::id());
    }

    /** @return list<array<string, mixed>> */
    private function activityList(): array
    {
        $off = Service::activitiesOff($this->business());
        $counts = Service::query()->selectRaw('activity, count(*) as n')->groupBy('activity')->pluck('n', 'activity');

        return collect(Service::ACTIVITIES)->map(fn (string $label, string $code) => [
            'code' => $code, 'label' => $label, 'is_on' => ! in_array($code, $off, true), 'services' => (int) ($counts[$code] ?? 0),
        ])->values()->all();
    }

    private function validated(Request $request, ?Service $service = null): array
    {
        $sometimes = $service ? 'sometimes' : 'required';
        $data = $request->validate([
            'name' => [$sometimes, 'string', 'max:100', Rule::unique('services', 'name')->where('business_id', BusinessContext::id())->ignore($service?->id)],
            'activity' => [$sometimes, 'string', Rule::in(array_keys(Service::ACTIVITIES))],
            'charge_unit' => [$sometimes, 'string', Rule::in(Service::CHARGE_UNITS)],
            'price' => [$sometimes, 'numeric', 'min:0', 'max:9999999999'],
            'is_active' => ['sometimes', 'boolean'],
            'materials' => ['sometimes', 'array', 'max:20'],
            'materials.*.product_id' => ['required', 'integer', 'distinct', 'exists:products,id'],
            'materials.*.quantity' => ['required', 'numeric', 'gt:0', 'max:100000'],
            'materials.*.per_sheet' => ['sometimes', 'boolean'],
            // P2-2: the machine and counter whose clicks this service's units make.
            'asset_id' => ['sometimes', 'nullable', 'integer', Rule::exists('assets', 'id')],
            'counter' => ['nullable', Rule::in(array_keys(MachineReading::COUNTERS))],
            'clicks_per_unit' => ['sometimes', 'integer', 'min:1', 'max:1000'],
            // P2-5: bulk prices, e.g. 100+ at 150 (the service's own price is 1+).
            'tiers' => ['sometimes', 'array', 'max:10'],
            'tiers.*.min_quantity' => ['required', 'integer', 'min:2', 'max:1000000', 'distinct'],
            'tiers.*.price' => ['required', 'numeric', 'min:0', 'max:9999999999'],
        ]);

        // The machine link: a machine needs one of its counters; no machine, no counter.
        if (array_key_exists('asset_id', $data) || array_key_exists('counter', $data)) {
            $assetId = array_key_exists('asset_id', $data) ? $data['asset_id'] : $service?->asset_id;
            $counter = array_key_exists('counter', $data) ? $data['counter'] : $service?->counter;
            if ($assetId === null) {
                $data['asset_id'] = null;
                $data['counter'] = null;
            } else {
                if ($counter === null) {
                    throw ValidationException::withMessages(['counter' => 'Choose the counter this service uses on the machine.']);
                }
                $asset = Asset::findOrFail($assetId);
                if (! ($counter === 'colour' ? $asset->has_colour_counter : $asset->has_bw_counter)) {
                    throw ValidationException::withMessages(['counter' => "{$asset->code} has no ".strtolower(MachineReading::COUNTERS[$counter]).' counter.']);
                }
                $data['asset_id'] = $assetId;
                $data['counter'] = $counter;
            }
        }

        // A product counted in pieces is used in whole pieces.
        $measures = Product::whereIn('id', array_column($data['materials'] ?? [], 'product_id'))->pluck('measure', 'id');
        foreach ($data['materials'] ?? [] as $i => $m) {
            if (($measures[$m['product_id']] ?? 'piece') === 'piece' && floor((float) $m['quantity']) != (float) $m['quantity']) {
                throw ValidationException::withMessages(["materials.{$i}.quantity" => 'This product is counted in whole pieces.']);
            }
        }

        return $data;
    }

    private function saveTiers(Service $service, array $tiers): void
    {
        foreach ($tiers as $t) {
            $service->tiers()->create(['min_quantity' => (int) $t['min_quantity'], 'price' => $t['price']]);
        }
    }

    private function saveMaterials(Service $service, array $materials): void
    {
        foreach ($materials as $m) {
            $service->materials()->create([
                'product_id' => $m['product_id'],
                'quantity' => $m['quantity'],
                'per_sheet' => (bool) ($m['per_sheet'] ?? false),
            ]);
        }
    }

    /** @param list<string> $off */
    private function present(Service $s, array $off): array
    {
        return [
            'id' => $s->id,
            'name' => $s->name,
            'activity' => $s->activity,
            'activity_label' => Service::ACTIVITIES[$s->activity] ?? $s->activity,
            'activity_on' => ! in_array($s->activity, $off, true),
            'charge_unit' => $s->charge_unit,
            'price' => $s->price,
            'is_active' => $s->is_active,
            'asset_id' => $s->asset_id,
            'counter' => $s->counter,
            'clicks_per_unit' => $s->clicks_per_unit,
            'has_per_sheet' => $s->materials->contains(fn ($m) => $m->per_sheet),
            'tiers' => $s->tiers->sortBy('min_quantity')->map(fn ($t) => ['min_quantity' => $t->min_quantity, 'price' => $t->price])->values(),
            'materials' => $s->materials->map(fn ($m) => [
                'product_id' => $m->product_id,
                'product_name' => $m->product?->name ?? '—',
                'unit' => $m->product?->unit,
                'quantity' => $m->quantity,
                'per_sheet' => $m->per_sheet,
            ])->values(),
        ];
    }
}
