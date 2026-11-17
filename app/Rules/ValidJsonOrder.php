<?php

namespace App\Rules;

use Illuminate\Contracts\Validation\Rule;

class ValidJsonOrder implements Rule
{
    public $message = '';
    /**
     * Create a new rule instance.
     *
     * @return void
     */
    public function __construct()
    {
    }

    /**
     * Determine if the validation rule passes.
     *
     * @param  string  $attribute
     * @param  mixed  $value
     * @return bool
     */
    public function passes($attribute, $value): bool
    {

        if (!is_string($value)) {
            return false;
        }

        $requestItems = json_decode($value);
        if (!is_array($requestItems) || $requestItems === []) {
            return false;
        }

        // JSON scalars and objects are valid JSON too. They cannot be counted
        // or iterated as order lines, and used to raise a TypeError at checkout.
        foreach ($requestItems as $item) {
            if (!is_object($item)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Get the validation error message.
     *
     * Translated, and said the way a shopper or a cashier can act on: this
     * answered one hard-coded English sentence about JSON arrays to everyone.
     * Built here rather than in passes() so the rule can still be checked
     * without the application booted (tests/Unit/ValidJsonOrderTest).
     *
     * @return string
     */
    public function message(): string
    {
        return $this->message ?: trans('all.message.invalid_order_products');
    }
}
