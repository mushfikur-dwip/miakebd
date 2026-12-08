<?php

namespace App\Support;

/**
 * The product page's Shipping & Return tab, in Bangla, for every product that
 * has no text of its own.
 *
 * Every product's shipping_and_return column was empty, so customers opened
 * the tab and saw nothing (2026-10-24, owner: "shipping and return details in
 * bangla for every product same"). A product whose admin field is written
 * keeps its own text; this is only the shop-wide default.
 *
 * The facts follow the policy drafts in docs/pages (shipping-and-delivery /
 * return-and-refund) with the owner's corrections of 2026-10-24: COD
 * everywhere, charges Rangpur ৳50 / Dhaka ৳95 / elsewhere ৳120, delivery
 * within 48 hours of confirmation, problems reported within 3 days WITH an
 * unboxing video (mandatory), helpline 01709786330. If the owner changes a
 * charge in Admin → Settings → Order Areas, this text and those pages must
 * follow.
 */
class ShippingReturnText
{
    public const HTML = <<<'HTML'
<p><strong>ডেলিভারি</strong></p>
<ul>
<li>সারা বাংলাদেশে হোম ডেলিভারি, ক্যাশ অন ডেলিভারিতে — পণ্য হাতে পেয়ে রাইডারকে টাকা দিন।</li>
<li>ডেলিভারি চার্জ: রংপুর ৳৫০, ঢাকা ৳৯৫, অন্যান্য জেলা ৳১২০। অর্ডার কনফার্ম করার আগে চেকআউটেই আপনার ঠিকানার সঠিক চার্জ দেখে নিতে পারবেন।</li>
<li>অর্ডার কনফার্মের পর ৪৮ ঘণ্টার মধ্যে ডেলিভারি পাবেন; দুর্গম এলাকা, ঈদের ছুটি বা খারাপ আবহাওয়ায় কিছুটা বেশি সময় লাগতে পারে।</li>
<li>ডেলিভারির সময় রাইডার ফোন করতে পারে, তাই ফোনটি খোলা রাখুন।</li>
</ul>
<p><strong>রিটার্ন ও রিফান্ড</strong></p>
<ul>
<li>পার্সেল খোলার সময় <strong>আনবক্সিং ভিডিও করা বাধ্যতামূলক</strong> — ভাঙা, লিক করা, ভুল, মেয়াদোত্তীর্ণ বা পার্সেলে না থাকা পণ্যের দাবি ভিডিও ছাড়া গ্রহণ করা যায় না। সমস্যা পেলে ভিডিও ও ছবিসহ ডেলিভারির ৩ দিনের মধ্যে জানান — বিনা খরচে বদলে দেব অথবা টাকা ফেরত দেব।</li>
<li>স্বাস্থ্যবিধির কারণে সিল খোলা বা ব্যবহার করা পণ্য, কিংবা মত বদলে ফেলার রিটার্ন নেওয়া সম্ভব নয়। ব্যবহারের আগে লেবেল পড়ুন ও প্যাচ টেস্ট করে নিন।</li>
<li>রিটার্ন করতে: My Account → Order History থেকে ডেলিভারি হওয়া অর্ডারে Return Request দিন (ছবিসহ), অথবা অর্ডার নম্বর, ভিডিও ও ছবিসহ কল করুন <a href="tel:+8801709786330">01709786330</a> নম্বরে।</li>
</ul>
HTML;

    /**
     * The text the storefront shows: the product's own, when the admin really
     * wrote some (a cleared editor leaves markup like <p><br></p> behind,
     * which is not text), otherwise the shop-wide default above.
     */
    public static function forProduct(?string $own): string
    {
        return trim(strip_tags((string) $own)) !== '' ? (string) $own : self::HTML;
    }
}
