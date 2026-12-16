<?php

use App\Support\StockLock;
use Illuminate\Support\Facades\DB;

/* Hardening: stock writers (shared) and purchase corrections / adjustments (exclusive) exclude each other. */

function slTry(string $fn, int $productId): bool
{
    // A second database session (the owner connection) tries the same per-product key.
    $other = DB::connection('pgsql_owner');
    $other->beginTransaction();
    try {
        return (bool) $other->selectOne("SELECT {$fn}(hashtext('purchase_correction'), ?::int) AS ok", [$productId])->ok;
    } finally {
        $other->rollBack();
    }
}

it('lets writers share a product while a correction must wait', function () {
    StockLock::shared([987654]);  // this session: a sale in progress

    expect(slTry('pg_try_advisory_xact_lock_shared', 987654))->toBeTrue()   // another sale: no wait
        ->and(slTry('pg_try_advisory_xact_lock', 987654))->toBeFalse()      // a correction: waits
        ->and(slTry('pg_try_advisory_xact_lock', 987655))->toBeTrue();      // other products: free
});

it('makes writers wait while a correction holds the product', function () {
    StockLock::exclusive([987656, 987657]);

    expect(slTry('pg_try_advisory_xact_lock_shared', 987656))->toBeFalse()
        ->and(slTry('pg_try_advisory_xact_lock_shared', 987657))->toBeFalse();
});
