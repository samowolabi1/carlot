<?php

namespace Database\Seeders;

use App\Domain\Accounts\Models\User;
use App\Domain\Appointments\Actions\BookAppointment;
use App\Domain\Appointments\Support\SlotGenerator;
use App\Domain\Deals\Actions\MakeOffer;
use App\Domain\Deals\Actions\StartReservation;
use App\Domain\Deals\Actions\SubmitTradeIn;
use App\Domain\Finance\Actions\SubmitFinanceApplication;
use App\Domain\Finance\Models\Lender;
use App\Domain\Helpdesk\Actions\OpenTicket;
use App\Domain\Helpdesk\Enums\TicketCategory;
use App\Domain\Inventory\Enums\VehicleStatus;
use App\Domain\Inventory\Models\Make;
use App\Domain\Inventory\Models\Vehicle;
use App\Domain\Leads\Actions\SendMessage;
use App\Domain\Leads\Actions\StartConversation;
use App\Domain\Legal\Actions\AcceptTerms;
use App\Domain\LotManager\Actions\ChangeOrderStatus;
use App\Domain\LotManager\Actions\CreateOrder;
use App\Domain\LotManager\Actions\RecordExpense;
use App\Domain\LotManager\Actions\RecordPayment;
use App\Domain\LotManager\Actions\RecordSupplierPayment;
use App\Domain\LotManager\Actions\RecordVehicleCost;
use App\Domain\LotManager\Actions\RecordWalkIn;
use App\Domain\LotManager\Actions\SaveSupplier;
use App\Domain\LotManager\Actions\SetCommissionRule;
use App\Domain\LotManager\Actions\SetOrderAgent;
use App\Domain\LotManager\Actions\StartConsignment;
use App\Domain\LotManager\Enums\CommissionType;
use App\Domain\LotManager\Enums\OrderStatus;
use App\Domain\LotManager\Models\SalesOrder;
use App\Domain\Lots\Actions\SaveBankAccount;
use App\Domain\Lots\Models\Lot;
use App\Domain\Lots\Models\LotMember;
use App\Domain\Lots\Models\Plan;
use App\Domain\Lots\Support\CurrentLot;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Throwable;

/**
 * A working day at Ade Motors on top of DemoMarketplaceSeeder, so every screen has something in it: walk-ins, a chat
 * and a booking, an offer, a trade-in and a reservation request, a car loan application, two sales (one delivered with
 * an agent's commission, one with a deposit), suppliers with money owed, shop expenses, a car sold for its owner and a
 * support ticket. Ade Motors is put on the Pro plan for the books. Two demo buyers can sign in (buyer@demo.test,
 * buyer2@demo.test). Runs once: a seller that already has sales is left alone. Everything goes through the real Actions,
 * and ClearDemoData removes it all with the demo sellers.
 *
 *     php artisan db:seed --class=DemoActivitySeeder
 */
class DemoActivitySeeder extends Seeder
{
    public const BUYERS = [
        ['name' => 'Ngozi Eze', 'phone' => '+2348000000301', 'email' => 'buyer@demo.test'],
        ['name' => 'Emeka Nwosu', 'phone' => '+2348000000302', 'email' => 'buyer2@demo.test'],
    ];

    public function run(): void
    {
        // On a server only through LoadDemoData (storage/app/load-demo-data), which sets lotlink.demo_allowed.
        if (app()->isProduction() && ! config('lotlink.demo_allowed')) {
            throw new RuntimeException('The demo seeder is for local development only.');
        }

        config(['queue.default' => 'sync']);
        Queue::setDefaultDriver('sync');

        $lot = Lot::withoutGlobalScopes()->where('name', 'Ade Motors')->first() ?? throw new RuntimeException('Run DemoMarketplaceSeeder first.');
        if (SalesOrder::withoutGlobalScopes()->where('lot_id', $lot->id)->exists()) {
            return;
        }

        // All or nothing: a half-loaded day would stop the next attempt (it skips a seller that already has sales).
        DB::transaction(fn () => $this->day($lot));
    }

    private function day(Lot $lot): void
    {
        $owner = $lot->owner;
        $lot->forceFill(['plan_id' => Plan::where('code', 'pro')->value('id') ?? $lot->plan_id])->save();
        app(CurrentLot::class)->set($lot);
        [$ngozi, $emeka] = array_map(fn (array $b) => $this->buyer($b), self::BUYERS);

        // Bank details: buyers pay the seller directly, and reservations need an account to pay into.
        if ($lot->bankAccounts()->doesntExist()) {
            app(SaveBankAccount::class)->save($lot, $owner, ['bank_name' => 'GTBank', 'account_number' => '0123456789', 'account_name' => 'Ade Motors Limited']);
        }
        $lot->forceFill(['reservation_deposit' => 50_000_000])->save();

        $cars = Vehicle::withoutGlobalScopes()->with(['make', 'model', 'lot'])->where('lot_id', $lot->id)->where('status', VehicleStatus::Available)->orderBy('id')->get();
        if ($cars->count() < 4) {
            throw new RuntimeException('Ade Motors needs its four demo cars.');
        }
        [$lexus, $camry, $accord, $corolla] = [$cars[0], $cars[1], $cars[2], $cars[3]];

        $this->books($lot, $owner, $lexus, $camry, $accord);
        $this->sales($lot, $owner, $accord, $corolla);
        $this->buyers($lot, $owner, $ngozi, $emeka, $lexus, $camry);

        foreach ([
            ['Folake Johnson', '08035550111', 'serious', 'test_drive', 'Wants a family SUV under ₦15m. Coming back Saturday with her husband.'],
            ['Ibrahim Sule', '08035550112', 'browsing', 'call_back', 'Looked at the Camry. Asked about paying in two parts.'],
            ['Chiamaka Okafor', '08035550113', 'ready_to_buy', 'order', 'Ready to buy the Accord if we can do ₦9.5m.'],
        ] as $i => [$name, $phone, $interest, $next, $notes]) {
            app(RecordWalkIn::class)->run($lot, $owner, ['name' => $name, 'phone' => $phone, 'interest' => $interest, 'next_step' => $next, 'notes' => $notes,
                'source' => 'walk_in', 'visited_at' => now()->subHours(2 + $i * 3)->toIso8601String()]);
        }

        app(OpenTicket::class)->run($lot, $owner, ['subject' => 'How do I add a second branch?', 'category' => TicketCategory::cases()[0]->value,
            'body' => 'We are opening a second yard in Ojodu. Can both share one account, or do we need two?']);
    }

    /** Suppliers and what is still owed, car costs, shop expenses, a staff commission rule and a car sold for its owner. */
    private function books(Lot $lot, User $owner, Vehicle $lexus, Vehicle $camry, Vehicle $accord): void
    {
        $importer = app(SaveSupplier::class)->run($lot, $owner, ['name' => 'Cotonou Auto Imports', 'kind' => 'importer', 'phone' => '08035550199', 'note' => 'Main importer; we pay within 30 days.']);
        $clearing = app(SaveSupplier::class)->run($lot, $owner, ['name' => 'Apapa Clearing Agents', 'kind' => 'clearing']);

        foreach ([$camry, $accord] as $i => $car) {
            app(RecordVehicleCost::class)->run($car, $owner, ['type' => 'purchase', 'amount' => (int) $car->price - 150_000_000, 'supplier_id' => $importer->id,
                'owed' => 100_000_000 * ($i + 1), 'incurred_at' => now()->subDays(25)->toDateString()]);
            app(RecordVehicleCost::class)->run($car, $owner, ['type' => 'clearing', 'amount' => 45_000_000, 'supplier_id' => $clearing->id,
                'owed' => 0, 'incurred_at' => now()->subDays(20)->toDateString(), 'note' => 'Duty and terminal charges']);
        }
        app(RecordVehicleCost::class)->run($camry, $owner, ['type' => 'repair', 'amount' => 8_500_000, 'supplier' => 'Allen Avenue Auto Clinic', 'incurred_at' => now()->subDays(12)->toDateString(), 'note' => 'Brake pads and service']);
        app(RecordSupplierPayment::class)->run($importer, $owner, ['amount' => 50_000_000, 'method' => 'transfer', 'paid_on' => now()->subDays(4)->toDateString(), 'reference' => 'TRF/2026/00341']);

        foreach ([['rent', 75_000_000, 'Landlord', 18], ['salaries', 120_000_000, 'Staff', 3], ['power', 8_500_000, 'Diesel for the generator', 6], ['marketing', 2_500_000, 'Instagram ads', 9]] as [$category, $amount, $to, $ago]) {
            app(RecordExpense::class)->run($lot, $owner, ['category' => $category, 'amount' => $amount, 'spent_on' => now()->subDays($ago)->toDateString(), 'paid_to' => $to]);
        }

        $member = LotMember::query()->where('lot_id', $lot->id)->where('user_id', $owner->id)->first();
        if ($member !== null) {
            app(SetCommissionRule::class)->run($member, $owner, CommissionType::PercentSale, 150);
        }

        app(StartConsignment::class)->run($lexus, $owner, ['owner_name' => 'Chidi Okeke', 'owner_phone' => '08035550133', 'deal' => 'fixed',
            'owner_amount' => (int) $lexus->price - 150_000_000, 'agreed_on' => now()->subDays(8)->toDateString(), 'note' => 'Owner relocating abroad.']);
    }

    /** One sale delivered (paid in full, an agent brought the buyer) and one waiting on the balance. */
    private function sales(Lot $lot, User $owner, Vehicle $accord, Vehicle $corolla): void
    {
        $sold = app(CreateOrder::class)->run($lot, $owner, ['vehicle' => $corolla->ulid, 'name' => 'Oluwaseun Adeyemi', 'phone' => '08035550101',
            'agreed_price' => (int) $corolla->price - 20_000_000, 'consent_whatsapp' => false]);
        app(RecordPayment::class)->run($sold->refresh(), $owner, ['amount' => $sold->balance, 'method' => 'transfer', 'reference' => 'NIP/0425/8812']);
        app(SetOrderAgent::class)->run($sold->refresh(), $owner, ['agent_name' => 'Musa Bello', 'agent_phone' => '08035550177', 'agent_commission' => 5_000_000]);
        app(ChangeOrderStatus::class)->run($sold->refresh(), $owner, OrderStatus::Delivered, 'Demo sale: papers handed over in person.');

        $deposit = app(CreateOrder::class)->run($lot, $owner, ['vehicle' => $accord->ulid, 'name' => 'Chiamaka Okafor', 'phone' => '08035550113',
            'agreed_price' => 950_000_000, 'deposit_required' => 200_000_000, 'consent_whatsapp' => false]);
        app(RecordPayment::class)->run($deposit->refresh(), $owner, ['amount' => 200_000_000, 'method' => 'pos']);
    }

    /** A chat and a booking, an offer, a trade-in, a reservation request and a car loan application. */
    private function buyers(Lot $lot, User $owner, User $ngozi, User $emeka, Vehicle $lexus, Vehicle $camry): void
    {
        $chat = app(StartConversation::class)->run($ngozi, $lot, $camry, 'Good afternoon. Is the Camry still available? Can I come and see it on Saturday?');
        app(SendMessage::class)->run($chat, $owner, 'lot', 'Yes, it is. Saturday from 10am is fine. Ask for Adebayo at the gate.');
        app(SendMessage::class)->run($chat, $ngozi, 'customer', 'Thank you. I will book a time.');

        try {
            foreach (app(SlotGenerator::class)->days($lot) as $day) {
                foreach ($day['slots'] ?? [] as $slot) {
                    if ($slot['available'] ?? true) {
                        app(BookAppointment::class)->run($lot, $ngozi, ['type' => 'viewing', 'starts_at' => $slot['starts_at'], 'vehicle' => $camry->ulid, 'notes' => 'Coming with my brother.']);
                        break 2;
                    }
                }
            }
        } catch (Throwable) {
            // No open slot this week (hours changed): the rest of the demo doesn't depend on it.
        }

        app(MakeOffer::class)->run($emeka, $lexus, (int) round($lexus->price * 0.9, -5), 'I can pay this week if you can do this price.');

        $make = Make::query()->where('name', 'Toyota')->first() ?? Make::query()->firstOrFail();
        app(SubmitTradeIn::class)->run($lot, $ngozi, ['make_id' => $make->id, 'model_name' => 'Corolla', 'year' => 2012, 'mileage_km' => 145_000,
            'condition' => 'good', 'notes' => 'One owner, full service history, a small scratch on the rear bumper.'], [], $camry);

        app(StartReservation::class)->run($emeka, $camry, 48);

        $kobo = Lender::query()->where('slug', 'kobo-motor-finance')->first();
        if ($kobo !== null) {
            $officer = $kobo->members()->first();
            if ($officer instanceof User) {
                app(AcceptTerms::class)->forLender($kobo, $officer);
            }
            $price = intdiv((int) $lexus->price, 100);
            app(SubmitFinanceApplication::class)->run($ngozi, $lexus, $kobo, ['consent' => true, 'deposit' => (int) round($price * 0.3, -5), 'tenor_months' => 24,
                'monthly_income' => 1_500_000, 'monthly_commitments' => 200_000, 'employment' => 'salaried', 'employer' => 'First Bank of Nigeria']);
        }
    }

    /** @param array{name: string, phone: string, email: string} $data */
    private function buyer(array $data): User
    {
        $user = User::withTrashed()->where('email', $data['email'])->orWhere('phone', $data['phone'])->first()
            ?? User::create(['name' => $data['name'], 'phone' => $data['phone'], 'email' => $data['email'], 'password' => 'password']);
        $user->forceFill(['phone_verified_at' => $user->phone_verified_at ?? now(), 'email_verified_at' => $user->email_verified_at ?? now(), 'deleted_at' => null])->save();
        if ($user->terms_version === null) {
            app(AcceptTerms::class)->run($user);
        }

        return $user;
    }
}
