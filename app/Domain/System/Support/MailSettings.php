<?php

namespace App\Domain\System\Support;

use App\Domain\Accounts\Models\User;
use App\Domain\Audit\AuditLog;
use App\Domain\Platform\Models\PlatformSetting;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

/**
 * Outgoing email (sign-in codes, alerts) set from /admin → Settings → Email instead of the MAIL_* lines in .env, for hosts
 * without a terminal. Stored in `platform_settings` (the password encrypted with APP_KEY) and laid over `config('mail')` at
 * boot and before each queued job, like FinanceRates; turned off, .env's MAIL_* apply again. Every change is audit-logged
 * (never the password).
 */
final class MailSettings
{
    public const KEY = 'mail';

    private const CACHE = 'lotlink.settings.mail';

    public const SCHEMES = ['smtp' => 'TLS (STARTTLS), usually port 587', 'smtps' => 'SSL, usually port 465'];

    /** @var array<string, mixed>|null config('mail') before any override */
    private static ?array $defaults = null;

    private static bool $applied = false;

    /** The stored settings this process last applied: unchanged, a later apply() leaves config alone (so a runtime
     *  change, e.g. LoadDemoData switching mail to log while it loads, isn't undone by the next queued job). */
    private static ?string $seen = null;

    /** @return array{enabled: bool, host: string, port: int, scheme: string, username: string, password: string, from_address: string, from_name: string} */
    public static function current(): array
    {
        $value = [];
        try {
            /** @var array<string, mixed> $value */
            $value = Cache::rememberForever(self::CACHE, fn (): array => PlatformSetting::query()->where('key', self::KEY)->first()?->value ?? []);
        } catch (Throwable) {
            // Before migrations (fresh install) or with the database down: .env.
        }

        $password = '';
        if (filled($value['password'] ?? null)) {
            try {
                $password = Crypt::decryptString((string) $value['password']);
            } catch (Throwable) {
                $password = ''; // saved under another APP_KEY: enter it again
            }
        }

        return [
            'enabled' => (bool) ($value['enabled'] ?? false),
            'host' => (string) ($value['host'] ?? ''),
            'port' => (int) ($value['port'] ?? 587),
            'scheme' => in_array($value['scheme'] ?? null, array_keys(self::SCHEMES), true) ? (string) $value['scheme'] : 'smtp',
            'username' => (string) ($value['username'] ?? ''),
            'password' => $password,
            'from_address' => (string) ($value['from_address'] ?? ''),
            'from_name' => (string) ($value['from_name'] ?? ''),
        ];
    }

    /** True when a password was saved but can't be read any more (APP_KEY changed). */
    public static function passwordUnreadable(): bool
    {
        try {
            $raw = PlatformSetting::query()->where('key', self::KEY)->first()?->value['password'] ?? null;
        } catch (Throwable) {
            return false;
        }

        return filled($raw) && self::current()['password'] === '';
    }

    public static function apply(): void
    {
        self::$defaults ??= (array) config('mail');
        $mail = self::current();
        $signature = md5(serialize($mail));
        if ($signature === self::$seen) {
            return;
        }
        self::$seen = $signature;
        $wanted = self::$defaults;

        if ($mail['enabled'] && $mail['host'] !== '') {
            $wanted = array_replace_recursive(self::$defaults, [
                'default' => 'smtp',
                'mailers' => ['smtp' => [
                    'transport' => 'smtp',
                    'url' => null,
                    'scheme' => $mail['scheme'],
                    'host' => $mail['host'],
                    'port' => $mail['port'],
                    'username' => $mail['username'] !== '' ? $mail['username'] : null,
                    'password' => $mail['password'] !== '' ? $mail['password'] : null,
                ]],
                'from' => array_filter(['address' => $mail['from_address'], 'name' => $mail['from_name']]),
            ]);
            self::$applied = true;
        } elseif (! self::$applied) {
            return; // .env's settings, untouched
        } else {
            self::$applied = false;
        }

        if (config('mail') === $wanted) {
            return;
        }
        config(['mail' => $wanted]);
        // A mailer made before this change keeps its old connection: drop it so the next email uses the new settings.
        if (app()->resolved('mail.manager')) {
            app('mail.manager')->purge('smtp');
        }
    }

    /** @param  array<string, mixed>  $values  an empty password keeps the saved one */
    public static function save(array $values, ?User $by = null): void
    {
        $before = self::current();
        $password = (string) ($values['password'] ?? '');
        $password = $password !== '' ? $password : $before['password'];

        $stored = [
            'enabled' => (bool) ($values['enabled'] ?? false),
            'host' => Str::lower(trim((string) ($values['host'] ?? ''))),
            'port' => (int) ($values['port'] ?? 587),
            'scheme' => (string) ($values['scheme'] ?? 'smtp'),
            'username' => trim((string) ($values['username'] ?? '')),
            'password' => $password !== '' ? Crypt::encryptString($password) : null,
            'from_address' => Str::lower(trim((string) ($values['from_address'] ?? ''))),
            'from_name' => trim((string) ($values['from_name'] ?? '')),
        ];

        PlatformSetting::query()->updateOrCreate(['key' => self::KEY], ['value' => $stored, 'updated_by' => $by?->id]);
        Cache::forget(self::CACHE);
        self::apply();

        $shown = fn (array $s) => array_diff_key($s, ['password' => true]);
        AuditLog::record('admin.mail_settings_changed', null, [
            'before' => $shown($before), 'after' => $shown(self::current()), 'password_changed' => $password !== $before['password'],
        ], $by);
    }

    /**
     * Sends a short test email and says what happened in plain words (the mail server's own reply when it fails).
     *
     * @return array{ok: bool, title: string, body: string}
     */
    public static function sendTest(string $to): array
    {
        $mailer = (string) config('mail.default');

        try {
            Mail::raw('This is a test email from CarYard. If you can read it, email sign-in codes and notifications will arrive too.', function (Message $message) use ($to): void {
                $message->to($to)->subject('CarYard test email');
            });
        } catch (Throwable $e) {
            report($e);

            return ['ok' => false, 'title' => 'The email could not be sent', 'body' => self::describe().' The mail server said: '.Str::limit($e->getMessage(), 400).' '.self::hint($e->getMessage())];
        }

        return $mailer === 'log'
            ? ['ok' => true, 'title' => 'Written to the log only', 'body' => 'Email is set to "log", so nothing is sent. Turn on "Send with these settings" in Settings → Email, or set the MAIL_* lines in .env.']
            : ['ok' => true, 'title' => "Sent to {$to}", 'body' => 'Check the inbox (and the spam folder). '.self::describe()];
    }

    /** The settings in use, without the password. */
    public static function describe(): string
    {
        $mailer = (string) config('mail.default');
        $smtp = (array) config('mail.mailers.smtp');
        $from = self::current()['enabled'] ? 'Settings → Email' : '.env';

        return $mailer === 'smtp'
            ? sprintf('In use (from %s): host %s, port %s, %s, user %s, from %s.', $from, $smtp['host'] ?? '?', $smtp['port'] ?? '?', ($smtp['scheme'] ?? '') === 'smtps' ? 'SSL' : 'TLS', $smtp['username'] ?? 'none', config('mail.from.address'))
            : "In use (from .env): MAIL_MAILER={$mailer}.";
    }

    /** What the usual mail server replies mean. */
    private static function hint(string $error): string
    {
        $e = Str::lower($error);

        return match (true) {
            Str::contains($e, ['connection could not be established', 'timed out', 'connection refused', 'network is unreachable', 'getaddrinfo'])
                => 'The site could not reach the mail server: check the host and port, and ask your host whether outgoing mail to other servers (ports 587/465) is blocked. A cPanel email account on this server always works.',
            Str::contains($e, ['535', 'authentication', 'auth', 'credentials', 'username and password'])
                => 'The username or password was refused: copy them again from your mail provider (Mailtrap: username "api", password = the domain\'s API token).',
            Str::contains($e, ['550', '553', '554', 'sender', 'not allowed', 'domain', 'verify'])
                => 'The sender was refused: the "From" address must be on a domain your mail provider has verified.',
            Str::contains($e, ['certificate', 'ssl', 'tls', 'crypto'])
                => 'A secure-connection problem: use TLS with port 587 or SSL with port 465 (not mixed), and the host name the provider gives.',
            default => '',
        };
    }

    /** Test helper. */
    public static function flush(): void
    {
        if (self::$defaults !== null) {
            config(['mail' => self::$defaults]);
        }
        self::$defaults = null;
        self::$applied = false;
        self::$seen = null;
        Cache::forget(self::CACHE);
    }
}
