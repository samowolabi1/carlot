<?php

namespace App\Domain\System\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Throwable;

/**
 * Reads the app's logs for /admin → System → Error log and System health, so a host without a terminal can see what went
 * wrong: which file Laravel writes to now (LOG_CHANNEL single = laravel.log, daily = laravel-YYYY-MM-DD.log), whether it
 * can write there, the latest errors, and the tails of the cron job's auto-update.log and PHP's own error_log.
 */
final class ErrorLog
{
    /** Up to this much of the end of a file is read (logs can be large on shared hosting). */
    private const TAIL_BYTES = 400_000;

    /** The file the default channel writes to today. */
    public static function currentFile(): string
    {
        $channel = (string) config('logging.default');
        $config = (array) config("logging.channels.{$channel}");
        if (($config['driver'] ?? null) === 'stack') {
            $first = (string) (((array) ($config['channels'] ?? ['single']))[0] ?? 'single');
            $config = (array) config('logging.channels.'.trim($first));
        }

        $path = (string) ($config['path'] ?? storage_path('logs/laravel.log'));

        return ($config['driver'] ?? 'single') === 'daily'
            ? preg_replace('/(\.log)$/', '-'.now()->format('Y-m-d').'$1', $path) ?? $path
            : $path;
    }

    /** Whether the web server can write the log (the file, or its folder while the file doesn't exist yet). */
    public static function writable(): bool
    {
        $file = self::currentFile();

        return is_file($file) ? is_writable($file) : is_writable(dirname($file));
    }

    /** @return list<string> the app's log files, newest first */
    public static function files(): array
    {
        $files = glob(storage_path('logs/laravel*.log')) ?: [];
        usort($files, fn (string $a, string $b) => (int) @filemtime($b) <=> (int) @filemtime($a));

        return array_values($files);
    }

    /**
     * The latest entries at warning level or above from the newest log files, newest first.
     *
     * @return list<array{time: string, level: string, message: string, trace: string, file: string}>
     */
    public static function recent(int $limit = 30): array
    {
        $entries = [];
        foreach (array_slice(self::files(), 0, 3) as $file) {
            $text = self::tail($file);
            $parts = preg_split('/^(?=\[\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2})/m', $text) ?: [];
            foreach (array_reverse($parts) as $part) {
                if (! preg_match('/^\[([^\]]+)\]\s+[\w-]+\.(EMERGENCY|ALERT|CRITICAL|ERROR|WARNING):\s?(.*)$/s', trim($part), $m)) {
                    continue;
                }
                [$head, $trace] = array_pad(explode('[stacktrace]', $m[3], 2), 2, '');
                $entries[] = [
                    'time' => self::localTime($m[1]),
                    'level' => strtolower($m[2]),
                    'message' => Str::limit(trim(preg_replace('/\s+/', ' ', $head) ?? $head), 1200),
                    'trace' => Str::limit(implode("\n", array_slice(preg_split('/\R/', trim($trace)) ?: [], 0, 12)), 3000),
                    'file' => basename($file),
                ];
                if (count($entries) >= $limit) {
                    return $entries;
                }
            }
        }

        return $entries;
    }

    /** The last lines of the cron job's update log and of PHP's own error_log files (those that exist). @return array<string, string> */
    public static function otherLogs(int $lines = 40): array
    {
        $candidates = array_filter([
            'Cron job (storage/logs/auto-update.log)' => storage_path('logs/auto-update.log'),
            'PHP error_log (site folder)' => public_path('error_log'),
            'PHP error_log (app folder)' => base_path('error_log'),
            'PHP error_log (php.ini)' => (string) ini_get('error_log'),
        ]);

        $out = [];
        foreach (array_unique($candidates) as $label => $path) {
            if (@is_file($path) && @is_readable($path)) {
                $out[$label] = implode("\n", array_slice(preg_split('/\R/', rtrim(self::tail($path, 60_000))) ?: [], -$lines));
            }
        }

        return $out;
    }

    private static function tail(string $file, int $bytes = self::TAIL_BYTES): string
    {
        $size = (int) @filesize($file);
        $handle = @fopen($file, 'rb');
        if ($handle === false) {
            return '';
        }
        if ($size > $bytes) {
            fseek($handle, -$bytes, SEEK_END);
        }
        $text = (string) stream_get_contents($handle);
        fclose($handle);

        return $text;
    }

    private static function localTime(string $stamp): string
    {
        try {
            return Carbon::parse($stamp)->format('j M Y, H:i:s');
        } catch (Throwable) {
            return $stamp;
        }
    }
}
