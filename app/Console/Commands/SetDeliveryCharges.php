<?php

namespace App\Console\Commands;

use App\Enums\ShippingMethod;
use App\Enums\Status;
use App\Models\OrderArea;
use App\Support\OrderTotals;
use App\Support\Thanas;
use Dipokhalder\Settings\Facades\Settings;
use Illuminate\Console\Command;
use App\Http\Middleware\CachePublicResponse;

/**
 * Sets the delivery charges the owner asked for on 2026-11-15:
 *
 *   Rangpur city              50
 *   the rest of Rangpur       70
 *   Dhaka district            95
 *   everywhere else          130
 *
 * They are ordinary settings (Settings -> Shipping Setup): the area-wise
 * default cost and three delivery areas. This only writes them in one go, so
 * nobody has to type the city's thanas by hand. Every figure stays editable in
 * the admin afterwards.
 *
 * Safe to run again: it updates the same rows and creates nothing twice.
 * Other districts' areas are left as they are and listed, because an area of
 * their own keeps beating the 130 default.
 */
class SetDeliveryCharges extends Command
{
    protected $signature = 'delivery:set-charges {--dry-run : Show what would change without changing it}';

    protected $description = 'Set delivery charges: Rangpur city 50, Rangpur district 70, Dhaka 95, everywhere else 130';

    public const COUNTRY = 'Bangladesh';

    public const RANGPUR_CITY     = 50;
    public const RANGPUR_DISTRICT = 70;
    public const DHAKA            = 95;
    public const ELSEWHERE        = 130;

    /**
     * Rangpur city: the six metropolitan police thanas, and Rangpur Sadar,
     * which is what most people in the city pick.
     */
    public const RANGPUR_CITY_THANAS = ['Haragach', 'Hazirhat', 'Kotwali', 'Mahiganj', 'Parshuram', 'Rangpur Sadar', 'Tajhat'];

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');

        $unknown = array_diff(self::RANGPUR_CITY_THANAS, Thanas::of('Rangpur'));
        if ($unknown !== []) {
            $this->error('Not in the thana list of Rangpur: ' . implode(', ', $unknown));

            return self::FAILURE;
        }

        $this->line(($dryRun ? 'Would set' : 'Setting') . ' the shipping method to area-wise, default ' . self::ELSEWHERE);
        if (!$dryRun) {
            Settings::group('shipping_setup')->set([
                'shipping_setup_method'                 => ShippingMethod::AREA_WISE,
                'shipping_setup_area_wise_default_cost' => (string) self::ELSEWHERE,
            ]);
        }

        $this->area('Dhaka', [], self::DHAKA, $dryRun);
        $this->area('Rangpur', [], self::RANGPUR_DISTRICT, $dryRun);
        $this->area('Rangpur', self::RANGPUR_CITY_THANAS, self::RANGPUR_CITY, $dryRun);

        $others = OrderArea::where('country', self::COUNTRY)->whereNotIn('state', ['Dhaka', 'Rangpur'])->orderBy('state')->get();
        foreach ($others as $other) {
            $this->warn('Left as it is: ' . $other->state . (filled($other->city) ? ' (' . $other->city . ')' : '') . ' = ' . $other->shipping_cost
                . ' - delete it in Settings -> Shipping Setup for this district to pay ' . self::ELSEWHERE);
        }

        if (!$dryRun) {
            // The storefront reads the areas and the default through the
            // public API cache.
            CachePublicResponse::flush();
        }

        $this->info($dryRun ? 'Dry run: nothing was changed.' : 'Delivery charges are set.');

        return self::SUCCESS;
    }

    /** The district's whole-district area (no thanas) or its city area (some thanas): updated, or created. */
    private function area(string $district, array $thanas, int $cost, bool $dryRun): void
    {
        $label = $district . ($thanas ? ' city (' . implode(', ', $thanas) . ')' : ' district');

        $rows = OrderArea::where('country', self::COUNTRY)->where('state', $district)->orderBy('id')->get()
            ->filter(fn(OrderArea $area) => (OrderTotals::areaThanas($area->city) === []) === ($thanas === []))
            ->values();

        $this->line(($dryRun ? 'Would set ' : 'Setting ') . $label . ' = ' . $cost);
        if ($dryRun) {
            return;
        }

        $values = ['city' => $thanas ? implode(', ', $thanas) : null, 'shipping_cost' => (string) $cost, 'status' => Status::ACTIVE];

        if ($rows->isEmpty()) {
            OrderArea::create(['country' => self::COUNTRY, 'state' => $district] + $values);

            return;
        }

        // One row of each kind per district: the first is kept, doubles go.
        $rows->first()->update($values);
        $rows->slice(1)->each(fn(OrderArea $double) => $double->delete());
    }
}
