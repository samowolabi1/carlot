<?php

namespace App\Domain\Admin\Actions;

use App\Domain\Accounts\Models\User;
use App\Domain\Audit\AuditLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Clears an admin's two-step sign-in (authenticator app and recovery codes) so it is set up afresh at the next sign-in; the
 * password stays. Used by owners for another admin (ManageAdminTeam::resetTwoFactor) and, on a host without a terminal, by
 * the cron job when storage/app/reset-admin-2fa exists: the file may hold an admin's email, else it is ADMIN_EMAIL's admin.
 * Needed when a phone is lost, or when APP_KEY changed and the saved authenticator can no longer be read. Audit-logged.
 */
final class ResetAdminTwoFactor
{
    public const FILE = 'app/reset-admin-2fa';

    public function run(User $admin, ?User $by = null, string $how = 'admin team'): void
    {
        DB::transaction(function () use ($admin, $by, $how) {
            $admin->forceFill(['two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null])->save();
            // Open sessions already passed the old check: sign them out, so the next sign-in sets up the new authenticator.
            if (config('session.driver') === 'database') {
                DB::table((string) config('session.table', 'sessions'))->where('user_id', $admin->id)->delete();
            }
            AuditLog::record('admin.two_factor_reset', $admin, ['how' => $how], $by);
        });
    }

    /** The cron job's side of storage/app/reset-admin-2fa. Null when there is no such file. */
    public function fromFile(): ?string
    {
        $file = storage_path(self::FILE);
        if (! is_file($file)) {
            return null;
        }

        $email = Str::lower(trim((string) @file_get_contents($file))) ?: Str::lower(trim((string) config('lotlink.first_admin.email')));
        @unlink($file);

        $admin = $email === '' ? null : User::query()->where('email', $email)->first();
        if (! $admin || ! $admin->isAdmin()) {
            return "Two-step sign-in reset skipped: no admin with the email \"{$email}\". Put the admin's email in storage/app/reset-admin-2fa, or leave it empty for ADMIN_EMAIL.";
        }

        $this->run($admin, null, 'reset file');

        return "Two-step sign-in cleared for {$email}: sign in at /admin with the password and set up the authenticator app again.";
    }
}
