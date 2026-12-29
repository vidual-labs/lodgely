<?php

namespace Database\Seeders;

use App\Domain\Demo\DemoDataManager;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Deployment;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DatabaseSeeder extends Seeder
{
    /**
     * Bootstrap a demo install: the default tenant plus the canonical demo
     * dataset — the demo operator (`operator@example.com`), two scoped client
     * logins and ~74 neutral leads with a known duplicate pair.
     *
     * The dataset comes from {@see DemoDataManager::load()}, the same code the
     * Settings → Demo data page runs, so seeded leads carry the demo_seed
     * import tag and that page can remove them again. (The seeder used to
     * build its own untagged copy, which "Unload" could not see.) load() is a
     * no-op while demo content exists, so re-running the seeder no longer
     * piles up another 74 leads.
     *
     * On a public install (APP_ENV=production or an https:// APP_URL) only the
     * tenant is created: the demo operator's password is in the README.
     */
    public function run(): void
    {
        // Default tenant — single-tenant MVP, but schema is ready for more.
        Tenant::firstOrCreate(
            ['id' => Tenant::DEFAULT_ID],
            ['slug' => 'default', 'name' => config('lodgely.brand.name')],
        );

        if (Deployment::isPublic()) {
            $this->command?->warn('Public install: demo accounts and leads were not created.');
            $this->command?->line('Create your login with: php artisan lodgely:user:create --role=operator');

            return;
        }

        // The README's first sign-in. Ensured on its own because load() skips
        // everything while any demo content (e.g. mock ad metrics) exists. An
        // existing account keeps its password.
        User::firstOrCreate(
            ['email' => DemoDataManager::DEMO_OPERATOR_EMAIL],
            [
                'name'      => 'Demo Operator',
                'password'  => Hash::make(DemoDataManager::DEMO_PASSWORD),
                'role'      => 'operator',
                'is_active' => true,
            ],
        );

        app(DemoDataManager::class)->load();
    }
}
