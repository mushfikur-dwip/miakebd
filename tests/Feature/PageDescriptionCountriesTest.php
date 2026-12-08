<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The owner's sourcing list (2026-10-19) includes South Korea and Japan. The
 * structured data, the crawler HTML and llms.txt were brought in line; the two
 * page descriptions in master.blade.php - the homepage's and every other
 * page's - still named only Malaysia, Thailand and Indonesia, so the snippet
 * under the Google result contradicted the page it belonged to.
 */
class PageDescriptionCountriesTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_page_descriptions_name_every_source_country(): void
    {
        // The homepage, and a page with no description of its own (the
        // product listing has one).
        foreach (['/', '/wishlist'] as $path) {
            $html = $this->get($path)->assertOk()->getContent();

            $this->assertSame(1, preg_match('/<meta name="description" content="([^"]*)"/', $html, $match), $path . ' has a description');
            $this->assertStringContainsString(
                'Imported from South Korea, Japan, Malaysia, Thailand & Indonesia',
                html_entity_decode($match[1]),
                $path
            );
        }
    }
}
