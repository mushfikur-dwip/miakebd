<?php

namespace App\Support;

use App\Enums\PromotionType;
use App\Enums\SliderPosition;
use App\Enums\Status;
use App\Http\Middleware\CachePublicResponse;
use Illuminate\Support\Facades\Log;

/**
 * The answers for the home page's sections, handed over with the HTML.
 *
 * The page under the hero is eleven lists - banners, categories, promotions,
 * product rows, brands, benefits - and the app used to ask the API for each
 * one after its bundle had run. A phone therefore drew the hero, then waited a
 * round trip per section before the rest of the first screen appeared. With
 * the answers already in window.__BOOT_API__ (resources/js/services/bootApi.js)
 * the whole first screen is drawn in one go.
 *
 * Nothing is built here. The API keeps a short-lived copy of each of these
 * answers for anonymous visitors (CachePublicResponse), and this reads those
 * copies back: one answer per URL, word for word what the API would send that
 * same second, for two cache reads and no query. So the page can never say
 * something the API does not, a copy is gone the moment an admin change clears
 * the API's, and a signed-in customer's rows - never stored there - can never
 * reach a page.
 *
 * What the API is not holding is simply left out, and that section asks for
 * itself as it always did. The first visitor after a quiet spell, or after a
 * sale cleared the copies, gets the page as it was before; their own requests
 * fill the copies for whoever comes next.
 */
class HomeBootApi
{
    /**
     * The URLs the sections ask for, top to bottom, letter for letter as the
     * storefront builds them (services/requestQuery.js: the payload's keys in
     * the order they were written). tests/fixtures/home-boot-keys.json is the
     * same list, and tests/js/bootApi.test.js holds the components to it - a
     * section that changes its request has to change here too, or its answer
     * is handed over under a URL nobody asks for.
     *
     * @return string[]
     */
    public static function keys(): array
    {
        $list   = 'paginate=0&order_column=id&order_type=asc';
        $active = '&status=' . Status::ACTIVE;

        return [
            // HomeBannerComponent: the tiles, then the wide banner.
            'frontend/slider?' . $list . $active . '&position=' . SliderPosition::GRID . '&vuex=false',
            'frontend/slider?' . $list . $active . '&position=' . SliderPosition::WIDE . '&vuex=false',
            // MobileSectionComponent
            'frontend/mobile-section',
            // CategoryComponent
            'frontend/product-category?' . $list . $active,
            // PromotionComponent
            'frontend/promotion?' . $list . '&type=' . PromotionType::SMALL . $active,
            // ProductSectionComponent: its rows, then the banner between them.
            'frontend/product-section',
            'frontend/promotion?' . $list . '&type=' . PromotionType::BIG . $active . '&vuex=false',
            // MostPopularComponent
            'frontend/product/popular-products?paginate=1&per_page=8',
            // FlashSaleComponent
            'frontend/product/flash-sale-products?paginate=0&rand=8',
            // ProductBrandComponent
            'frontend/product-brand?' . $list . $active,
            // BenefitComponent
            'frontend/benefit?' . $list . $active,
        ];
    }

    /**
     * [url => answer] for every section the API holds a copy of, in page
     * order. Never throws: this is an extra, and the page must load without it.
     *
     * @return array<string, \stdClass>
     */
    public function answers(): array
    {
        return $this->heldAnswers(self::keys(), 'the home sections');
    }

    /**
     * What the header, the menus and the footer of every storefront page ask
     * for as the app starts, letter for letter as the storefront builds them
     * (seen in the browser on 2026-11-13): the languages and the default
     * language's words, the category tree, the featured categories, the
     * product sections for the menu, the pages and the collections. The
     * campaigns are not here: the API does not keep copies of them (they
     * depend on the hour).
     *
     * They were asked for after the bundle had run and only then could the
     * header and menus settle - on PageSpeed at 2.8-3.4 s - and the language
     * list waited for the settings first.
     *
     * @return string[]
     */
    public static function shellKeys(int $defaultLanguage): array
    {
        $list   = 'paginate=0&order_column=id&order_type=asc';
        $active = '&status=' . Status::ACTIVE;

        return array_values(array_filter([
            'frontend/language?' . $list . $active,
            $defaultLanguage > 0 ? 'frontend/language/show/' . $defaultLanguage : null,
            'frontend/product-category/tree',
            'frontend/product-category?' . $list . $active . '&is_featured=1',
            'frontend/product-section?paginate=0',
            'frontend/page?' . $list . $active,
            'frontend/collection/origin',
            'frontend/collection/type',
        ]));
    }

    /**
     * [url => answer] for the shell's first requests (shellKeys()) the API
     * holds a copy of. Handed over with every storefront page.
     *
     * @return array<string, \stdClass>
     */
    public function shellAnswers(int $defaultLanguage): array
    {
        return $this->heldAnswers(self::shellKeys($defaultLanguage), 'the header and menus', true);
    }

    /**
     * Every URL the storefront:warm command keeps a fresh copy of.
     *
     * @return string[]
     */
    public static function warmKeys(int $defaultLanguage): array
    {
        return array_values(array_unique(array_merge(self::keys(), self::shellKeys($defaultLanguage))));
    }

    /** @return array<string, \stdClass|array> */
    private function heldAnswers(array $wanted, string $what, bool $listsToo = false): array
    {
        try {
            // The page tells the app these answers are English ('locale' in
            // master.blade.php) and the API files its copies under the
            // language it answered in. A shop set up to answer in another
            // language hands nothing over.
            if (app()->getLocale() !== 'en') {
                return [];
            }

            $keys = [];
            foreach ($wanted as $key) {
                $keys['/api/' . $key] = $key;
            }

            // A first visit sends no language at all; a returning visitor's
            // browser says "en". Both are answered in English, so either copy
            // will do.
            $answers = [];
            foreach (CachePublicResponse::held(array_keys($keys), ['', 'en']) as $uri => $body) {
                // As objects, so {} is still {} when the page prints it.
                $answer = json_decode($body);

                // Only what the API says to a list request: a JSON object -
                // or, for the header's category tree, the bare list of
                // categories that endpoint answers with.
                if ($answer instanceof \stdClass || ($listsToo && is_array($answer) && array_is_list($answer)
                    && array_filter($answer, fn ($item) => !$item instanceof \stdClass) === [])) {
                    $answers[$keys[$uri]] = $answer;
                }
            }

            return $answers;
        } catch (\Throwable $e) {
            Log::warning('Could not hand ' . $what . ' to the page: ' . $e->getMessage());

            return [];
        }
    }
}
