<?php

namespace App\Listeners\AccountingV2;

use App\Events\PaymentCreated;
use App\Listeners\AccountingV2\Concerns\SkipsWhenManual;
use App\Services\AccountingV2\AccountingHelper;

class GeneratePaymentSaleJournal
{
    use SkipsWhenManual;

    public function handle(PaymentCreated $event): void
    {
        if ($this->shouldSkipForModel($event->payment)) {
            return;
        }

        // AccountingHelper logs failures at error level; nothing is swallowed here.
        AccountingHelper::fromPaymentSale($event->payment);
    }
}
