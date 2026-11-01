<?php

namespace Tests\Unit;

use App\Enums\PosPaymentMethod;
use App\Libraries\AppLibrary;
use App\Support\PosTenders;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\MessageBag;
use Tests\TestCase;

/**
 * The arithmetic of a split till sale, in one place: how the rows the till
 * sends are normalized, summed, compared and refused. The same checks run
 * when a sale is rung up and when its payment method is corrected.
 */
class PosTendersTest extends TestCase
{
    private function tenders(): array
    {
        return [
            ['method' => '10', 'amount' => '3000', 'note' => ' 1234 '],
            ['method' => 5, 'amount' => 2588.999, 'note' => null],
        ];
    }

    private function row(int $method, mixed $amount, ?string $note = null): array
    {
        return ['method' => $method, 'amount' => $amount, 'note' => $note];
    }

    // The field rules, then check() as the form requests run it.
    private function errors(array $rows, float $total = 5589, mixed $received = 3000, bool $withReceived = true): MessageBag
    {
        $data      = ['pos_payments' => $rows, 'pos_received_amount' => $received, 'total' => $total];
        $validator = Validator::make($data, PosTenders::rules());
        $validator->after(fn($validator) => PosTenders::check($validator, $rows, $total, $received, $withReceived));
        $validator->fails();

        return $validator->errors();
    }

    public function test_rows_are_normalized_into_till_order_with_two_decimals(): void
    {
        $this->assertSame([
            ['method' => PosPaymentMethod::CASH, 'amount' => 2589.0, 'note' => null],
            ['method' => PosPaymentMethod::CARD, 'amount' => 3000.0, 'note' => '1234'],
        ], PosTenders::normalize($this->tenders()));
    }

    public function test_the_summary_names_every_tender_with_its_reference(): void
    {
        $this->assertSame(
            'Cash ' . AppLibrary::currencyAmountFormat(2589) . ' + Card ' . AppLibrary::currencyAmountFormat(3000) . ' (1234)',
            PosTenders::summary(PosTenders::normalize($this->tenders()))
        );
    }

    public function test_the_cash_portion_is_the_cash_row_or_nothing(): void
    {
        $this->assertSame(2589.0, PosTenders::cashPortion(PosTenders::normalize($this->tenders())));
        $this->assertSame(0.0, PosTenders::cashPortion([$this->row(PosPaymentMethod::CARD, 3000.0, '1234')]));
    }

    public function test_same_compares_the_normalized_rows(): void
    {
        $a = PosTenders::normalize($this->tenders());

        $this->assertTrue(PosTenders::same($a, PosTenders::normalize(array_reverse($this->tenders()))));
        $this->assertTrue(PosTenders::same($a, PosTenders::normalize([
            $this->row(10, 3000.0, '1234'), $this->row(5, '2589', ''),
        ])), 'strings and an empty note read the same');
        $this->assertFalse(PosTenders::same($a, PosTenders::normalize([
            $this->row(10, 3001, '1234'), $this->row(5, 2588),
        ])), 'an amount differs');
        $this->assertFalse(PosTenders::same($a, PosTenders::normalize([
            $this->row(10, 3000, '4321'), $this->row(5, 2589),
        ])), 'a reference differs');
    }

    public function test_rows_that_add_up_pass(): void
    {
        $this->assertTrue($this->errors([$this->row(5, 2589), $this->row(10, 3000, '1234')])->isEmpty());
        // Float noise under half a paisa is not a mistake.
        $this->assertTrue($this->errors([$this->row(5, 1999.996), $this->row(10, 3589, '1234')])->isEmpty());
    }

    public function test_rows_short_of_the_total_are_refused_with_the_shortfall(): void
    {
        $errors = $this->errors([$this->row(5, 2589), $this->row(10, 2999.99, '1234')]);

        $this->assertSame(
            trans('all.message.pos_split_short', ['amount' => AppLibrary::currencyAmountFormat(0.01)]),
            $errors->first('pos_payments')
        );
    }

    public function test_rows_over_the_total_are_refused_with_the_excess(): void
    {
        $errors = $this->errors([$this->row(5, 2589), $this->row(10, 3000.01, '1234')]);

        $this->assertSame(
            trans('all.message.pos_split_over', ['amount' => AppLibrary::currencyAmountFormat(0.01)]),
            $errors->first('pos_payments')
        );
    }

    public function test_a_split_needs_at_least_two_rows(): void
    {
        $this->assertSame(trans('all.message.pos_split_min_rows'), $this->errors([$this->row(5, 5589)], 5589, 5589)->first('pos_payments'));
    }

    public function test_a_method_may_appear_once(): void
    {
        $this->assertSame(trans('all.message.pos_split_duplicate'), $this->errors([$this->row(5, 2589), $this->row(5, 3000)], 5589, 5589)->first('pos_payments'));
    }

    public function test_each_method_needs_its_reference(): void
    {
        $this->assertSame(trans('all.message.pos_split_card_note'), $this->errors([$this->row(5, 2589), $this->row(10, 3000, '12')])->first('pos_payments.1.note'));
        $this->assertSame(trans('all.message.pos_split_mfs_note'), $this->errors([$this->row(5, 2589), $this->row(15, 3000, '')])->first('pos_payments.1.note'));
        $this->assertSame(trans('all.message.pos_split_other_note'), $this->errors([$this->row(5, 2589), $this->row(20, 3000, '  ')])->first('pos_payments.1.note'));
    }

    public function test_cash_received_must_cover_the_cash_row(): void
    {
        $rows    = [$this->row(5, 2589), $this->row(10, 3000, '1234')];
        $message = trans('all.message.pos_split_received', ['amount' => AppLibrary::currencyAmountFormat(2589)]);

        $this->assertSame($message, $this->errors($rows, 5589, 2000)->first('pos_received_amount'));
        $this->assertSame($message, $this->errors($rows, 5589, null)->first('pos_received_amount'));
        $this->assertTrue($this->errors($rows, 5589, null, false)->isEmpty(), 'a method change knows nothing about the notes handed over');
        $this->assertTrue($this->errors([$this->row(10, 3000, '1234'), $this->row(15, 2589, 'TRX9')], 5589, null)->isEmpty(), 'no cash row, nothing to receive');
    }

    public function test_an_unknown_method_or_a_zero_amount_is_refused_by_the_rules(): void
    {
        $this->assertTrue($this->errors([$this->row(5, 2589), $this->row(99, 3000, 'x')])->has('pos_payments.1.method'));
        $this->assertTrue($this->errors([$this->row(5, 5589), $this->row(10, 0, '1234')], 5589, 5589)->has('pos_payments.1.amount'));
    }
}
