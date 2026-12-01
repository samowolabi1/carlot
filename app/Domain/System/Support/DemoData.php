<?php

namespace App\Domain\System\Support;

use App\Domain\Accounts\Models\User;
use App\Domain\Finance\Models\Lender;
use App\Domain\Lots\Models\Lot;
use App\Domain\Platform\Models\PlatformSetting;
use Database\Seeders\DemoActivitySeeder;
use Database\Seeders\DemoMarketplaceSeeder;
use Database\Seeders\DemoTrustSeeder;
use Illuminate\Database\Eloquent\Builder;
use Throwable;

/**
 * Which records are the demo: the accounts the demo seeders create (made-up 0800 numbers and *.test emails), the
 * sellers those accounts own, and the demo lenders. LoadDemoData creates them and ClearDemoData removes exactly these,
 * with everything that hangs off them, so real sellers, buyers and lenders are never touched.
 */
final class DemoData
{
    /** Where the last load's summary (accounts, how to sign in) is kept for /admin → System → Demo data. */
    public const SETTING = 'demo_data';

    public const LENDER_SLUGS = ['demo', 'demo-finance', 'kobo-motor-finance'];

    /** @return list<string> */
    public static function phones(): array
    {
        return array_values(array_unique([
            ...array_column(DemoMarketplaceSeeder::LOTS, 'phone'),
            ...array_column(DemoTrustSeeder::REVIEWS, 0),
            DemoTrustSeeder::INSPECTOR_PHONE,
            ...array_column(DemoActivitySeeder::BUYERS, 'phone'),
        ]));
    }

    /** @return list<string> */
    public static function emails(): array
    {
        return array_values(array_unique([
            'lender@lotlink.test',
            ...array_column(DemoMarketplaceSeeder::LOTS, 'email'),
            ...array_values(DemoTrustSeeder::EMAILS),
            DemoTrustSeeder::INSPECTOR_EMAIL,
            ...array_column(DemoActivitySeeder::BUYERS, 'email'),
        ]));
    }

    /** @return Builder<User> */
    public static function users(): Builder
    {
        // Reviewers from loads before they moved to 0800 numbers: only accounts that are clearly the demo's.
        $legacy = [];
        foreach (DemoTrustSeeder::REVIEWS as [$phone, $name]) {
            $old = array_search($phone, DemoTrustSeeder::LEGACY_PHONES, true);
            if (is_string($old) && ($user = DemoTrustSeeder::legacyReviewer($old, $name)) !== null) {
                $legacy[] = $user->id;
            }
        }

        return User::withTrashed()->where(fn (Builder $q) => $q->whereIn('phone', self::phones())->orWhereIn('email', self::emails())->orWhereIn('id', $legacy));
    }

    /** @return Builder<Lot> */
    public static function lots(): Builder
    {
        return Lot::withoutGlobalScopes()->withTrashed()->whereIn('owner_id', self::users()->select('id'));
    }

    /** @return Builder<Lender> */
    public static function lenders(): Builder
    {
        return Lender::query()->whereIn('slug', self::LENDER_SLUGS);
    }

    public static function present(): bool
    {
        try {
            return self::lots()->exists() || self::lenders()->exists();
        } catch (Throwable) {
            return false;
        }
    }

    /** @return array{lines: list<string>, at: string}|null */
    public static function lastLoad(): ?array
    {
        $value = PlatformSetting::query()->where('key', self::SETTING)->value('value');

        return is_array($value) && isset($value['lines'], $value['at']) ? $value : null;
    }

    /** @param list<string> $lines */
    public static function rememberLoad(array $lines): void
    {
        PlatformSetting::query()->updateOrCreate(['key' => self::SETTING], ['value' => ['lines' => $lines, 'at' => now()->toIso8601String()]]);
    }

    public static function forgetLoad(): void
    {
        PlatformSetting::query()->where('key', self::SETTING)->delete();
    }
}
