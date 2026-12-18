<?php

namespace Tests\Feature;

use App\Domain\Leads\Enums\ClientType;
use App\Domain\Leads\Enums\LeadNoteSnippet;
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
 * The status badges on the inbox row and in the lead panel use the client's
 * own wording (Jobs: "Invited", not "Offer sent"), the same as the status
 * filter and the panel's status buttons.
 */
class InboxClientTypeStatusLabelTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Tenant::firstOrCreate(['id' => Tenant::DEFAULT_ID], ['slug' => 'default', 'name' => 'lodgely']);
    }

    private function user(string $role, ?ClientType $type = null): User
    {
        $user = User::create([
            'name' => 'U', 'email' => $role.'@example.com', 'password' => Hash::make('p'),
            'role' => $role, 'is_active' => true, 'client_type' => $type?->value,
        ]);
        if ($role === 'client') {
            UserLeadScope::create(['user_id' => $user->id, 'tenant_id' => Tenant::DEFAULT_ID, 'client_name' => 'Acme']);
        }

        return $user;
    }

    /** The rendered <tbody>, i.e. the table rows without the filter selects. */
    private function tableBody(string $html): string
    {
        preg_match('/<tbody.*?<\/tbody>/s', $html, $m);

        return $m[0] ?? '';
    }

    public function test_jobs_client_sees_its_own_wording_on_the_row_badge(): void
    {
        $client = $this->user('client', ClientType::Jobs);
        Lead::factory()->create(['client_name' => 'Acme', 'status' => 'offer_sent']);

        $body = $this->tableBody(
            Livewire::actingAs($client)->withQueryParams(['status' => 'offer_sent'])->test(InboxPage::class)->html()
        );

        $this->assertStringContainsString('Invited', $body);
        $this->assertStringNotContainsString('Offer sent', $body);
    }

    public function test_jobs_client_sees_its_own_wording_on_the_lead_panel_badge(): void
    {
        $client = $this->user('client', ClientType::Jobs);
        $lead = Lead::factory()->create(['client_name' => 'Acme', 'status' => 'successful']);

        $html = Livewire::actingAs($client)->test(InboxPage::class)
            ->call('selectLead', $lead->id)
            ->html();

        // Every Successful-coloured badge on the page (table row + panel
        // header). The page also offers "Successful — booked" quick-note
        // phrases, which are note text, not a status badge.
        $badgeClasses = preg_quote(\App\Domain\Leads\Enums\LeadStatus::Successful->badgeClasses(), '/');
        preg_match_all('/'.$badgeClasses.'">\s*(.*?)\s*<\/span>/s', $html, $m);

        $this->assertGreaterThanOrEqual(2, count($m[1]), 'row badge and panel badge');
        $this->assertSame(['Hired'], array_values(array_unique($m[1])));
    }

    public function test_individual_intent_client_sees_enrolled(): void
    {
        $client = $this->user('client', ClientType::IndividualIntent);
        Lead::factory()->create(['client_name' => 'Acme', 'status' => 'successful']);

        $body = $this->tableBody(Livewire::actingAs($client)->test(InboxPage::class)->html());

        $this->assertStringContainsString('Enrolled', $body);
        $this->assertStringNotContainsString('Successful', $body);
    }

    public function test_operators_keep_the_default_wording(): void
    {
        $operator = $this->user('operator');
        Lead::factory()->create(['client_name' => 'Acme', 'status' => 'offer_sent']);

        $body = $this->tableBody(Livewire::actingAs($operator)->test(InboxPage::class)->html());

        $this->assertStringContainsString('Offer sent', $body);
        $this->assertStringNotContainsString('Invited', $body);
    }

    public function test_jobs_client_gets_quick_note_phrases_with_its_status_words(): void
    {
        $client = $this->user('client', ClientType::Jobs);
        $lead = Lead::factory()->create(['client_name' => 'Acme', 'status' => 'new']);

        Livewire::actingAs($client)->test(InboxPage::class)
            ->call('selectLead', $lead->id)
            ->assertSee('Rejected — price')
            ->assertSee('Hired — booked')
            ->assertDontSee('Declined — price')
            ->assertDontSee('Successful — booked')
            // Phrases without a status word are the same for every type.
            ->assertSee('Mailed them');
    }

    public function test_other_client_types_keep_the_default_quick_note_phrases(): void
    {
        foreach ([ClientType::B2b, ClientType::B2c, ClientType::IndividualIntent] as $type) {
            $this->assertSame(
                LeadNoteSnippet::options(),
                LeadNoteSnippet::options($type),
                "{$type->value} should read as B2B",
            );
        }
    }

    public function test_jobs_phrases_are_translated_to_german(): void
    {
        app()->setLocale('de');

        $this->assertSame('Abgelehnt — Preis', LeadNoteSnippet::DeclinedPrice->text(ClientType::Jobs));
        $this->assertSame('Eingestellt — unterschrieben', LeadNoteSnippet::SuccessfulSigned->text(ClientType::Jobs));
    }
}

