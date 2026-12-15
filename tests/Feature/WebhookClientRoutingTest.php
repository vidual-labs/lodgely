<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WebhookEndpoint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * A webhook token is handed to one client's site, so the payload must not be
 * able to file leads under another client, and the reply must not reveal
 * whether a contact already exists anywhere in the install.
 */
class WebhookClientRoutingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Tenant::firstOrCreate(['id' => Tenant::DEFAULT_ID], ['slug' => 'default', 'name' => 'lodgely']);
    }

    private function endpoint(?string $defaultClient): WebhookEndpoint
    {
        $user = User::create([
            'name' => 'Op', 'email' => 'op'.uniqid().'@example.com', 'password' => Hash::make('p'),
            'role' => 'operator', 'is_active' => true,
        ]);

        return WebhookEndpoint::create([
            'tenant_id'           => Tenant::DEFAULT_ID,
            'user_id'             => $user->id,
            'token'               => bin2hex(random_bytes(16)),
            'label'               => 'Site form',
            'default_client_name' => $defaultClient,
            'is_active'           => true,
        ]);
    }

    public function test_endpoint_with_a_default_client_ignores_client_name_in_the_body(): void
    {
        $endpoint = $this->endpoint('Client A');

        $this->postJson('/api/webhooks/'.$endpoint->token, [
            'email'       => 'jane@example.com',
            'client_name' => 'Client B',
        ])->assertCreated();

        $this->assertSame(['Client A'], Lead::pluck('client_name')->all());
    }

    public function test_endpoint_without_a_default_client_uses_client_name_from_the_body(): void
    {
        $endpoint = $this->endpoint(null);

        $this->postJson('/api/webhooks/'.$endpoint->token, [
            'email'       => 'jane@example.com',
            'client_name' => 'Client B',
        ])->assertCreated();

        $this->assertSame(['Client B'], Lead::pluck('client_name')->all());
    }

    public function test_reply_does_not_reveal_an_existing_contact(): void
    {
        Lead::create([
            'tenant_id' => Tenant::DEFAULT_ID, 'source' => 'manual', 'client_name' => 'Other client',
            'email' => 'jane@example.com', 'email_normalized' => 'jane@example.com',
            'status' => 'new', 'priority' => 'medium',
        ]);
        $endpoint = $this->endpoint('Client A');

        $this->postJson('/api/webhooks/'.$endpoint->token, ['email' => 'jane@example.com'])
            ->assertCreated()
            ->assertExactJson(['status' => 'accepted']);
    }
}
