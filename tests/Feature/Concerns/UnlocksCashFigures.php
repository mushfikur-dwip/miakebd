<?php

namespace Tests\Feature\Concerns;

use App\Models\Outlet;
use App\Support\CashViewLock;

/**
 * The Cash Calculation figures open only with the branch PIN (CashViewLock).
 * Tests that read them type the PIN once, as the page does, and send the
 * unlock with every request after it.
 */
trait UnlocksCashFigures
{
    protected function unlockCashFigures(Outlet $outlet, string $pin = '51920'): string
    {
        $token = $this->postJson('/api/admin/cash-calculation/unlock', ['outlet_id' => $outlet->id, 'pin' => $pin])
            ->assertOk()
            ->json('data.token');

        $this->withHeader(CashViewLock::HEADER, $token);

        return $token;
    }
}
