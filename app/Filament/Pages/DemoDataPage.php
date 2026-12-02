<?php

namespace App\Filament\Pages;

use App\Domain\Accounts\Models\User;
use App\Domain\Admin\AdminArea;
use App\Domain\Inventory\Models\Vehicle;
use App\Domain\System\Actions\ClearDemoData;
use App\Domain\System\Actions\LoadDemoData;
use App\Domain\System\Support\DemoData;
use App\Filament\Pages\Concerns\AdminPage;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Demo data for a new site: load the demo sellers, cars, buyers and lenders to show CarYard off, and clear them all
 * (ClearDemoData) once the real sellers are in. Both run straight away in the request (loading processes 16 cars' photos,
 * about a minute), so they work even when the cron job isn't running; the page says when it isn't, and shows a request
 * still waiting in storage/app/load-demo-data (the no-admin way) so it can be loaded now or cancelled.
 */
class DemoDataPage extends Page
{
    use AdminPage;

    public static function adminAreas(): array
    {
        return [AdminArea::System];
    }

    protected static ?string $navigationIcon = 'heroicon-o-beaker';

    protected static ?string $navigationGroup = 'System';

    protected static ?string $navigationLabel = 'Demo data';

    protected static ?string $title = 'Demo data';

    protected static ?string $slug = 'demo-data';

    protected static ?int $navigationSort = 5;

    protected static string $view = 'filament.pages.demo-data';

    /** @return array{present: bool, sellers: int, cars: int, lenders: int, accounts: int, waiting: string|null, cron: string|null, last: array{lines: list<string>, at: string}|null} */
    public function status(): array
    {
        $lotIds = DemoData::lots()->pluck('id');
        $requested = is_file(self::loadRequest()) ? @filemtime(self::loadRequest()) : false;
        $beat = Cache::get('lotlink:cron-heartbeat');
        $cron = is_string($beat) ? Carbon::parse($beat) : null;

        return [
            'present' => DemoData::present(),
            'sellers' => $lotIds->count(),
            'cars' => Vehicle::withoutGlobalScopes()->whereIn('lot_id', $lotIds)->count(),
            'lenders' => DemoData::lenders()->count(),
            'accounts' => DemoData::users()->count(),
            'waiting' => $requested ? Carbon::createFromTimestamp($requested)->diffForHumans() : null,
            // When the cron job last ran, or null when it hasn't in the last 3 minutes (then background requests never start).
            'cron' => $cron !== null && $cron->gt(now()->subMinutes(3)) ? $cron->diffForHumans() : null,
            'last' => DemoData::lastLoad(),
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('load')->authorize(fn (): bool => static::canAccess())->label(fn () => DemoData::present() ? 'Load demo data again' : 'Load demo data')->icon('heroicon-o-arrow-down-tray')
                ->requiresConfirmation()
                ->modalHeading('Load the demo data?')
                ->modalDescription('Adds 4 made-up sellers with 16 cars and photos, 2 lenders, demo buyers, reviews, and a working day at Ade Motors (sales, books, chats, bookings). Real data is not changed, and loading again adds nothing twice. It takes about a minute: keep this page open until it says it\'s done.')
                ->modalSubmitActionLabel('Load now')
                ->action(function (): void {
                    @unlink(self::loadRequest()); // a request still waiting for the cron job is done now
                    try {
                        $lines = app(LoadDemoData::class)->run();
                    } catch (Throwable $e) {
                        report($e);
                        Notification::make()->title('The demo data could not be loaded')->body($e->getMessage())->danger()->persistent()->send();

                        return;
                    }
                    $photos = collect($lines)->first(fn (string $line) => str_starts_with($line, 'Photos:')) ?? '';
                    if (str_contains($photos, "couldn't be made")) {
                        Notification::make()->title('Demo data loaded, but the car photos could not be made')->body($photos)->warning()->persistent()->send();

                        return;
                    }
                    Notification::make()->title('Demo data loaded')->body(trim(($lines[0] ?? '').' '.$photos))->success()->send();
                }),
            Action::make('cancel')->authorize(fn (): bool => static::canAccess())->label('Cancel the waiting request')->color('gray')
                ->visible(fn () => is_file(self::loadRequest()))
                ->action(function (): void {
                    @unlink(self::loadRequest());
                    Notification::make()->title('Request cancelled')->success()->send();
                }),
            Action::make('clear')->authorize(fn (): bool => static::canAccess())->label('Clear demo data')->icon('heroicon-o-trash')->color('danger')
                ->visible(fn () => DemoData::present())
                ->requiresConfirmation()
                ->modalHeading('Clear all demo data?')
                ->modalDescription('Removes the demo sellers with their cars, photos, sales, books, chats and bookings, the demo lenders and the demo accounts. Real sellers, buyers and lenders are not touched. This cannot be undone.')
                ->modalSubmitActionLabel('Clear demo data')
                ->action(function (): void {
                    /** @var User $admin */
                    $admin = auth()->user();
                    $lines = app(ClearDemoData::class)->run($admin);
                    Notification::make()->title('Demo data cleared')->body(implode(' ', $lines))->success()->send();
                }),
        ];
    }

    private static function loadRequest(): string
    {
        return storage_path('app/load-demo-data');
    }
}
