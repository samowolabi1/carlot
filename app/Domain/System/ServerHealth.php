<?php

namespace App\Domain\System;

use App\Domain\Accounts\Enums\UserRole;
use App\Domain\Accounts\Models\User;
use App\Domain\Admin\Actions\EnsureFirstAdmin;
use App\Domain\Inventory\Enums\MediaStatus;
use App\Domain\Inventory\Models\VehicleMedia;
use App\Domain\System\Support\ErrorLog;
use App\Domain\System\Support\MailSettings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * What the server needs for CarYard, checked from inside the app: PHP and its extensions, writable folders, the image
 * repository, the cron job (and the queue it drives on shared hosting), mail, search and the built front end. Used by
 * `php artisan lotlink:doctor` and /admin → System health, so a cPanel install can be checked without SSH.
 */
final class ServerHealth
{
    public const OK = 'ok';

    public const WARN = 'warn';

    public const FAIL = 'fail';

    /**
     * @param  string|null  $visitedHost  the host the admin is browsing on (System health page); null from the command line
     * @return list<array{group: string, label: string, status: string, detail: string}>
     */
    public static function checks(?string $visitedHost = null): array
    {
        $checks = [];
        $add = function (string $group, string $label, string $status, string $detail = '') use (&$checks): void {
            $checks[] = compact('group', 'label', 'status', 'detail');
        };
        $production = app()->isProduction();

        // PHP
        $add('PHP', 'PHP version', version_compare(PHP_VERSION, '8.3.0', '>=') ? self::OK : self::FAIL, PHP_VERSION.' (8.3 or newer)');
        foreach (['pdo_mysql', 'mbstring', 'openssl', 'intl', 'gd', 'fileinfo', 'curl', 'xml', 'dom', 'ctype', 'tokenizer', 'iconv', 'zip'] as $ext) {
            $add('PHP', "{$ext} extension", extension_loaded($ext) ? self::OK : self::FAIL, extension_loaded($ext) ? '' : 'Turn it on in cPanel → Select PHP Version → Extensions.');
        }
        foreach (['exif' => 'reads photo orientation', 'gmp' => 'faster web push'] as $ext => $why) {
            $add('PHP', "{$ext} extension", extension_loaded($ext) ? self::OK : self::WARN, extension_loaded($ext) ? '' : "Recommended ({$why}).");
        }
        $webp = function_exists('imagewebp') && (imagetypes() & IMG_WEBP);
        $add('PHP', 'GD can write WebP', $webp ? self::OK : self::FAIL, $webp ? '' : 'Car photos are saved as WebP. Ask the host for GD with WebP support.');
        $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));
        $procOpen = function_exists('proc_open') && ! in_array('proc_open', $disabled, true);
        $add('PHP', 'proc_open allowed', $procOpen ? self::OK : self::WARN, $procOpen ? '' : 'Disabled by the host: scheduled tasks run inside the cron job instead (fine; a slow task delays the next ones).');
        $memory = self::bytes((string) ini_get('memory_limit'));
        $add('PHP', 'memory_limit', $memory === -1 || $memory >= 256 * 1024 * 1024 ? self::OK : self::WARN, ini_get('memory_limit').' (256M or more for photo processing)');
        $upload = min(self::bytes((string) ini_get('upload_max_filesize')), self::bytes((string) ini_get('post_max_size')));
        $add('PHP', 'Upload size', $upload >= 12 * 1024 * 1024 ? self::OK : self::WARN, ini_get('upload_max_filesize').' / post '.ini_get('post_max_size').' (12M or more: phone photos)');

        // App
        $add('App', 'APP_KEY set', filled(config('app.key')) ? self::OK : self::FAIL, filled(config('app.key')) ? '' : 'The cron job writes one into .env within a minute (.env must be writable). With a terminal: php artisan key:generate.');
        $add('App', 'Debug off in production', ! $production || ! config('app.debug') ? self::OK : self::FAIL, $production && config('app.debug') ? 'Set APP_DEBUG=false: debug pages show secrets.' : '');
        $https = str_starts_with((string) config('app.url'), 'https://');
        $url = (string) config('app.url');
        $scheme = (bool) preg_match('#^https?://#', $url);
        $add('App', 'APP_URL uses https', $https || ! $production ? self::OK : ($scheme ? self::WARN : self::FAIL),
            $scheme ? $url : "{$url}: write the full address with https://, e.g. APP_URL=https://{$url}, or links and images break.");
        if ($visitedHost !== null) {
            // Images, emails and share links are built from APP_URL: a different address than the site breaks them all.
            $appHost = strtolower((string) parse_url($scheme ? $url : "https://{$url}", PHP_URL_HOST));
            $add('App', 'APP_URL matches this site', $appHost === strtolower($visitedHost) ? self::OK : self::FAIL, $appHost === strtolower($visitedHost)
                ? $visitedHost
                : "You're on {$visitedHost} but APP_URL is {$url}: images and links point to the wrong site. Set APP_URL=https://{$visitedHost} in .env.");
        }
        try {
            DB::select('select 1');
            $add('App', 'Database', self::OK, (string) config('database.default'));
            $admins = User::where('role', UserRole::Admin)->count();
            $add('App', 'Admin account', $admins > 0 ? self::OK : self::FAIL, $admins > 0 ? "{$admins} admin".($admins > 1 ? 's' : '')
                : EnsureFirstAdmin::why(Str::lower(trim((string) config('lotlink.first_admin.email'))), (string) config('lotlink.first_admin.password')));
            // A secret saved under another APP_KEY can't be read: that admin can't pass two-step sign-in until it's reset.
            $unreadable = User::where('role', UserRole::Admin)->whereNotNull('two_factor_secret')->get(['id', 'email', 'two_factor_secret'])
                ->reject(function (User $u) {
                    try {
                        decrypt((string) $u->two_factor_secret);

                        return true;
                    } catch (Throwable) {
                        return false;
                    }
                })->pluck('email')->filter()->values()->all();
            if ($unreadable !== []) {
                $add('App', 'Admin two-step sign-in', self::FAIL, 'APP_KEY changed since '.implode(', ', $unreadable).' set up the authenticator app, so it cannot be checked. '
                    .'Reset it in Admin team, or create storage/app/reset-admin-2fa holding that email. Keep APP_KEY the same from now on: it also protects sign-ins and loan applicants\' details.');
            }
        } catch (Throwable $e) {
            $add('App', 'Database', self::FAIL, $e->getMessage());
        }
        $logFile = ErrorLog::currentFile();
        $add('App', 'Error log', ErrorLog::writable() ? self::OK : self::FAIL, ErrorLog::writable()
            ? str_replace(base_path().'/', '', $logFile).' (see System → Error log)'
            : 'The site can\'t write '.str_replace(base_path().'/', '', $logFile).': errors go to PHP\'s error_log instead. Set storage/logs to 755 and the file to 644, or delete it.');
        // Saved .env changes only count once the cron job has refreshed the cached settings.
        $cached = app()->getCachedConfigPath();
        $envFile = base_path('.env');
        if (app()->configurationIsCached() && is_file($envFile) && (int) @filemtime($envFile) > (int) @filemtime($cached) + 5) {
            $add('App', 'Latest .env in use', self::WARN, 'You saved .env after the settings were cached, so the old values are still in use. The cron job applies it within a minute; '
                .'if it isn\'t running, delete bootstrap/cache/config.php in File Manager.');
        }
        foreach (['storage/app', 'storage/framework/cache', 'storage/framework/sessions', 'storage/framework/views', 'storage/logs', 'bootstrap/cache'] as $dir) {
            $add('App', "{$dir} writable", is_writable(base_path($dir)) ? self::OK : self::FAIL, is_writable(base_path($dir)) ? '' : 'Set the folder to 755 (owned by your cPanel user).');
        }
        $built = is_file(public_path('build/manifest.json'));
        $version = AppVersion::current(base_path());
        if ($version !== null) {
            $pending = AppVersion::pending(base_path());
            $add('App', 'Version', $pending ? self::WARN : self::OK, $pending
                ? "{$version} uploaded, waiting for the cron job to finish the update (see storage/logs/auto-update.log)"
                : $version);
        }
        $add('App', 'Front end built', $built ? self::OK : self::FAIL, $built ? '' : 'Upload public/build from npm run build (the cPanel package includes it).');
        $filament = is_dir(public_path('js/filament'));
        $add('App', 'Admin assets published', $filament ? self::OK : self::WARN, $filament ? '' : 'Run php artisan filament:assets.');

        // Images
        $disk = (string) config('lotlink.media_disk');
        if ($disk === 'public') {
            $add('Images', 'Image repository', self::WARN, 'LOTLINK_MEDIA_DISK=public needs the storage:link symlink. Use media (public/media) instead.');
        } else {
            $driver = (string) config("filesystems.disks.{$disk}.driver");
            if ($driver === 'local') {
                $root = (string) config("filesystems.disks.{$disk}.root");
                $writable = (is_dir($root) || @mkdir($root, 0755, true)) && is_writable($root);
                $add('Images', 'Image repository writable', $writable ? self::OK : self::FAIL, $root);
                $add('Images', 'Image repository URL', self::OK, Storage::disk($disk)->url('vehicles/…'));
                $guard = is_file($root.'/.htaccess');
                $add('Images', 'Scripts blocked in the image folder', $guard ? self::OK : self::WARN, $guard ? '' : 'public/media/.htaccess is missing: re-upload it.');

                // On a web request, the folder the site really serves: photos saved anywhere else never show.
                $docRoot = request()->server('DOCUMENT_ROOT');
                $docRoot = is_string($docRoot) ? $docRoot : '';
                if (! app()->runningInConsole() && $docRoot !== '' && ($web = realpath($docRoot)) !== false) {
                    $media = realpath($root) ?: $root;
                    $served = str_starts_with($media.'/', rtrim($web, '/').'/');
                    $add('Images', 'Photos saved where the site serves them', $served ? self::OK : self::FAIL,
                        $served ? '' : "Photos are saved in {$media}, but the site serves {$web}. Set MEDIA_ROOT={$web}/media in .env.");
                    $link = parse_url(Storage::disk($disk)->url('x'));
                    $host = ($link['host'] ?? '').(isset($link['port']) ? ':'.$link['port'] : '');
                    $same = $host === '' || strcasecmp($host, request()->getHttpHost()) === 0;
                    $add('Images', 'Photo links point at this site', $same ? self::OK : self::FAIL,
                        $same ? '' : "Photo links use {$host}, but this site is ".request()->getHttpHost().'. Set APP_URL in .env to this site\'s address (as it appears in the browser).');
                }
            } else {
                $add('Images', 'Image repository', self::OK, "{$disk} ({$driver})");
            }
        }

        // WebP: every car photo is saved as WebP; without it the photos never appear.
        $webp = function_exists('imagewebp') && (bool) (gd_info()['WebP Support'] ?? false);
        $add('Images', 'WebP support (GD)', $webp ? self::OK : self::FAIL, $webp ? '' : 'Car photos can\'t be processed: in cPanel → Select PHP Version, turn on the gd extension (with WebP), or ask the host.');

        // Photos whose files are missing from the image folder (first 200 checked).
        try {
            $mediaDisk = Storage::disk($disk);
            $checked = VehicleMedia::query()->where('status', MediaStatus::Ready)->whereNotNull('path')->latest('id')->limit(200)->pluck('path');
            $missing = $checked->reject(fn ($path) => $mediaDisk->exists((string) $path))->count();
            if ($checked->isNotEmpty()) {
                $add('Images', 'Car photo files present', $missing === 0 ? self::OK : self::FAIL,
                    $missing === 0 ? '' : "{$missing} of the last {$checked->count()} photos have no file in the image folder. Check the two image checks above; for the demo cars, Load demo data again puts them back.");
            }
            // End to end, from a web request: load one photo by its link, as a browser would.
            $sample = VehicleMedia::query()->where('status', MediaStatus::Ready)->whereNotNull('path')->latest('id')->first();
            if ($sample !== null && ! app()->runningInConsole() && ! app()->runningUnitTests()) {
                [$status, $detail] = self::fetchPhoto($mediaDisk->url((string) $sample->path), $mediaDisk->exists((string) $sample->path));
                $add('Images', 'A photo opens in the browser', $status, $detail);
            }
        } catch (Throwable) {
            // No media table yet (fresh install).
        }

        // Cron and queue
        $beat = Cache::get('lotlink:cron-heartbeat');
        $last = $beat ? Carbon::parse($beat) : null;
        $fresh = $last !== null && $last->gt(now()->subMinutes(3));
        $add('Cron and queue', 'Cron job running', $fresh ? self::OK : self::FAIL, $last ? 'last run '.$last->diffForHumans() : 'never ran. Add the cron job: * * * * * cd '.base_path().' && php artisan schedule:run >> /dev/null 2>&1');
        $connection = (string) config('queue.default');
        $viaCron = (bool) config('lotlink.queue_via_cron');
        $add('Cron and queue', 'Queue', match (true) {
            $connection === 'sync' => self::WARN,
            $connection === 'database' && ! $viaCron => self::WARN,
            default => self::OK,
        }, match (true) {
            $connection === 'sync' => 'sync: photos and messages are processed during the request (slow). Use database + QUEUE_VIA_CRON=true.',
            $connection === 'database' && ! $viaCron => 'database without a worker: set QUEUE_VIA_CRON=true on shared hosting, or run php artisan queue:work.',
            default => $connection.($viaCron ? ' (worked by the cron job)' : ''),
        });
        if ($connection === 'database') {
            try {
                $pending = DB::table((string) config('queue.connections.database.table', 'jobs'))->count();
                $oldest = DB::table((string) config('queue.connections.database.table', 'jobs'))->min('created_at');
                $stuck = $oldest !== null && (int) $oldest < now()->subMinutes(10)->getTimestamp();
                $add('Cron and queue', 'Jobs waiting', $stuck ? self::WARN : self::OK, $pending.($stuck ? ', the oldest over 10 minutes: check the cron job' : ''));
            } catch (Throwable) {
                $add('Cron and queue', 'Jobs waiting', self::FAIL, 'jobs table missing: run php artisan migrate.');
            }
        }
        try {
            $failed = DB::table('failed_jobs')->count();
            $add('Cron and queue', 'Failed jobs', $failed === 0 ? self::OK : self::WARN, $failed === 0 ? 'none' : "{$failed}: see php artisan queue:failed (retry with queue:retry all)");
        } catch (Throwable) {
            // no failed_jobs table on this connection
        }

        // Services
        $mailer = (string) config('mail.default');
        $add('Services', 'Mail', $mailer === 'log' && $production ? self::FAIL : ($mailer === 'log' ? self::WARN : self::OK), $mailer === 'log' ? 'log: emails (and email sign-in codes) only go to the log. Enter a mail server in Settings → Email.' : MailSettings::describe().' Check it with "Send a test email".');
        if (MailSettings::passwordUnreadable()) {
            $add('Services', 'Mail password', self::FAIL, 'The password saved in Settings → Email can\'t be read since APP_KEY changed: enter it again.');
        }
        $scout = (string) config('scout.driver');
        if ($scout === 'meilisearch') {
            try {
                $up = Http::timeout(3)->get(rtrim((string) config('scout.meilisearch.host'), '/').'/health')->successful();
            } catch (Throwable) {
                $up = false;
            }
            $add('Services', 'Search', $up ? self::OK : self::WARN, $up ? 'Meilisearch' : 'Meilisearch unreachable: searches fall back to MySQL. On cPanel use SCOUT_DRIVER=null.');
        } else {
            $add('Services', 'Search', self::OK, 'MySQL (no search server needed)');
        }
        $broadcast = (string) config('broadcasting.default');
        if (in_array($broadcast, ['reverb', 'pusher'], true) && config("broadcasting.connections.{$broadcast}.options.host")) {
            // The server side sends to Reverb/Pusher over HTTP; if nothing answers, live updates are lost (chat still polls).
            $host = (string) config("broadcasting.connections.{$broadcast}.options.host");
            $port = (int) config("broadcasting.connections.{$broadcast}.options.port", 443);
            $socket = @fsockopen($host, $port, $errno, $error, 1.0);
            $up = $socket !== false;
            $up && fclose($socket);
            $add('Services', 'Live chat', $up ? self::OK : self::WARN, $up ? ucfirst($broadcast)." at {$host}:{$port}"
                : ucfirst($broadcast)." not reachable at {$host}:{$port}: start it (php artisan reverb:start) or set BROADCAST_CONNECTION=log. Chat keeps working by polling.");
        } else {
            $add('Services', 'Live chat', self::OK, 'polling every few seconds (no websocket server needed)');
        }
        foreach (['cache.default' => 'Cache', 'session.driver' => 'Sessions'] as $key => $label) {
            $value = (string) config($key);
            $add('Services', $label, $value === 'redis' && ! extension_loaded('redis') ? self::FAIL : self::OK, $value);
        }
        $add('Services', 'WhatsApp', config('lotlink.whatsapp_driver') === 'log' && $production ? self::WARN : self::OK, (string) config('lotlink.whatsapp_driver'));

        return $checks;
    }

    /** @return array{ok: int, warn: int, fail: int} */
    /**
     * Requests one photo the way a browser would. Hosts that block the server calling itself only get a "Check".
     *
     * @return array{0: string, 1: string}
     */
    private static function fetchPhoto(string $url, bool $fileExists): array
    {
        try {
            $response = Http::timeout(6)->withoutRedirecting()->get($url);
        } catch (Throwable $e) {
            return [self::WARN, "Couldn't test {$url} from the server ({$e->getMessage()}). Open it in your browser: it should show a car photo."];
        }

        $type = strtolower((string) $response->header('Content-Type'));
        if ($response->successful() && str_starts_with($type, 'image/')) {
            return [self::OK, $url];
        }
        if ($response->successful()) {
            return [self::FAIL, "{$url} comes back as \"{$type}\", not an image, so browsers won't show it. Ask the host to serve .webp files as image/webp "
                .'(cPanel → MIME Types: add image/webp with the extension webp).'];
        }

        return [self::FAIL, match (true) {
            $response->status() === 404 && $fileExists => "{$url} gives 404 although the file exists: the site serves another folder. Check \"Photos saved where the site serves them\" above, or set MEDIA_ROOT in .env to the media folder inside the site's folder.",
            $response->status() === 404 => "{$url} gives 404 and the file is missing: load the demo data again (it repairs missing photos).",
            $response->status() === 403 => "{$url} gives 403 (forbidden): in File Manager set the media folder and its subfolders to 755 and the files to 644.",
            $response->status() >= 500 => "{$url} gives a server error ({$response->status()}): the .htaccess file in the media folder may use a setting the host doesn't allow. Replace it with one line: Options -Indexes",
            $response->status() >= 300 && $response->status() < 400 => "{$url} redirects to ".$response->header('Location').': photo links should use the site\'s final address (https, with or without www as in the browser). Set APP_URL to it.',
            default => "{$url} gives HTTP {$response->status()}.",
        }];
    }

    public static function summary(): array
    {
        $counts = ['ok' => 0, 'warn' => 0, 'fail' => 0];
        foreach (self::checks() as $c) {
            $counts[$c['status']]++;
        }

        return $counts;
    }

    private static function bytes(string $value): int
    {
        $value = trim($value);
        if ($value === '-1') {
            return -1;
        }
        $number = (int) $value;

        return match (strtolower(substr($value, -1))) {
            'g' => $number * 1024 ** 3,
            'm' => $number * 1024 ** 2,
            'k' => $number * 1024,
            default => $number,
        };
    }
}
