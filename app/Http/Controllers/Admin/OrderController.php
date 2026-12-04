<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\PageUrls;
use App\Services\PortalOrders;
use App\Support\LicencePlan;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Ordering a plan from Admin → Branding. The Branding screen shows the window and collects the key. */
class OrderController extends Controller
{
    public function __construct(private PortalOrders $orders) {}

    /** Asks the shop for the price and opens the order window with it. */
    public function quote(string $plan): RedirectResponse
    {
        abort_unless(isset(PortalOrders::PLANS[$plan]) && PortalOrders::available(), 404);
        if ($this->orders->waiting()) {
            return $this->toPlans();
        }

        $quote = $this->orders->quote($plan);
        if ($quote === null) {
            // The shop itself still works when this call does not: order there, as before.
            return redirect()->away((string) LicencePlan::buyUrl($plan));
        }

        return $this->toPlans()->with('order', ['key' => $plan] + $quote);
    }

    /** Sends the buyer to the payment page. */
    public function start(string $plan): RedirectResponse
    {
        abort_unless(isset(PortalOrders::PLANS[$plan]) && PortalOrders::available(), 404);
        // A paid order still waits for its key: a new one would take the place of its secret.
        if ($this->orders->waiting()) {
            return $this->toPlans();
        }

        $url = $this->orders->start($plan);

        return $url !== null
            ? redirect()->away($url)
            : $this->toPlans()->withErrors(['order' => 'The order could not be started. Try again in a moment, or order on the website.']);
    }

    /** Where the payment page sends the buyer back to. */
    public function back(Request $request): RedirectResponse
    {
        if ($request->query('order') === 'cancelled') {
            // Nothing is forgotten here: this is a plain link, and whoever makes a browser
            // follow it must not be able to drop the key of an order that was paid.
            return $this->toPlans()->with('status', 'Order cancelled. Nothing was charged and nothing changed.');
        }
        $this->orders->markPaid();

        return $this->toPlans();
    }

    private function toPlans(): RedirectResponse
    {
        return redirect()->to(PageUrls::route('admin.branding').'#plan');
    }
}
