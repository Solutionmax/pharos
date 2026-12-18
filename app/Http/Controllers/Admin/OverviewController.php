<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\PageContext;
use App\Services\PageHealth;
use App\Services\PageOverview;
use App\Services\Registration;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** The landing screen for a page: its live state, history and loose ends. */
class OverviewController extends Controller
{
    public function show(Request $request, PageOverview $overview, PageHealth $health, Registration $registration): View
    {
        $user = $request->user();
        $page = app(PageContext::class)->page();
        // Registering is for whoever runs the installation, not for someone with one page.
        $offer = $user->isAdmin() && Registration::available();
        if ($offer) {
            $registration->refresh();
        }

        return view('admin.overview', [
            'page' => $page,
            'data' => $overview->build(),
            'health' => $health->checks($user, $page),
            // Closed with its cross: stays closed for this person on this page (Profile brings it back).
            'readiness' => $user->hasDismissed('overview.ready.'.$page->id) ? [] : $health->readiness($user, $page),
            'canEdit' => $user->canEditPage($page->id),
            'registration' => $offer ? $registration->state() : null,
        ]);
    }
}
