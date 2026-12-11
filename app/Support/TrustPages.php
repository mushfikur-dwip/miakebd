<?php

namespace App\Support;

use App\Enums\Status;
use App\Models\Page;
use Dipokhalder\Settings\Facades\Settings;

/**
 * About us, Legal and Support: the pages a shopper, Google and the AI answer
 * engines read to decide whether a shop is real - who runs it, where it is,
 * how to reach it, what the terms are.
 *
 * On 2026-11-03 all three were live and empty (the title and the footer line,
 * 14-18 words each), while every shop ChatGPT, Perplexity and Google AI Mode
 * ranked above Suglow published exactly that; the engines said so in their
 * own words ("published authenticity policies", "available customer
 * information"). This writes the pages from the facts the rest of the site
 * already states - SiteSchema, Stores, CollectionSeo, ProductSeoContent - so
 * they cannot contradict the homepage, /stores or the product questions.
 *
 * fillBlank() touches a page only while its body is empty: Admin -> Pages
 * stays the owner's, and a page they have written is never overwritten.
 * Not stated, because not verified: trade licence number, importer company
 * name, opening hours. The owner adds those in Admin -> Pages when ready.
 */
class TrustPages
{
    public const SLUGS = ['about-us', 'legal', 'support'];

    /**
     * One page per policy, in the wording /page/legal, /page/support and the
     * product questions already publish (seo-ai-9).
     *
     * Asked "what is Suglow's return policy" or "is Suglow genuine", an answer
     * engine needs ONE short address stating that one policy; the lumped legal
     * page gave it terms, returns and privacy in a single body and it answered
     * from a forum instead. Published by `seo:trust-pages`, editable in
     * Admin -> Pages afterwards like every other page, and never overwritten
     * once a person has written one.
     *
     * @var array<string,string> slug => page title
     */
    public const GENERATED = [
        'return-policy'             => 'Return Policy',
        'delivery-charges-and-time' => 'Delivery Charges and Delivery Time',
        'authenticity-guarantee'    => 'Authenticity Guarantee',
    ];

    /**
     * Write the content into every trust page whose body is blank.
     *
     * @return list<string> the slugs written, in SLUGS order
     */
    public static function fillBlank(): array
    {
        $written = [];

        foreach (self::SLUGS as $slug) {
            $page = Page::query()->where('slug', $slug)->first();

            if (!$page || !self::isBlank((string) $page->description, (string) $page->title)) {
                continue;
            }

            $page->description = self::html($slug);
            $page->save();
            $written[] = $slug;
        }

        return $written;
    }

    /**
     * Nothing a reader would learn: no text once tags, entities and nbsp are
     * gone, or only the page's own title typed into the editor again. That
     * second case is what the live pages held on 2026-11-03 ("About us" as a
     * centred heading, "<p>Legal</p>", "<p>Support</p>"), and the first
     * migration rightly left it alone as content; it says nothing, though.
     */
    public static function isBlank(string $html, string $title = ''): bool
    {
        $text = self::words($html);

        return $text === '' || ($title !== '' && strcasecmp($text, self::words($title)) === 0);
    }

    /** The readable words of an HTML fragment, lower-cased and single-spaced. */
    private static function words(string $html): string
    {
        $text = html_entity_decode(preg_replace('/<[^>]*>/', ' ', $html), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', str_replace("\u{00A0}", ' ', $text))));
    }

    /**
     * Create every GENERATED policy page that does not exist yet, and fill the
     * ones whose body is blank. A page a person wrote is left exactly as it is.
     *
     * @return list<string> the slugs written, in GENERATED order
     */
    public static function publishGenerated(): array
    {
        $written = [];

        foreach (array_keys(self::GENERATED) as $slug) {
            $page = Page::query()->where('slug', $slug)->first();

            if ($page !== null) {
                if (self::isBlank((string) $page->description, (string) $page->title)) {
                    $page->description = self::html($slug);
                    $page->save();
                    $written[] = $slug;
                }

                continue;
            }

            $section = self::sectionId();

            if ($section === null) {
                continue;
            }

            Page::create([
                'title'           => self::GENERATED[$slug],
                'slug'            => $slug,
                'description'     => self::html($slug),
                'menu_section_id' => $section,
                'status'          => Status::ACTIVE,
            ]);
            $written[] = $slug;
        }

        return $written;
    }

    /**
     * Put the delivery charge the checkout really makes into the pages that
     * still state the old flat rate.
     *
     * The pages are stored text, written while one charge applied
     * everywhere ("The delivery charge is ৳130 nationwide."). The checkout
     * has charged by area since 2026-11-15, so that sentence is wrong for
     * Rangpur and Dhaka. Only that one phrase is replaced, wherever it still
     * stands: everything else on a page, including what the owner has
     * written in Admin -> Pages, is left exactly as it is.
     *
     * @return list<string> the slugs corrected
     */
    public static function refreshDeliveryCharge(): array
    {
        $charges = DeliveryCharges::phrase();
        $changed = [];

        foreach (array_merge(self::SLUGS, array_keys(self::GENERATED)) as $slug) {
            $page = Page::query()->where('slug', $slug)->first();

            if ($page === null) {
                continue;
            }

            $body  = (string) $page->description;
            $fixed = preg_replace('/(delivery charge is )৳[\d,]+ nationwide/iu', '${1}' . e($charges), $body);

            if (is_string($fixed) && $fixed !== $body) {
                $page->description = $fixed;
                $page->save();
                $changed[] = $slug;
            }
        }

        return $changed;
    }

    /**
     * Which footer group a new policy page joins: the one /page/legal is in,
     * so the three pages appear beside the terms in the footer and nowhere
     * unexpected. menu_section_id is a NOT NULL foreign key, so a shop with no
     * menu section at all gets no page rather than a failed insert.
     */
    private static function sectionId(): ?int
    {
        $section = Page::query()->whereIn('slug', ['legal', 'support', 'about-us'])
            ->orderByRaw("case slug when 'legal' then 1 when 'support' then 2 else 3 end")
            ->value('menu_section_id');

        return $section !== null ? (int) $section : \App\Models\MenuSection::query()->min('id');
    }

    /**
     * The policy pages that really are published, for the link row the
     * crawler HTML prints. Cached for the same 30 minutes the other
     * server-rendered SEO blocks are.
     *
     * @return array<int,array{title: string, url: string}>
     */
    public static function links(): array
    {
        try {
            return \Illuminate\Support\Facades\Cache::remember('trust-pages:links', now()->addMinutes(30), function (): array {
                $site = self::site();

                return Page::query()
                    ->whereIn('slug', array_keys(self::GENERATED))
                    ->where('status', Status::ACTIVE)
                    ->get(['title', 'slug'])
                    ->map(fn (Page $page) => [
                        'title' => trim((string) $page->title) ?: (self::GENERATED[$page->slug] ?? ''),
                        'url'   => $site . '/page/' . rawurlencode((string) $page->slug),
                    ])
                    ->values()
                    ->all();
            });
        } catch (\Throwable $e) {
            // The homepage prints this row: a settings or cache failure must
            // never take the landing page down with it.
            \Illuminate\Support\Facades\Log::warning('TrustPages::links failed: ' . $e->getMessage());

            return [];
        }
    }

    /** The page body, in the HTML the admin editor (Quill) produces, or null for a slug this does not cover. */
    public static function html(string $slug): ?string
    {
        return match ($slug) {
            'about-us'                  => self::about(),
            'legal'                     => self::legal(),
            'support'                   => self::support(),
            'return-policy'             => self::generated($slug, 'Suglow accepts returns on every order placed on suglow.com and in our two Rangpur stores. These are the terms, in full.'),
            'delivery-charges-and-time' => self::generated($slug, 'Suglow delivers anywhere in Bangladesh, with cash on delivery. These are the charges and the delivery times.'),
            'authenticity-guarantee'    => self::generated($slug, 'Every product Suglow sells is imported directly from the country it is made in, and sold by us. This is how you can check it yourself.'),
            default                     => null,
        };
    }

    /**
     * The questions and answers a policy page states, word for word the ones
     * it also publishes as FAQPage data - one list, so the text a reader sees
     * and the text Google is given cannot drift apart.
     *
     * Every sentence here is already published somewhere on the site (the
     * legal page's terms, the support page's answers, the product questions).
     * Nothing is invented: no delivery promise, no guarantee, no licence.
     *
     * @return array<int,array{question: string, answer: string}>
     */
    public static function faqs(string $slug): array
    {
        // Every CMS page render asks for this, so an ordinary page must not
        // pay for the settings read below.
        if (!array_key_exists($slug, self::GENERATED)) {
            return [];
        }

        $phone   = SiteSchema::PHONE_TEXT;
        $returns = ProductSeoContent::RETURN_DAYS;
        $charges = DeliveryCharges::phrase();
        $sources = CollectionSeo::SOURCES;

        return match ($slug) {
            'return-policy' => [
                [
                    'question' => 'Can I return a product to Suglow?',
                    'answer'   => "You can return a product within {$returns} days of delivery. Keep it unused and in its original packaging, together with the invoice.",
                ],
                [
                    'question' => 'Who pays for the return?',
                    'answer'   => "Returns are free. Call {$phone} and we arrange the pickup, or bring the product to either of our Rangpur stores. You can also request a return from your account on suglow.com, under your order.",
                ],
                [
                    'question' => 'When do I get my money back?',
                    'answer'   => 'Once the returned product reaches us and has been checked, we refund the product price.',
                ],
                [
                    'question' => 'What if the product arrived damaged or wrong?',
                    'answer'   => 'A product that arrived damaged, wrong, expired or not as described is always accepted.',
                ],
            ],
            'delivery-charges-and-time' => [
                [
                    'question' => 'How long does delivery take?',
                    'answer'   => 'Orders are dispatched within a day and delivered in 1 to 3 days anywhere in Bangladesh.',
                ],
                [
                    'question' => 'How much is the delivery charge?',
                    'answer'   => "The delivery charge is {$charges}. The charge for your own address is shown at checkout before you confirm the order.",
                ],
                [
                    'question' => 'Can I pay cash on delivery?',
                    'answer'   => 'Cash on delivery anywhere in Bangladesh: pay the courier in cash when your order arrives. Online payment is also offered at checkout.',
                ],
                [
                    'question' => 'Where does Suglow deliver?',
                    'answer'   => 'Anywhere in Bangladesh. Shoppers in Rangpur City can also buy in person at either of our two outlets.',
                ],
            ],
            'authenticity-guarantee' => [
                [
                    'question' => 'Are Suglow products genuine?',
                    'answer'   => "We import directly from {$sources} through our own warehouse in Kuala Lumpur, Malaysia, and sell the products ourselves online and in our two Rangpur stores.",
                ],
                [
                    'question' => 'How can I check a product myself?',
                    'answer'   => "Every item carries the manufacturer's batch code and expiry date. Check them when your order arrives, and compare the packaging with the brand's own photos if you wish.",
                ],
                [
                    'question' => 'What proof of purchase do I get?',
                    'answer'   => 'Every order comes with a Suglow invoice, so you always have proof of where and when you bought the product.',
                ],
                [
                    'question' => 'What if a product looks wrong?',
                    'answer'   => "Call {$phone} with the product name and batch code and we will check it for you. If a product arrives damaged, wrong, expired or not as described, return it within {$returns} days; returns are free.",
                ],
            ],
            default => [],
        };
    }

    /**
     * The questions whose answer the page really shows, so the markup can
     * never claim an answer a reader cannot find - which is exactly what
     * Google's FAQPage rules require. An owner who rewrites the page in
     * Admin -> Pages keeps the markup for the answers they kept.
     *
     * @return array<int,array{question: string, answer: string}>
     */
    public static function visibleFaqs(string $slug, string $html): array
    {
        $body = self::words($html);

        return array_values(array_filter(
            self::faqs($slug),
            fn (array $faq) => $body !== '' && str_contains($body, self::words($faq['answer']))
        ));
    }

    /** A generated policy page: the lead paragraph, then the questions it answers. */
    private static function generated(string $slug, string $intro): string
    {
        $site  = self::site();
        $lines = ['<p>' . $intro . '</p>'];

        foreach (self::faqs($slug) as $faq) {
            $lines[] = '<h2>' . e($faq['question']) . '</h2>';
            $lines[] = '<p>' . e($faq['answer']) . '</p>';
        }

        $lines[] = "<p>See also our <a href=\"{$site}/page/legal\">terms, returns and privacy</a>, the "
            . "<a href=\"{$site}/page/support\">support page</a> and "
            . "<a href=\"{$site}/stores\">our two stores in Rangpur</a>.</p>";

        return implode("\n", $lines);
    }

    private static function about(): string
    {
        $site    = self::site();
        $phone   = SiteSchema::PHONE_TEXT;
        $sources = CollectionSeo::SOURCES;
        $returns = ProductSeoContent::RETURN_DAYS;
        $charges = DeliveryCharges::phrase();
        $brands  = Stores::koreanBrandPhrase();

        $lines = [
            // The first words become the meta description, so the local facts lead.
            '<p>Suglow is an authentic cosmetics, skincare and personal care retailer in Bangladesh: two stores in Rangpur City, and delivery anywhere in the country from suglow.com.</p>',
            '<h2>Who we are</h2>',
            '<p>We sell online at suglow.com with cash on delivery across Bangladesh, and in person at our two outlets in Rangpur City.</p>',
            "<p>Every product we sell is imported directly from {$sources} through our own warehouse in Kuala Lumpur, Malaysia. Buying at the source, not from middlemen, is how we keep products genuine and prices fair.</p>",
            '<p>Our catalogue covers ' . e(SiteSchema::productCountPhrase()) . ' across skincare, makeup, hair care, fragrance, sunscreen, baby care and personal care'
                . ($brands !== '' ? ', with Korean skincare' . e($brands) : '') . '. Every product page shows the current price, the brand, the country it is made in and whether it is in stock.</p>',
            '<h2>Our stores in Rangpur</h2>',
            '<ul>',
        ];

        foreach (Stores::all() as $store) {
            $lines[] = '<li><strong>' . e($store['short']) . ' outlet</strong>: ' . e($store['street']) . ', Rangpur City. <a href="' . e($store['maps_url']) . '">Open in Google Maps</a></li>';
        }

        $lines[] = '</ul>';
        $lines[] = "<p>Both stores carry the same products as the website. Directions, the phone number and the Korean brands in stock are on our <a href=\"{$site}/stores\">store page</a>. Shoppers elsewhere in Bangladesh get the same products delivered in 1 to 3 days with cash on delivery; the delivery charge is {$charges}.</p>";
        $lines[] = '<h2>How we keep products authentic</h2>';
        $lines[] = '<ul>';
        $lines[] = '<li>We import directly from the countries where the products are made, through our own warehouse in Kuala Lumpur, and sell them ourselves online and in our stores.</li>';
        $lines[] = '<li>Every item carries the manufacturer\'s batch code and expiry date. Check them when your order arrives, and compare the packaging with the brand\'s own photos if you wish.</li>';
        $lines[] = '<li>Every order comes with a Suglow invoice, so you always have proof of where and when you bought the product.</li>';
        $lines[] = "<li>If a product arrives damaged, wrong, expired or not as described, return it within {$returns} days; returns are free. See our <a href=\"{$site}/page/legal\">terms, returns and privacy</a>.</li>";
        $lines[] = "<li>Unsure about an item? Call {$phone} with the product name and batch code and we will check it for you.</li>";
        $lines[] = '</ul>';
        $lines[] = '<h2>How to reach us</h2>';
        $lines[] = "<p>Call {$phone}, 24 hours a day, in Bengali or English. " . self::emailSentence() . "More ways to reach us, and answers to common questions, are on the <a href=\"{$site}/page/support\">support page</a>.</p>";
        $lines[] = '<h2>আমাদের সম্পর্কে</h2>';
        $lines[] = '<p>Suglow বাংলাদেশের একটি অথেনটিক কসমেটিকস ও স্কিনকেয়ার শপ। আমরা দক্ষিণ কোরিয়া, জাপান, মালয়েশিয়া, থাইল্যান্ড ও ইন্দোনেশিয়া থেকে সরাসরি পণ্য আমদানি করি, মালয়েশিয়ার কুয়ালালামপুরে আমাদের নিজস্ব ওয়্যারহাউসের মাধ্যমে। সারা বাংলাদেশে ক্যাশ অন ডেলিভারিতে ১ থেকে ৩ দিনে ডেলিভারি দিই।</p>';
        $lines[] = "<p>রংপুরে আমাদের দুটি আউটলেট: শপ নং ৫২, লেভেল ১, RAMC শপিং কমপ্লেক্স, রংপুর সিটি; এবং প্রাইম মেডিকেল কলেজ গেট, বদরগঞ্জ রোড, রংপুর সিটি। যেকোনো প্রশ্নে কল করুন {$phone}, ২৪ ঘণ্টা, বাংলা ও ইংরেজিতে।</p>";

        return implode("\n", $lines);
    }

    private static function legal(): string
    {
        $site    = self::site();
        $phone   = SiteSchema::PHONE_TEXT;
        $returns = ProductSeoContent::RETURN_DAYS;
        $charges = DeliveryCharges::phrase();
        $stores  = Stores::all();
        $ramc    = $stores['ramc'] ?? reset($stores);
        $email   = self::email();

        $lines = [
            '<h2>Terms of sale</h2>',
            '<p>These terms apply to every order placed on suglow.com and to purchases in our Rangpur stores. By placing an order you agree to them.</p>',
            '<ul>',
            '<li><strong>Prices</strong> are in Bangladeshi Taka (BDT). The price shown at checkout is the price you pay, plus the delivery charge shown there.</li>',
            '<li><strong>Orders.</strong> We may call to confirm an order before it is dispatched. If we cannot fulfil an order, for example because an item has sold out, we cancel it and tell you; nothing is charged for a cancelled order.</li>',
            '<li><strong>Payment.</strong> Cash on delivery anywhere in Bangladesh, or online payment where offered at checkout.</li>',
            "<li><strong>Delivery.</strong> Orders are dispatched within a day and delivered in 1 to 3 days anywhere in Bangladesh. The delivery charge is {$charges}.</li>",
            '<li><strong>Products.</strong> We describe products as the manufacturer does. Skincare results differ from person to person: patch-test a new product and stop using it if irritation occurs.</li>',
            '</ul>',
            '<h2>Returns and refunds</h2>',
            '<ul>',
            "<li>You can return a product within {$returns} days of delivery. Keep it unused and in its original packaging, together with the invoice.</li>",
            "<li>Returns are free. Call {$phone} and we arrange the pickup, or bring the product to either of our Rangpur stores. You can also request a return from your account on suglow.com, under your order.</li>",
            '<li>Once the returned product reaches us and has been checked, we refund the product price. A product that arrived damaged, wrong, expired or not as described is always accepted.</li>',
            '</ul>',
            '<h2>Privacy</h2>',
            '<ul>',
            '<li><strong>What we collect.</strong> Your name, phone number and delivery address, so that we can deliver your order; your email address if you give it; and a one-time code sent by SMS to verify your phone number when you sign in.</li>',
            '<li><strong>How we use it.</strong> To process and deliver your orders, to answer your questions, and to tell you about offers if you have agreed to that. We do not sell your personal information.</li>',
            '<li><strong>Cookies and measurement.</strong> suglow.com uses cookies to keep your cart and your sign-in, and advertising measurement tools such as the Meta Pixel and the TikTok Pixel to understand which of our advertisements lead to orders.</li>',
            "<li><strong>Your choices.</strong> Call {$phone}" . ($email !== '' ? ' or write to ' . e($email) : '') . ' to correct or delete the personal information we hold about you.</li>',
            '</ul>',
            '<h2>Who you are dealing with</h2>',
            '<p>Suglow, ' . e($ramc['street']) . ', Rangpur City, Bangladesh. Phone ' . $phone . ($email !== '' ? ', email ' . e($email) : '') . ". Our stores are listed with maps on the <a href=\"{$site}/stores\">store page</a>.</p>",
        ];

        return implode("\n", $lines);
    }

    private static function support(): string
    {
        $site    = self::site();
        $phone   = SiteSchema::PHONE_TEXT;
        $returns = ProductSeoContent::RETURN_DAYS;
        $charges = DeliveryCharges::phrase();
        $email   = self::email();

        $lines = [
            '<h2>Contact us</h2>',
            '<ul>',
            "<li><strong>Phone:</strong> {$phone}, 24 hours a day, 7 days a week, in Bengali or English.</li>",
        ];

        if ($email !== '') {
            $lines[] = '<li><strong>Email:</strong> ' . e($email) . '</li>';
        }

        $lines[] = "<li><strong>In person:</strong> either of our two stores in Rangpur City; addresses and maps are on the <a href=\"{$site}/stores\">store page</a>.</li>";

        foreach (SocialProfiles::all() as $url) {
            $lines[] = '<li><strong>' . e(self::network($url)) . ':</strong> <a href="' . e($url) . '">' . e($url) . '</a></li>';
        }

        $lines[] = '</ul>';
        $lines[] = '<h2>Orders and delivery</h2>';
        $lines[] = '<ul>';
        $lines[] = "<li>We deliver anywhere in Bangladesh in 1 to 3 days. The delivery charge is {$charges}.</li>";
        $lines[] = '<li>Cash on delivery: pay the courier in cash when your order arrives. Online payment is also offered at checkout.</li>';
        $lines[] = "<li>To check an order, sign in to your account on suglow.com and open your orders, or call {$phone} with your order number.</li>";
        $lines[] = "<li>To change or cancel an order, call {$phone} before it is dispatched.</li>";
        $lines[] = '</ul>';
        $lines[] = '<h2>Returns</h2>';
        $lines[] = "<p>You can return a product within {$returns} days of delivery, free of charge: call {$phone} or request the return from your account under the order. The full terms are on the <a href=\"{$site}/page/legal\">legal page</a>.</p>";
        $lines[] = '<h2>Is this product genuine?</h2>';
        $lines[] = "<p>Every product carries the manufacturer's batch code and expiry date, and every order comes with a Suglow invoice. If anything about a product looks wrong, call {$phone} with the product name and batch code and we will check it for you. How we source our products is explained on the <a href=\"{$site}/page/about-us\">about page</a>.</p>";

        return implode("\n", $lines);
    }

    /** "Email info@example.com. " when the admin panel has a valid company email, else "". */
    private static function emailSentence(): string
    {
        $email = self::email();

        return $email === '' ? '' : 'Email ' . e($email) . '. ';
    }

    /** The company email from Admin -> Settings -> Company, when it is one. */
    private static function email(): string
    {
        try {
            $email = trim((string) Settings::group('company')->get('company_email'));
        } catch (\Throwable $e) {
            return '';
        }

        return filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : '';
    }

    /** "Facebook", "Instagram", ... from a profile address, for the contact list. */
    private static function network(string $url): string
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        foreach (['facebook' => 'Facebook', 'instagram' => 'Instagram', 'youtube' => 'YouTube', 'tiktok' => 'TikTok', 'twitter' => 'X', 'x.com' => 'X'] as $needle => $name) {
            if (str_contains($host, $needle)) {
                return $name;
            }
        }

        return $host;
    }

    private static function site(): string
    {
        return rtrim((string) config('app.url'), '/');
    }
}
