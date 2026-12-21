<?php

namespace App\Http\Requests\Api\V1;

use App\Http\Requests\Api\V1\Concerns\IgnoresExpiryWithoutModule;
use App\Models\Batch;
use App\Models\Location;
use App\Models\Product;
use App\Rules\Quantity;
use App\Support\Subscription\Entitlements;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;

/**
 * A purchase is received into the business's store or one of its active shops (location_id).
 *
 * - Admin and store-keeper bases always need purchases.record. The seller base cannot hold it:
 *   the business setting direct_purchase_roles (by base role, Project 3) alone lets a seller in.
 * - Store: needs the distribution module and purchases.record.
 * - Shop: the base role in direct_purchase_roles (and purchases.record unless a seller); a seller
 *   only into their own shop (data scope).
 * - No location_id: the store when distribution is ticked, otherwise location_id is required.
 */
class StorePurchaseRequest extends FormRequest
{
    use IgnoresExpiryWithoutModule;

    private ?Location $receivingLocation = null;

    public function authorize(): bool
    {
        $user = $this->user();

        if ($user->role === 'seller') {
            return in_array($user->role, Entitlements::forUser($user)?->directPurchaseRoles() ?? [], true);
        }

        return $user->hasPermission('purchases.record');
    }

    public function rules(): array
    {
        return [
            'location_id' => ['nullable', 'integer'],
            'purchase_date' => ['required', 'date'],
            'supplier_name' => ['nullable', 'string', 'max:100'],
            // A supplier from the list (its name is copied to supplier_name); or a typed name only.
            'supplier_id' => ['nullable', 'integer', 'exists:suppliers,id'],
            'invoice_number' => ['nullable', 'string', 'max:50'],
            'notes' => ['nullable', 'string'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'integer', 'exists:products,id'],
            'items.*.quantity' => ['required', 'bail', 'numeric', new Quantity(Quantity::forItems())],
            'items.*.unit_cost' => ['required', 'numeric', 'min:0'],
            // Stationery: a line in packs (quantity of packs, cost per pack), converted to base units.
            'items.*.unit' => ['nullable', 'string', 'in:base,pack'],
            'items.*.batch_id' => ['nullable', 'integer', 'exists:batches,id'],
            'items.*.batch_number' => ['nullable', 'string', 'max:50'],
            'items.*.expiry_date' => ['nullable', 'date'],
        ];
    }

    /** A given batch_id must be a batch of that item's product. */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            foreach ((array) $this->input('items', []) as $i => $item) {
                // A line in packs needs a product that has a pack.
                if (($item['unit'] ?? null) === 'pack'
                    && ! Product::whereKey((int) ($item['product_id'] ?? 0))->whereNotNull('pack_size')->exists()) {
                    $validator->errors()->add("items.{$i}.unit", 'This product has no pack: enter the quantity in single units.');
                }
                $batchId = $item['batch_id'] ?? null;
                if ($batchId === null) {
                    continue;
                }
                $productId = Batch::whereKey((int) $batchId)->value('product_id');
                if ((int) $productId !== (int) $item['product_id']) {
                    $validator->errors()->add("items.{$i}.batch_id", 'The batch does not belong to this product.');
                }
            }
        });
    }

    /**
     * The location the purchase is received into, after the module and role rules.
     *
     * @throws ValidationException 422 when location_id is missing (no distribution) or not the store / an active shop
     * @throws AuthorizationException 403 when the user's role may not receive into that location
     */
    public function receivingLocation(): Location
    {
        if ($this->receivingLocation !== null) {
            return $this->receivingLocation;
        }

        $user = $this->user();
        $entitlements = Entitlements::forUser($user) ?? throw new AuthorizationException;
        $id = $this->validated('location_id');

        if ($id === null) {
            if (! $entitlements->hasModule('distribution')) {
                throw ValidationException::withMessages(['location_id' => 'Choose the shop to receive this purchase into.']);
            }
            // The default is the store; refused before the lookup, which a seller's RLS would hide.
            $this->denyUnless($user->hasPermission('purchases.record'));
            // The first ACTIVE store (a switched-off store receives nothing).
            $location = Location::where('type', 'store')->where('is_active', true)->orderBy('id')->first()
                ?? throw ValidationException::withMessages(['location_id' => 'This business has no active store; choose a shop to receive this purchase into.']);
        } else {
            // Checked before the lookup: a seller can only see their own location under RLS.
            $this->denyUnless($user->role !== 'seller' || (int) $id === (int) $user->location_id);

            $location = Location::whereKey((int) $id)->first();
            if ($location === null || ! $location->is_active || ! in_array($location->type, ['store', 'shop'], true)) {
                throw ValidationException::withMessages(['location_id' => 'The location must be one of this business\'s active stores or shops.']);
            }
        }

        if ($location->type === 'store') {
            $entitlements->assertModule('distribution');
            $this->denyUnless($user->hasPermission('purchases.record'));
        } else {
            $this->denyUnless(in_array($user->role, $entitlements->directPurchaseRoles(), true));
            $this->denyUnless($user->role === 'seller' || $user->hasPermission('purchases.record'));
            $this->denyUnless($user->role !== 'seller' || $location->id === (int) $user->location_id);
        }

        return $this->receivingLocation = $location;
    }

    /**
     * The shop a purchase must be sent on to as a pending distribution, or null when it is
     * received directly: only a purchase into a shop by a user whose base role is not seller
     * (admin- or store-keeper-based roles), only with the distribution module, and only when the
     * business has a store. A seller's purchase into their own shop, and every purchase without
     * the module, go straight in.
     */
    public function deliveryShop(): ?Location
    {
        $location = $this->receivingLocation();

        if ($location->type !== 'shop' || $this->user()->role === 'seller') {
            return null;
        }
        if (! (Entitlements::forUser($this->user())?->hasModule('distribution') ?? false)) {
            return null;
        }

        return $this->storeLocation() !== null ? $location : null;
    }

    /** The business's active store (the lowest id, as receivingLocation() chooses it), if it has one. */
    public function storeLocation(): ?Location
    {
        return Location::where('type', 'store')->where('is_active', true)->orderBy('id')->first();
    }

    private function denyUnless(bool $allowed): void
    {
        if (! $allowed) {
            throw new AuthorizationException('You may not receive purchases into this location.');
        }
    }
}
