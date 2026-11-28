<?php

namespace App\Platform\Commerce;

use App\Models\Payment;
use App\Models\Product;
use InvalidArgumentException;

/**
 * A payment keeps the product's active funnel version at its start
 * (payments.sales_funnel_id): a diagnostic only, since a conversion stays
 * attributed to the version of the prospect's entry. Set once on creation,
 * never changed; empty when the product had no active funnel.
 */
final class PaymentFunnelVersion
{
    public static function register(): void
    {
        Payment::creating(function (Payment $payment) {
            if ($payment->getAttribute('sales_funnel_id') === null && $payment->product_id !== null) {
                $payment->setAttribute('sales_funnel_id', Product::whereKey($payment->product_id)->value('active_sales_funnel_id'));
            }
        });

        Payment::updating(function (Payment $payment) {
            if ($payment->isDirty('sales_funnel_id')) {
                throw new InvalidArgumentException('The funnel version a payment started with never changes.');
            }
        });
    }
}
