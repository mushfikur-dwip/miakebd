<?php

namespace App\Http\Controllers\Frontend;

use App\Http\Controllers\Controller;
use App\Support\StoresPage;
use Illuminate\Http\JsonResponse;

/**
 * GET /api/frontend/stores - the Rangpur store page for the app's /stores
 * screen: the same array the server renders into the crawler block and the
 * FAQPage markup (App\Support\StoresPage), with site-relative paths so the
 * app routes to brands and categories without a reload.
 */
class StoresController extends Controller
{
    public function index(): JsonResponse
    {
        $page    = StoresPage::build();
        $siteUrl = rtrim((string) config('app.url'), '/');
        $path    = fn (?string $url) => $url === null ? null : (str_starts_with($url, $siteUrl) ? substr($url, strlen($siteUrl)) : $url);

        return response()->json(['data' => [
            'title'          => $page['title'],
            'description'    => $page['description'],
            'heading'        => $page['heading'],
            'crumb'          => $page['crumb'],
            'intro'          => $page['intro'],
            'stores'         => $page['stores'],
            'brands_heading' => $page['brands_heading'],
            'brands'         => array_values(array_map(fn (array $brand) => [
                'name'  => $brand['name'],
                'path'  => $path($brand['url']),
                'count' => (int) $brand['count'],
            ], $page['brands'])),
            'korean_path'    => $path($page['korean_url']),
            'japanese_heading' => $page['japanese_heading'],
            'japanese_brands'  => array_values(array_map(fn (array $brand) => [
                'name'  => $brand['name'],
                'path'  => $path($brand['url']),
                'count' => (int) $brand['count'],
            ], $page['japanese_brands'])),
            'japanese_path'    => $path($page['japanese_url']),
            'categories'     => array_values(array_map(fn (array $category) => [
                'name' => $category['name'],
                'path' => $path($category['url']),
            ], $page['categories'])),
            'faqs'           => $page['faqs'],
            'bangla'         => $page['bangla'],
        ]]);
    }
}
