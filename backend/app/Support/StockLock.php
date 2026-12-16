<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Per-product transaction locks that keep stock writes and purchase corrections apart.
 *
 * A purchase correction reads a product's stock and then takes some back, holding the EXCLUSIVE lock;
 * sales, distributions and stock adjustments hold the SHARED lock while they write movements. Shared
 * holders never wait for each other; a correction waits for in-flight writers and they wait for it, so a
 * correction never acts on stock that is changing under it. Locks are taken in ascending product id
 * order (deadlock-free) and released at commit or rollback. Call inside a transaction.
 */
final class StockLock
{
    private const KEY = 'purchase_correction';

    /** @param iterable<int|string> $productIds */
    public static function shared(iterable $productIds): void
    {
        foreach (self::sorted($productIds) as $id) {
            DB::select("SELECT pg_advisory_xact_lock_shared(hashtext('".self::KEY."'), ?::int)", [$id]);
        }
    }

    /** @param iterable<int|string> $productIds */
    public static function exclusive(iterable $productIds): void
    {
        foreach (self::sorted($productIds) as $id) {
            DB::select("SELECT pg_advisory_xact_lock(hashtext('".self::KEY."'), ?::int)", [$id]);
        }
    }

    /** @return list<int> */
    private static function sorted(iterable $productIds): array
    {
        $ids = [];
        foreach ($productIds as $id) {
            $ids[(int) $id] = true;
        }
        $ids = array_keys($ids);
        sort($ids);

        return $ids;
    }
}
