<?php

namespace Tests\Feature;

use App\Http\Requests\PosOrderRequest;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PosOrderValidationTest extends TestCase
{
    private function paymentValidator(array $input): \Illuminate\Validation\Validator
    {
        $request = PosOrderRequest::create('/api/admin/pos', 'POST', $input);
        $this->app->instance('request', $request);

        return Validator::make($input, Arr::only($request->rules(), [
            'pos_payment_method', 'pos_payment_note', 'pos_received_amount',
        ]));
    }

    public function test_cash_payment_as_a_form_string_requires_the_received_amount(): void
    {
        $validator = $this->paymentValidator(['pos_payment_method' => '5', 'total' => 500]);

        $this->assertTrue($validator->fails());
        $this->assertTrue($validator->errors()->has('pos_received_amount'));
    }

    public function test_cash_payment_as_a_form_string_refuses_underpayment(): void
    {
        $validator = $this->paymentValidator([
            'pos_payment_method' => '5', 'total' => 500, 'pos_received_amount' => 1,
        ]);

        $this->assertTrue($validator->fails());
        $this->assertTrue($validator->errors()->has('pos_received_amount'));
    }

    #[DataProvider('nonCashMethods')]
    public function test_non_cash_form_payments_require_a_reference(string $method): void
    {
        $validator = $this->paymentValidator(['pos_payment_method' => $method, 'total' => 500]);

        $this->assertTrue($validator->fails());
        $this->assertTrue($validator->errors()->has('pos_payment_note'));
    }

    public static function nonCashMethods(): array
    {
        return [['10'], ['15'], ['20']];
    }

    public function test_an_unknown_payment_method_is_refused(): void
    {
        $this->assertTrue($this->paymentValidator(['pos_payment_method' => 999, 'total' => 500])->fails());
    }

    // A split sent as a form string still has to carry its parts.
    public function test_a_split_payment_as_a_form_string_requires_its_parts(): void
    {
        $input     = ['pos_payment_method' => '25', 'total' => 500, 'pos_received_amount' => 200];
        $request   = PosOrderRequest::create('/api/admin/pos', 'POST', $input);
        $this->app->instance('request', $request);
        $validator = Validator::make($input, Arr::only($request->rules(), [
            'pos_payment_method', 'pos_payment_note', 'pos_received_amount', 'pos_payments',
        ]));

        $this->assertTrue($validator->fails());
        $this->assertTrue($validator->errors()->has('pos_payments'));
        $this->assertFalse($validator->errors()->has('pos_payment_note'), 'the summary note is written by the server');
    }

    public function test_valid_cash_and_card_form_payments_are_accepted(): void
    {
        $this->assertFalse($this->paymentValidator([
            'pos_payment_method' => '5', 'total' => 500, 'pos_received_amount' => 500,
        ])->fails());
        $this->assertFalse($this->paymentValidator([
            'pos_payment_method' => '10', 'total' => 500, 'pos_payment_note' => '1234',
        ])->fails());
    }
}
