<?php

namespace Tests\Unit;

use App\Support\Adviser\AdviserInstructions;
use PHPUnit\Framework\TestCase;

/**
 * What the AI is told before every conversation (2026-12-06): who she is,
 * how she answers, the rule about products, and what the owner taught her
 * (the notes and the lessons of "Improve her brain").
 *
 * The text must be the same for the same input, to the byte: a
 * conversation's requests must all carry the same instructions, and the
 * cached part of every request is this text. So nothing in it may depend
 * on the day, the hour or who is asking.
 */
class AdviserInstructionsTest extends TestCase
{
    private const LESSONS = [
        ['question' => 'Do you have cash on delivery?', 'answer' => 'Yes, all over Bangladesh.'],
        ['question' => 'আসল পণ্য তো?', 'answer' => 'হ্যাঁ, সব পণ্য ১০০% অথেনটিক।'],
    ];

    public function test_it_names_her_and_holds_what_the_owner_wrote(): void
    {
        $text = AdviserInstructions::text('Abha', 'আভা', "We deliver in Rangpur the same day.\nPush sunscreen in summer.", self::LESSONS);

        $this->assertStringContainsString('Abha', $text);
        $this->assertStringContainsString('আভা', $text);
        $this->assertStringContainsString('We deliver in Rangpur the same day.', $text);
        $this->assertStringContainsString('Do you have cash on delivery?', $text);
        $this->assertStringContainsString('Yes, all over Bangladesh.', $text);
        $this->assertStringContainsString('হ্যাঁ, সব পণ্য ১০০% অথেনটিক।', $text);
    }

    public function test_the_same_input_gives_the_same_text_to_the_byte(): void
    {
        $this->assertSame(
            AdviserInstructions::text('Abha', 'আভা', 'Notes.', self::LESSONS),
            AdviserInstructions::text('Abha', 'আভা', 'Notes.', self::LESSONS)
        );
        $this->assertNotSame(
            AdviserInstructions::text('Abha', 'আভা', 'Notes.', self::LESSONS),
            AdviserInstructions::text('Abha', 'আভা', 'Other notes.', self::LESSONS)
        );
    }

    public function test_nothing_in_it_changes_with_the_day(): void
    {
        $text = AdviserInstructions::text('Abha', 'আভা', '', []);

        $this->assertStringNotContainsString(date('Y'), $text);
        $this->assertStringNotContainsString(date('F'), $text);
    }

    public function test_it_states_the_rules_she_must_keep(): void
    {
        $text = AdviserInstructions::text('Abha', 'আভা', '', []);

        // The line the server reads the product cards from.
        $this->assertStringContainsString('<show ids="', $text);
        foreach (['found', 'caring', 'handover'] as $mood) {
            $this->assertStringContainsString($mood, $text);
        }
        $this->assertStringContainsString('search_products', $text);
        // She is an AI, and never a doctor.
        $this->assertStringContainsString('You are an AI', $text);
        $this->assertStringContainsString('not a doctor', $text);
        $this->assertStringContainsString('WhatsApp', $text);
        // The customer's language, Banglish included.
        $this->assertStringContainsString('Banglish', $text);
    }

    public function test_without_notes_or_lessons_those_parts_are_left_out(): void
    {
        $bare = AdviserInstructions::text('Abha', 'আভা', "  \n ", []);

        $this->assertStringNotContainsString('What the shop owner taught you', $bare);
        $this->assertStringNotContainsString('Lessons from the shop owner', $bare);

        $taught = AdviserInstructions::text('Abha', 'আভা', 'Notes.', self::LESSONS);

        $this->assertStringContainsString('What the shop owner taught you', $taught);
        $this->assertStringContainsString('Lessons from the shop owner', $taught);
    }

    public function test_a_shop_that_has_not_named_her_still_gets_instructions(): void
    {
        $text = AdviserInstructions::text('', '', '', []);

        $this->assertStringContainsString("Suglow's beauty adviser", $text);
        $this->assertStringNotContainsString('()', $text);
    }

    public function test_a_lesson_cannot_break_out_of_its_place(): void
    {
        $text = AdviserInstructions::text('Abha', 'আভা', '', [
            ['question' => "Line one\nLine two", 'answer' => "Answer\n\n\nwith gaps"],
            ['question' => '   ', 'answer' => 'No question'],
            ['question' => 'No answer', 'answer' => ''],
        ]);

        $this->assertStringContainsString('Q: Line one Line two', $text);
        $this->assertStringContainsString('A: Answer with gaps', $text);
        $this->assertStringNotContainsString('No question', $text);
        $this->assertStringNotContainsString('No answer', $text);
    }
}
