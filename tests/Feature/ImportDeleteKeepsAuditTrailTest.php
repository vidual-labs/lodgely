<?php

namespace Tests\Feature;

use App\Domain\Leads\Services\LeadIngestor;
use App\Models\Import;
use App\Models\Lead;
use App\Models\LeadEvent;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Deleting an import soft-deletes its leads (audit trail and vigilo
 * tombstones survive) but still lets a re-fetch rebuild them.
 */
class ImportDeleteKeepsAuditTrailTest extends TestCase
{
    use RefreshDatabase;

    private User $operator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Tenant::firstOrCreate(['id' => Tenant::DEFAULT_ID], ['slug' => 'default', 'name' => 'lodgely']);
        $this->operator = User::create([
            'name' => 'Op', 'email' => 'op@example.com', 'password' => Hash::make('p'),
            'role' => 'operator', 'is_active' => true,
        ]);
    }

    private function import(string $source): Import
    {
        return Import::create(['tenant_id' => Tenant::DEFAULT_ID, 'source' => $source, 'label' => 'batch']);
    }

    private function ingest(Import $import, string $externalId, string $email): Lead
    {
        return app(LeadIngestor::class)->ingest([
            'source'      => $import->source,
            'external_id' => $externalId,
            'client_name' => 'Acme',
            'email'       => $email,
        ], $import);
    }

    /** @return array<string, array{string, string, string}> */
    public static function sources(): array
    {
        return [
            'openflow'      => ['openflow', 'imports.openflow.imports.destroy', 'imports.openflow.imports.destroy-all'],
            'google sheets' => ['google_sheets', 'imports.google-sheets.imports.destroy', 'imports.google-sheets.imports.destroy-all'],
            'meta leads'    => ['meta_leads', 'imports.meta-leads.imports.destroy', 'imports.meta-leads.imports.destroy-all'],
        ];
    }

    #[DataProvider('sources')]
    public function test_deleting_one_import_soft_deletes_its_leads_and_allows_a_refetch(string $source, string $destroyRoute, string $_): void
    {
        $import = $this->import($source);
        $lead = $this->ingest($import, 'sub-1', 'jane@example.com');
        $eventsBefore = LeadEvent::where('lead_id', $lead->id)->count();

        $this->actingAs($this->operator)->post(route($destroyRoute, $import))->assertRedirect();

        $trashed = Lead::withTrashed()->find($lead->id);
        $this->assertNotNull($trashed, 'lead must not be hard-deleted');
        $this->assertTrue($trashed->trashed());
        $this->assertNull($trashed->external_id);

        $deleted = LeadEvent::where('lead_id', $lead->id)->where('type', 'lead.deleted')->first();
        $this->assertNotNull($deleted);
        $this->assertSame('sub-1', $deleted->payload['external_id']);
        $this->assertSame('import_deleted', $deleted->payload['reason']);
        $this->assertSame($eventsBefore + 1, LeadEvent::where('lead_id', $lead->id)->count());

        $again = $this->ingest($this->import($source), 'sub-1', 'jane@example.com');
        $this->assertNotSame($lead->id, $again->id);
        $this->assertTrue($again->wasRecentlyCreated);
        $this->assertFalse((bool) $again->duplicate_flag, 'the soft-deleted copy must not make the re-fetched lead a duplicate');
    }

    #[DataProvider('sources')]
    public function test_deleting_all_imports_soft_deletes_every_lead_including_already_deleted_ones(string $source, string $_, string $destroyAllRoute): void
    {
        $import = $this->import($source);
        $live = $this->ingest($import, 'sub-1', 'a@example.com');
        $alreadyGone = $this->ingest($import, 'sub-2', 'b@example.com');
        $alreadyGone->delete();

        $this->actingAs($this->operator)->post(route($destroyAllRoute))->assertRedirect();

        $this->assertSame(0, Lead::count());
        $this->assertSame(2, Lead::onlyTrashed()->count());
        $this->assertSame(0, Lead::withTrashed()->whereNotNull('external_id')->count());
        $this->assertSame(1, LeadEvent::where('lead_id', $live->id)->where('type', 'lead.deleted')->count());

        // Both rows come back on the next fetch.
        $import2 = $this->import($source);
        $this->assertTrue($this->ingest($import2, 'sub-1', 'a@example.com')->wasRecentlyCreated);
        $this->assertTrue($this->ingest($import2, 'sub-2', 'b@example.com')->wasRecentlyCreated);
    }
}
