<?php

namespace App\Listeners\AccountingV2;

use App\Events\PaymentPurchaseReturnDeleted;
use App\Listeners\AccountingV2\Concerns\SkipsWhenManual;
use App\Services\AccountingV2\AccountingHelper;

class GeneratePaymentPurchaseReturnReversal
{
    use SkipsWhenManual;

    public function handle(PaymentPurchaseReturnDeleted $event): void
    {
        if ($this->shouldSkipForModel($event->payment)) {
            return;
        }

        // AccountingHelper logs failures at error level; nothing is swallowed here.
        AccountingHelper::reversePaymentPurchaseReturn($event->payment);
    }
}
