<?php

namespace App\Filament\Pages;

use App\Domain\Admin\AdminArea;
use App\Domain\System\Support\ErrorLog;
use App\Filament\Pages\Concerns\AdminPage;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Log;

/** The latest errors from storage/logs (and the cron job's and PHP's own logs), for hosts without a terminal. */
class ErrorLogPage extends Page
{
    use AdminPage;

    public static function adminAreas(): array
    {
        return [AdminArea::System];
    }

    protected static ?string $navigationIcon = 'heroicon-o-exclamation-triangle';

    protected static ?string $navigationGroup = 'System';

    protected static ?string $navigationLabel = 'Error log';

    protected static ?string $title = 'Error log';

    protected static ?string $slug = 'error-log';

    protected static ?int $navigationSort = 1;

    protected static string $view = 'filament.pages.error-log';

    protected function getHeaderActions(): array
    {
        return [
            Action::make('refresh')->label('Refresh')->icon('heroicon-o-arrow-path')->color('gray')->action(fn () => null),
            Action::make('probe')->label('Write a test entry')->icon('heroicon-o-pencil-square')->color('gray')
                ->action(function (): void {
                    $file = ErrorLog::currentFile();
                    $before = (int) @filesize($file);
                    Log::warning('Log test from /admin → Error log: if you can read this, logging works.');
                    clearstatcache(true, $file);
                    $ok = (int) @filesize($file) > $before;
                    $notice = Notification::make()
                        ->title($ok ? 'Logging works' : 'The log file could not be written')
                        ->body($ok ? 'A test entry was written to '.basename($file).'.'
                            : 'The entry went to PHP\'s own error_log instead (shown below if the host keeps it here). Set storage/logs to 755 and '
                                .basename($file).' to 644 in File Manager, owned by your cPanel user, or delete the file so it is made again.');
                    ($ok ? $notice->success() : $notice->danger()->persistent())->send();
                }),
        ];
    }

    /** @return array{file: string, writable: bool, entries: list<array{time: string, level: string, message: string, trace: string, file: string}>, others: array<string, string>, channel: string} */
    public function logs(): array
    {
        return [
            'file' => ErrorLog::currentFile(),
            'writable' => ErrorLog::writable(),
            'entries' => ErrorLog::recent(),
            'others' => ErrorLog::otherLogs(),
            'channel' => (string) config('logging.default'),
        ];
    }
}
