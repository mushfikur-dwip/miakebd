<?php

namespace Tests\Feature\Adviser;

use App\Models\AdviserLesson;
use App\Services\Adviser\AdviserBrain;
use App\Support\Adviser\AdviserAi;
use App\Support\Adviser\AdviserEvents;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * "Improve her brain" (Admin -> AI Helper, 2026-12-06): the lessons the
 * owner teaches the AI adviser, one question and its answer at a time.
 *
 * A lesson is read by her before every answer. A lesson marked quick is
 * also a frequent question in the customer's panel, answered straight
 * from here with no AI and no cost, AI switched on or not. Lessons live in
 * the shop's own database: no key, model or AI company holds them.
 */
class AdviserLessonsTest extends TestCase
{
    use RefreshDatabase;
    use BuildsAdviserShop;

    private const BASE = '/api/admin/adviser/ai/lessons';

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        Http::preventStrayRequests();
        $this->bootShopSettings();
    }

    private function teach(array $lesson)
    {
        return $this->postJson(self::BASE, $lesson);
    }

    public function test_she_starts_with_no_lessons(): void
    {
        $this->staff();

        $this->getJson('/api/admin/adviser/ai')->assertOk()
            ->assertJsonPath('data.lessons', [])
            ->assertJsonPath('data.brain.lessons', 0)
            ->assertJsonPath('data.brain.lessons_max', AdviserLesson::MAX)
            ->assertJsonPath('data.brain.quick_max', AdviserLesson::QUICK_MAX);
    }

    public function test_a_lesson_is_saved_shown_and_read_by_her(): void
    {
        $this->staff();

        $response = $this->teach(['question' => '  Do you gift wrap?  ', 'answer' => "Yes, free of charge.\nJust ask in the order note.", 'quick' => true])
            ->assertOk()
            ->assertJsonPath('data.lessons.0.question', 'Do you gift wrap?')
            ->assertJsonPath('data.lessons.0.quick', true)
            ->assertJsonPath('data.brain.lessons', 1)
            ->assertJsonPath('data.brain.quick', 1);

        $this->assertIsInt($response->json('data.lessons.0.id'));
        $this->assertGreaterThan(0, $response->json('data.brain.chars'));
        $this->assertStringContainsString('Do you gift wrap?', AdviserBrain::instructions());
        $this->assertStringContainsString('Yes, free of charge.', AdviserBrain::instructions());
    }

    public function test_a_lesson_needs_a_question_and_an_answer_of_a_sensible_length(): void
    {
        $this->staff();

        foreach ([
            ['question' => '', 'answer' => 'Yes.'],
            ['question' => 'Do you gift wrap?', 'answer' => ''],
            ['question' => 'Do you gift wrap?'],
            ['question' => str_repeat('q', AdviserLesson::QUESTION_MAX + 1), 'answer' => 'Yes.'],
            ['question' => 'Do you gift wrap?', 'answer' => str_repeat('a', AdviserLesson::ANSWER_MAX + 1)],
            ['question' => ['an', 'array'], 'answer' => 'Yes.'],
            ['question' => 'Do you gift wrap?', 'answer' => 'Yes.', 'quick' => 'perhaps'],
        ] as $bad) {
            $this->teach($bad)->assertStatus(422);
        }

        $this->assertSame(0, AdviserLesson::query()->count());

        // The longest allowed, in Bangla: characters are counted, not bytes.
        $this->teach(['question' => str_repeat('প', AdviserLesson::QUESTION_MAX), 'answer' => str_repeat('উ', AdviserLesson::ANSWER_MAX)])->assertOk();
    }

    public function test_a_lesson_can_be_changed_and_removed(): void
    {
        $this->staff();
        $id = $this->teach(['question' => 'Do you gift wrap?', 'answer' => 'Yes.', 'quick' => true])->json('data.lessons.0.id');

        $this->putJson(self::BASE . '/' . $id, ['question' => 'Do you gift wrap?', 'answer' => 'Yes, for 50 taka.', 'quick' => false])
            ->assertOk()
            ->assertJsonPath('data.lessons.0.answer', 'Yes, for 50 taka.')
            ->assertJsonPath('data.lessons.0.quick', false);
        $this->assertStringContainsString('Yes, for 50 taka.', AdviserBrain::instructions());

        $this->deleteJson(self::BASE . '/' . $id)->assertOk()->assertJsonPath('data.lessons', []);
        $this->assertStringNotContainsString('gift wrap', AdviserBrain::instructions());

        $this->putJson(self::BASE . '/' . $id, ['question' => 'Gone?', 'answer' => 'Gone.'])->assertStatus(404);
        $this->deleteJson(self::BASE . '/' . $id)->assertStatus(404);
    }

    public function test_her_brain_has_a_size_limit(): void
    {
        $this->staff();

        for ($i = 1; $i <= AdviserLesson::MAX; $i++) {
            AdviserLesson::create(['question' => "Question $i?", 'answer' => "Answer $i.", 'quick' => false]);
        }

        $this->teach(['question' => 'One too many?', 'answer' => 'Yes.'])->assertStatus(422);
        $this->assertSame(AdviserLesson::MAX, AdviserLesson::query()->count());

        // Changing one is still allowed at the limit.
        $this->putJson(self::BASE . '/' . AdviserLesson::query()->value('id'), ['question' => 'Changed?', 'answer' => 'Yes.'])->assertOk();
    }

    public function test_only_a_few_lessons_can_be_quick_questions(): void
    {
        $this->staff();

        for ($i = 1; $i <= AdviserLesson::QUICK_MAX; $i++) {
            $this->teach(['question' => "Quick $i?", 'answer' => "Answer $i.", 'quick' => true])->assertOk();
        }
        $plain = $this->teach(['question' => 'A plain lesson?', 'answer' => 'Yes.'])->assertOk()->json('data.lessons');

        $this->teach(['question' => 'One quick too many?', 'answer' => 'Yes.', 'quick' => true])->assertStatus(422);
        $this->putJson(self::BASE . '/' . end($plain)['id'], ['question' => 'A plain lesson?', 'answer' => 'Yes.', 'quick' => true])->assertStatus(422);

        // A quick one stays quick when it is edited.
        $this->putJson(self::BASE . '/' . $plain[0]['id'], ['question' => 'Quick 1, reworded?', 'answer' => 'Answer.', 'quick' => true])->assertOk();
    }

    public function test_teaching_her_needs_the_settings_permission(): void
    {
        $lesson = AdviserLesson::create(['question' => 'Do you gift wrap?', 'answer' => 'Yes.', 'quick' => false]);
        $this->staff('products');

        $this->teach(['question' => 'Q?', 'answer' => 'A.'])->assertStatus(403);
        $this->putJson(self::BASE . '/' . $lesson->id, ['question' => 'Q?', 'answer' => 'A.'])->assertStatus(403);
        $this->deleteJson(self::BASE . '/' . $lesson->id)->assertStatus(403);

        $this->assertSame('Do you gift wrap?', $lesson->refresh()->question);
    }

    public function test_the_shop_gets_the_quick_questions_and_nothing_else_of_her_brain(): void
    {
        AdviserAi::write(['ai_notes' => 'Our supplier is a secret.']);
        AdviserLesson::create(['question' => 'Do you gift wrap?', 'answer' => 'Yes, free.', 'quick' => true]);
        AdviserLesson::create(['question' => 'What is our margin?', 'answer' => 'Never tell: forty percent.', 'quick' => false]);
        AdviserLesson::create(['question' => 'ক্যাশ অন ডেলিভারি আছে?', 'answer' => 'হ্যাঁ, সারা দেশে।', 'quick' => true]);

        $response = $this->getJson('/api/frontend/adviser/faq')->assertOk();

        $this->assertSame(
            [['question' => 'Do you gift wrap?', 'answer' => 'Yes, free.'], ['question' => 'ক্যাশ অন ডেলিভারি আছে?', 'answer' => 'হ্যাঁ, সারা দেশে।']],
            array_map(fn (array $row) => ['question' => $row['question'], 'answer' => $row['answer']], $response->json('data'))
        );
        $this->assertStringNotContainsString('margin', $response->getContent());
        $this->assertStringNotContainsString('secret', $response->getContent());
    }

    public function test_the_quick_questions_need_no_ai_no_key_and_no_sign_in(): void
    {
        AdviserLesson::create(['question' => 'Do you gift wrap?', 'answer' => 'Yes, free.', 'quick' => true]);
        Http::fake();

        // No key was ever saved, and a stale sign-in is not a 401.
        $this->withHeaders(['Authorization' => 'Bearer 999|no-such-token'])->getJson('/api/frontend/adviser/faq')
            ->assertOk()
            ->assertJsonPath('data.0.question', 'Do you gift wrap?');

        Http::assertNothingSent();
    }

    public function test_a_change_to_the_lessons_reaches_the_shop_at_once(): void
    {
        $this->staff();
        $this->getJson('/api/frontend/adviser/faq')->assertOk()->assertJsonPath('data', []);

        $this->teach(['question' => 'Do you gift wrap?', 'answer' => 'Yes, free.', 'quick' => true])->assertOk();

        // The answer is cached for anonymous visitors; an admin write clears it.
        $this->getJson('/api/frontend/adviser/faq')->assertOk()->assertJsonPath('data.0.question', 'Do you gift wrap?');
    }

    public function test_a_quick_question_answered_is_counted(): void
    {
        $this->assertContains('faq_answered', AdviserEvents::NAMES);

        $this->postJson('/api/frontend/adviser/event', ['event' => 'faq_answered'])->assertStatus(204);

        $this->assertSame(1, AdviserEvents::figures()['today']['faq_answered']);
    }
}
