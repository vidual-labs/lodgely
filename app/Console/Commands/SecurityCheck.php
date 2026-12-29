<?php

namespace App\Console\Commands;

use App\Domain\Demo\DemoDataManager;
use App\Domain\Leads\Enums\UserRole;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Reports the settings that leave a public install exposed: demo logins that
 * still use the published password, missing HTTPS settings, debug mode, the
 * default database password, operators without two-factor login.
 *
 * Read-only unless --disable-demo-logins is given. Exits non-zero when it
 * finds something, so it can run from cron or a deploy script.
 */
class SecurityCheck extends Command
{
    protected $signature = 'lodgely:security:check
        {--disable-demo-logins : Deactivate demo accounts that still use the published password}';

    protected $description = 'Check this install for demo logins and unsafe settings.';

    public function handle(): int
    {
        $exposed = $this->exposedDemoLogins();

        if ($this->option('disable-demo-logins') && $exposed->isNotEmpty()) {
            if (! $this->disable($exposed)) {
                return self::FAILURE;
            }
            $exposed = $this->exposedDemoLogins();
        }

        $problems = $this->problems($exposed);

        if ($problems === []) {
            $this->info('No problems found.');

            return self::SUCCESS;
        }

        foreach ($problems as $problem) {
            $this->line(" - {$problem}");
        }
        $this->error(count($problems).' problem(s) found.');

        return self::FAILURE;
    }

    /** @return Collection<int, User> */
    private function exposedDemoLogins(): Collection
    {
        return User::query()
            ->whereIn('email', DemoDataManager::demoEmails())
            ->where('is_active', true)
            ->get()
            ->filter(static fn (User $u) => Hash::check(DemoDataManager::DEMO_PASSWORD, $u->password))
            ->values();
    }

    /** @param Collection<int, User> $users */
    private function disable(Collection $users): bool
    {
        $otherOperator = User::query()
            ->where('role', UserRole::Operator->value)
            ->where('is_active', true)
            ->whereNotIn('id', $users->pluck('id'))
            ->exists();

        if (! $otherOperator) {
            $this->error('Nothing changed: no other active operator account exists, so you would be locked out.');
            $this->line('Create your own first: php artisan lodgely:user:create --role=operator');

            return false;
        }

        foreach ($users as $user) {
            // EnsureUserIsActive ends any open session on its next request.
            $user->forceFill(['is_active' => false, 'remember_token' => Str::random(60)])->save();
            Log::warning('lodgely.user.demo_login_disabled', ['user_id' => $user->id, 'by' => 'cli']);
            $this->info("Deactivated {$user->email}.");
        }

        return true;
    }

    /**
     * @param  Collection<int, User>  $exposed
     * @return list<string>
     */
    private function problems(Collection $exposed): array
    {
        $problems = [];

        foreach ($exposed as $user) {
            $problems[] = "Demo login {$user->email} ({$user->role->value}) is active with the published password. Run this command with --disable-demo-logins.";
        }
        if (! str_starts_with((string) config('app.url'), 'https://')) {
            $problems[] = 'APP_URL is not an https:// address. Password-reset links are built from it.';
        }
        if (config('session.secure') === false) {
            $problems[] = 'SESSION_SECURE_COOKIE=false lets the login cookie travel over plain HTTP. Remove it from .env.';
        }
        if (config('app.debug')) {
            $problems[] = 'APP_DEBUG=true shows configuration details on error pages. Set it to false.';
        }
        $connection = (string) config('database.default');
        if ($connection === 'pgsql' && in_array(config('database.connections.pgsql.password'), [null, '', 'lodgely'], true)) {
            $problems[] = 'DB_PASSWORD is empty or still the default.';
        }
        if (blank(config('lodgely.backup.passphrase'))) {
            $problems[] = 'LODGELY_BACKUP_PASSPHRASE is not set, so backups hold all leads unencrypted.';
        }

        $withoutTwoFactor = User::query()
            ->where('role', UserRole::Operator->value)
            ->where('is_active', true)
            ->get()
            ->reject(static fn (User $u) => $u->hasTwoFactorEnabled())
            ->count();
        if ($withoutTwoFactor > 0) {
            $problems[] = "{$withoutTwoFactor} active operator account(s) without two-factor authentication.";
        }

        return $problems;
    }
}
