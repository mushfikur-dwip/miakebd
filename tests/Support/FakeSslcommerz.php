<?php

namespace Tests\Support;

use App\Http\PaymentGateways\Gateways\Sslcommerz;

/**
 * The SSLCommerz gateway with its one outbound HTTP call - the validation API
 * for a val_id - answered from the test. Everything that decides whether a
 * validated payment may settle an order is the real code.
 */
class FakeSslcommerz extends Sslcommerz
{
    public static array $validation = [];

    protected function validation(string $valId): ?array
    {
        return static::$validation;
    }
}
