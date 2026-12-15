<?php

namespace App\Domain\Leads\Services;

use App\Models\Import;
use App\Models\Lead;
use App\Support\Audit\AuditLogger;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Removes the leads an import created when an operator deletes that import
 * (or a source's whole backlog).
 *
 * Leads are soft-deleted, never hard-deleted: the lead_events audit trail
 * stays intact, and the vigilo metadata feed sees each removal as a
 * tombstone (a hard delete would leave vigilo counting the lead forever).
 *
 * The external_id is cleared at the same time. Recurring sources skip any
 * row whose external_id already exists, soft-deleted or not, so an
 * operator's individual deletion is never undone by the next pull. Deleting
 * the *import* means "drop this batch so a re-fetch can rebuild it", so the
 * link is cut on purpose; the original id is kept in the audit event.
 */
class ImportLeadRemover
{
    public function __construct(private AuditLogger $audit) {}

    /** Remove every lead created by one import. Returns how many were removed. */
    public function removeForImport(Import $import): int
    {
        return $this->remove(Lead::query()->where('import_id', $import->id));
    }

    /**
     * Remove every lead of a recurring source: those linked to any of its
     * imports, plus any carrying the source key (covers leads whose
     * import_id was nulled). Already soft-deleted leads lose their
     * external_id too, so the next fetch rebuilds the whole backlog.
     *
     * @param  iterable<int>  $importIds
     */
    public function removeForSource(string $source, iterable $importIds): int
    {
        $ids = collect($importIds)->all();

        return $this->remove(
            Lead::withTrashed()->where(function (Builder $q) use ($ids, $source) {
                $q->whereIn('import_id', $ids)->orWhere('source', $source);
            })
        );
    }

    private function remove(Builder $query): int
    {
        $count = 0;

        DB::transaction(function () use ($query, &$count) {
            $query->chunkById(200, function ($leads) use (&$count) {
                foreach ($leads as $lead) {
                    /** @var Lead $lead */
                    $alreadyDeleted = $lead->trashed();

                    if (! $alreadyDeleted) {
                        $this->audit->record($lead, 'lead.deleted', [
                            'source'      => $lead->source,
                            'import_id'   => $lead->import_id,
                            'external_id' => $lead->external_id,
                            'reason'      => 'import_deleted',
                        ]);
                    }

                    $lead->external_id = null;
                    $lead->save();

                    if (! $alreadyDeleted) {
                        $lead->delete();
                    }

                    $count++;
                }
            });
        });

        return $count;
    }
}
