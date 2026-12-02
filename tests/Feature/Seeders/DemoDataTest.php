<?php

use App\Domain\Accounts\Models\User;
use App\Domain\Admin\AdminRole;
use App\Domain\Audit\AuditLog;
use App\Domain\Deals\Models\Offer;
use App\Domain\Finance\Models\FinanceApplication;
use App\Domain\Finance\Models\Lender;
use App\Domain\Inventory\Models\Vehicle;
use App\Domain\Leads\Actions\StartConversation;
use App\Domain\Leads\Models\Conversation;
use App\Domain\Leads\Models\Lead;
use App\Domain\LotManager\Models\Commission;
use App\Domain\LotManager\Models\SalesOrder;
use App\Domain\LotManager\Models\Supplier;
use App\Domain\LotManager\Models\WalkIn;
use App\Domain\Lots\Models\Lot;
use App\Domain\System\Actions\ClearDemoData;
use App\Domain\System\Actions\LoadDemoData;
use App\Domain\System\Support\DemoData;
use App\Filament\Pages\DemoDataPage;
use Database\Seeders\DemoLenderSeeder;
use Database\Seeders\DemoMarketplaceSeeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/* Demo data on a server without a terminal (storage/app/load-demo-data → LoadDemoData). */

it('refuses the demo seeder on a real server unless LoadDemoData asks', function () {
    $this->app['env'] = 'production';

    expect(fn () => (new DemoMarketplaceSeeder)->run())->toThrow(RuntimeException::class);
});

it('loads the demo on a server and gives the demo accounts DEMO_PASSWORD', function () {
    $this->app['env'] = 'production';
    Storage::fake(config('lotlink.media_disk'));
    Storage::fake('local');
    config(['lotlink.demo_password' => 'demo-password-2026', 'lotlink.share_cards' => false]);
    $queue = config('queue.default');
    $whatsapp = config('lotlink.whatsapp_driver');
    $mail = config('mail.default');

    $lines = app(LoadDemoData::class)->run();

    expect(Lot::withoutGlobalScopes()->where('name', 'Ade Motors')->exists())->toBeTrue()
        ->and(Vehicle::withoutGlobalScopes()->count())->toBe(16)
        ->and(Hash::check('demo-password-2026', User::where('phone', '+2348000000101')->sole()->password))->toBeTrue()
        ->and(Hash::check('demo-password-2026', User::where('email', 'lender@lotlink.test')->sole()->password))->toBeTrue()
        ->and(implode("\n", $lines))->toContain('ade@demo.test (seller, Ade Motors)')->toContain('Photos: ')->not->toContain("couldn't be made")->not->toContain('demo-password-2026')
        ->and(config('queue.default'))->toBe($queue)
        ->and(config('lotlink.whatsapp_driver'))->toBe($whatsapp)
        ->and(config('mail.default'))->toBe($mail)
        ->and(config('lotlink.demo_allowed'))->toBeFalse();
});

it('loads a working day at Ade Motors that every Sales Manager and Books screen can show', function () {
    $this->app['env'] = 'production';
    Storage::fake(config('lotlink.media_disk'));
    Storage::fake('local');
    config(['lotlink.share_cards' => false]);

    app(LoadDemoData::class)->run();
    $lot = Lot::withoutGlobalScopes()->where('name', 'Ade Motors')->sole();

    expect(SalesOrder::withoutGlobalScopes()->where('lot_id', $lot->id)->pluck('status')->map->value->sort()->values()->all())->toBe(['delivered', 'deposit_paid'])
        ->and(WalkIn::withoutGlobalScopes()->where('lot_id', $lot->id)->count())->toBe(3)
        ->and(Supplier::withoutGlobalScopes()->where('lot_id', $lot->id)->count())->toBe(2)
        ->and(Commission::withoutGlobalScopes()->where('lot_id', $lot->id)->count())->toBe(2)
        ->and(Offer::withoutGlobalScopes()->where('lot_id', $lot->id)->count())->toBe(1)
        ->and(FinanceApplication::query()->count())->toBe(1)
        ->and(User::where('email', 'buyer@demo.test')->sole()->terms_version)->not->toBeNull()
        ->and(DemoData::lastLoad()['lines'] ?? [])->toContain('  buyer@demo.test (buyer, Ngozi Eze)');

    // Loading again doesn't add a second day.
    app(LoadDemoData::class)->run();
    expect(SalesOrder::withoutGlobalScopes()->where('lot_id', $lot->id)->count())->toBe(2);
});

it('clears only the demo: real sellers, buyers and their data stay', function () {
    $this->app['env'] = 'production';
    $media = Storage::fake(config('lotlink.media_disk'));
    Storage::fake('local');
    config(['lotlink.share_cards' => false]);

    $realLot = Lot::factory()->active()->create(['name' => 'Prime Motors']);
    $realCar = Vehicle::factory()->create(['lot_id' => $realLot->id]);
    app(LoadDemoData::class)->run();
    $realBuyer = User::factory()->create(['email' => 'ada@example.com']);
    $demoLot = Lot::withoutGlobalScopes()->where('name', 'Lekki Prestige Autos')->sole();
    $demoCar = Vehicle::withoutGlobalScopes()->where('lot_id', $demoLot->id)->firstOrFail();
    app(StartConversation::class)->run($realBuyer, $demoLot, $demoCar, 'Is it available?');
    app(StartConversation::class)->run($realBuyer, $realLot, null, 'Do you have any SUVs?');
    expect($media->directories('vehicles'))->not->toBeEmpty();

    $lines = app(ClearDemoData::class)->run();

    expect($lines[0])->toContain('4 sellers, 16 cars')
        ->and(DemoData::present())->toBeFalse()
        ->and(DemoData::users()->count())->toBe(0)
        ->and(Lot::withoutGlobalScopes()->withTrashed()->pluck('name')->all())->toBe(['Prime Motors'])
        ->and(Vehicle::withoutGlobalScopes()->withTrashed()->pluck('id')->all())->toBe([$realCar->id])
        ->and(Lender::query()->count())->toBe(0)
        ->and(SalesOrder::withoutGlobalScopes()->count())->toBe(0)
        ->and(User::whereKey($realBuyer->id)->exists())->toBeTrue()
        ->and(Lead::withoutGlobalScopes()->where('customer_id', $realBuyer->id)->pluck('lot_id')->all())->toBe([$realLot->id])
        ->and(Conversation::withoutGlobalScopes()->count())->toBe(1)
        ->and($media->directories('vehicles'))->toBe([])
        ->and(DemoData::lastLoad())->toBeNull()
        ->and(AuditLog::where('action', 'admin.demo_data_cleared')->exists())->toBeTrue();

    expect(app(ClearDemoData::class)->run())->toBe(['There is no demo data to clear.']);
});

it('keeps the Demo data page from admins without System', function () {
    $this->actingAs(User::factory()->adminAs(AdminRole::Support)->create())->get('/admin/demo-data')->assertForbidden();
});

it('lets System admins load and clear demo data in /admin', function () {
    $owner = User::factory()->admin()->create();
    $this->actingAs($owner)->get('/admin/demo-data')->assertOk()->assertSee('No demo data');

    // A request left for a cron job that isn't running can be cancelled.
    touch(storage_path('app/load-demo-data'));
    $this->get('/admin/demo-data')->assertSee('A load is waiting for the cron job')->assertSee("The cron job isn't running", false);
    Livewire::test(DemoDataPage::class)->callAction('cancel');
    expect(is_file(storage_path('app/load-demo-data')))->toBeFalse();

    (new DemoLenderSeeder)->run();
    Livewire::test(DemoDataPage::class)->assertActionVisible('clear')->callAction('clear');
    expect(Lender::query()->count())->toBe(0)
        ->and(User::where('email', 'lender@lotlink.test')->exists())->toBeFalse()
        ->and(User::whereKey($owner->id)->exists())->toBeTrue();
});

it('loads the demo straight from /admin, without the cron job', function () {
    Storage::fake(config('lotlink.media_disk'));
    Storage::fake('local');
    config(['lotlink.share_cards' => false]);
    $this->actingAs(User::factory()->admin()->create());
    touch(storage_path('app/load-demo-data'));

    Livewire::test(DemoDataPage::class)->callAction('load')->assertNotified('Demo data loaded');

    expect(DemoData::present())->toBeTrue()
        ->and(Lot::withoutGlobalScopes()->where('name', 'Ade Motors')->exists())->toBeTrue()
        ->and(is_file(storage_path('app/load-demo-data')))->toBeFalse();
});

it('never takes over or clears a real person on a number the demo reviewers used to have', function () {
    $this->app['env'] = 'production';
    Storage::fake(config('lotlink.media_disk'));
    Storage::fake('local');
    config(['lotlink.share_cards' => false]);
    // A real buyer now owns 0803 555 0777; an older demo load left Ada Obi on 0803 555 0778 without an email.
    $real = User::factory()->create(['name' => 'Tunde A.', 'phone' => '+2348035550777', 'email' => 'tunde@example.com']);
    $oldDemo = User::factory()->create(['name' => 'Ada Obi', 'phone' => '+2348035550778', 'email' => null]);

    app(LoadDemoData::class)->run();

    expect($real->refresh()->email)->toBe('tunde@example.com')
        ->and($real->phone)->toBe('+2348035550777')
        ->and($oldDemo->refresh()->phone)->toBe('+2348000000312')
        ->and($oldDemo->email)->toBe('ada.obi@demo.test');

    app(ClearDemoData::class)->run();

    expect(User::whereKey($real->id)->exists())->toBeTrue()
        ->and(User::withTrashed()->whereKey($oldDemo->id)->exists())->toBeFalse();
});
