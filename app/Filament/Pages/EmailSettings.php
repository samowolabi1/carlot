<?php

namespace App\Filament\Pages;

use App\Domain\Accounts\Models\User;
use App\Domain\Admin\AdminArea;
use App\Domain\System\Support\MailSettings;
use App\Filament\Pages\Concerns\AdminPage;
use Filament\Actions\Action;
use Filament\Forms;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\HtmlString;

/**
 * Outgoing email (sign-in codes, alerts, invitations) entered here instead of .env's MAIL_* lines: MailSettings. The
 * password is kept encrypted and never shown again; leave it empty to keep it. "Send a test email" shows the mail
 * server's own reply.
 *
 * @property Form $form
 */
class EmailSettings extends Page implements HasForms
{
    use AdminPage;
    use InteractsWithForms;

    public static function adminAreas(): array
    {
        return [AdminArea::Settings];
    }

    protected static ?string $navigationIcon = 'heroicon-o-envelope';

    protected static ?string $navigationGroup = 'Settings';

    protected static ?int $navigationSort = 1;

    protected static ?string $navigationLabel = 'Email';

    protected static ?string $title = 'Email';

    protected static ?string $slug = 'settings/email';

    protected static string $view = 'filament.pages.email-settings';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    public function mount(): void
    {
        $saved = MailSettings::current();
        $this->form->fill(array_replace($saved, [
            'password' => '',
            'from_name' => $saved['from_name'] !== '' ? $saved['from_name'] : (string) config('app.name'),
        ]));
    }

    public function form(Form $form): Form
    {
        $saved = MailSettings::current();

        return $form->statePath('data')->schema([
            Forms\Components\Section::make('Mail server')
                ->description(new HtmlString(e(MailSettings::describe()).' Sign-in codes go by email, so this must work.'))
                ->schema([
                    Forms\Components\Toggle::make('enabled')->label('Send with these settings')
                        ->helperText('Off: the MAIL_* lines in .env are used instead.'),
                    Forms\Components\Radio::make('driver')->label('Send through')->options(MailSettings::DRIVERS)->required()->live()
                        ->helperText('If the test says "Connection refused" or "certificate verify failed", your host blocks mail ports: choose Mailtrap API.'),
                    Forms\Components\Grid::make(['default' => 1, 'sm' => 2])->schema([
                        Forms\Components\TextInput::make('host')->visible(fn (Forms\Get $get) => $get('driver') !== 'mailtrap_api')->label('SMTP host')->placeholder('live.smtp.mailtrap.io or mail.yourdomain.com')
                            ->maxLength(190)->regex('/^[A-Za-z0-9.-]+$/')->required(fn (Forms\Get $get) => (bool) $get('enabled') && $get('driver') !== 'mailtrap_api')->validationAttribute('SMTP host'),
                        Forms\Components\TextInput::make('port')->visible(fn (Forms\Get $get) => $get('driver') !== 'mailtrap_api')->label('Port')->integer()->minValue(1)->maxValue(65535)->required(fn (Forms\Get $get) => $get('driver') !== 'mailtrap_api'),
                        Forms\Components\Select::make('scheme')->visible(fn (Forms\Get $get) => $get('driver') !== 'mailtrap_api')->label('Security')->options(MailSettings::SCHEMES)->required(fn (Forms\Get $get) => $get('driver') !== 'mailtrap_api')->native(false)
                            ->helperText('Port 587 or 2525 → TLS. Port 465 → SSL. Don\'t mix them.'),
                        Forms\Components\TextInput::make('username')->visible(fn (Forms\Get $get) => $get('driver') !== 'mailtrap_api')->label('Username')->maxLength(190)->autocomplete('off')
                            ->helperText('Mailtrap: api. cPanel: the full email address.'),
                        Forms\Components\TextInput::make('password')->label(fn (Forms\Get $get) => $get('driver') === 'mailtrap_api' ? 'Mailtrap API token' : 'Password or API token')->password()->revealable()->maxLength(500)->autocomplete('new-password')
                            ->placeholder($saved['password'] !== '' ? 'Saved: leave empty to keep it' : '')
                            ->helperText(MailSettings::passwordUnreadable() ? 'The saved password can\'t be read since APP_KEY changed: enter it again.' : 'Kept encrypted and never shown again.'),
                        Forms\Components\Toggle::make('skip_certificate_check')->visible(fn (Forms\Get $get) => $get('driver') !== 'mailtrap_api')->label('Skip the certificate check')->columnSpanFull()
                            ->helperText('Only if the test says "certificate verify failed" and port 2525 doesn\'t help: some shared hosts redirect outgoing mail. '
                                .'The connection is still encrypted, but the server\'s identity isn\'t checked.'),
                    ]),
                ]),
            Forms\Components\Section::make('Sent from')->schema([
                Forms\Components\Grid::make(['default' => 1, 'sm' => 2])->schema([
                    Forms\Components\TextInput::make('from_address')->label('From address')->email()->maxLength(190)->requiredIf('enabled', true)
                        ->helperText('Must be on a domain your mail provider has verified (e.g. no-reply@yourdomain.com).'),
                    Forms\Components\TextInput::make('from_name')->label('From name')->maxLength(100),
                ]),
            ]),
            Forms\Components\Section::make('Common setups')->collapsible()->collapsed()->schema([
                Forms\Components\Placeholder::make('help')->hiddenLabel()->content(new HtmlString(
                    '<p><strong>Mailtrap API</strong> (best on shared hosting): choose "Mailtrap API", paste the API token of your verified sending domain '
                    .'(Sending Domains → your domain → Integration → API), and use a From address on that domain.</p>'
                    .'<p class="mt-2"><strong>Mailtrap SMTP:</strong> host <code>live.smtp.mailtrap.io</code>, port 587 (or 2525 if your host blocks 587), TLS, username <code>api</code>, '
                    .'password = the API token of your verified sending domain (Sending Domains → Integration → SMTP).</p>'
                    .'<p class="mt-2"><strong>cPanel email account:</strong> host <code>mail.yourdomain.com</code> (or the server name under Email Accounts → Connect Devices), '
                    .'port 465, SSL, username = the full email address, its password.</p>'
                    .'<p class="mt-2">"Could not reach the mail server" with correct details usually means the host blocks outgoing mail to other servers: '
                    .'use a cPanel email account, or ask the host to allow ports 587/465.</p>'
                )),
            ]),
        ]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('test')->label('Send a test email')->icon('heroicon-o-paper-airplane')->color('gray')
                ->action(function (): void {
                    $result = MailSettings::sendTest((string) auth()->user()?->email);
                    $notice = Notification::make()->title($result['title'])->body($result['body']);
                    ($result['ok'] ? $notice->success() : $notice->danger()->persistent())->send();
                }),
        ];
    }

    public function save(): void
    {
        /** @var User $admin */
        $admin = auth()->user();
        MailSettings::save($this->form->getState(), $admin);
        $this->data['password'] = '';

        Notification::make()->title('Email settings saved')->body('Use "Send a test email" to check them.')->success()->send();
    }
}
