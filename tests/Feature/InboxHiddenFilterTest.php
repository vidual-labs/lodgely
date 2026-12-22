<?php

namespace Tests\Feature;

use App\Livewire\Inbox\InboxPage;
use App\Models\Lead;
use App\Models\SavedFilter;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UserLeadScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * A filter whose dropdown the user has hidden in Filter options never
 * filters the list: there would be no way to see or clear it. Source is the
 * exception, because the Sources chips show and clear it.
 */
class InboxHiddenFilterTest extends TestCase
{
    use RefreshDatabase;

    private User $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Tenant::firstOrCreate(['id' => Tenant::DEFAULT_ID], ['slug' => 'default', 'name' => 'lodgely']);

        $this->client = User::create([
            'name' => 'C', 'email' => 'c@example.com', 'password' => Hash::make('p'),
            'role' => 'client', 'is_active' => true,
        ]);
        UserLeadScope::create(['user_id' => $this->client->id, 'tenant_id' => Tenant::DEFAULT_ID, 'client_name' => 'Acme']);

        Lead::factory()->create(['client_name' => 'Acme', 'status' => 'new', 'source' => 'csv', 'full_name' => 'Nina New']);
        Lead::factory()->create(['client_name' => 'Acme', 'status' => 'reviewed', 'source' => 'webhook', 'full_name' => 'Rita Reviewed']);
    }

    public function test_a_default_view_value_for_a_hidden_dropdown_is_ignored(): void
    {
        SavedFilter::create([
            'user_id' => $this->client->id, 'tenant_id' => Tenant::DEFAULT_ID,
            'name' => 'New only', 'is_default' => true, 'filters' => ['status' => 'new'],
        ]);
        $this->client->forceFill(['inbox_filters' => ['priority', 'source']])->save();

        $this->actingAs($this->client)->get('/inbox')
            ->assertSee('Nina New')
            ->assertSee('Rita Reviewed');
    }

    public function test_a_url_value_for_a_hidden_dropdown_is_ignored(): void
    {
        $this->client->forceFill(['inbox_filters' => ['priority', 'source']])->save();

        $this->actingAs($this->client);
        Livewire::withQueryParams(['status' => 'new', 'priority' => 'high'])
            ->test(InboxPage::class)
            ->assertSet('status', '')
            ->assertSet('priority', 'high');
    }

    public function test_a_shown_dropdown_still_filters(): void
    {
        $this->actingAs($this->client)->get('/inbox?status=new')
            ->assertSee('Nina New')
            ->assertDontSee('Rita Reviewed');
    }

    public function test_a_source_filter_survives_a_hidden_source_dropdown_and_opens_the_sources_chips(): void
    {
        $this->client->forceFill(['inbox_filters' => ['status']])->save();

        $this->actingAs($this->client);
        Livewire::withQueryParams(['source' => 'csv'])
            ->test(InboxPage::class)
            ->assertSet('source', 'csv')
            ->assertSee('sourcesOpen: true', false)
            ->assertSee('Nina New')
            ->assertDontSee('Rita Reviewed');
    }

    public function test_array_shaped_filter_params_are_ignored_instead_of_failing(): void
    {
        $this->actingAs($this->client);

        $this->get('/inbox?status[]=new&q[]=x&sort[]=name_asc')
            ->assertOk()
            ->assertSee('Rita Reviewed');

        $this->get('/inbox/export?status[]=new&format[]=csv')
            ->assertOk();
    }
}
