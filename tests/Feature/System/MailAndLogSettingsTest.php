<?php

use App\Domain\Accounts\Models\User;
use App\Domain\Admin\AdminRole;
use App\Domain\Audit\AuditLog;
use App\Domain\Platform\Models\PlatformSetting;
use App\Domain\System\Support\ErrorLog;
use App\Domain\System\Support\MailSettings;
use App\Filament\Pages\EmailSettings;
use App\Filament\Pages\ErrorLogPage;
use App\Logging\FallBackToPhpErrorLog;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Monolog\Handler\FallbackGroupHandler;

beforeEach(function () {
    $this->admin = User::factory()->adminAs(AdminRole::Owner)->create(['email' => 'boss@caryard.test']);
});

afterEach(fn () => MailSettings::flush());

it('opens the email and error log pages for admins only (roles: AdminTeamTest)', function () {
    $this->actingAs($this->admin)->get('/admin/settings/email')->assertOk()->assertSee('Mail server');
    $this->actingAs($this->admin)->get('/admin/error-log')->assertOk()->assertSee('Latest errors and warnings');
    $this->actingAs(User::factory()->create())->get('/admin/settings/email')->assertForbidden();
});

it('sends email with the mail server entered in /admin, keeping the password encrypted', function () {
    MailSettings::flush();
    config(['mail.default' => 'log']);

    $this->actingAs($this->admin);
    Livewire::test(EmailSettings::class)
        ->fillForm(['enabled' => true, 'host' => 'live.smtp.mailtrap.io', 'port' => 587, 'scheme' => 'smtp', 'username' => 'api',
            'password' => 'token-123', 'from_address' => 'Hello@Larnexa.com', 'from_name' => 'CarYard'])
        ->call('save')->assertHasNoFormErrors();

    expect(config('mail.default'))->toBe('smtp')
        ->and(config('mail.mailers.smtp'))->toMatchArray(['host' => 'live.smtp.mailtrap.io', 'port' => 587, 'scheme' => 'smtp', 'username' => 'api', 'password' => 'token-123'])
        ->and(config('mail.from.address'))->toBe('hello@larnexa.com');

    $stored = PlatformSetting::find(MailSettings::KEY)->value;
    expect($stored['password'])->not->toBe('token-123')->not->toContain('token-123')
        ->and(json_encode(AuditLog::where('action', 'admin.mail_settings_changed')->sole()->changes))->not->toContain('token-123');

    // Saving again with an empty password keeps it; switching off goes back to .env.
    Livewire::test(EmailSettings::class)->fillForm(['host' => 'mail.caryardng.com', 'password' => ''])->call('save')->assertHasNoFormErrors();
    expect(config('mail.mailers.smtp.host'))->toBe('mail.caryardng.com')->and(config('mail.mailers.smtp.password'))->toBe('token-123');

    Livewire::test(EmailSettings::class)->fillForm(['enabled' => false])->call('save');
    expect(config('mail.default'))->toBe('log');
});

it('needs a host and sender before switching it on', function () {
    $this->actingAs($this->admin);
    Livewire::test(EmailSettings::class)->fillForm(['enabled' => true, 'host' => '', 'from_address' => ''])->call('save')
        ->assertHasFormErrors(['host' => 'required', 'from_address' => 'required_if']);
});

it('explains what a failed test email means', function () {
    Mail::shouldReceive('raw')->andThrow(new RuntimeException('Connection could not be established with host "live.smtp.mailtrap.io:587"'));
    $result = MailSettings::sendTest('boss@caryard.test');

    expect($result['ok'])->toBeFalse()
        ->and($result['body'])->toContain('live.smtp.mailtrap.io:587')->toContain('outgoing mail');
});

it('shows the latest errors from the log, newest first', function () {
    $file = storage_path('logs/laravel.log');
    $before = is_file($file) ? file_get_contents($file) : null;
    file_put_contents($file, "[2026-12-06 09:00:00] production.ERROR: Older failure {\"exception\":\"x\"}\n[stacktrace]\n#0 a.php\n"
        ."[2026-12-06 09:00:01] production.INFO: Just info\n"
        ."[2026-12-06 09:00:02] production.ERROR: Connection could not be established with host \"mail\" {\"exception\":\"y\"}\n[stacktrace]\n#0 b.php\n#1 {main}\n");

    try {
        $entries = ErrorLog::recent();
        expect($entries)->toHaveCount(2)
            ->and($entries[0]['message'])->toContain('Connection could not be established')
            ->and($entries[0]['trace'])->toContain('#0 b.php')
            ->and($entries[1]['message'])->toContain('Older failure');

        $this->actingAs($this->admin)->get('/admin/error-log')->assertOk()->assertSee('Connection could not be established');
        Livewire::actingAs($this->admin)->test(ErrorLogPage::class)->callAction('probe')->assertNotified();
    } finally {
        $before === null ? @unlink($file) : file_put_contents($file, $before);
    }
});

it('falls back to PHP\'s error log when the log file can\'t be written', function () {
    config(['logging.channels.broken' => ['driver' => 'single', 'path' => '/proc/nope/laravel.log', 'tap' => [FallBackToPhpErrorLog::class]]]);
    $phpLog = tempnam(sys_get_temp_dir(), 'phplog');
    $old = ini_set('error_log', $phpLog);

    try {
        $handlers = Log::channel('broken')->getLogger()->getHandlers();
        expect($handlers)->toHaveCount(1)->and($handlers[0])->toBeInstanceOf(FallbackGroupHandler::class);

        Log::channel('broken')->error('Could not write the normal log');
        expect(file_get_contents($phpLog))->toContain('Could not write the normal log');
    } finally {
        ini_set('error_log', (string) $old);
        @unlink($phpLog);
    }
});

it('explains a certificate that can\'t be checked, and can skip the check when the host redirects mail', function () {
    MailSettings::save(['enabled' => true, 'host' => 'live.smtp.mailtrap.io', 'port' => 2525, 'scheme' => 'smtp', 'username' => 'api',
        'password' => 'token', 'from_address' => 'hello@larnexa.com', 'skip_certificate_check' => true], $this->admin);
    expect(config('mail.mailers.smtp.verify_peer'))->toBeFalse()->and(config('mail.mailers.smtp.port'))->toBe(2525);

    Mail::shouldReceive('raw')->andThrow(new RuntimeException('Unable to connect with STARTTLS: stream_socket_enable_crypto(): SSL operation failed with code 1. OpenSSL Error messages: error:1416F086:SSL routines:tls_process_server_certificate:certificate verify failed'));
    $body = MailSettings::sendTest('boss@caryard.test')['body'];
    expect($body)->toContain('Mailtrap API')->not->toContain('sender was refused');
});

it('sends through Mailtrap\'s HTTPS API when the host blocks mail ports', function () {
    Http::fake(['send.api.mailtrap.io/*' => Http::sequence()
        ->push(['success' => true, 'message_ids' => ['abc-123']])
        ->push(['success' => false, 'errors' => ['Unauthorized']], 401)]);

    $this->actingAs($this->admin);
    Livewire::test(EmailSettings::class)
        ->fillForm(['enabled' => true, 'driver' => 'mailtrap_api', 'password' => 'api-token-9', 'from_address' => 'info@caryardng.com', 'from_name' => 'CarYard'])
        ->call('save')->assertHasNoFormErrors();
    expect(config('mail.default'))->toBe('mailtrap-api');

    $result = MailSettings::sendTest('boss@caryard.test');
    expect($result['ok'])->toBeTrue()->and($result['body'])->toContain('Mailtrap API');
    Http::assertSent(fn ($request) => $request->url() === 'https://send.api.mailtrap.io/api/send'
        && $request->hasHeader('Authorization', 'Bearer api-token-9')
        && $request['from'] === ['email' => 'info@caryardng.com', 'name' => 'CarYard']
        && $request['to'] === [['email' => 'boss@caryard.test']]
        && $request['subject'] === 'CarYard test email'
        && str_contains((string) $request['text'], 'test email from CarYard'));

    // Mailtrap's refusal comes back in plain words.
    $failed = MailSettings::sendTest('boss@caryard.test');
    expect($failed['ok'])->toBeFalse()->and($failed['body'])->toContain('Unauthorized')->toContain('API token');
});
