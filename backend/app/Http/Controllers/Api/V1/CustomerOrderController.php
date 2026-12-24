<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\CustomerOrder;
use App\Models\OrderPayment;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Service;
use App\Models\User;
use App\Rules\ActivePaymentMethod;
use App\Rules\Quantity;
use App\Services\Sales\RecordSale;
use App\Services\Sms\OrderSms;
use App\Services\Sms\SmsException;
use App\Support\Money;
use App\Support\Permissions;
use App\Support\PriceBook;
use App\Support\Subscription\Entitlements;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Stationery customer orders (P2-4). orders.manage takes and progresses orders and their payments
 * (a seller only at their own shop); orders.cancel cancels, refunds and voids payments.
 *
 * Quotation → confirmed → in progress → completed → delivered; cancelled before completion.
 * Completing records the sale (stock and service materials leave the shop; revenue counts that
 * day) at the quoted prices. Payments are the money in, on the day each is received; the order's
 * sale is marked so that it is not counted again. Debt = completed or delivered totals − payments.
 */
class CustomerOrderController extends Controller
{
    private const WITH = ['client:id,name,phone', 'location:id,name', 'assignee:id,name', 'lines.product:id,name,unit,pack_name,pack_size', 'lines.service:id,name,charge_unit', 'payments.receiver:id,name'];

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $this->requireAny($user, 'orders.manage', 'orders.cancel');
        $data = $request->validate([
            'status' => ['nullable', Rule::in([...CustomerOrder::STATUSES, 'open', 'debt'])],
            'client_id' => ['nullable', 'integer'],
            'from' => ['nullable', 'date'], 'to' => ['nullable', 'date', 'after_or_equal:from'],
        ]);

        $orders = CustomerOrder::with(self::WITH)
            ->when($user->role !== 'admin', fn ($q) => $q->where('location_id', $user->location_id))
            ->when(($data['status'] ?? null) === 'open', fn ($q) => $q->whereIn('status', ['quotation', 'confirmed', 'in_progress']))
            ->when(($data['status'] ?? null) === 'debt', fn ($q) => $q->whereIn('status', CustomerOrder::DEBT))
            ->when(in_array($data['status'] ?? null, CustomerOrder::STATUSES, true), fn ($q) => $q->where('status', $data['status']))
            ->when($data['client_id'] ?? null, fn ($q, $id) => $q->where('client_id', $id))
            ->when($data['from'] ?? null, fn ($q, $d) => $q->whereDate('created_at', '>=', $d))
            ->when($data['to'] ?? null, fn ($q, $d) => $q->whereDate('created_at', '<=', $d))
            ->orderByDesc('id')->limit(300)->get();
        if (($data['status'] ?? null) === 'debt') {
            $orders = $orders->filter(fn (CustomerOrder $o) => bccomp($o->balance(), '0', 2) > 0);
        }

        return response()->json(['data' => $orders->map(fn (CustomerOrder $o) => $this->present($o))->values()]);
    }

    public function show(Request $request, CustomerOrder $order): JsonResponse
    {
        $this->requireAny($request->user(), 'orders.manage', 'orders.cancel');
        $this->assertOwnShop($request->user(), $order);

        return response()->json(['data' => $this->present($order->load(self::WITH), true)]);
    }

    /** A new order starts as a quotation, priced now. */
    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        $this->requireAny($user, 'orders.manage');
        $data = $this->validatedOrder($request);
        [$lines, $total] = $this->priceLines($user, $data, (int) $data['client_id']);
        // A seller's own shop; an admin picks one, or the only active shop is used.
        $locationId = $user->role === 'admin'
            ? ($data['location_id'] ?? $this->onlyShop())
            : $user->location_id;
        if ($locationId === null) {
            throw ValidationException::withMessages(['location_id' => 'Choose the shop taking the order.']);
        }
        $this->assertClientAtShop((int) $data['client_id'], (int) $locationId);

        $order = DB::transaction(function () use ($data, $user, $locationId, $lines, $total) {
            $order = CustomerOrder::create([
                'location_id' => $locationId, 'client_id' => $data['client_id'], 'status' => 'quotation',
                'due_date' => $data['due_date'] ?? null, 'assigned_user_id' => $data['assigned_user_id'] ?? null,
                'notes' => $this->clean($data['notes'] ?? null), 'total' => $total, 'created_by' => $user->id,
            ]);
            $order->lines()->createMany($lines);

            return $order;
        });

        return response()->json(['data' => $this->present($order->fresh()->load(self::WITH), true)], 201);
    }

    /** A quotation can be changed (lines re-priced); after confirmation only the deadline, employee and notes. */
    public function update(Request $request, CustomerOrder $order): JsonResponse
    {
        $user = $request->user();
        $this->requireAny($user, 'orders.manage');
        $this->assertOwnShop($user, $order);
        $data = $this->validatedOrder($request, partial: true);

        DB::transaction(function () use ($order, $data, $user) {
            // The status is checked on the locked row, so a confirmation at the same moment cannot slip past.
            $order = CustomerOrder::whereKey($order->id)->lockForUpdate()->firstOrFail();
            if (! in_array($order->status, ['quotation', 'confirmed', 'in_progress'], true)) {
                throw ValidationException::withMessages(['status' => 'A '.str_replace('_', ' ', $order->status).' order cannot be changed.']);
            }
            $quotation = $order->status === 'quotation';
            if (! $quotation && (array_key_exists('items', $data) || array_key_exists('services', $data) || array_key_exists('client_id', $data))) {
                throw ValidationException::withMessages(['items' => 'Lines and customer can be changed only while the order is a quotation.']);
            }
            if (array_key_exists('client_id', $data)) {
                $this->assertClientAtShop((int) $data['client_id'], (int) $order->location_id);
            }
            $values = array_intersect_key($data, array_flip(['due_date', 'assigned_user_id', 'client_id']));
            if (array_key_exists('notes', $data)) {
                $values['notes'] = $this->clean($data['notes']);
            }
            // A new customer re-prices the quotation (their agreed prices), even when no lines are sent.
            $clientChanged = array_key_exists('client_id', $data) && (int) $data['client_id'] !== (int) $order->client_id;
            if ($quotation && $clientChanged && ! array_key_exists('items', $data) && ! array_key_exists('services', $data)) {
                $order->load('lines');
                $data['items'] = $order->lines->whereNotNull('product_id')->map(fn ($l) => [
                    'product_id' => $l->product_id, 'quantity' => (string) $l->quantity, 'unit' => $l->unit,
                ])->values()->all();
                $data['services'] = $order->lines->whereNotNull('service_id')->map(fn ($l) => [
                    'service_id' => $l->service_id, 'quantity' => (int) $l->quantity, 'duplex' => $l->duplex,
                ])->values()->all();
            }
            if ($quotation && (array_key_exists('items', $data) || array_key_exists('services', $data))) {
                [$lines, $total] = $this->priceLines($user, $data + ['items' => [], 'services' => []], (int) ($data['client_id'] ?? $order->client_id));
                $order->lines()->delete();
                $order->lines()->createMany($lines);
                $values['total'] = $total;
            }
            $order->update($values);
        });

        return response()->json(['data' => $this->present($order->fresh()->load(self::WITH), true)]);
    }

    public function confirm(Request $request, CustomerOrder $order): JsonResponse
    {
        return $this->move($request, $order, ['quotation'], 'confirmed', ['confirmed_at' => now()]);
    }

    public function start(Request $request, CustomerOrder $order): JsonResponse
    {
        $assignee = $request->validate(['assigned_user_id' => ['nullable', 'integer', Rule::exists('users', 'id')->where('business_id', $request->user()->business_id)]])['assigned_user_id'] ?? null;

        return $this->move($request, $order, ['confirmed'], 'in_progress', $assignee ? ['assigned_user_id' => $assignee] : []);
    }

    /** Completing records the sale at the quoted prices: stock and materials leave the shop now. */
    public function complete(Request $request, CustomerOrder $order): JsonResponse
    {
        $user = $request->user();
        $this->requireAny($user, 'orders.manage');
        $this->assertOwnShop($user, $order);

        DB::transaction(function () use ($order, $user) {
            $order = CustomerOrder::with('lines')->whereKey($order->id)->lockForUpdate()->firstOrFail();
            $this->assertStatus($order, ['confirmed', 'in_progress'], 'completed');
            $items = $order->lines->whereNotNull('product_id')->map(fn ($l) => [
                'product_id' => $l->product_id, 'quantity' => (string) $l->quantity, 'unit' => $l->unit, 'unit_price' => (string) $l->unit_price,
            ])->values()->all();
            $services = $order->lines->whereNotNull('service_id')->map(fn ($l) => [
                'service_id' => $l->service_id, 'quantity' => (int) $l->quantity, 'duplex' => $l->duplex, 'unit_price' => (string) $l->unit_price,
            ])->values()->all();
            $sale = app(RecordSale::class)->record($user, [
                'items' => $items, 'services' => $services, 'client_id' => $order->client_id,
                'payment_method' => 'customer_order', 'sale_date' => today()->toDateString(), 'discount_amount' => 0,
            ], ['location_id' => $order->location_id, 'exact_prices' => true, 'customer_order_id' => $order->id]);
            $order->update(['status' => 'completed', 'sale_id' => $sale->id, 'completed_at' => now(), 'completed_by' => $user->id]);
        });
        // After the commit: an SMS problem never undoes the completion (it is recorded on the order).
        app(OrderSms::class)->sendReady($order->fresh(), $user);

        return response()->json(['data' => $this->present($order->fresh()->load(self::WITH), true)]);
    }

    /** Handed over with a receipt; a balance left is customer debt. */
    public function deliver(Request $request, CustomerOrder $order): JsonResponse
    {
        return $this->move($request, $order, ['completed'], 'delivered', ['delivered_at' => now(), 'delivered_by' => $request->user()->id]);
    }

    /** Cancel before completion; refund all or part of what was paid (the rest is a kept deposit). */
    public function cancel(Request $request, CustomerOrder $order): JsonResponse
    {
        $user = $request->user();
        $this->requireAny($user, 'orders.cancel');
        $data = $request->validate([
            'reason' => ['required', 'string', 'max:255'],
            'refund_amount' => ['nullable', 'numeric', 'min:0'],
            'refund_method' => ['nullable', 'required_with:refund_amount', 'string', new ActivePaymentMethod],
        ]);

        DB::transaction(function () use ($order, $user, $data) {
            $order = CustomerOrder::with('payments')->whereKey($order->id)->lockForUpdate()->firstOrFail();
            $this->assertStatus($order, ['quotation', 'confirmed', 'in_progress'], 'cancelled');
            $refund = number_format((float) ($data['refund_amount'] ?? 0), 2, '.', '');
            if (bccomp($refund, $order->paid(), 2) > 0) {
                throw ValidationException::withMessages(['refund_amount' => "The refund cannot be more than what was paid ({$order->paid()})."]);
            }
            if (bccomp($refund, '0', 2) > 0) {
                $order->payments()->create([
                    'location_id' => $order->location_id, 'kind' => 'refund', 'amount' => bcmul($refund, '-1', 2),
                    'payment_method' => $data['refund_method'], 'paid_on' => today()->toDateString(), 'received_by' => $user->id,
                ]);
            }
            $order->update(['status' => 'cancelled', 'cancelled_at' => now(), 'cancelled_by' => $user->id, 'cancel_reason' => trim($data['reason'])]);
        });

        return response()->json(['data' => $this->present($order->fresh()->load(self::WITH), true)]);
    }

    /** A deposit, part payment or the balance: never more than what is still owed. */
    public function pay(Request $request, CustomerOrder $order): JsonResponse
    {
        $user = $request->user();
        $this->requireAny($user, 'orders.manage');
        $this->assertOwnShop($user, $order);
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'gt:0', 'max:9999999999'],
            'payment_method' => ['required', 'string', new ActivePaymentMethod],
            'paid_on' => ['nullable', 'date', 'before_or_equal:today'],
        ]);

        DB::transaction(function () use ($order, $user, $data) {
            $order = CustomerOrder::with('payments')->whereKey($order->id)->lockForUpdate()->firstOrFail();
            if (! in_array($order->status, CustomerOrder::PAYABLE, true)) {
                throw ValidationException::withMessages(['status' => $order->status === 'quotation'
                    ? 'Confirm the quotation before taking a payment.'
                    : 'A cancelled order takes no payments.']);
            }
            $amount = number_format((float) $data['amount'], 2, '.', '');
            if (bccomp($amount, $order->balance(), 2) > 0) {
                throw ValidationException::withMessages(['amount' => "The payment cannot be more than the balance ({$order->balance()})."]);
            }
            $order->payments()->create([
                'location_id' => $order->location_id, 'kind' => 'payment', 'amount' => $amount, 'payment_method' => $data['payment_method'],
                'paid_on' => $data['paid_on'] ?? today()->toDateString(), 'received_by' => $user->id,
            ]);
        });

        return response()->json(['data' => $this->present($order->fresh()->load(self::WITH), true)], 201);
    }

    /** The owner voids a wrong payment with a reason; it stays on record. */
    public function voidPayment(Request $request, CustomerOrder $order, OrderPayment $payment): JsonResponse
    {
        $user = $request->user();
        $this->requireAny($user, 'orders.cancel');
        $reason = $request->validate(['reason' => ['required', 'string', 'max:255']])['reason'];
        if ((int) $payment->customer_order_id !== (int) $order->id) {
            abort(404);
        }
        DB::transaction(function () use ($payment, $user, $reason) {
            $payment = OrderPayment::whereKey($payment->id)->lockForUpdate()->firstOrFail();
            if ($payment->voided_at !== null) {
                throw ValidationException::withMessages(['payment' => 'This payment is already voided.']);
            }
            $payment->update(['voided_at' => now(), 'voided_by' => $user->id, 'void_reason' => trim($reason)]);
        });

        return response()->json(['data' => $this->present($order->fresh()->load(self::WITH), true)]);
    }

    /** The owner sends a debt reminder SMS now (at most once a day per order). */
    public function remind(Request $request, CustomerOrder $order): JsonResponse
    {
        $user = $request->user();
        $this->requireAny($user, 'orders.cancel');
        try {
            $out = app(OrderSms::class)->remind($order, false, $user);
        } catch (SmsException|\InvalidArgumentException $e) {
            throw ValidationException::withMessages(['sms' => $e->getMessage()]);
        }
        if ($out->sent !== 1) {
            throw ValidationException::withMessages(['sms' => 'The SMS provider did not accept the message.']);
        }

        return response()->json(['data' => $this->present($order->fresh()->load(self::WITH), true)]);
    }

    /** Orders by status, payments received by method, and customer debt (with overdue) for a period. */
    public function report(Request $request): JsonResponse
    {
        $this->requireAny($request->user(), 'orders.cancel');
        $data = $request->validate(['from' => ['nullable', 'date'], 'to' => ['nullable', 'date', 'after_or_equal:from']]);
        $from = $data['from'] ?? now()->startOfMonth()->toDateString();
        $to = $data['to'] ?? today()->toDateString();
        $fmt = fn ($v) => number_format((float) $v, 2, '.', '');

        $byStatus = DB::table('customer_orders')->whereBetween(DB::raw('created_at::date'), [$from, $to])
            ->groupBy('status')->selectRaw('status, count(*) AS n, sum(total) AS total')->get()
            ->map(fn ($r) => ['status' => $r->status, 'orders' => (int) $r->n, 'total' => $fmt($r->total)])->values();
        $names = PaymentMethod::query()->pluck('name', 'code');
        $payments = DB::table('order_payments')->whereNull('voided_at')->whereBetween('paid_on', [$from, $to])
            ->groupBy('payment_method')->selectRaw('payment_method, sum(amount) AS amount')->get()
            ->map(fn ($r) => ['payment_method' => $r->payment_method, 'name' => $names[$r->payment_method] ?? $r->payment_method, 'amount' => $fmt($r->amount)])->values();

        $debts = CustomerOrder::with(['client:id,name,phone', 'payments'])->whereIn('status', CustomerOrder::DEBT)->get()
            ->map(fn (CustomerOrder $o) => ['order' => $o, 'balance' => $o->balance()])
            ->filter(fn ($r) => bccomp($r['balance'], '0', 2) > 0);
        $debt = $debts->groupBy(fn ($r) => $r['order']->client_id)->map(fn ($g) => [
            'client_id' => $g->first()['order']->client_id,
            'order_ids' => $g->map(fn ($r) => $r['order']->id)->values()->all(),
            'client_name' => $g->first()['order']->client?->name,
            'phone' => $g->first()['order']->client?->phone,
            'orders' => $g->count(),
            'balance' => $fmt($g->sum(fn ($r) => (float) $r['balance'])),
            'overdue' => $fmt($g->filter(fn ($r) => $r['order']->due_date !== null && $r['order']->due_date->lt(today()))->sum(fn ($r) => (float) $r['balance'])),
        ])->sortByDesc(fn ($r) => (float) $r['balance'])->values();

        return response()->json(['data' => [
            'period' => ['from' => $from, 'to' => $to],
            'by_status' => $byStatus,
            'payments' => $payments,
            'payments_total' => $fmt($payments->sum(fn ($r) => (float) $r['amount'])),
            'debt' => $debt,
            'debt_total' => $fmt($debt->sum(fn ($r) => (float) $r['balance'])),
        ]]);
    }

    /** Moves an order from one of $from to $to (orders.manage, own shop). */
    private function move(Request $request, CustomerOrder $order, array $from, string $to, array $extra): JsonResponse
    {
        $user = $request->user();
        $this->requireAny($user, 'orders.manage');
        $this->assertOwnShop($user, $order);
        DB::transaction(function () use ($order, $from, $to, $extra) {
            $order = CustomerOrder::whereKey($order->id)->lockForUpdate()->firstOrFail();
            $this->assertStatus($order, $from, $to);
            $order->update(['status' => $to] + $extra);
        });

        return response()->json(['data' => $this->present($order->fresh()->load(self::WITH), true)]);
    }

    private function assertStatus(CustomerOrder $order, array $from, string $to): void
    {
        if (! in_array($order->status, $from, true)) {
            $label = fn (string $s) => str_replace('_', ' ', $s);
            throw ValidationException::withMessages(['status' => "A {$label($order->status)} order cannot be {$label($to)}."]);
        }
    }

    private function assertOwnShop(User $user, CustomerOrder $order): void
    {
        if ($user->role !== 'admin' && (int) $order->location_id !== (int) $user->location_id) {
            abort(404);
        }
    }

    private function validatedOrder(Request $request, bool $partial = false): array
    {
        $req = $partial ? 'sometimes' : 'required';
        $businessId = $request->user()->business_id;

        return $request->validate([
            'client_id' => [$req, 'integer', Rule::exists('clients', 'id')],
            'location_id' => ['nullable', 'integer', Rule::exists('locations', 'id')],
            'due_date' => ['nullable', 'date'],
            'assigned_user_id' => ['nullable', 'integer', Rule::exists('users', 'id')->where('business_id', $businessId)],
            'notes' => ['nullable', 'string', 'max:500'],
            'items' => ['array', 'max:50'],
            'items.*.product_id' => ['required', 'integer', Rule::exists('products', 'id')],
            'items.*.quantity' => ['required', 'bail', 'numeric', new Quantity(Quantity::forItems())],
            'items.*.unit' => ['nullable', 'in:base,pack'],
            'services' => ['array', 'max:50'],
            'services.*.service_id' => ['required', 'integer', Rule::exists('services', 'id')],
            'services.*.quantity' => ['required', 'integer', 'min:1', 'max:100000'],
            'services.*.duplex' => ['sometimes', 'boolean'],
        ]);
    }

    /**
     * Prices the lines as a sale would now, for this client: the lowest of the normal price
     * (retail, wholesale by quantity, pack price; a service's price), a service's bulk tier and
     * the client's price (PriceBook). Needs at least one line.
     *
     * @return array{0: list<array<string, mixed>>, 1: string}
     */
    private function priceLines(User $user, array $data, int $clientId): array
    {
        if (empty($data['items']) && empty($data['services'])) {
            throw ValidationException::withMessages(['items' => 'Add at least one product or service.']);
        }
        $wholesale = Entitlements::forUser($user)?->hasModule('wholesale_tier') ?? true;
        $off = Service::activitiesOff(Business::findOrFail($user->business_id));
        $book = new PriceBook($clientId);
        $lines = [];
        $total = '0';
        foreach ($data['items'] ?? [] as $i => $item) {
            $product = Product::findOrFail($item['product_id']);
            $quantity = Quantity::normalize($item['quantity']);
            $pack = ($item['unit'] ?? 'base') === 'pack';
            if ($pack && ! $product->hasPack()) {
                throw ValidationException::withMessages(["items.{$i}.unit" => "{$product->name} has no pack."]);
            }
            $price = $book->product($product, $quantity, $pack, $wholesale)['price'];
            $lineTotal = Money::lineTotal($price, $quantity);
            $total = bcadd($total, $lineTotal, 2);
            $lines[] = ['product_id' => $product->id, 'unit' => $pack ? 'pack' : 'base', 'quantity' => $quantity, 'unit_price' => $price, 'line_total' => $lineTotal];
        }
        foreach ($data['services'] ?? [] as $i => $line) {
            $service = Service::with('materials')->findOrFail($line['service_id']);
            if (! $service->is_active || in_array($service->activity, $off, true)) {
                throw ValidationException::withMessages(["services.{$i}.service_id" => "{$service->name} is not on sale."]);
            }
            $units = (string) (int) $line['quantity'];
            $price = $book->service($service, (int) $units)['price'];
            $lineTotal = Money::lineTotal($price, $units);
            $total = bcadd($total, $lineTotal, 2);
            $lines[] = [
                'service_id' => $service->id, 'unit' => 'base', 'quantity' => $units,
                'duplex' => (bool) ($line['duplex'] ?? false) && $service->materials->contains(fn ($m) => $m->per_sheet),
                'unit_price' => $price, 'line_total' => $lineTotal,
            ];
        }

        return [$lines, $total];
    }

    /** Clients belong to a shop: an order's customer must be one of that shop's clients. */
    private function assertClientAtShop(int $clientId, int $locationId): void
    {
        if (! DB::table('clients')->where('id', $clientId)->where('location_id', $locationId)->exists()) {
            throw ValidationException::withMessages(['client_id' => "Choose a customer of this order's shop."]);
        }
    }

    private function onlyShop(): ?int
    {
        $shops = DB::table('locations')->where('type', 'shop')->where('is_active', true)->limit(2)->pluck('id');

        return $shops->count() === 1 ? (int) $shops->first() : null;
    }

    private function clean(?string $text): ?string
    {
        $text = trim((string) $text);

        return $text === '' ? null : $text;
    }

    private function present(CustomerOrder $o, bool $detail = false): array
    {
        $paid = $o->paid();
        $balance = bcsub((string) $o->total, $paid, 2);
        // Overdue: past the deadline and still being worked on, or done with money still owed.
        $late = $o->due_date !== null && $o->due_date->lt(today());
        $overdue = $late && (in_array($o->status, ['confirmed', 'in_progress'], true)
            || (in_array($o->status, CustomerOrder::DEBT, true) && bccomp($balance, '0', 2) > 0));

        return [
            'id' => $o->id,
            'status' => $o->status,
            'client_id' => $o->client_id,
            'client_name' => $o->client?->name,
            'client_phone' => $o->client?->phone,
            'location_id' => $o->location_id,
            'location_name' => $o->location?->name,
            'due_date' => $o->due_date?->toDateString(),
            'overdue' => $overdue,
            'assigned_user_id' => $o->assigned_user_id,
            'assigned_name' => $o->assignee?->name,
            'notes' => $o->notes,
            'total' => $o->total,
            'paid' => $paid,
            'balance' => $o->status === 'cancelled' ? '0.00' : $balance,
            'sale_id' => $o->sale_id,
            'created_at' => $o->created_at?->toIso8601String(),
            'confirmed_at' => $o->confirmed_at?->toIso8601String(),
            'completed_at' => $o->completed_at?->toIso8601String(),
            'delivered_at' => $o->delivered_at?->toIso8601String(),
            'cancelled_at' => $o->cancelled_at?->toIso8601String(),
            'cancel_reason' => $o->cancel_reason,
            'ready_sms_at' => $o->ready_sms_at?->toIso8601String(),
            'ready_sms_error' => $o->ready_sms_error,
            'lines' => $o->lines->map(fn ($l) => [
                'id' => $l->id,
                'kind' => $l->product_id ? 'product' : 'service',
                'product_id' => $l->product_id,
                'service_id' => $l->service_id,
                'name' => $l->product?->name ?? $l->service?->name ?? '—',
                'unit' => $l->unit,
                'unit_label' => $l->product_id ? ($l->unit === 'pack' ? $l->product?->pack_name : $l->product?->unit) : $l->service?->charge_unit,
                'quantity' => $l->quantity,
                'duplex' => $l->duplex,
                'unit_price' => $l->unit_price,
                'line_total' => $l->line_total,
            ])->values(),
        ] + ($detail ? ['sms' => $o->smsMessages()->orderBy('id')->get()->map(fn ($m) => [
            'kind' => $m->kind,
            'status' => $m->status,
            'automatic' => str_starts_with((string) $m->period_key, 'auto:'),
            'sent_at' => $m->created_at?->toIso8601String(),
            'error' => $m->error,
        ])->values()] : []) + ($detail ? ['payments' => $o->payments->sortBy('id')->map(fn (OrderPayment $p) => [
            'id' => $p->id,
            'kind' => $p->kind,
            'amount' => $p->amount,
            'payment_method' => $p->payment_method,
            'paid_on' => $p->paid_on->toDateString(),
            'received_by_name' => $p->receiver?->name,
            'voided' => $p->voided_at !== null,
            'void_reason' => $p->void_reason,
        ])->values()] : []);
    }

    private function requireAny(User $user, string ...$anyOf): void
    {
        foreach ($anyOf as $key) {
            if ($user->hasPermission($key)) {
                return;
            }
        }
        abort(Permissions::deniedResponse($anyOf[0]));
    }
}
