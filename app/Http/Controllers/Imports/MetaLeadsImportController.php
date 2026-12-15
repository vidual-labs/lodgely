<?php

namespace App\Http\Controllers\Imports;

use App\Domain\Leads\Services\ImportLeadRemover;
use App\Http\Controllers\Controller;
use App\Models\Import;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Native HTML form endpoints for deleting Meta Lead Ads imports.
 *
 * Same rationale as {@see GoogleSheetsImportController}: the Livewire
 * `wire:click` delete button on the "Recent imports" table silently drops
 * clicks in production (the CLAUDE.md morph-drop gotcha). Plain
 * `<form method="POST">` submissions are indestructible.
 */
class MetaLeadsImportController extends Controller
{
    /** Delete a single Meta Lead Ads import and the leads it created. */
    public function destroy(Request $request, Import $import, ImportLeadRemover $remover): RedirectResponse
    {
        abort_unless($request->user()?->isOperator(), 403);
        abort_unless($import->source === 'meta_leads', 404);

        // Soft-delete with the external_id cleared: the audit trail and
        // vigilo's tombstones survive, and a re-fetch still rebuilds them.
        $deleted = $remover->removeForImport($import);
        $import->delete();

        return redirect()
            ->route('imports.meta-leads')
            ->with('status', __('Import deleted — :count leads removed.', ['count' => $deleted]));
    }

    /**
     * Wipe the whole Meta Lead Ads backlog: soft-delete every meta_leads lead
     * (including copies whose import_id was nulled) and every import. The next
     * idempotent scheduled fetch rebuilds one clean copy per Meta lead.
     */
    public function destroyAll(Request $request, ImportLeadRemover $remover): RedirectResponse
    {
        abort_unless($request->user()?->isOperator(), 403);

        $importIds = Import::where('source', 'meta_leads')->pluck('id');

        $deletedLeads = $remover->removeForSource('meta_leads', $importIds);

        $deletedImports = Import::where('source', 'meta_leads')->delete();

        return redirect()
            ->route('imports.meta-leads')
            ->with('status', __(':imports import(s) and :leads lead(s) removed.', [
                'imports' => $deletedImports,
                'leads'   => $deletedLeads,
            ]));
    }
}
