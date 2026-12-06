<?php

namespace App\Filament\Pages;

use App\Domain\Admin\AdminArea;
use App\Domain\System\ServerHealth;
use App\Filament\Pages\Concerns\AdminPage;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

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

    /** "Send a test email" to the signed-in admin: shows the mail server's own error when the MAIL_* settings are wrong. */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('testEmail')
                ->label('Send a test email')
                ->icon('heroicon-o-envelope')
                ->action(function (): void {
                    $to = (string) auth()->user()?->email;
                    $mailer = (string) config('mail.default');

                    try {
                        Mail::raw('This is a test email from CarYard. If you can read it, email sign-in codes and notifications will arrive too.', function (Message $message) use ($to): void {
                            $message->to($to)->subject('CarYard test email');
                        });
                    } catch (Throwable $e) {
                        report($e);
                        Notification::make()->danger()->persistent()->title('The email could not be sent')
                            ->body(self::mailSettings().' The mail server said: '.Str::limit($e->getMessage(), 400))->send();

                        return;
                    }

                    Notification::make()->success()->title($mailer === 'log' ? 'Written to the log only' : "Sent to {$to}")
                        ->body($mailer === 'log'
                            ? 'MAIL_MAILER is log, so emails only go to storage/logs. Set the MAIL_* lines in .env to your cPanel email account.'
                            : 'Check the inbox (and the spam folder). '.self::mailSettings())->send();
                }),
        ];
    }

    /** The mail settings in use, without the password. */
    private static function mailSettings(): string
    {
        $mailer = (string) config('mail.default');
        $smtp = (array) config('mail.mailers.smtp');

        return $mailer === 'smtp'
            ? sprintf('Settings: smtp, host %s, port %s, scheme %s, user %s, from %s.', $smtp['host'] ?? '?', $smtp['port'] ?? '?', $smtp['scheme'] ?? 'none', $smtp['username'] ?? 'none', config('mail.from.address'))
            : "Settings: MAIL_MAILER={$mailer}.";
    }

    /** @return array<string, list<array{group: string, label: string, status: string, detail: string}>> */
    public function groups(): array
    {
        return collect(ServerHealth::checks(request()->getHost()))->groupBy('group')->map(fn ($c) => $c->values()->all())->all();
    }
}
