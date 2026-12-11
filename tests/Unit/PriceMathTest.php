<?php

namespace Tests\Unit;

use App\Support\PriceMath;
use PHPUnit\Framework\TestCase;

/**
 * The arithmetic of the one-click price change (2026-11-16).
 *
 * Two promises the owner never has to think about: a price never moves the
 * wrong way (rounding 11 up by 2% to the nearest 5 must not make it 10), and
 * a price never reaches zero.
 */
class PriceMathTest extends TestCase
{
    public function test_a_percent_goes_up_and_down(): void
    {
        $this->assertSame(605.0, PriceMath::apply(550, 'increase', 'percent', 10, 1));
        $this->assertSame(495.0, PriceMath::apply(550, 'decrease', 'percent', 10, 1));
    }

    public function test_a_fixed_amount_goes_up_and_down(): void
    {
        $this->assertSame(600.0, PriceMath::apply(550, 'increase', 'fixed', 50, 1));
        $this->assertSame(500.0, PriceMath::apply(550, 'decrease', 'fixed', 50, 1));
    }

    public function test_the_result_is_a_whole_taka_and_a_half_rounds_up(): void
    {
        $this->assertSame(356.0, PriceMath::apply(333, 'increase', 'percent', 7, 1), '356.31');
        $this->assertSame(32.0, PriceMath::apply(30, 'increase', 'percent', 5, 1), '31.50');
    }

    public function test_it_can_round_to_five_or_ten_taka(): void
    {
        $this->assertSame(355.0, PriceMath::apply(333, 'increase', 'percent', 7, 5), '356.31');
        $this->assertSame(360.0, PriceMath::apply(333, 'increase', 'percent', 7, 10));
        $this->assertSame(310.0, PriceMath::apply(333, 'decrease', 'percent', 7, 5), '309.69');
    }

    public function test_rounding_never_moves_a_price_the_wrong_way(): void
    {
        // 11 + 2% = 11.22, and the nearest 5 is 10: lower than before.
        $this->assertSame(11.0, PriceMath::apply(11, 'increase', 'percent', 2, 5));
        // 3 - 10% = 2.70, and the nearest 5 is 5: higher than before.
        $this->assertSame(3.0, PriceMath::apply(3, 'decrease', 'percent', 10, 5));
        // A price with paisa: 99.40 + 0.1% rounds to 99, below where it was.
        $this->assertSame(99.4, PriceMath::apply(99.4, 'increase', 'percent', 0.1, 1));
    }

    public function test_rounding_never_takes_a_small_price_to_zero(): void
    {
        // 2 - 10% = 1.80, and the nearest 5 is 0.
        $this->assertSame(2.0, PriceMath::apply(2, 'decrease', 'percent', 10, 5));
        $this->assertSame(2.0, PriceMath::apply(2, 'decrease', 'percent', 10, 10));
    }

    public function test_a_price_that_would_reach_zero_is_not_changed_at_all(): void
    {
        $this->assertNull(PriceMath::apply(40, 'decrease', 'fixed', 50, 1));
        $this->assertNull(PriceMath::apply(50, 'decrease', 'fixed', 50, 1));
        $this->assertNull(PriceMath::apply(1, 'decrease', 'percent', 90, 1), '0.10');
    }

    public function test_a_product_with_no_price_is_left_without_one(): void
    {
        $this->assertNull(PriceMath::apply(0, 'increase', 'fixed', 50, 1));
        $this->assertNull(PriceMath::apply(0, 'increase', 'percent', 10, 1));
    }
}
