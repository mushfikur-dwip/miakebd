<?php

namespace Tests\Unit;

use App\Support\Adviser\AdviserQuiz;
use App\Support\ProductTypes;
use PHPUnit\Framework\TestCase;

/**
 * What the adviser's quiz may be asked (2026-12-05). The answers arrive as
 * query parameters on a public, cached endpoint, so anything unknown has to
 * fall back to "no preference" instead of failing or being passed on.
 */
class AdviserQuizTest extends TestCase
{
    public function test_an_unknown_kind_is_a_skin_routine(): void
    {
        $this->assertSame('skin', AdviserQuiz::kind('x'));
        $this->assertSame('skin', AdviserQuiz::kind(null));
        $this->assertSame('skin', AdviserQuiz::kind(['hair']));
        $this->assertSame('hair', AdviserQuiz::kind(' Hair '));
    }

    public function test_a_skin_type_is_trimmed_and_anything_else_is_not_sure(): void
    {
        $this->assertSame('oily', AdviserQuiz::skin('OILY '));
        $this->assertSame('combination', AdviserQuiz::skin('combination'));
        $this->assertSame('unsure', AdviserQuiz::skin('<script>'));
        $this->assertSame('unsure', AdviserQuiz::skin(null));
    }

    public function test_at_most_two_known_concerns_are_kept_in_order(): void
    {
        $this->assertSame(['acne', 'brightening'], AdviserQuiz::concerns('acne.brightening.hydration', 'skin'));
        $this->assertSame(['hydration'], AdviserQuiz::concerns('nope.hydration..', 'skin'));
        $this->assertSame(['acne'], AdviserQuiz::concerns('acne.acne', 'skin'));
        $this->assertSame([], AdviserQuiz::concerns(null, 'skin'));
        $this->assertSame([], AdviserQuiz::concerns(['acne'], 'skin'));
    }

    public function test_a_hair_routine_only_takes_hair_concerns(): void
    {
        $this->assertSame([], AdviserQuiz::concerns('acne', 'hair'));
        $this->assertSame(['hair-fall'], AdviserQuiz::concerns('hair-fall.acne', 'hair'));
        $this->assertSame([], AdviserQuiz::concerns('hair-fall', 'skin'));
    }

    public function test_finding_one_product_takes_any_concern(): void
    {
        // "Find a shampoo for hair fall" and "find a serum for acne" go
        // through the same question; with no kind, any known concern counts.
        $this->assertSame(['hair-fall'], AdviserQuiz::concerns('hair-fall', null));
        $this->assertSame(['acne', 'dandruff'], AdviserQuiz::concerns('acne.dandruff.hydration', null));
        $this->assertSame([], AdviserQuiz::concerns('nope', null));
    }

    public function test_only_the_three_offered_budgets_count(): void
    {
        $this->assertSame(2500, AdviserQuiz::budget('2500'));
        $this->assertSame(1000, AdviserQuiz::budget(1000));
        $this->assertNull(AdviserQuiz::budget('7'));
        $this->assertNull(AdviserQuiz::budget(0));
        $this->assertNull(AdviserQuiz::budget('abc'));
        $this->assertNull(AdviserQuiz::budget(null));
    }

    public function test_a_type_must_be_in_the_registry(): void
    {
        $this->assertSame('serum', AdviserQuiz::type(' Serum'));
        $this->assertNull(AdviserQuiz::type('nope'));
        $this->assertNull(AdviserQuiz::type(null));
    }

    public function test_every_routine_step_has_types_and_its_shares_add_up(): void
    {
        foreach (AdviserQuiz::ROUTINES as $kind => $steps) {
            $this->assertEqualsWithDelta(1.0, array_sum($steps), 0.0001, "$kind shares");

            foreach (array_keys($steps) as $step) {
                $this->assertNotEmpty(ProductTypes::stepTypes($step), "no product type belongs to the $step step");
            }
        }

        $this->assertSame(['face-wash'], ProductTypes::stepTypes('cleanser'));
        $this->assertEqualsCanonicalizing(['serum', 'toner'], ProductTypes::stepTypes('treatment'));
        $this->assertSame([], ProductTypes::stepTypes('nope'));
    }
}
