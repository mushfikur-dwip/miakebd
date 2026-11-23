<?php

namespace App\Support;

/**
 * A till bill is always a whole taka, rounded UP: 55.50 becomes 56 with an
 * adjustment of 0.50; 55.00 stays 55. The till shows the same figures
 * (resources/js/services/posRounding.js) - keep the two in step.
 */
final class PosRounding
{
    /** @return array{total: float, rounding: float} */
    public static function apply(float $total): array
    {
        // To the paisa first, so 55.000000001 from float arithmetic is 55, not 56.
        $exact   = round($total, 2);
        $rounded = (float) ceil($exact);

        return ['total' => $rounded, 'rounding' => round($rounded - $exact, 2)];
    }
}
