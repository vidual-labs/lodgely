<?php

namespace Tests\Feature;

use App\Domain\Leads\Enums\LeadStatus;
use App\Domain\Leads\Services\DuplicateDetector;
use App\Domain\Leads\Services\LeadIngestor;
use App\Livewire\Inbox\InboxPage;
use App\Models\Lead;
use App\Models\LeadEvent;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Duplicates match within one client only, and re-checking a duplicate keeps
 * its status in step with the flag.
 */
class DuplicateDetectionPerClientTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Tenant::firstOrCreate(['id' => Tenant::DEFAULT_ID], ['slug' => 'default', 'name' => 'lodgely']);
    }

    private function ingest(?string $client, string $email = 'sam@example.com'): Lead
    {
        return app(LeadIngestor::class)->ingest([
            'source' => 'csv', 'full_name' => 'Sam', 'email' => $email, 'client_name' => $client,
        ]);
    }

    public function test_the_same_person_enquiring_with_two_clients_is_a_lead_for_each(): void
    {
        $this->ingest('Acme');
        $b = $this->ingest('Bolt');

        $this->assertFalse((bool) $b->duplicate_flag);
        $this->assertSame(LeadStatus::New, $b->status);
    }

    public function test_a_repeat_enquiry_with_the_same_client_is_still_a_duplicate(): void
    {
        $first = $this->ingest('Acme');
        $again = $this->ingest('Acme');

        $this->assertTrue((bool) $again->duplicate_flag);
        $this->assertSame($first->id, $again->duplicate_of_id);
        $this->assertSame(LeadStatus::Duplicate, $again->status);
    }

    public function test_leads_without_a_client_only_match_each_other(): void
    {
        $this->ingest('Acme');
        $none = $this->ingest(null);
        $noneAgain = $this->ingest(null);

        $this->assertFalse((bool) $none->duplicate_flag);
        $this->assertSame($none->id, $noneAgain->duplicate_of_id);
    }

    public function test_recheck_returns_a_duplicate_to_new_once_its_original_is_gone(): void
    {
        $first = $this->ingest('Acme');
        $dupe = $this->ingest('Acme');
        $first->delete();

        $this->assertTrue(app(DuplicateDetector::class)->reconcile($dupe));

        $this->assertSame(LeadStatus::New, $dupe->fresh()->status);
        $this->assertFalse((bool) $dupe->fresh()->duplicate_flag);
    }

    public function test_recheck_marks_a_new_lead_that_now_matches_as_duplicate(): void
    {
        $lead = Lead::factory()->create([
            'client_name' => 'Acme', 'email_normalized' => 'sam@example.com', 'status' => 'new',
        ]);
        $later = Lead::factory()->create([
            'client_name' => 'Acme', 'email_normalized' => 'sam@example.com', 'status' => 'new',
        ]);

        app(DuplicateDetector::class)->reconcile($later);

        $this->assertSame(LeadStatus::Duplicate, $later->fresh()->status);
        $this->assertSame($lead->id, $later->fresh()->duplicate_of_id);
    }

    public function test_recheck_leaves_a_worked_status_alone(): void
    {
        Lead::factory()->create(['client_name' => 'Acme', 'email_normalized' => 'sam@example.com', 'status' => 'new']);
        $worked = Lead::factory()->create([
            'client_name' => 'Acme', 'email_normalized' => 'sam@example.com', 'status' => 'pending',
        ]);

        app(DuplicateDetector::class)->reconcile($worked);

        $this->assertTrue((bool) $worked->fresh()->duplicate_flag);
        $this->assertSame(LeadStatus::Pending, $worked->fresh()->status);
    }

    public function test_the_inbox_recheck_logs_the_status_change(): void
    {
        $operator = User::create([
            'name' => 'O', 'email' => 'o@example.com', 'password' => Hash::make('p'),
            'role' => 'operator', 'is_active' => true,
        ]);
        $first = $this->ingest('Acme');
        $dupe = $this->ingest('Acme');
        $first->delete();

        $this->actingAs($operator);
        Livewire::test(InboxPage::class)->call('reconcileDuplicate', $dupe->id);

        $event = LeadEvent::where('lead_id', $dupe->id)->where('type', 'lead.status_changed')->first();
        $this->assertNotNull($event);
        $this->assertSame(['from' => 'duplicate', 'to' => 'new'], array_intersect_key($event->payload, ['from' => 1, 'to' => 1]));
    }
}
