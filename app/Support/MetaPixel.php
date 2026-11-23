<?php

namespace App\Support;

use App\Enums\Status;
use App\Models\Analytic;
use Dipokhalder\Settings\Facades\Settings;
use Illuminate\Support\Collection;

/**
 * Where the Meta (Facebook) Pixel id comes from, and whether this page still
 * needs to load the base code.
 *
 * The id can be configured three ways, because a shop can reasonably have done
 * any of them already:
 *   1. META_PIXEL_ID in .env          - fastest to set on the server
 *   2. a `site_meta_pixel_id` setting - if an admin field is added later
 *   3. the snippet pasted into Admin -> Analytics, which is the screen built
 *      for exactly this; the id is read back out of it
 *
 * The third case also tells us the base code is already on the page, so the
 * shell must not print a second copy: two `fbq('init')` calls for one id send
 * every PageView twice and inflate every number in Events Manager.
 */
class MetaPixel
{
    /** Meta ids are numeric and 15-16 digits today; the range is deliberately loose. */
    private const ID_PATTERN = '/^\d{10,20}$/';
    private const INIT_PATTERN = '~\b(fbq\s*\(\s*[\'"]init[\'"]\s*,\s*[\'"])(\d{10,20})([\'"])~';
    private const SNIPPET_ATTRIBUTE = 'storefront.meta_snippet_id';

    /**
     * @param  Collection|iterable|null  $analytics  Analytic models with their sections, as the shell already loads them.
     * @return array{id: ?string, render_base: bool}
     */
    public static function resolve($analytics = null): array
    {
        $fromSnippet = self::snippetId($analytics);
        $id = self::configuredId() ?? $fromSnippet;

        return [
            'id' => $id,
            'snippet_id' => $fromSnippet,
            // Only when nothing on the page loads it already.
            'render_base' => $id !== null && $fromSnippet === null,
            // Every value sent to Meta needs a currency beside it, and the
            // storefront settings only carry the symbol.
            'currency' => self::currencyCode(),
            // 'id' or 'sku' - whichever the Facebook catalogue feed is keyed
            // on. Shared with the browser so its content_ids and the server's
            // cannot disagree.
            'content_id' => config('services.meta_pixel.content_id') === 'sku' ? 'sku' : 'id',
        ];
    }

    /** The same dataset for the server sender, click cookies and storefront. */
    public static function id(): ?string
    {
        return self::configuredId() ?? self::snippetId();
    }

    /** Keep the pasted base code and any other tags in the same section. */
    public static function snippetHtml(string $html, array $pixel, ?string $pageViewId): string
    {
        $snippetId = $pixel['snippet_id'] ?? null;
        if ($snippetId === null) {
            return $html;
        }

        if ($pixel['id'] !== $snippetId) {
            $html = preg_replace_callback(self::INIT_PATTERN, static fn ($m) =>
                $m[2] === $snippetId ? $m[1] . $pixel['id'] . $m[3] : $m[0], $html);
            $html = preg_replace_callback('~(facebook\.com/tr/?\?id=)' . $snippetId . '\b~i',
                static fn ($m) => $m[1] . $pixel['id'], $html);
        }

        // Standard Meta snippets send a bare PageView. Give its server twin
        // the same event id when this landing is reported by both.
        if ($pageViewId !== null) {
            $html = preg_replace_callback('~\b(fbq\s*\(\s*[\'"]track[\'"]\s*,\s*[\'"]PageView[\'"])\s*\)~',
                static fn ($m) => $m[1] . ', {}, {eventID: ' . json_encode($pageViewId) . '})', $html);
        }

        return $html;
    }

    private static function currencyCode(): string
    {
        try {
            $currency = \App\Models\Currency::find(Settings::group('site')->get('site_default_currency'));

            if ($currency && !blank($currency->code)) {
                return strtoupper($currency->code);
            }
        } catch (\Throwable $e) {
            // Falls through to the env default below.
        }

        return strtoupper((string) env('CURRENCY', 'BDT')) ?: 'BDT';
    }

    /** The id from .env or settings - not from a pasted snippet. */
    public static function configuredId(): ?string
    {
        $id = trim((string) config('services.meta_pixel.id'));

        if ($id === '') {
            // A key the settings table may not have; the store returns null then.
            $id = trim((string) Settings::group('site')->get('site_meta_pixel_id'));
        }

        return preg_match(self::ID_PATTERN, $id) ? $id : null;
    }

    /**
     * Reads the id out of whatever the shop pasted into Analytics.
     *
     * Matches the `fbq('init', '123...')` line of Meta's own snippet, which is
     * the one part of it that has not changed in years. A GTM container or any
     * other tag manager simply will not match, and then the pixel is left
     * entirely to that tag manager.
     */
    private static function snippetId($analytics = null): ?string
    {
        $attributes = request()->attributes;
        if ($analytics === null && $attributes->has(self::SNIPPET_ATTRIBUTE)) {
            return $attributes->get(self::SNIPPET_ATTRIBUTE);
        }

        $analytics ??= Analytic::with('analyticSections')->where('status', Status::ACTIVE)->orderBy('id')->get();
        foreach ($analytics as $analytic) {
            foreach ($analytic->analyticSections ?? [] as $section) {
                if (preg_match(self::INIT_PATTERN, (string) $section->data, $matches)) {
                    $attributes->set(self::SNIPPET_ATTRIBUTE, $matches[2]);
                    return $matches[2];
                }
            }
        }

        $attributes->set(self::SNIPPET_ATTRIBUTE, null);
        return null;
    }
}
