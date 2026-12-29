<?php

namespace Tests\Feature;

use App\Domain\Demo\DemoDataManager;
use App\Models\Lead;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * The demo accounts' password is published in the README, so it must never
 * open an install others can reach.
 */
class SecurityCheckTest extends TestCase
{
    use RefreshDatabase;

    private function makePublic(): void
    {
        config(['app.url' => 'https://leads.example.com']);
    }

    private function realOperator(): User
    {
        return User::factory()->create(['email' => 'me@example.org', 'role' => 'operator', 'is_active' => true]);
    }

    public function test_seeding_a_public_install_creates_no_demo_accounts_or_leads(): void
    {
        $this->makePublic();
        $this->seed(DatabaseSeeder::class);

        $this->assertSame(0, User::count());
        $this->assertSame(0, Lead::count());
    }

    public function test_demo_data_on_a_public_install_has_no_known_password(): void
    {
        $this->makePublic();
        app(DemoDataManager::class)->load();

        $this->assertFalse(User::where('email', DemoDataManager::DEMO_OPERATOR_EMAIL)->exists());
        $clients = User::whereIn('email', DemoDataManager::DEMO_CLIENT_EMAILS)->get();
        $this->assertCount(2, $clients);
        foreach ($clients as $client) {
            $this->assertFalse(Hash::check(DemoDataManager::DEMO_PASSWORD, $client->password));
        }
    }

    public function test_it_reports_demo_logins_without_changing_them(): void
    {
        $this->seed(DatabaseSeeder::class);

        $this->artisan('lodgely:security:check')
            ->expectsOutputToContain('Demo login operator@example.com')
            ->assertFailed();

        $this->assertSame(3, User::where('is_active', true)->count());
    }

    public function test_it_disables_demo_logins_but_leaves_a_changed_password_alone(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->realOperator();
        User::where('email', 'client.acme@example.com')->sole()->update(['password' => Hash::make('changed-long-ago')]);

        $this->artisan('lodgely:security:check', ['--disable-demo-logins' => true])->run();

        $this->assertFalse(Auth::validate(['email' => 'operator@example.com', 'password' => 'password', 'is_active' => true]));
        $this->assertFalse(User::where('email', 'client.northwind@example.com')->sole()->is_active);
        $this->assertTrue(User::where('email', 'client.acme@example.com')->sole()->is_active);
        $this->assertTrue(User::where('email', 'me@example.org')->sole()->is_active);
    }

    public function test_it_never_locks_out_the_last_operator(): void
    {
        $this->seed(DatabaseSeeder::class);

        $this->artisan('lodgely:security:check', ['--disable-demo-logins' => true])
            ->expectsOutputToContain('no other active operator')
            ->assertFailed();

        $this->assertSame(3, User::where('is_active', true)->count());
    }

    public function test_the_session_cookie_is_secure_on_https_even_when_app_url_is_not(): void
    {
        config(['session.secure' => null]);

        $name = config('session.cookie');
        $this->assertFalse($this->get('http://localhost/login')->getCookie($name, false)->isSecure());
        $this->assertTrue($this->get('https://localhost/login')->getCookie($name, false)->isSecure());
    }
}
