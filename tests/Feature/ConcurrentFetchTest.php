<?php

namespace Tests\Feature;

use App\Domain\Leads\Services\LeadIngestor;
use App\Domain\Reporting\DTOs\AdMetricsSnapshot;
use App\Domain\Reporting\DTOs\CreativeMetricsSnapshot;
use App\Domain\Reporting\Services\CreativeMetricsIngestor;
use App\Domain\Reporting\Services\MetricsIngestor;
use App\Models\AdCreativeReport;
use App\Models\AdSpendReport;
use App\Models\Lead;
use App\Models\Tenant;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Two fetches of the same source overlapping: the "other" fetch writes its
 * row right after this one looked for it and found nothing. The unique
 * indexes stop the second insert, and the ingestors fall back to the row
 * that is already there instead of failing or writing it twice.
 */
class ConcurrentFetchTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Tenant::firstOrCreate(['id' => Tenant::DEFAULT_ID], ['slug' => 'default', 'name' => 'lodgely']);
    }

    /** Run $otherFetch once, right after the first lookup on $table. */
    private function interleaveAfterFirstLookup(string $table, callable $otherFetch): void
    {
        $done = false;
        Event::listen(QueryExecuted::class, function (QueryExecuted $q) use (&$done, $table, $otherFetch) {
            if (! $done && str_starts_with($q->sql, 'select') && str_contains($q->sql, '"'.$table.'"')) {
                $done = true;
                $otherFetch();
            }
        });
    }

    public function test_an_overlapping_lead_fetch_returns_the_lead_the_other_fetch_wrote(): void
    {
        $this->interleaveAfterFirstLookup('leads', fn () => DB::table('leads')->insert([
            'tenant_id' => Tenant::DEFAULT_ID, 'source' => 'google_sheets', 'external_id' => 'row-7',
            'full_name' => 'Other fetch', 'status' => 'new', 'priority' => 'medium',
            'created_at' => now(), 'updated_at' => now(),
        ]));

        $lead = app(LeadIngestor::class)->ingest([
            'source' => 'google_sheets', 'external_id' => 'row-7', 'full_name' => 'This fetch',
        ]);

        $this->assertSame('Other fetch', $lead->full_name);
        $this->assertFalse($lead->wasRecentlyCreated);
        $this->assertSame(1, Lead::where('external_id', 'row-7')->count());
    }

    public function test_an_overlapping_metrics_fetch_updates_instead_of_doubling_spend(): void
    {
        $this->interleaveAfterFirstLookup('ad_spend_reports', fn () => AdSpendReport::create([
            'tenant_id' => Tenant::DEFAULT_ID, 'platform' => 'meta', 'date' => '2026-12-01',
            'campaign_id' => 'c1', 'impressions' => 1, 'clicks' => 1, 'spend_cents' => 500,
            'currency' => 'EUR', 'platform_leads' => 0,
        ]));

        $result = app(MetricsIngestor::class)->ingest([
            new AdMetricsSnapshot('meta', '2026-12-01', 'c1', 'Camp', 10, 2, 500, 'EUR', 1),
        ], Tenant::DEFAULT_ID);

        $this->assertSame(['inserted' => 0, 'updated' => 1], $result);
        $this->assertSame(1, AdSpendReport::count());
        $this->assertSame(500, (int) AdSpendReport::sum('spend_cents'));
    }

    public function test_an_overlapping_creative_fetch_updates_instead_of_duplicating(): void
    {
        $this->interleaveAfterFirstLookup('ad_creative_reports', fn () => AdCreativeReport::create([
            'tenant_id' => Tenant::DEFAULT_ID, 'platform' => 'meta', 'date' => '2026-12-01',
            'dimension' => 'ad', 'external_id' => 'ad-1', 'label' => 'Ad', 'impressions' => 1, 'clicks' => 1,
            'spend_cents' => 300, 'currency' => 'EUR', 'platform_leads' => 0,
        ]));

        $result = app(CreativeMetricsIngestor::class)->ingest([
            new CreativeMetricsSnapshot('meta', '2026-12-01', 'ad', 'ad-1', 'Ad', null, null, 10, 2, 300, 'EUR', 1),
        ], Tenant::DEFAULT_ID);

        $this->assertSame(['inserted' => 0, 'updated' => 1], $result);
        $this->assertSame(1, AdCreativeReport::count());
    }

    public function test_default_connector_snapshots_are_unique_despite_a_null_client_name(): void
    {
        $row = [
            'tenant_id' => Tenant::DEFAULT_ID, 'client_name' => null, 'platform' => 'meta', 'date' => '2026-12-01',
            'campaign_id' => 'c1', 'impressions' => 1, 'clicks' => 1, 'spend_cents' => 500,
            'currency' => 'EUR', 'platform_leads' => 0,
        ];
        DB::table('ad_spend_reports')->insert($row);

        $this->expectException(UniqueConstraintViolationException::class);
        DB::table('ad_spend_reports')->insert($row);
    }
}
