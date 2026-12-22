<?php

namespace App\Domain\Reporting\Services;

use App\Domain\Reporting\DTOs\AdMetricsSnapshot;
use App\Models\AdSpendReport;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

class MetricsIngestor
{
    /**
     * Upsert a batch of snapshots into ad_spend_reports.
     *
     * Two fetches can run at once (the daily pull and a "Fetch data now"
     * click). The unique indexes on the snapshot key make the second insert
     * fail instead of doubling the spend; that insert then becomes an update
     * of the row the other fetch just wrote.
     *
     * @param  iterable<AdMetricsSnapshot>  $snapshots
     * @return array{inserted: int, updated: int}
     */
    public function ingest(iterable $snapshots, int $tenantId): array
    {
        $inserted = 0;
        $updated  = 0;

        foreach ($snapshots as $snap) {
            $find = fn () => AdSpendReport::where('tenant_id', $tenantId)
                ->where('platform', $snap->platform)
                ->whereDate('date', $snap->date)
                ->where('campaign_id', $snap->campaignId)
                ->when(
                    $snap->clientName === null,
                    fn ($q) => $q->whereNull('client_name'),
                    fn ($q) => $q->where('client_name', $snap->clientName),
                )
                ->first();

            $existing = $find();

            if (! $existing) {
                try {
                    DB::transaction(fn () => AdSpendReport::create([
                        'tenant_id'      => $tenantId,
                        'client_name'    => $snap->clientName,
                        'platform'       => $snap->platform,
                        'date'           => $snap->date,
                        'campaign_id'    => $snap->campaignId,
                        'campaign_name'  => $snap->campaignName,
                        'impressions'    => $snap->impressions,
                        'clicks'         => $snap->clicks,
                        'spend_cents'    => $snap->spendCents,
                        'currency'       => $snap->currency,
                        'reach'          => $snap->reach,
                        'platform_leads' => $snap->platformLeads,
                        'raw_payload'    => $snap->rawPayload,
                    ]));
                    $inserted++;

                    continue;
                } catch (UniqueConstraintViolationException $e) {
                    // Another fetch inserted this snapshot first: update it.
                    $existing = $find() ?? throw $e;
                }
            }

            $existing->update([
                'campaign_name'  => $snap->campaignName,
                'impressions'    => $snap->impressions,
                'clicks'         => $snap->clicks,
                'spend_cents'    => $snap->spendCents,
                'currency'       => $snap->currency,
                'reach'          => $snap->reach,
                'platform_leads' => $snap->platformLeads,
                'raw_payload'    => $snap->rawPayload,
            ]);
            $updated++;
        }

        return ['inserted' => $inserted, 'updated' => $updated];
    }
}
