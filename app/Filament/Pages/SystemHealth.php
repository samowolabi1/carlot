<?php

namespace App\Filament\Pages;

use App\Domain\Admin\AdminArea;
use App\Domain\System\ServerHealth;
use App\Domain\System\Support\MailSettings;
use App\Filament\Pages\Concerns\AdminPage;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;

/** The server checks from `php artisan lotlink:doctor`, for hosts without SSH (cPanel): PHP, folders, images, cron, queue, mail. */
class SystemHealth extends Page
{
    use AdminPage;

    public static function adminAreas(): array
    {
        return [AdminArea::System];
    }

    protected static ?string $navigationIcon = 'heroicon-o-heart';

    protected static ?string $navigationGroup = 'System';

    protected static ?string $navigationLabel = 'System health';

    protected static ?string $title = 'System health';

    protected static ?string $slug = 'system-health';

    protected static ?int $navigationSort = 0;

    protected static string $view = 'filament.pages.system-health';

    /** "Send a test email" to the signed-in admin: shows the mail server's own error when the settings are wrong. */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('testEmail')
                ->label('Send a test email')
                ->icon('heroicon-o-envelope')
                ->action(function (): void {
                    $result = MailSettings::sendTest((string) auth()->user()?->email);
                    $notice = Notification::make()->title($result['title'])->body($result['body']);
                    ($result['ok'] ? $notice->success() : $notice->danger()->persistent())->send();
                }),
        ];
    }

    /** @return array<string, list<array{group: string, label: string, status: string, detail: string}>> */
    public function groups(): array
    {
        return collect(ServerHealth::checks(request()->getHost()))->groupBy('group')->map(fn ($c) => $c->values()->all())->all();
    }
}
