<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\SavedFilter;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UserLeadScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * With a default saved view ("New only"), an explicit action that lands on
 * "no filters" shows all leads once, instead of silently re-applying the
 * default view. A plain reload still opens the default view.
 */
class InboxDefaultViewSkipTest extends TestCase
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

        SavedFilter::create([
            'user_id' => $this->client->id, 'tenant_id' => Tenant::DEFAULT_ID,
            'name' => 'New only', 'is_default' => true, 'filters' => ['status' => 'new'],
        ]);
    }

    public function test_a_bare_inbox_opens_the_default_view(): void
    {
        $this->actingAs($this->client)->get('/inbox')
            ->assertSee('Nina New')
            ->assertDontSee('Rita Reviewed');
    }

    public function test_loading_an_empty_saved_view_shows_all_leads_and_a_reload_restores_the_default(): void
    {
        $all = SavedFilter::create([
            'user_id' => $this->client->id, 'tenant_id' => Tenant::DEFAULT_ID,
            'name' => 'All', 'is_default' => false,
            'filters' => ['search' => '', 'status' => '', 'sort' => 'created_desc'],
        ]);

        $this->actingAs($this->client)
            ->followingRedirects()
            ->post(route('inbox.saved-filters.action', $all), ['action' => 'load'])
            ->assertSee('Nina New')
            ->assertSee('Rita Reviewed');

        // The skip is one-shot: reloading /inbox opens the default view again.
        $this->get('/inbox')->assertDontSee('Rita Reviewed');
    }

    public function test_turning_off_the_last_source_chip_shows_all_leads(): void
    {
        $this->actingAs($this->client)
            ->get('/inbox?source=csv')
            ->assertSee(route('inbox.all'), false);

        $this->followingRedirects()
            ->get(route('inbox.all'))
            ->assertSee('Nina New')
            ->assertSee('Rita Reviewed');
    }

    public function test_applying_the_column_panel_with_no_filters_keeps_all_leads(): void
    {
        $this->actingAs($this->client)
            ->followingRedirects()
            ->post(route('inbox.columns.update'), ['action' => 'apply', 'columns' => ['name', 'status']])
            ->assertSee('Nina New')
            ->assertSee('Rita Reviewed');
    }

    public function test_redirects_that_keep_filters_do_not_skip_anything(): void
    {
        $this->actingAs($this->client)
            ->post(route('inbox.columns.update'), ['action' => 'apply', 'columns' => ['name'], 'status' => 'reviewed'])
            ->assertRedirect(route('inbox', ['status' => 'reviewed']))
            ->assertSessionMissing('inbox.skip-default-view');
    }
}
