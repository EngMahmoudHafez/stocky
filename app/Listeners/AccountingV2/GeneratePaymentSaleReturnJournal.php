<?php

namespace App\Listeners\AccountingV2;

use App\Events\PaymentSaleReturnCreated;
use App\Listeners\AccountingV2\Concerns\SkipsWhenManual;
use App\Services\AccountingV2\AccountingHelper;

class GeneratePaymentSaleReturnJournal
{
    use SkipsWhenManual;

    public function handle(PaymentSaleReturnCreated $event): void
    {
        if ($this->shouldSkipForModel($event->payment)) {
            return;
        }

        // AccountingHelper logs failures at error level; nothing is swallowed here.
        AccountingHelper::fromPaymentSaleReturn($event->payment);
    }
}
