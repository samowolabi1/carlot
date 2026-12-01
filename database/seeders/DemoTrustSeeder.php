<?php

namespace Database\Seeders;

use App\Domain\Accounts\Models\User;
use App\Domain\Appointments\Enums\AppointmentStatus;
use App\Domain\Appointments\Enums\AppointmentType;
use App\Domain\Appointments\Models\Appointment;
use App\Domain\Inventory\Models\Vehicle;
use App\Domain\Lots\Models\Lot;
use App\Domain\Trust\Actions\SaveInspection;
use App\Domain\Trust\Actions\SubmitReview;
use App\Domain\Trust\Enums\InspectorType;
use App\Domain\Trust\Support\InspectionChecklist;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Queue;
use RuntimeException;

/**
 * S12 demo data on top of DemoMarketplaceSeeder: reviews and an inspection at Ade Motors (Ikeja),
 * and a registered inspector (sign in as 08000000200) to try independent inspections.
 *
 *     php artisan db:seed --class=DemoTrustSeeder
 */
class DemoTrustSeeder extends Seeder
{
    public const REVIEWS = [
        ['+2348000000311', 'Tunde Adebayo', 5, ['as_described', 'friendly', 'on_time'], 'Kemi had the car ready when I arrived and let me drive on the expressway.'],
        ['+2348000000312', 'Ada Obi', 4, ['honest_price'], 'Fair price and no pressure. Paperwork took a little while.'],
        ['+2348000000313', 'Musa Bello', 5, ['quick_replies', 'friendly'], null],
    ];

    public const INSPECTOR_PHONE = '+2348000000200';

    public const INSPECTOR_EMAIL = 'inspector@demo.test';

    /** Emails to sign in with (phone sign-in is off by default). */
    public const EMAILS = ['+2348000000311' => 'tunde@demo.test', '+2348000000312' => 'ada.obi@demo.test', '+2348000000313' => 'musa@demo.test'];

    /**
     * Earlier loads gave the reviewers real-looking 0803 numbers that a real person could own. Those accounts move to the
     * 0800 numbers above, and only when they are clearly the demo's (same name, no email or the demo email).
     */
    public const LEGACY_PHONES = ['+2348035550777' => '+2348000000311', '+2348035550778' => '+2348000000312', '+2348035550779' => '+2348000000313'];

    public function run(): void
    {
        // On a server only through LoadDemoData (storage/app/load-demo-data), which sets lotlink.demo_allowed.
        if (app()->isProduction() && ! config('lotlink.demo_allowed')) {
            throw new RuntimeException('The demo seeder is for local development only.');
        }

        config(['queue.default' => 'sync']);
        Queue::setDefaultDriver('sync');

        $lot = Lot::whereIn('name', ['Ade Motors', 'Demo Seller Ikeja'])->first() ?? throw new RuntimeException('Run DemoMarketplaceSeeder first.');

        foreach (self::REVIEWS as $i => [$phone, $name, $rating, $tags, $body]) {
            $legacy = array_search($phone, self::LEGACY_PHONES, true);
            if (is_string($legacy) && User::where('phone', $phone)->doesntExist()) {
                self::legacyReviewer($legacy, $name)?->forceFill(['phone' => $phone])->save();
            }
            $buyer = User::firstOrCreate(['phone' => $phone], ['name' => $name, 'phone_verified_at' => now()]);
            self::giveEmail($buyer, self::EMAILS[$phone]);
            $start = now()->subDays(10 + $i * 4)->setTime(10, 0);
            $visit = Appointment::withoutGlobalScopes()->where('lot_id', $lot->id)->where('customer_id', $buyer->id)->where('status', AppointmentStatus::Completed)->first()
                ?? tap(new Appointment, fn (Appointment $a) => $a->forceFill([
                    'lot_id' => $lot->id, 'customer_id' => $buyer->id, 'type' => $i === 0 ? AppointmentType::TestDrive : AppointmentType::Viewing,
                    'starts_at' => $start, 'ends_at' => $start->copy()->addMinutes(30), 'status' => AppointmentStatus::Completed,
                    'confirmed_at' => $start->copy()->subDay(), 'checked_in_at' => $start, 'completed_at' => $start->copy()->addMinutes(40), 'review_invited_at' => $start->copy()->addHours(3),
                ])->save());

            if ($visit->review()->doesntExist()) {
                app(SubmitReview::class)->run($visit, $buyer, $rating, $tags, $body);
            }
        }

        $camry = Vehicle::withoutGlobalScopes()->where('lot_id', $lot->id)->where('slug', 'like', '2018-toyota-camry%')->first();
        if ($camry !== null && $camry->inspection_id === null) {
            $checklist = collect(InspectionChecklist::keys())->mapWithKeys(fn ($k) => [$k => ['status' => 'pass', 'note' => null]])->all();
            $checklist['paint'] = ['status' => 'advisory', 'note' => 'Light stone chips on the bonnet'];
            $checklist['tread_front'] = ['status' => 'advisory', 'note' => 'About 4 mm left'];
            app(SaveInspection::class)->run($camry, $lot->owner, InspectorType::Dealer, $checklist, 'Serviced before listing. Duty paid, papers ready.', [], 'Allen Avenue Auto Clinic');
        }

        $inspector = User::firstOrCreate(['phone' => self::INSPECTOR_PHONE], ['name' => 'Tayo Bello', 'phone_verified_at' => now()]);
        $inspector->forceFill(['inspector_since' => $inspector->inspector_since ?? now(), 'inspector_company' => 'AutoCheck NG'])->save();
        self::giveEmail($inspector, self::INSPECTOR_EMAIL);
    }

    /** The account an earlier load made for this reviewer on an old 0803 number, if it is clearly the demo's. */
    public static function legacyReviewer(string $phone, string $name): ?User
    {
        $email = self::EMAILS[self::LEGACY_PHONES[$phone]];

        return User::withTrashed()->where('phone', $phone)->where('name', $name)
            ->where(fn ($q) => $q->whereNull('email')->orWhere('email', $email))->first();
    }

    private static function giveEmail(User $user, string $email): void
    {
        if ($user->email === null && User::where('email', $email)->doesntExist()) {
            $user->forceFill(['email' => $email, 'email_verified_at' => now()])->save();
        }
    }
}
