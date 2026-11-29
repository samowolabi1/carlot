<?php

namespace App\Domain\System\Actions;

use App\Domain\Accounts\Models\User;
use App\Domain\Admin\AdminCounters;
use App\Domain\Audit\AuditLog;
use App\Domain\Inventory\Models\Vehicle;
use App\Domain\Lots\Models\Lot;
use App\Domain\Marketplace\Search\SearchFacets;
use App\Domain\System\Support\DemoData;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Removes the demo (see DemoData) once the real sellers are in: the demo sellers with their cars, photos, share cards,
 * sales, books, chats, bookings, offers and reviews; the demo lenders with their applications; and the demo accounts.
 * Real sellers, buyers and lenders are never touched: anything of theirs that only pointed at a demo car or seller
 * (a saved car, a chat with a demo seller) goes with it. Safe to run when there is no demo data. Audit-logged.
 */
final class ClearDemoData
{
    /** @return list<string> lines for the log and the admin page */
    public function run(?User $by = null): array
    {
        $userIds = DemoData::users()->pluck('id')->all();
        $lotIds = DemoData::lots()->pluck('id')->all();
        $lenderIds = DemoData::lenders()->pluck('id')->all();

        if ($userIds === [] && $lotIds === [] && $lenderIds === []) {
            DemoData::forgetLoad();

            return ['There is no demo data to clear.'];
        }

        $vehicles = Vehicle::withoutGlobalScopes()->withTrashed()->whereIn('lot_id', $lotIds)->get(['id', 'ulid', 'lot_id']);
        $vehicleIds = $vehicles->pluck('id')->all();

        // Out of the search index first (reported, never fatal: scout:import catches the index up).
        try {
            if ($vehicles->isNotEmpty()) {
                $vehicles->first()->syncRemoveFromSearch($vehicles);
            }
        } catch (Throwable $e) {
            report($e);
        }

        DB::transaction(function () use ($userIds, $lotIds, $lenderIds, $vehicleIds) {
            // Rows that point at a seller, car or account without deleting with it go first.
            DB::table('sales_orders')->whereIn('lot_id', $lotIds)->orWhereIn('vehicle_id', $vehicleIds)->delete();
            foreach (['appointments', 'offers', 'trade_ins', 'reservations'] as $table) {
                DB::table($table)->whereIn('customer_id', $userIds)->orWhereIn('lot_id', $lotIds)->delete();
            }
            DB::table('reports')->where(fn ($q) => $q->where('reportable_type', (new Vehicle)->getMorphClass())->whereIn('reportable_id', $vehicleIds))
                ->orWhere(fn ($q) => $q->where('reportable_type', (new Lot)->getMorphClass())->whereIn('reportable_id', $lotIds))
                ->delete();

            // The sellers take their cars, customers, books, chats and stats with them (foreign keys cascade).
            DB::table('lots')->whereIn('id', $lotIds)->delete();
            DB::table('lenders')->whereIn('id', $lenderIds)->delete();

            $morph = (new User)->getMorphClass();
            DB::table('notifications')->where('notifiable_type', $morph)->whereIn('notifiable_id', $userIds)->delete();
            DB::table('personal_access_tokens')->where('tokenable_type', $morph)->whereIn('tokenable_id', $userIds)->delete();
            DB::table('sessions')->whereIn('user_id', $userIds)->delete();
            DB::table('users')->whereIn('id', $userIds)->delete();
        });

        // Photos and share cards (public media disk); originals never reach it.
        $disk = Storage::disk(config('lotlink.media_disk'));
        foreach ($vehicles as $vehicle) {
            $disk->deleteDirectory("vehicles/{$vehicle->ulid}");
            $disk->deleteDirectory("share-cards/{$vehicle->ulid}");
        }

        SearchFacets::forget();
        AdminCounters::forget();
        Cache::forget('seo:cities');
        DemoData::forgetLoad();

        $summary = ['sellers' => count($lotIds), 'cars' => count($vehicleIds), 'lenders' => count($lenderIds), 'accounts' => count($userIds)];
        AuditLog::record('admin.demo_data_cleared', null, $summary, $by);

        return ["Demo data cleared: {$summary['sellers']} sellers, {$summary['cars']} cars with their photos, {$summary['lenders']} lenders and {$summary['accounts']} demo accounts."];
    }
}
