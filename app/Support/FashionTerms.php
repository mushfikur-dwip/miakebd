<?php

namespace App\Support;

/**
 * The other names shoppers type for a fashion category.
 *
 * People in Bangladesh search the same thing three ways - "saree price in
 * bangladesh", "sharee dam", "শাড়ি" - and a category page that says only
 * the name the owner typed matches one of them. When a category's name holds
 * one of the words below, its page adds the other names in one sentence and
 * its keyword list gains the phrases people actually search.
 *
 * A category the list does not know simply gets neither: the owner can name
 * a category anything, and nothing here is required for a page to work.
 */
class FashionTerms
{
    /**
     * [words that mark the entry in a name, other names for it, search phrases].
     *
     * The words are matched lower-case at the START of a word ("ring" does
     * not match "earring", "men" does not match "women"), and a match is
     * taken out of the name before the next entry is tried - so the order
     * matters: "key ring" before "ring", "t-shirt" before "shirt", "money
     * bag" before "bag".
     */
    private const TERMS = [
        [['t-shirt', 'tshirt', 't shirt', 'tee'], ['tee', 'টি-শার্ট'], ['t-shirt price in bangladesh', 'mens t-shirt bd']],
        [['shirt'], ['শার্ট'], ['shirt price in bangladesh', 'formal shirt bd', 'casual shirt bangladesh']],
        [['saree', 'sari', 'sharee', 'shari'], ['sari', 'sharee', 'শাড়ি'], ['saree price in bangladesh', 'cotton saree bd', 'silk saree bangladesh']],
        [['three piece', 'three-piece', '3 piece', '3-piece', '3piece', 'salwar', 'shalwar', 'kameez'], ['salwar kameez', '3 piece', 'থ্রি পিস'], ['three piece price in bangladesh', 'unstitched three piece bd', 'salwar kameez bangladesh']],
        [['kurti', 'tunic'], ['kurtis', 'tunic', 'কুর্তি'], ['kurti price in bangladesh', 'kurti bd']],
        [['panjabi', 'punjabi', 'kurta'], ['punjabi', 'kurta', 'পাঞ্জাবি'], ['panjabi price in bangladesh', 'eid panjabi bd', 'mens panjabi bangladesh']],
        [['hijab', 'scarf', 'scarves', 'orna', 'dupatta'], ['scarf', 'orna', 'হিজাব', 'ওড়না'], ['hijab price in bangladesh', 'orna bd']],
        [['borka', 'burqa', 'burka', 'abaya'], ['burqa', 'abaya', 'বোরকা'], ['borka price in bangladesh', 'abaya bd']],
        [['dress', 'gown', 'frock', 'lehenga'], ['gown', 'frock', 'ড্রেস'], ['dress price in bangladesh', 'party dress bd']],
        [['pant', 'jeans', 'trouser', 'jogger', 'chino', 'palazzo', 'legging'], ['trousers', 'jeans', 'প্যান্ট'], ['pant price in bangladesh', 'jeans pant bd']],
        [['lungi'], ['লুঙ্গি'], ['lungi price in bangladesh']],
        [['jewel', 'ornament', 'gohona'], ['jewelry', 'ornaments', 'gohona', 'গহনা'], ['jewellery price in bangladesh', 'imitation jewellery bd', 'ladies ornaments bangladesh']],
        [['churi', 'bangle', 'bracelet'], ['bangles', 'churi', 'চুড়ি'], ['churi price in bangladesh', 'bangles bd', 'reshmi churi']],
        [['earring', 'ear ring', 'jhumka'], ['jhumka', 'ear rings', 'কানের দুল', 'ঝুমকা'], ['earrings price in bangladesh', 'jhumka bd']],
        [['key ring', 'keyring', 'key chain', 'keychain'], ['keychain', 'চাবির রিং'], ['key ring price in bangladesh']],
        [['ring', 'angti'], ['finger ring', 'আংটি'], ['ring price in bangladesh', 'finger ring bd']],
        [['necklace', 'mala', 'locket', 'pendant'], ['mala', 'locket', 'নেকলেস', 'মালা'], ['necklace price in bangladesh', 'locket bd']],
        [['anklet', 'payel', 'nupur'], ['payel', 'nupur', 'পায়েল', 'নূপুর'], ['payel price in bangladesh']],
        [['nose pin', 'nosepin', 'nakful'], ['nakful', 'নাকফুল'], ['nose pin price in bangladesh']],
        [['wallet', 'money bag', 'moneybag'], ['money bag', 'মানিব্যাগ', 'ওয়ালেট'], ['wallet price in bangladesh', 'mens wallet bd']],
        [['bag', 'purse', 'handbag', 'clutch', 'backpack', 'vanity'], ['handbag', 'purse', 'vanity bag', 'ব্যাগ'], ['ladies bag price in bangladesh', 'vanity bag bd', 'purse price in bangladesh']],
        [['shoe', 'sandal', 'footwear', 'sneaker', 'slipper', 'heel', 'loafer'], ['footwear', 'sandals', 'জুতা', 'স্যান্ডেল'], ['shoes price in bangladesh', 'ladies sandal bd', 'mens shoes bangladesh']],
        [['watch'], ['wrist watch', 'ঘড়ি'], ['watch price in bangladesh', 'mens watch bd', 'ladies watch bangladesh']],
        [['belt'], ['বেল্ট'], ['belt price in bangladesh']],
        [['sunglass', 'sun glass', 'eyewear'], ['shades', 'সানগ্লাস'], ['sunglass price in bangladesh']],
        [['cap', 'hat', 'tupi'], ['tupi', 'টুপি'], ['cap price in bangladesh']],
        [['hair clip', 'hair band', 'hair accessor', 'claw clip', 'scrunch', 'clip', 'kakra'], ['hair clips', 'claw clip', 'kakra', 'hair band', 'চুলের ক্লিপ'], ['hair clip price in bangladesh', 'claw clip bd', 'hair band bangladesh']],
        [['innerwear', 'inner wear', 'undergarment', 'underwear', 'lingerie'], ['undergarments', 'অন্তর্বাস'], ['undergarments price in bangladesh']],
        [['nightwear', 'night dress', 'nighty', 'maxi'], ['nighty', 'maxi', 'নাইটি'], ['nighty price in bangladesh']],
        [['sweater', 'hoodie', 'jacket', 'shawl', 'winter', 'blazer', 'cardigan'], ['winter wear', 'শীতের পোশাক'], ['winter collection bangladesh', 'hoodie price in bangladesh', 'jacket price in bd']],
        [['women', 'woman', 'ladies', 'girl'], ['ladies fashion', 'মেয়েদের ফ্যাশন'], ['womens fashion bangladesh', 'ladies fashion bd', 'online shopping for women bd']],
        [['men', 'gents', 'boy'], ['gents fashion', 'ছেলেদের ফ্যাশন'], ['mens fashion bangladesh', 'gents fashion bd', 'online shopping for men bd']],
        [['kid', 'child', 'baby'], ['kids wear', 'বাচ্চাদের পোশাক'], ['kids fashion bangladesh', 'baby dress bd']],
    ];

    /** How many other names one sentence carries before it stops reading like one. */
    private const MAX_SYNONYMS = 6;

    /**
     * @return array{synonyms: string[], keywords: string[]}
     */
    public static function for(?string $name): array
    {
        $haystack = ' ' . mb_strtolower(trim((string) $name)) . ' ';
        $original = $haystack;
        $synonyms = [];
        $keywords = [];

        foreach (self::TERMS as [$needles, $others, $phrases]) {
            foreach ($needles as $needle) {
                if (!preg_match('/(?<![\p{L}\p{N}])' . preg_quote($needle, '/') . '/u', $haystack)) {
                    continue;
                }

                // Taken out, so a longer name's tail ("key ring" -> "ring")
                // is not read again as a different thing.
                $haystack = str_replace($needle, ' ', $haystack);

                foreach ($others as $other) {
                    // Not a name the category already carries.
                    if (!str_contains($original, mb_strtolower($other))) {
                        $synonyms[] = $other;
                    }
                }
                $keywords = array_merge($keywords, $phrases);

                break;
            }
        }

        return [
            'synonyms' => array_slice(array_values(array_unique($synonyms)), 0, self::MAX_SYNONYMS),
            'keywords' => array_values(array_unique($keywords)),
        ];
    }
}
