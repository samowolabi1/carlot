<?php

namespace App\Domain\System\Support;

use Illuminate\Support\Facades\File;
use Throwable;

/**
 * Where car photos go when the website is served from another folder than the app's own public/ (cPanel "method C":
 * caryard/public copied into public_html, whose index.php calls usePublicPath()). Web requests know that folder, but
 * the cron job and the queue don't, and a cached config holds caryard/public/media for both: photos landed where the
 * site can't serve them unless MEDIA_ROOT was set by hand. Web requests now note the web folder in
 * storage/app/web-public-path, and every process saves photos under it while MEDIA_ROOT is left at its default.
 * relocate() copies photos saved in the old place across. With MEDIA_ROOT set, or on R2, nothing changes.
 */
final class MediaLocation
{
    /** Call early on every request and command (AppServiceProvider::boot). */
    public static function apply(): void
    {
        try {
            $web = self::webPublicPath(); // first: a web request notes its folder for the cron job and queue
            $disk = (string) config('lotlink.media_disk');
            if (config("filesystems.disks.{$disk}.driver") !== 'local') {
                return;
            }
            self::followLocalAddress($disk);
            if (! self::isDefault((string) config("filesystems.disks.{$disk}.root"))) {
                return;
            }

            if ($web !== null) {
                config(["filesystems.disks.{$disk}.root" => $web.'/media']);
            }
        } catch (Throwable) {
            // Never stop the site over this: photos keep the configured folder.
        }
    }

    /**
     * On a computer (APP_ENV=local), photo links follow the address in the browser: APP_URL is often http://localhost
     * while the site is opened at http://127.0.0.1:8000 or http://carlot.test, and then every photo link was broken.
     * Only when MEDIA_URL isn't set. Live sites keep APP_URL (System health flags a mismatch there).
     */
    private static function followLocalAddress(string $disk): void
    {
        if (app()->runningInConsole() || ! app()->environment('local')) {
            return;
        }
        $url = rtrim((string) config("filesystems.disks.{$disk}.url"), '/');
        $here = request()->getSchemeAndHttpHost();
        if ($url === rtrim((string) config('app.url'), '/').'/media' && $url !== $here.'/media') {
            config(["filesystems.disks.{$disk}.url" => $here.'/media']);
        }
    }

    /** The folder the website serves, when it isn't the app's own public/ (null otherwise). */
    public static function webPublicPath(): ?string
    {
        $own = self::normalise(base_path('public'));

        if (! app()->runningInConsole()) {
            $current = self::normalise(public_path());
            self::remember($current === $own ? null : $current);

            return $current === $own ? null : $current;
        }

        $saved = is_file(self::file()) ? trim((string) @file_get_contents(self::file())) : '';

        return $saved !== '' && is_dir($saved) && self::normalise($saved) !== $own ? self::normalise($saved) : null;
    }

    /**
     * Copies photos that were saved under the app's own public/media into the folder the site serves, skipping files
     * already there. Nothing is deleted. Returns how many files were copied.
     */
    public static function relocate(): int
    {
        $disk = (string) config('lotlink.media_disk');
        $target = self::normalise((string) config("filesystems.disks.{$disk}.root"));
        $source = self::normalise(base_path('public/media'));
        if (config("filesystems.disks.{$disk}.driver") !== 'local' || $target === $source || ! is_dir($source)) {
            return 0;
        }

        $copied = 0;
        foreach (['vehicles', 'share-cards', 'lots', 'ads'] as $folder) {
            if (! is_dir("{$source}/{$folder}")) {
                continue;
            }
            foreach (File::allFiles("{$source}/{$folder}") as $file) {
                $to = "{$target}/{$folder}/".$file->getRelativePathname();
                if (is_file($to)) {
                    continue;
                }
                File::ensureDirectoryExists(dirname($to), 0755);
                if (@copy($file->getPathname(), $to)) {
                    $copied++;
                }
            }
        }

        return $copied;
    }

    private static function remember(?string $path): void
    {
        $saved = is_file(self::file()) ? trim((string) @file_get_contents(self::file())) : null;
        if ($path === null && $saved !== null) {
            @unlink(self::file());
        } elseif ($path !== null && $saved !== $path) {
            @file_put_contents(self::file(), $path);
        }
    }

    private static function isDefault(string $root): bool
    {
        return self::normalise($root) === self::normalise(base_path('public/media'));
    }

    private static function normalise(string $path): string
    {
        return rtrim((string) (realpath($path) ?: $path), '/');
    }

    private static function file(): string
    {
        return storage_path('app/web-public-path');
    }
}
