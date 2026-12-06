<?php

use App\Domain\System\Support\MediaLocation;
use Illuminate\Support\Facades\File;

/* cPanel "method C": the site is served from public_html, so car photos must be saved there by the cron job and queue too. */

beforeEach(function () {
    $this->web = sys_get_temp_dir().'/caryard-web-'.uniqid();
    File::ensureDirectoryExists($this->web);
    $this->own = public_path('media');
    config(['lotlink.media_disk' => 'media', 'filesystems.disks.media.root' => $this->own]);
});

afterEach(function () {
    @unlink(storage_path('app/web-public-path'));
    File::deleteDirectory($this->web);
    File::deleteDirectory(public_path('media/vehicles/test-relocate'));
});

it('saves photos in the folder the site serves once a web request has noted it', function () {
    file_put_contents(storage_path('app/web-public-path'), $this->web);

    MediaLocation::apply();

    expect(config('filesystems.disks.media.root'))->toBe(realpath($this->web).'/media');
});

it('leaves an explicit MEDIA_ROOT, and a normal install, alone', function () {
    MediaLocation::apply();
    expect(config('filesystems.disks.media.root'))->toBe($this->own);

    file_put_contents(storage_path('app/web-public-path'), $this->web);
    config(['filesystems.disks.media.root' => '/somewhere/else/media']);
    MediaLocation::apply();
    expect(config('filesystems.disks.media.root'))->toBe('/somewhere/else/media');
});

it('copies photos saved in the old place into the served folder, once', function () {
    File::ensureDirectoryExists(public_path('media/vehicles/test-relocate'));
    file_put_contents(public_path('media/vehicles/test-relocate/a-1600.webp'), 'photo');
    config(['filesystems.disks.media.root' => $this->web.'/media']);

    expect(MediaLocation::relocate())->toBe(1)
        ->and(file_get_contents($this->web.'/media/vehicles/test-relocate/a-1600.webp'))->toBe('photo')
        ->and(MediaLocation::relocate())->toBe(0);
});

it('finds the web folder from the running index.php when public_html\'s index.php never set it', function () {
    File::ensureDirectoryExists($this->web.'/build');
    touch($this->web.'/index.php');

    expect(MediaLocation::detect(public_path(), $this->web.'/index.php'))->toBe(realpath($this->web))
        // A normal install (the app's own public/index.php), a command, or a folder without the built site: nothing changes.
        ->and(MediaLocation::detect(public_path(), public_path('index.php')))->toBeNull()
        ->and(MediaLocation::detect(public_path(), null))->toBeNull()
        ->and(MediaLocation::detect(public_path(), sys_get_temp_dir().'/index.php'))->toBeNull()
        // index.php that called usePublicPath() wins.
        ->and(MediaLocation::detect($this->web, public_path('index.php')))->toBe(realpath($this->web));
});
