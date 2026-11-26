<?php

namespace App\Support\Platform;

use Illuminate\Database\Connection;
use RuntimeException;

/**
 * Every condition that can make a 2026_11_27 subscription migration abort, in one place.
 *
 * Laravel commits each migration on its own. The first migration (090000, plans) runs all of
 * these checks before anything changes, and the migrations that depend on them (090400 Hair &
 * Beauty, 090500 super admin location CHECK) run their own check through the same methods, so
 * the two can never disagree.
 *
 * All methods are read-only.
 */
final class SubscriptionMigrationChecks
{
    public const HAIR_BEAUTY_ID = 1;

    public static function hairBeautyMissing(Connection $db): bool
    {
        return ! $db->table('businesses')->where('id', self::HAIR_BEAUTY_ID)->exists();
    }

    /** @return list<string> emails of super admins that have a location */
    public static function superAdminsWithLocation(Connection $db): array
    {
        return $db->table('users')->where('role', 'super_admin')->whereNotNull('location_id')
            ->orderBy('email')->pluck('email')->all();
    }

    /** @return list<string> one message per problem */
    public static function problems(Connection $db): array
    {
        $problems = [];

        if (self::hairBeautyMissing($db)) {
            $problems[] = 'Business '.self::HAIR_BEAUTY_ID.' (Hair & Beauty) does not exist.';
        }

        $superAdmins = self::superAdminsWithLocation($db);
        if ($superAdmins !== []) {
            $problems[] = 'Super admins with a location (must be NULL): '.implode(', ', $superAdmins).'.';
        }

        return $problems;
    }

    public static function assertPreflight(Connection $db): void
    {
        $problems = self::problems($db);

        if ($problems !== []) {
            throw new RuntimeException('Subscription migrations stopped before any change. '.implode(' ', $problems));
        }
    }
}
