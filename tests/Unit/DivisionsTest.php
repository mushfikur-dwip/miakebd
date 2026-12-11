<?php

namespace Tests\Unit;

use App\Support\Divisions;
use PHPUnit\Framework\TestCase;

/**
 * Meta's "state" for a Bangladeshi address is the division of its district
 * (App\Support\Divisions, used by MetaConversionsService::userData()).
 */
class DivisionsTest extends TestCase
{
    /** Every district an address can be saved under has its division. */
    public function test_every_district_in_the_thana_list_has_a_division(): void
    {
        $districts = array_keys(json_decode(file_get_contents(__DIR__ . '/../../public/data/bd-thanas.json'), true));

        $this->assertCount(64, $districts);

        $counts = [];
        foreach ($districts as $district) {
            $division = Divisions::of($district);
            $this->assertNotNull($division, $district);
            $counts[$division] = ($counts[$division] ?? 0) + 1;
        }

        ksort($counts);
        $this->assertSame([
            'Barishal' => 6, 'Chattogram' => 11, 'Dhaka' => 13, 'Khulna' => 10,
            'Mymensingh' => 4, 'Rajshahi' => 8, 'Rangpur' => 8, 'Sylhet' => 4,
        ], $counts);
    }

    public function test_older_spellings_and_untidy_input_are_the_same_district(): void
    {
        $this->assertSame('Chattogram', Divisions::of('Chittagong'));
        $this->assertSame('Chattogram', Divisions::of('Comilla'));
        $this->assertSame('Chattogram', Divisions::of('coxs bazar'));
        $this->assertSame('Khulna', Divisions::of('Jessore'));
        $this->assertSame('Rajshahi', Divisions::of('Bogra'));
        $this->assertSame('Rajshahi', Divisions::of('Chapai Nawabganj'));
        $this->assertSame('Sylhet', Divisions::of('Moulvibazar'));
        $this->assertSame('Rangpur', Divisions::of('  RANGPUR '));
    }

    public function test_anything_else_has_no_division(): void
    {
        $this->assertNull(Divisions::of(null));
        $this->assertNull(Divisions::of(''));
        $this->assertNull(Divisions::of('Kotwali'));
        $this->assertNull(Divisions::of('Kolkata'));
    }
}
