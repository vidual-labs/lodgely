<?php

namespace Tests\Feature;

use App\Livewire\Inbox\InboxPage;
use App\Models\Lead;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UserLeadScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * A bulk selection only covers the page on screen, and a bulk edit that
 * empties the current page does not strand the user on an empty page.
 */
class InboxBulkSelectionPagingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config()->set('lodgely.pagination.per_page', 25);
    }

    private function client(): User
    {
        Tenant::firstOrCreate(['id' => Tenant::DEFAULT_ID], ['slug' => 'default', 'name' => 'lodgely']);
        $user = User::create([
            'name' => 'C', 'email' => 'c@example.com', 'password' => Hash::make('p'),
            'role' => 'client', 'is_active' => true,
        ]);
        UserLeadScope::create(['user_id' => $user->id, 'tenant_id' => Tenant::DEFAULT_ID, 'client_name' => 'Acme']);

        return $user;
    }

    public function test_changing_page_clears_the_selection(): void
    {
        $client = $this->client();
        Lead::factory()->count(30)->create(['client_name' => 'Acme']);

        $t = Livewire::actingAs($client)->test(InboxPage::class)->call('bulkToggleAll');
        $this->assertCount(25, $t->get('bulkSelected'));

        $t->call('nextPage')->assertSet('bulkSelected', []);
    }

    public function test_select_all_on_page_two_selects_the_rows_of_page_two(): void
    {
        $client = $this->client();
        // Two full pages: the old count-based check saw "25 of 25 selected"
        // on page 2 and cleared the selection instead of selecting.
        Lead::factory()->count(50)->create(['client_name' => 'Acme']);

        $t = Livewire::actingAs($client)->test(InboxPage::class)
            ->call('bulkToggleAll');
        $page1 = $t->get('bulkSelected');

        $t->call('setPage', 2)->call('bulkToggleAll');

        $this->assertCount(25, $t->get('bulkSelected'));
        $this->assertSame([], array_intersect($page1, $t->get('bulkSelected')));

        // Clicking it again deselects them.
        $t->call('bulkToggleAll')->assertSet('bulkSelected', []);
    }

    public function test_bulk_edit_that_empties_the_page_moves_back_to_a_page_with_rows(): void
    {
        $client = $this->client();
        Lead::factory()->count(26)->create(['client_name' => 'Acme', 'status' => 'new']);

        $t = Livewire::actingAs($client)->withQueryParams(['status' => 'new'])->test(InboxPage::class)
            ->call('setPage', 2)
            ->call('bulkToggleAll');
        $this->assertCount(1, $t->get('bulkSelected'));

        $t->set('bulkStatusValue', 'reviewed')
            ->call('bulkSetStatus')
            ->assertDontSee('No leads match these filters yet.');

        $this->assertSame(1, $t->instance()->getPage());
    }

    public function test_bulk_edit_that_leaves_rows_on_the_page_stays_on_it(): void
    {
        $client = $this->client();
        Lead::factory()->count(30)->create(['client_name' => 'Acme', 'priority' => 'low']);

        $t = Livewire::actingAs($client)->test(InboxPage::class)
            ->call('setPage', 2)
            ->call('bulkToggleAll')
            ->set('bulkPriorityValue', 'high')
            ->call('bulkSetPriority');

        $this->assertSame(2, $t->instance()->getPage());
    }
}
