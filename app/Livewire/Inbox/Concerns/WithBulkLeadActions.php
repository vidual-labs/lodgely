<?php

namespace App\Livewire\Inbox\Concerns;

use App\Domain\Leads\Enums\LeadPriority;
use App\Domain\Leads\Enums\LeadStatus;
use App\Domain\Leads\Enums\PrioritySource;
use App\Models\Lead;
use App\Support\Audit\AuditLogger;
use Livewire\Attributes\On;

/**
 * Bulk selection and bulk status/priority application for the inbox table.
 *
 * Both operators and clients may select leads and bulk-apply status/priority
 * — {@see Lead::scopeVisibleTo()} (via `visibleTo(auth()->user())` in every
 * query here) scopes a client to their own leads exactly as the single-lead
 * editors do. Bulk delete stays operator-only: it's destructive, and
 * "editing" doesn't extend to permanently removing another party's data.
 *
 * Relies on {@see WithLeadFilters::applyFilters()} / {@see WithLeadFilters::applySort()}
 * for the "select all on page" query, and reacts to the
 * `inbox-filters-cleared` event so selections do not survive a filter reset.
 *
 * A selection only ever covers the page on screen: changing page clears it
 * (see updatingPaginators()), so a bulk edit can never hit rows the user is
 * no longer looking at. After a bulk edit or delete that empties the current
 * page, the inbox moves back to the last page that still has rows.
 */
trait WithBulkLeadActions
{
    public array $bulkSelected = [];

    public string $bulkStatusValue = '';

    public string $bulkPriorityValue = '';

    #[On('inbox-filters-cleared')]
    public function clearBulkSelectionOnFiltersCleared(): void
    {
        $this->bulkSelected = [];
    }

    /**
     * Livewire calls this before every page change (next/previous/goto and
     * resetPage()). A selection made on another page must not travel along:
     * the bar would count rows that are off screen, and a bulk edit would
     * change them unseen.
     */
    public function updatingPaginators(mixed $page, string $pageName): void
    {
        $this->bulkSelected = [];
    }

    public function bulkToggleAll(): void
    {
        abort_unless(auth()->check(), 403);

        // Must order exactly as render() does, tiebreakers included — otherwise
        // "select all on page" selects a different set of rows than the page
        // the operator is looking at.
        $base = Lead::query()->visibleTo(auth()->user());
        $pageIds = $this->applySort($this->applyFilters($base))
            ->paginate(config('lodgely.pagination.per_page'))
            ->pluck('id')
            ->map(fn ($id) => (string) $id)
            ->all();

        $allOnPageSelected = $pageIds !== [] && array_diff($pageIds, $this->bulkSelected) === [];

        $this->bulkSelected = $allOnPageSelected ? [] : $pageIds;
    }

    /**
     * After a bulk edit or delete the rows on this page may no longer match
     * the filters (e.g. status=new, page 2, all set to Reviewed). Staying put
     * would show "No leads match" while matching leads sit on earlier pages,
     * so move to the last page that still has rows.
     */
    private function moveOffEmptyPageAfterBulkChange(): void
    {
        $perPage = max(1, (int) config('lodgely.pagination.per_page'));
        $total = $this->applyFilters(Lead::query()->visibleTo(auth()->user()))->count();
        $lastPage = max(1, (int) ceil($total / $perPage));

        if ($this->getPage() > $lastPage) {
            $this->setPage($lastPage);
        }
    }

    public function clearBulkSelection(): void
    {
        $this->bulkSelected = [];
    }

    public function toggleBulkItem(string $id): void
    {
        if (in_array($id, $this->bulkSelected, true)) {
            $this->bulkSelected = array_values(array_diff($this->bulkSelected, [$id]));
        } else {
            $this->bulkSelected[] = $id;
        }
    }

    public function bulkSetStatus(AuditLogger $audit): void
    {
        abort_unless(auth()->check(), 403);

        if ($this->bulkStatusValue === '' || empty($this->bulkSelected)) {
            return;
        }

        $statusEnum = LeadStatus::from($this->bulkStatusValue);
        $ids = array_map('intval', $this->bulkSelected);
        $leads = Lead::query()->visibleTo(auth()->user())->whereIn('id', $ids)->get();

        foreach ($leads as $lead) {
            if ($lead->status === $statusEnum) {
                continue;
            }
            $previous = $lead->status?->value;
            $lead->status = $statusEnum;
            $lead->save();
            $audit->record($lead, 'lead.status_changed', ['from' => $previous, 'to' => $statusEnum->value]);
        }

        $count = $leads->count();
        $this->bulkSelected = [];
        $this->bulkStatusValue = '';
        $this->moveOffEmptyPageAfterBulkChange();
        $this->dispatch('toast', message: trans_choice(':count lead updated.|:count leads updated.', $count, ['count' => $count]));
    }

    public function bulkSetPriority(AuditLogger $audit): void
    {
        abort_unless(auth()->check(), 403);

        if ($this->bulkPriorityValue === '' || empty($this->bulkSelected)) {
            return;
        }

        $priorityEnum = LeadPriority::from($this->bulkPriorityValue);
        $ids = array_map('intval', $this->bulkSelected);
        $leads = Lead::query()->visibleTo(auth()->user())->whereIn('id', $ids)->get();

        foreach ($leads as $lead) {
            if ($lead->priority === $priorityEnum) {
                continue;
            }
            $previous   = $lead->priority?->value;
            $overrodeAi = $lead->isAiRanked();
            $lead->priority = $priorityEnum;
            $lead->priority_source = PrioritySource::User; // a person's choice wins over the AI ranker
            $lead->save();
            $payload = ['from' => $previous, 'to' => $priorityEnum->value];
            if ($overrodeAi) {
                $payload['overrode_ai'] = true;
            }
            $audit->record($lead, 'lead.priority_changed', $payload);
        }

        $count = $leads->count();
        $this->bulkSelected = [];
        $this->bulkPriorityValue = '';
        $this->moveOffEmptyPageAfterBulkChange();
        $this->dispatch('toast', message: trans_choice(':count lead updated.|:count leads updated.', $count, ['count' => $count]));
    }

    /** Destructive — stays operator-only, unlike the other bulk actions above. */
    public function bulkDelete(AuditLogger $audit): void
    {
        abort_unless(auth()->user()?->isOperator(), 403);

        if (empty($this->bulkSelected)) {
            return;
        }

        $ids = array_map('intval', $this->bulkSelected);
        $leads = Lead::query()->visibleTo(auth()->user())->whereIn('id', $ids)->get();

        foreach ($leads as $lead) {
            $audit->record($lead, 'lead.deleted', ['source' => $lead->source]);
            $lead->delete();
        }

        $count = $leads->count();
        $this->bulkSelected = [];
        $this->bulkStatusValue = '';
        $this->bulkPriorityValue = '';
        $this->moveOffEmptyPageAfterBulkChange();
        $this->dispatch('toast', message: trans_choice(':count lead deleted.|:count leads deleted.', $count, ['count' => $count]));
    }
}
