<?php

namespace Tests\Unit;

use App\Enums\SearchMatch;
use App\Support\Search\ProductSearch;
use App\Support\Search\ProductSearchIndex;
use App\Support\Search\ProductSearchResult;
use PHPUnit\Framework\TestCase;

class ProductSearchTest extends TestCase
{
    /**
     * The spec's fixture catalogue plus decoys: 17 "Mini" (shares the sound
     * key "mn" with "men"), 18 "Aloe" (shares the key "al" with "oil") and
     * six Fogg sprays, so that "men" has exactly eight exact matches.
     *
     * @return list<array{id: int, name: string, extra: list<string>}>
     */
    private function rows(): array
    {
        $rows = [
            ['id' => 1, 'name' => 'Nivea Soft Light Moisturizing Cream 100ml', 'extra' => ['Nivea', 'Skin Care', 'Moisturizer']],
            ['id' => 2, 'name' => 'Nivea Men Dark Spot Reduction Face Wash 100g', 'extra' => ['Nivea', 'Skin Care', 'Face Wash']],
            ['id' => 3, 'name' => 'Garnier Men Oil Clear Face Wash 100g', 'extra' => ['Garnier', 'Skin Care', 'Face Wash']],
            ['id' => 4, 'name' => 'CeraVe Hydrating Cleanser 236ml', 'extra' => ['CeraVe', 'Skin Care', 'Face Wash']],
            ['id' => 5, 'name' => "Pond's Bright Beauty Face Wash 100g", 'extra' => ["Pond's", 'Skin Care', 'Face Wash']],
            ['id' => 6, 'name' => 'Lakme Sun Expert SPF 50 Sunscreen Lotion 50ml', 'extra' => ['Lakme', 'Sunscreen', 'Sunscreen']],
            ['id' => 7, 'name' => 'Dove Intense Repair Shampoo 340ml', 'extra' => ['Dove', 'Hair Care', 'Shampoo']],
            ['id' => 8, 'name' => 'Tresemme Keratin Smooth Conditioner 340ml', 'extra' => ['Tresemme', 'Hair Care', 'Conditioner']],
            ['id' => 9, 'name' => 'Parachute Advansed Coconut Hair Oil 250ml', 'extra' => ['Parachute', 'Hair Care', 'Hair Oil & Treatment']],
            ['id' => 10, 'name' => 'Vaseline Intensive Care Body Lotion 400ml', 'extra' => ['Vaseline', 'Body Care', 'Body Lotion']],
            ['id' => 11, 'name' => 'Dettol Original Soap 125g', 'extra' => ['Dettol', 'Bath & Body']],
            ['id' => 12, 'name' => 'Enchanteur Perfumed Body Lotion 250ml (Charming)', 'extra' => ['Enchanteur', 'Body Care', 'Body Lotion']],
            ['id' => 13, 'name' => 'The Ordinary Niacinamide 10% + Zinc 1% Serum 30ml', 'extra' => ['The Ordinary', 'Skin Care', 'Serum']],
            ['id' => 14, 'name' => 'Lakme Absolute Matte Lipstick', 'extra' => ['Lakme', 'Lip Care', 'Lipstick']],
            ['id' => 15, 'name' => 'Dr.Jart Cicapair Tiger Grass Cream', 'extra' => ['Dr.Jart', 'Skin Care', 'Moisturizer']],
            ['id' => 16, 'name' => 'Olay Total Effects Day Cream 50g', 'extra' => ['Olay', 'Skin Care', 'Moisturizer']],
            ['id' => 17, 'name' => 'Mini Travel Kit', 'extra' => []],
            ['id' => 18, 'name' => 'Aloe Vera Gel 99%', 'extra' => []],
        ];

        for ($i = 1; $i <= 6; $i++) {
            $rows[] = ['id' => 18 + $i, 'name' => "Fogg Men Body Spray No. {$i}", 'extra' => ['Fogg']];
        }

        return $rows;
    }

    private function search(string $term): ?ProductSearchResult
    {
        return (new ProductSearch(ProductSearchIndex::fromRows($this->rows())))->search($term);
    }

    public function test_the_index_holds_words_pairs_and_keys(): void
    {
        $index = ProductSearchIndex::fromRows($this->rows());

        $this->assertSame([2, 3, 4, 5], $index['words']['face'], "CeraVe's cleanser carries the Face Wash type word");
        $this->assertSame([2, 3, 4, 5], $index['words']['facewash'], 'adjacent words are also indexed joined');
        $this->assertSame([15], $index['words']['drjart']);
        $this->assertSame([1, 15, 16], $index['words']['moisturizer'], 'the product type name counts as a word');
        $this->assertSame([9, 12], $index['words']['250']);
        $this->assertContains('shampoo', $index['keys']['smp']);
        $this->assertSame('nivea soft light moisturizing cream 100 ml', $index['products'][1]);

        $this->assertSame(
            $index,
            ProductSearchIndex::fromRows(array_reverse($this->rows())),
            'the same rows in any order build the identical index, which the cache depends on',
        );
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('acceptance')]
    public function test_acceptance_examples(string $typed, array $expectedFirst, string $match): void
    {
        $result = $this->search($typed);

        $this->assertNotNull($result, $typed);
        $this->assertSame($expectedFirst, array_slice($result->ids, 0, count($expectedFirst)), $typed);
        $this->assertSame($match, $result->match, $typed);
    }

    public static function acceptance(): array
    {
        return [
            'banglish brand and type'   => ['nivia crim', [1], SearchMatch::LOOSE],
            'bangla script'             => ['নিভিয়া ক্রিম', [1], SearchMatch::LOOSE],
            'sampu'                     => ['sampu', [7], SearchMatch::LOOSE],
            'shampu'                    => ['shampu', [7], SearchMatch::LOOSE],
            'champu'                    => ['champu', [7], SearchMatch::LOOSE],
            'bangla shampoo'            => ['শ্যাম্পু', [7], SearchMatch::LOOSE],
            'fes wash'                  => ['fes wash', [4, 3, 2, 5], SearchMatch::LOOSE],
            'feswash'                   => ['feswash', [4, 3, 2, 5], SearchMatch::LOOSE],
            'bangla face wash'          => ['ফেস ওয়াশ', [4, 3, 2, 5], SearchMatch::LOOSE],
            'sanskrin'                  => ['sanskrin', [6], SearchMatch::LOOSE],
            'sunscren'                  => ['sunscren', [6], SearchMatch::LOOSE],
            'sun screen'                => ['sun screen', [6], SearchMatch::EXACT],
            'bangla sunscreen'          => ['সানস্ক্রিন', [6], SearchMatch::LOOSE],
            'cera ve'                   => ['cera ve', [4], SearchMatch::EXACT],
            'cerave'                    => ['cerave', [4], SearchMatch::EXACT],
            'serave'                    => ['serave', [4], SearchMatch::LOOSE],
            'pons face wash'            => ['pons face wash', [5], SearchMatch::LOOSE],
            'chuler tel'                => ['chuler tel', [9], SearchMatch::EXACT],
            'bangla hair oil'           => ['চুলের তেল', [9], SearchMatch::EXACT],
            'shaban'                    => ['shaban', [11], SearchMatch::EXACT],
            'bangla soap'               => ['সাবান', [11], SearchMatch::EXACT],
            'vaselin (a prefix: strict)' => ['vaselin', [10], SearchMatch::EXACT],
            'baslin'                    => ['baslin', [10], SearchMatch::LOOSE],
            'bangla vaseline'           => ['ভ্যাসলিন', [10], SearchMatch::LOOSE],
            'kondisonar'                => ['kondisonar', [8], SearchMatch::LOOSE],
            'bangla conditioner'        => ['কন্ডিশনার', [8], SearchMatch::LOOSE],
            'moscharizer'               => ['moscharizer', [15, 1, 16], SearchMatch::LOOSE],
            'lipstik'                   => ['lipstik', [14], SearchMatch::LOOSE],
            'bangla lipstick'           => ['লিপস্টিক', [14], SearchMatch::LOOSE],
            'siram'                     => ['siram', [13], SearchMatch::LOOSE],
            'dr jart'                   => ['dr jart', [15], SearchMatch::EXACT],
            'drjart'                    => ['drjart', [15], SearchMatch::EXACT],
            'filler dropped'            => ['nivea men face wash dam', [2], SearchMatch::EXACT],
            'bangla digits'             => ['২৫০ml', [12, 9], SearchMatch::EXACT],
            'split size'                => ['250 ml', [12, 9], SearchMatch::EXACT],
            'exact name stays first'    => ['Nivea Soft Light Moisturizing Cream', [1], SearchMatch::EXACT],
            'mid-word like hit kept'    => ['ivea', [2, 1], SearchMatch::EXACT],
        ];
    }

    public function test_a_size_matches_by_its_digits_only(): void
    {
        // "250ml" is one letter from the 50 ml sunscreen's "50ml", which a
        // size must never be matched by: one digit out is another product.
        $this->assertSame([12, 9], $this->search('২৫০ml')->ids);
        $this->assertSame([12, 9], $this->search('250 ml')->ids);
    }

    public function test_the_result_carries_the_trimmed_term_and_its_normalised_form(): void
    {
        $result = $this->search('  Nivea Soft ');

        $this->assertSame(1, $result->count());
        $this->assertSame('Nivea Soft', $result->term);
        $this->assertSame('nivea soft', $result->normalized);
    }

    public function test_face_cream_shows_the_creams_by_the_half_the_words_rule(): void
    {
        $ids = $this->search('face cream')->ids;

        foreach ([1, 15, 16] as $cream) {
            $this->assertContains($cream, $ids);
        }
    }

    public function test_a_word_with_eight_exact_matches_takes_no_sound_alikes(): void
    {
        $ids = $this->search('men')->ids;

        $this->assertCount(8, $ids);
        $this->assertNotContains(17, $ids, 'Mini shares the sound key mn but is never shown');
    }

    public function test_a_word_with_few_exact_matches_also_takes_sound_alikes_ranked_below(): void
    {
        $result = $this->search('oil');

        $this->assertSame([3, 9], array_slice($result->ids, 0, 2));
        $this->assertContains(18, $result->ids, 'aloe shares the key al and follows the exact matches');
        $this->assertSame($result->ranks[3], $result->ranks[9]);
        $this->assertGreaterThan($result->ranks[9], $result->ranks[18]);
        $this->assertSame(SearchMatch::EXACT, $result->match);
    }

    public function test_equal_scores_share_a_rank_and_order_by_name(): void
    {
        $result = $this->search('nivea');

        $this->assertSame([2, 1], $result->ids, 'Nivea Men before Nivea Soft, by name');
        $this->assertSame(0, $result->ranks[2]);
        $this->assertSame(0, $result->ranks[1]);
    }

    public function test_nothing_found_and_fillers_only(): void
    {
        $none = $this->search('xqzw');
        $this->assertSame([], $none->ids);
        $this->assertSame(SearchMatch::NONE, $none->match);

        $this->assertNull($this->search('dam'));
        $this->assertNull($this->search('   '));
    }

    public function test_results_are_capped_at_five_hundred_closest_first(): void
    {
        // Every product matches "lotion" through its type word; only 601
        // holds the term in its own name, so only 601 takes the bonus.
        $rows = [];
        for ($i = 1; $i <= 600; $i++) {
            $rows[] = ['id' => $i, 'name' => "Sample Body Milk {$i} 100ml", 'extra' => ['Body Lotion']];
        }
        $rows[] = ['id' => 601, 'name' => 'Lotion', 'extra' => []];
        $rows[] = ['id' => 602, 'name' => 'Enchanteur Body Milk', 'extra' => ['Body Lotion']];

        $result = (new ProductSearch(ProductSearchIndex::fromRows($rows)))->search('lotion');

        $this->assertCount(500, $result->ids);
        $this->assertSame(601, $result->ids[0], 'the whole-name match carries the LIKE bonus');
        $this->assertGreaterThan(
            $result->ranks[601],
            $result->ranks[602],
            'an exact match whose own name never holds the term ranks below the bonus',
        );
    }

    public function test_a_very_long_query_still_answers(): void
    {
        $result = $this->search(str_repeat('nivea soft cream ', 60));

        $this->assertSame([1], array_slice($result->ids, 0, 1));
    }
}
