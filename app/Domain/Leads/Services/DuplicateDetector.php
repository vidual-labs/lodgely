<?php

namespace App\Domain\Leads\Services;

use App\Domain\Leads\Enums\LeadStatus;
use App\Models\Lead;
use Illuminate\Support\Facades\DB;

/**
 * MVP duplicate detection rule:
 *
 *   A lead is a potential duplicate of another lead of the same client
 *   (same tenant and client_name; leads without a client only match each
 *   other) if either its normalized email OR its normalized phone matches.
 *   Soft-deleted leads are ignored.
 *
 *   Matching is per client because a person who enquires with two clients is
 *   a genuine lead for each: a tenant-wide match marked the second client's
 *   lead Duplicate, which dropped it from that client's reporting and from
 *   the vigilo feed's countable leads.
 *
 * The rule is intentionally simple. More signals (fuzzy name match, time
 * windows, source-aware weighting) are easy to layer in here later without
 * changing callers.
 */
class DuplicateDetector
{
    /**
     * Idempotency lookup for recurring sources: returns the id of an existing
     * lead carrying the same stable external_id within this tenant and
     * source, or null. Used so re-reading a source (e.g. a Google Sheet, or an
     * OpenFlow form) recognizes rows it has already ingested instead of
     * creating duplicates.
     *
     * Deliberately includes soft-deleted leads: an operator deleting a lead
     * in the inbox is not "this row was never ingested" — it's a decision to
     * remove it, and the next recurring pull (which re-walks a window of
     * recent submissions, not just ones newer than the last fetch) must not
     * silently resurrect it as a fresh lead.
     */
    public function findByExternalId(int $tenantId, string $source, string $externalId): ?int
    {
        if ($externalId === '') {
            return null;
        }

        return Lead::withTrashed()
            ->where('tenant_id', $tenantId)
            ->where('source', $source)
            ->where('external_id', $externalId)
            ->orderBy('id')
            ->value('id');
    }

    /** Returns the id of an existing matching lead of the same client, or null. */
    public function findMatch(
        int $tenantId,
        ?string $clientName,
        ?string $emailNormalized,
        ?string $phoneNormalized,
        ?int $ignoreLeadId = null,
    ): ?int {
        if ($emailNormalized === null && $phoneNormalized === null) {
            return null;
        }

        $query = Lead::query()
            ->where('tenant_id', $tenantId)
            ->when(
                $clientName === null,
                fn ($q) => $q->whereNull('client_name'),
                fn ($q) => $q->where('client_name', $clientName),
            )
            ->whereNull('deleted_at')
            ->when($ignoreLeadId, fn ($q) => $q->where('id', '!=', $ignoreLeadId))
            ->where(function ($q) use ($emailNormalized, $phoneNormalized) {
                if ($emailNormalized !== null) {
                    $q->orWhere('email_normalized', $emailNormalized);
                }
                if ($phoneNormalized !== null) {
                    $q->orWhere('phone_normalized', $phoneNormalized);
                }
            })
            ->orderBy('id');

        return $query->value('id');
    }

    /**
     * Re-evaluate one specific lead and update its duplicate_flag /
     * duplicate_of_id columns in-place. Returns true if anything changed.
     *
     * The status follows the flag the way intake sets it, but only where it
     * still says what intake set: a lead no longer matching anything leaves
     * Duplicate for New, and a New lead that now matches becomes Duplicate.
     * A status a person has worked on (Reviewed, Pending, …) is left alone.
     */
    public function reconcile(Lead $lead): bool
    {
        $match = $this->findMatch(
            $lead->tenant_id,
            $lead->client_name,
            $lead->email_normalized,
            $lead->phone_normalized,
            $lead->id,
        );

        $newFlag = $match !== null;
        $status = $lead->status;
        $newStatus = match (true) {
            $newFlag && $status === LeadStatus::New => LeadStatus::Duplicate,
            ! $newFlag && $status === LeadStatus::Duplicate => LeadStatus::New,
            default => $status,
        };

        $changed = $newFlag !== (bool) $lead->duplicate_flag
            || ($lead->duplicate_of_id ?? null) !== $match
            || $newStatus !== $status;

        if ($changed) {
            DB::table('leads')->where('id', $lead->id)->update([
                'duplicate_flag'   => $newFlag,
                'duplicate_of_id'  => $match,
                'status'           => $newStatus?->value,
                'updated_at'       => now(),
            ]);
            $lead->duplicate_flag = $newFlag;
            $lead->duplicate_of_id = $match;
            $lead->status = $newStatus;
        }

        return $changed;
    }
}
