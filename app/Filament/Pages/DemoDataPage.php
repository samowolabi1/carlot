<?php

namespace App\Filament\Pages;

use App\Domain\Accounts\Models\User;
use App\Domain\Admin\AdminArea;
use App\Domain\Inventory\Models\Vehicle;
use App\Domain\System\Actions\ClearDemoData;
use App\Domain\System\Support\DemoData;
use App\Filament\Pages\Concerns\AdminPage;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;

/**
 * Demo data for a new site: load the demo sellers, cars, buyers and lenders to show CarYard off, and clear them all
 * (ClearDemoData) once the real sellers are in. Loading processes 16 cars' photos, so the cron job does it (a request
 * file, like storage/app/load-demo-data); clearing is quick and happens straight away.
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

    /** @return array{present: bool, sellers: int, cars: int, lenders: int, accounts: int, loading: bool, last: array{lines: list<string>, at: string}|null} */
    public function status(): array
    {
        $lotIds = DemoData::lots()->pluck('id');

        return [
            'present' => DemoData::present(),
            'sellers' => $lotIds->count(),
            'cars' => Vehicle::withoutGlobalScopes()->whereIn('lot_id', $lotIds)->count(),
            'lenders' => DemoData::lenders()->count(),
            'accounts' => DemoData::users()->count(),
            'loading' => is_file(self::loadRequest()),
            'last' => DemoData::lastLoad(),
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('load')->label('Load demo data')->icon('heroicon-o-arrow-down-tray')
                ->visible(fn () => ! is_file(self::loadRequest()))
                ->requiresConfirmation()
                ->modalHeading('Load the demo data?')
                ->modalDescription('Adds 4 made-up sellers with 16 cars and photos, 2 lenders, demo buyers, reviews, and a working day at Ade Motors (sales, books, chats, bookings). Real data is not changed. The cron job loads it within a few minutes.')
                ->action(function (): void {
                    @mkdir(dirname(self::loadRequest()), 0775, true);
                    file_put_contents(self::loadRequest(), '');
                    Notification::make()->title('Demo data is on its way')->body('The cron job loads it within a few minutes. Refresh this page to see the demo accounts.')->success()->send();
                }),
            Action::make('clear')->label('Clear demo data')->icon('heroicon-o-trash')->color('danger')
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
