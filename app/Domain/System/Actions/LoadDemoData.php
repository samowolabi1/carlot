<?php

namespace App\Domain\System\Actions;

use App\Domain\Accounts\Models\User;
use App\Domain\Inventory\Enums\MediaStatus;
use App\Domain\Inventory\Models\Vehicle;
use App\Domain\Inventory\Models\VehicleMedia;
use App\Domain\Legal\Actions\AcceptTerms;
use App\Domain\Legal\LegalDocuments;
use App\Domain\Support\PhoneNumber;
use App\Domain\System\Support\DemoData;
use App\Domain\System\Support\MediaLocation;
use Database\Seeders\DemoActivitySeeder;
use Database\Seeders\DemoMarketplaceSeeder;
use Database\Seeders\DemoTrustSeeder;
use Database\Seeders\PlanSeeder;
use Database\Seeders\VehicleCatalogueSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Demo data on a server without a terminal: an empty storage/app/load-demo-data makes the cron job (lotlink:auto-update)
 * run the demo seeders (4 sellers with real-photo cars, 2 lenders, reviews and an inspection, and a working day at Ade Motors:
 * sales, books, chats, bookings and offers). /admin → System → Demo data does the same, and ClearDemoData removes it all. The demo accounts get
 * DEMO_PASSWORD from .env (12+ characters), else a random one, so nobody can sign in with the well-known local
 * passwords. For test/staging sites: the people and sellers are made up.
 */
final class LoadDemoData
{
    /**
     * From the admin page (in the request) or the cron job. One load at a time: a second one waits for nothing and says so.
     *
     * @return list<string> lines for the log: what was loaded and how to sign in
     */
    public function run(): array
    {
        $lock = Cache::lock('lotlink:demo-data', 900);
        if (! $lock->get()) {
            throw new RuntimeException('The demo data is already loading. Give it a minute or two, then refresh.');
        }

        // Photos for 16 cars take a minute or two on shared hosting: don't stop half way if the page is closed.
        @set_time_limit(0);
        @ignore_user_abort(true);

        // The demo books a visit, starts chats and records sales, which normally message the people involved. They are made
        // up (0800 numbers, *.test emails), so nothing leaves the server while it loads: paid WhatsApp/SMS and bouncing
        // emails would cost money and hurt the sender's reputation. Notifications still land in the demo accounts' bell.
        $real = ['mail.default' => config('mail.default'), 'lotlink.whatsapp_driver' => config('lotlink.whatsapp_driver'),
            'lotlink.sms_driver' => config('lotlink.sms_driver'), 'services.webpush.public_key' => config('services.webpush.public_key')];
        config(['mail.default' => 'log', 'lotlink.whatsapp_driver' => 'log', 'lotlink.sms_driver' => 'log', 'services.webpush.public_key' => null]);
        Mail::forgetMailers();

        try {
            MediaLocation::relocate(); // photos an earlier load saved where the site couldn't serve them

            return $this->load();
        } finally {
            config($real);
            Mail::forgetMailers();
            $lock->release();
        }
    }

    /** How the demo cars' photos came out, with the reason when some couldn't be made (the admin page shows it as a warning). */
    public static function photoReport(): string
    {
        $vehicleIds = Vehicle::withoutGlobalScopes()->whereIn('lot_id', DemoData::lots()->select('id'))->pluck('id');
        $media = VehicleMedia::query()->whereIn('vehicle_id', $vehicleIds)->get(['status', 'error']);
        $ready = $media->where('status', MediaStatus::Ready)->count();
        $failed = $media->where('status', MediaStatus::Failed);

        if ($failed->isEmpty()) {
            return "Photos: {$ready} ready.";
        }

        return "Photos: {$failed->count()} of {$media->count()} couldn't be made. ".($failed->first()->error ?? '');
    }

    /** @return list<string> */
    private function load(): array
    {
        // The seeders process photos straight away (sync queue); put the queue back afterwards for the rest of the cron run.
        $queue = (string) config('queue.default');
        config(['lotlink.demo_allowed' => true]);
        try {
            // Plans and the car catalogue first (idempotent): the demo cars need them.
            foreach ([PlanSeeder::class, VehicleCatalogueSeeder::class, DemoMarketplaceSeeder::class, DemoTrustSeeder::class, DemoActivitySeeder::class] as $seeder) {
                Artisan::call('db:seed', ['--class' => $seeder, '--force' => true]);
            }
        } finally {
            config(['lotlink.demo_allowed' => false, 'queue.default' => $queue]);
            Queue::setDefaultDriver($queue);
        }

        $chosen = (string) config('lotlink.demo_password');
        $password = mb_strlen($chosen) >= 12 ? $chosen : Str::password(16, symbols: false);

        $accounts = [];
        foreach (DemoMarketplaceSeeder::LOTS as $lot) {
            $accounts[] = [$lot['email'], "seller, {$lot['name']}"];
        }
        $accounts[] = [DemoTrustSeeder::EMAILS[DemoTrustSeeder::REVIEWS[0][0]], 'buyer, '.DemoTrustSeeder::REVIEWS[0][1]];
        foreach (DemoActivitySeeder::BUYERS as $buyer) {
            $accounts[] = [$buyer['email'], "buyer, {$buyer['name']}"];
        }
        $accounts[] = [DemoTrustSeeder::INSPECTOR_EMAIL, 'independent inspector'];
        $accounts[] = ['lender@lotlink.test', 'lender, Kobo Motor Finance portal'];

        $lines = ['Demo data loaded: 4 sellers, their cars with photos, 2 lenders, reviews, an inspection, and sales, books, chats and bookings at Ade Motors.'];
        foreach ($accounts as [$login, $who]) {
            $user = str_contains($login, '@') ? User::where('email', $login)->first() : User::where('phone', $login)->first();
            if ($user) {
                $user->forceFill(['password' => $password])->save();
                // Made-up people: accept the Terms for them, so signing in as one opens the app, not the Terms page.
                if ($user->terms_version !== LegalDocuments::userVersion()) {
                    app(AcceptTerms::class)->run($user);
                }
                $lines[] = '  '.(str_contains($login, '@') ? $login : PhoneNumber::display($login))." ({$who})";
            }
        }
        $lines[] = mb_strlen($chosen) >= 12
            ? 'Sign in with the password at /login → "Sign in with a password": DEMO_PASSWORD from .env.'
            : "Sign in with the password at /login → \"Sign in with a password\": {$password} (set DEMO_PASSWORD in .env to choose your own).";
        $lines[] = self::photoReport();
        $lines[] = 'Clear it all in /admin → System → Demo data when the real sellers are in.';
        DemoData::rememberLoad($lines);

        return $lines;
    }
}
