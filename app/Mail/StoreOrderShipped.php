<?php

namespace App\Mail;

use App\Models\OnlineOrder;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;

/** W2-C: the online order left the shop — carrier + tracking link when known. */
class StoreOrderShipped extends Mailable
{
    use Queueable;

    public function __construct(public OnlineOrder $order, public ?string $storeName = null, public ?string $lookupUrl = null)
    {
    }

    public function build()
    {
        return $this->subject(__('storefront.shipped_mail_subject', ['ref' => $this->order->ref]))
            ->markdown('emails.store_order_shipped')
            ->with([
                'order' => $this->order,
                'storeName' => $this->storeName ?: config('app.name'),
                'lookupUrl' => $this->lookupUrl,
            ]);
    }
}
