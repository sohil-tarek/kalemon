<?php

namespace App\Console\Commands;

use App\Enums\PlatformRole;
use App\Enums\UserStatus;
use App\Enums\UserType;
use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Makes sure the platform owner from config/kalemon.php (OWNER_EMAIL / OWNER_PASSWORD) can log in.
 *
 * Without --reset-password it only creates a missing owner. With --reset-password (or
 * OWNER_RESET_PASSWORD=true on a server, see docker/start.sh) it also sets the password from
 * OWNER_PASSWORD and re-activates the account — useful on hosts without a terminal.
 */
#[Signature('kalemon:sync-owner {--reset-password : Also set the password from OWNER_PASSWORD}')]
#[Description('Create the platform owner, or reset their password from OWNER_PASSWORD')]
class SyncOwner extends Command
{
    public function handle(): int
    {
        $owner = config('kalemon.owner');
        $resetPassword = $this->option('reset-password') || config('kalemon.owner.reset_password');

        if (blank($owner['password']) && $resetPassword) {
            $this->error('OWNER_PASSWORD is empty, so the password cannot be reset.');

            return self::FAILURE;
        }

        $user = User::query()->where('email', $owner['email'])->first();

        if ($user === null) {
            if (blank($owner['password'])) {
                $this->warn("No owner {$owner['email']} yet and OWNER_PASSWORD is empty: run db:seed to create one with a random password.");

                return self::SUCCESS;
            }

            User::query()->create([
                'type' => UserType::Platform,
                'name' => $owner['name'],
                'email' => $owner['email'],
                'platform_role' => PlatformRole::Owner,
                'status' => UserStatus::Active,
                'password' => $owner['password'],
                'locale' => 'ar',
            ]);
            $this->info("Owner {$owner['email']} created.");

            return self::SUCCESS;
        }

        if (! $resetPassword) {
            $this->line("Owner {$owner['email']} already exists (password unchanged).");

            return self::SUCCESS;
        }

        $user->forceFill([
            'type' => UserType::Platform,
            'platform_role' => PlatformRole::Owner,
            'status' => UserStatus::Active,
            'password' => $owner['password'],
        ])->save();
        $user->tokens()->delete();

        $this->warn("Owner {$owner['email']}: password reset from OWNER_PASSWORD and account re-activated.");
        $this->warn('Set OWNER_RESET_PASSWORD=false now, so later restarts do not reset it again.');

        return self::SUCCESS;
    }
}
