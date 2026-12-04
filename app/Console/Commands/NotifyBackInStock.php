<?php

namespace App\Console\Commands;

use App\Http\Controllers\BaseController;
use App\Mail\StoreBackInStock;
use App\Models\Product;
use App\Models\StockNotifyRequest;
use App\Models\StoreSetting;
use App\Services\StoreAvailability;
use App\Services\StoreUrls;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * W2-C: email customers who asked "notify me when available" once the
 * product/variant has AVAILABLE stock again (store warehouses minus
 * reservations). Runs from schedule:run (hourly) — no queue worker needed:
 * mails are sent synchronously here, at most --limit per run. A request is
 * marked notified only after its mail went out, so a failed send is retried
 * on the next run.
 */
class NotifyBackInStock extends Command
{
    protected $signature = 'store:notify-back-in-stock {--limit=100 : Emails to send per run}';

    protected $description = 'Email customers waiting for a product to come back in stock';

    public function handle(StoreAvailability $availability): int
    {
        $limit = max(1, (int) $this->option('limit'));
        $s = StoreSetting::first();
        if (! $s || ! $s->enabled) {
            $this->info('Store disabled: nothing sent.');

            return self::SUCCESS;
        }

        // Oldest waiting requests first; look at a bounded window per run.
        $pending = StockNotifyRequest::whereNull('notified_at')->orderBy('id')->limit($limit * 10)->get();
        if ($pending->isEmpty()) {
            $this->info('Sent 0 back-in-stock email(s).');

            return self::SUCCESS;
        }

        $products = Product::whereIn('id', $pending->pluck('product_id')->unique())
            ->whereNull('deleted_at')->where('is_active', 1)->where('hide_from_online_store', 0)
            ->get(['id', 'name'])->keyBy('id');
        $pairs = $pending->map(fn ($r) => [(int) $r->product_id, $r->product_variant_id ? (int) $r->product_variant_id : null])->unique()->values()->all();
        $available = $availability->forPairs($pairs, $s->activeWarehouseIds());

        $due = $pending->filter(fn ($r) => $products->has($r->product_id)
            && ($available[$r->product_id.':'.($r->product_variant_id ?: 'p')] ?? 0) > 0)->take($limit);

        if ($due->isNotEmpty()) {
            app(BaseController::class)->Set_config_mail();
        }

        $sent = 0;
        foreach ($due as $request) {
            $product = $products->get($request->product_id);
            $locale = in_array($request->locale, \App\Models\Language::SUPPORTED_LOCALES, true) ? $request->locale : 'ar';
            $url = StoreUrls::productUrl($product, $s);
            $url .= (str_contains($url, '?') ? '&' : '?').'lang='.$locale;
            try {
                Mail::to($request->email)->locale($locale)->send(new StoreBackInStock((string) $product->name, $url, $s->store_name));
                $request->forceFill(['notified_at' => now()])->save();
                $sent++;
            } catch (\Throwable $e) {
                Log::warning('Back-in-stock email failed for request '.$request->id.': '.$e->getMessage());
            }
        }

        $this->info("Sent {$sent} back-in-stock email(s).");

        return self::SUCCESS;
    }
}
