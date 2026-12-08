<?php

namespace App\Services\Purchases;

use App\Rules\Quantity;
use Illuminate\Http\JsonResponse;
use RuntimeException;

/** A purchase correction refused for a business reason. Renders as 422 {code, message, ...extra}. */
class PurchaseCorrectionException extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message, public readonly array $extra = [])
    {
        parent::__construct($message);
    }

    public static function windowClosed(): self
    {
        return new self('correction_window_closed', 'This purchase is more than '.PurchaseCorrection::WINDOW_DAYS.' days old and can no longer be corrected.');
    }

    public static function insufficientStock(string $removable, string $required, ?int $productId = null): self
    {
        $extra = ['removable' => $removable, 'required' => $required];
        if ($productId !== null) {
            $extra['product_id'] = $productId;
        }

        return new self('insufficient_stock_for_correction', 'Only '.Quantity::display($removable).' of the '.Quantity::display($required).' units are still in stock; the rest has been sold.', $extra);
    }

    public static function allocationMismatch(string $message, array $details): self
    {
        return new self('allocation_mismatch', $message, ['details' => $details]);
    }

    public static function distributionPending(int $distributionId): self
    {
        return new self(
            'purchase_distribution_pending',
            'This purchase is still waiting for the shop to confirm its distribution. Correct it after the seller confirms, or cancel the distribution first.',
            ['distribution_id' => $distributionId],
        );
    }

    public function render(): JsonResponse
    {
        return response()->json(['code' => $this->errorCode, 'message' => $this->getMessage(), ...$this->extra], 422);
    }
}
