<?php

namespace App\Http\Controllers;

use App\Livewire\Inbox\InboxPage;
use Illuminate\Http\RedirectResponse;

/**
 * Target for plain links that mean "show all leads" (e.g. turning off the
 * last active source chip). A link cannot set a session flash itself, so it
 * goes through here: redirect to a bare /inbox with the one-shot flash that
 * skips the user's default saved view for that load.
 */
class InboxAllLeadsController extends Controller
{
    public function __invoke(): RedirectResponse
    {
        return InboxPage::redirectWithFilters([]);
    }
}
