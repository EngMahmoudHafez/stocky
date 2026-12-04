<?php

namespace App\Http\Controllers\Api\Store;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\OnlineOrder;
use App\Models\StoreSetting;
use App\Services\EgyptianPhone;
use App\Services\GuestCheckout;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Phase 4 – W2-C: storefront pages for customers without an account —
 * guest checkout (COD), the "order placed" page, and order lookup by order
 * number + phone (works for any online order, guest or account).
 */
class GuestOrderController extends Controller
{
    /** GET /online_store/guest-checkout */
    public function checkout(GuestCheckout $guests)
    {
        if (Auth::guard('store')->check()) {
            return redirect()->route('checkout');
        }
        if (! $guests->enabled()) {
            return redirect()->route('store.login.show');
        }

        return view('store.checkout', ['s' => StoreSetting::first(), 'guestCheckout' => true]);
    }

    /** GET /online_store/order-placed — the thank-you page without the account requirement. */
    public function placed()
    {
        return view('store.thank-you', ['s' => StoreSetting::first()]);
    }

    /** GET /online_store/order-lookup */
    public function lookupForm()
    {
        return $this->lookupView();
    }

    /**
     * POST /online_store/order-lookup (throttled). The order number and the
     * phone on the order must both match; any miss gets the same answer, so
     * the form cannot be used to probe which order numbers exist.
     */
    public function lookup(Request $request)
    {
        $data = $request->validate([
            'ref' => ['required', 'string', 'max:40'],
            'phone' => ['required', 'string', 'max:40'],
        ]);

        $phone = EgyptianPhone::normalize($data['phone']);
        $order = $phone
            ? OnlineOrder::with(['items.product:id,name', 'items.productVariant:id,name'])->where('ref', strtoupper(trim($data['ref'])))->first()
            : null;
        if (! $order || EgyptianPhone::normalize($order->customer_phone) !== $phone) {
            return $this->lookupView(['error' => __('storefront.lookup_not_found')], $data)->setStatusCode(404);
        }

        return $this->lookupView(['order' => $order], $data);
    }

    private function lookupView(array $extra = [], array $old = [])
    {
        return response()->view('store.order-lookup', $extra + [
            's' => StoreSetting::first(),
            'categories' => Category::with('subcategories')->orderBy('name')->get(),
            'oldRef' => $old['ref'] ?? '',
            'oldPhone' => $old['phone'] ?? '',
            'seo' => ['title' => __('storefront.lookup_title'), 'noindex' => true],
        ]);
    }
}
