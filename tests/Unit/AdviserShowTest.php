<?php

namespace Tests\Unit;

use App\Support\Adviser\AdviserShow;
use PHPUnit\Framework\TestCase;

/**
 * How the AI names the products to show (2026-12-06): one last line,
 * `<show ids="12,55" mood="found">`, which the server reads and removes.
 *
 * The API no longer lets a request force a tool call, so "which cards go
 * under the answer" cannot be a tool. A line of her own text can, as long
 * as nothing in it is trusted: the ids are only numbers to check against
 * what she really looked up, and the customer never sees the line.
 */
class AdviserShowTest extends TestCase
{
    public function test_the_last_line_names_the_products_and_is_removed(): void
    {
        $read = AdviserShow::read("Oily skin does well with a gel cleanser.\n\nThese two suit you.\n<show ids=\"12,55\" mood=\"found\">");

        $this->assertSame("Oily skin does well with a gel cleanser.\n\nThese two suit you.", $read['text']);
        $this->assertSame([12, 55], $read['ids']);
        $this->assertSame('found', $read['mood']);
    }

    public function test_an_answer_without_the_line_shows_nothing(): void
    {
        $read = AdviserShow::read('Retinol is best used at night, two or three times a week at first.');

        $this->assertSame('Retinol is best used at night, two or three times a week at first.', $read['text']);
        $this->assertSame([], $read['ids']);
        $this->assertSame('caring', $read['mood']);
    }

    public function test_only_whole_positive_numbers_count_as_ids_once_each(): void
    {
        $read = AdviserShow::read("Here.\n<show ids=\"12, abc, 12, -3, 0, 7.5, 9\" mood=\"found\">");

        $this->assertSame([12, 9], $read['ids']);
    }

    public function test_at_most_six_products_are_shown(): void
    {
        $read = AdviserShow::read("Here.\n<show ids=\"1,2,3,4,5,6,7,8,9\" mood=\"found\">");

        $this->assertSame([1, 2, 3, 4, 5, 6], $read['ids']);
    }

    public function test_a_mood_she_made_up_falls_back_to_what_the_ids_say(): void
    {
        $this->assertSame('found', AdviserShow::read("Here.\n<show ids=\"4\" mood=\"ecstatic\">")['mood']);
        $this->assertSame('caring', AdviserShow::read("Here.\n<show ids=\"\" mood=\"ecstatic\">")['mood']);
        // "found" with nothing to show is not found.
        $this->assertSame('caring', AdviserShow::read("Here.\n<show ids=\"\" mood=\"found\">")['mood']);
    }

    public function test_handing_over_to_a_person_needs_no_products(): void
    {
        $read = AdviserShow::read("Our team can check that order for you on WhatsApp.\n<show ids=\"\" mood=\"handover\">");

        $this->assertSame('handover', $read['mood']);
        $this->assertSame([], $read['ids']);
        $this->assertSame('Our team can check that order for you on WhatsApp.', $read['text']);
    }

    public function test_the_line_is_read_however_she_wrote_it(): void
    {
        foreach ([
            "Here.\n<show ids='3,4' mood='found' />",
            "Here.\n<SHOW  ids = \"3,4\"   mood = \"found\" >",
            "Here.\n<show mood=\"found\" ids=\"3,4\"></show>",
            "Here.\n`<show ids=\"3,4\" mood=\"found\">`",
        ] as $text) {
            $read = AdviserShow::read($text);

            $this->assertSame([3, 4], $read['ids'], $text);
            $this->assertSame('Here.', $read['text'], $text);
        }
    }

    public function test_a_line_in_the_middle_is_removed_too_and_the_last_one_counts(): void
    {
        $read = AdviserShow::read("First.\n<show ids=\"1\" mood=\"found\">\nSecond.\n<show ids=\"2\" mood=\"found\">");

        $this->assertSame("First.\n\nSecond.", $read['text']);
        $this->assertSame([2], $read['ids']);
    }

    public function test_markdown_marks_are_taken_out_of_the_text(): void
    {
        $read = AdviserShow::read("## Your routine\n**Morning:** wash, then `SPF`.\n- cleanser\n* moisturizer\n\n\n\n__Night:__ wash again.");

        $this->assertSame("Your routine\nMorning: wash, then SPF.\n- cleanser\n- moisturizer\n\nNight: wash again.", $read['text']);
    }

    public function test_bangla_text_comes_through_untouched(): void
    {
        $read = AdviserShow::read("তৈলাক্ত ত্বকের জন্য জেল ক্লিনজার ভালো।\n<show ids=\"8\" mood=\"found\">");

        $this->assertSame('তৈলাক্ত ত্বকের জন্য জেল ক্লিনজার ভালো।', $read['text']);
        $this->assertSame([8], $read['ids']);
    }

    public function test_nothing_but_the_line_is_an_empty_answer(): void
    {
        $this->assertSame('', AdviserShow::read('<show ids="3" mood="found">')['text']);
        $this->assertSame('', AdviserShow::read("   \n ")['text']);
    }
}
