<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;

/** W2-C: "the item you asked about is available again" (sent in the customer's language). */
class StoreBackInStock extends Mailable
{
    use Queueable;

    public function __construct(public string $productName, public string $productUrl, public ?string $storeName = null)
    {
    }

    public function build()
    {
        $store = $this->storeName ?: config('app.name');

        return $this->subject(__('storefront.notify_mail_subject', ['product' => $this->productName]))
            ->markdown('emails.store_back_in_stock')
            ->with(['productName' => $this->productName, 'productUrl' => $this->productUrl, 'storeName' => $store]);
    }
}
