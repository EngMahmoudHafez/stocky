<?php

namespace App\Http\Controllers\Api\Store;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\StockNotifyRequest;
use App\Models\StoreSetting;
use App\Services\StoreAvailability;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * W2-C: "notify me when available" (نبّهني لما يتوفر).
 * The storefront form posts here (rate-limited per IP on the route); the
 * hourly store:notify-back-in-stock command sends the emails.
 */
class StockNotifyController extends Controller
{
    /** Pending requests one email may hold (stops one address being used to spam the table). */
    private const MAX_PENDING_PER_EMAIL = 30;

    /** POST /online_store/stock-notify */
    public function store(Request $request, StoreAvailability $availability)
    {
        $data = $request->validate([
            'product_id' => ['required', 'integer'],
            'product_variant_id' => ['nullable', 'integer'],
            'email' => ['required', 'string', 'email', 'max:190'],
        ]);
        $email = mb_strtolower(trim($data['email']));

        $product = Product::query()->whereKey((int) $data['product_id'])
            ->whereNull('deleted_at')->where('is_active', 1)->where('hide_from_online_store', 0)
            ->first(['id']);
        abort_unless($product, 404);

        $hasVariants = ProductVariant::where('product_id', $product->id)->whereNull('deleted_at')->exists();
        $variantId = ! empty($data['product_variant_id']) ? (int) $data['product_variant_id'] : null;
        if ($hasVariants) {
            if (! $variantId || ! ProductVariant::whereKey($variantId)->where('product_id', $product->id)->whereNull('deleted_at')->exists()) {
                return response()->json(['message' => __('storefront.notify_variant_required')], 422);
            }
        } else {
            $variantId = null;
        }

        $key = $product->id.':'.($variantId ?? 'p');
        if (($availability->forPairs([[$product->id, $variantId]])[$key] ?? 0) > 0) {
            return response()->json(['message' => __('storefront.notify_in_stock')], 422);
        }

        $existing = StockNotifyRequest::where('product_id', $product->id)
            ->where('variant_key', (int) ($variantId ?? 0))->where('email', $email)->first();
        if ($existing) {
            // De-duplicated: a pending request stays as is; one already sent
            // is re-armed so the customer is told the next time it comes back.
            if ($existing->notified_at !== null) {
                $existing->update(['notified_at' => null, 'locale' => app()->getLocale()]);
            }

            return response()->json(['message' => __('storefront.notify_saved')]);
        }

        if (StockNotifyRequest::where('email', $email)->whereNull('notified_at')->count() >= self::MAX_PENDING_PER_EMAIL) {
            return response()->json(['message' => __('storefront.notify_failed')], 429);
        }

        $client = Auth::guard('store')->user();
        try {
            StockNotifyRequest::create([
                'product_id' => $product->id,
                'product_variant_id' => $variantId,
                'variant_key' => (int) ($variantId ?? 0),
                'email' => $email,
                'locale' => in_array(app()->getLocale(), \App\Models\Language::SUPPORTED_LOCALES, true) ? app()->getLocale() : 'ar',
                'client_id' => $client?->client_id,
            ]);
        } catch (QueryException $e) {
            // Two identical submits at once: the unique index kept one row.
            if (! StockNotifyRequest::where('product_id', $product->id)->where('variant_key', (int) ($variantId ?? 0))->where('email', $email)->exists()) {
                throw $e;
            }
        }

        return response()->json(['message' => __('storefront.notify_saved')], 201);
    }

    /**
     * GET /api/store/stock-notify-requests — waiting / sent counts per product
     * (admin, «عرض إعدادات المتجر»).
     */
    public function index(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'view', StoreSetting::class);

        $rows = DB::table('stock_notify_requests as r')
            ->leftJoin('products as p', 'p.id', '=', 'r.product_id')
            ->select('r.product_id', 'p.name', 'p.code',
                DB::raw('SUM(CASE WHEN r.notified_at IS NULL THEN 1 ELSE 0 END) AS waiting'),
                DB::raw('SUM(CASE WHEN r.notified_at IS NULL THEN 0 ELSE 1 END) AS notified'),
                DB::raw('MAX(r.created_at) AS last_request_at'))
            ->groupBy('r.product_id', 'p.name', 'p.code')
            ->orderByDesc('waiting')->orderByDesc('last_request_at')
            ->limit(500)
            ->get()
            ->map(fn ($r) => [
                'product_id' => (int) $r->product_id,
                'name' => $r->name ?? ('#'.$r->product_id),
                'code' => $r->code,
                'waiting' => (int) $r->waiting,
                'notified' => (int) $r->notified,
                'last_request_at' => $r->last_request_at,
            ]);

        return response()->json(['data' => $rows]);
    }
}
