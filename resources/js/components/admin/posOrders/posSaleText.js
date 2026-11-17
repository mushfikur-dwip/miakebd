import i18n from "../../../i18n";

/**
 * Wording for putting a POS sale right - Reverse and Change payment method -
 * and for the history of its receipt link, in English and Bangla. Kept beside
 * the POS order pages rather than in languages/*.json, which ship with the
 * storefront.
 */
const text = {
    en: {
        reverse_sale: "Reverse sale",
        change_method: "Change payment method",
        reversed: "Reversed",
        reversed_banner: "This sale was reversed. Its money, its stock and every report have been taken back; it stays here as a record.",
        reverse_help: "The whole sale is taken back everywhere: the money leaves the drawer (or the day's card / MFS sales), the items go back into this branch's stock, and the sale leaves every report. It cannot be undone - a real sale reversed by mistake is rung up again.",
        method_help: "For a sale that was paid differently from what was chosen at the till. Its money moves to the right place; the sale itself stays as it is.",
        paid_now: "Paid now by",
        new_method: "Paid by",
        reason: "Reason",
        reason_placeholder: "Why is this being done?",
        branch_pin: "Branch PIN",
        method_pin: "Payment-method PIN",
        cancel: "Cancel",
        reversed_ok: "Sale reversed.",
        method_ok: "Payment method changed.",
        history: "Changes to this sale",
        history_reverse: "Reversed",
        history_method: "Payment method changed",
        by: "By",
        locked_note: "Both need a PIN. Every change is recorded with your name and sent to the owner.",
        split_incomplete: "Type the parts so they add up to the sale's total.",
        // The private receipt link in the customer's SMS (posReceiptLink.js).
        receipt_title: "Receipt link (SMS)",
        receipt_state_open: "Open",
        receipt_state_destroyed: "Destroyed",
        receipt_state_failed: "SMS not sent",
        receipt_sent: "SMS sent {at} to {phone}",
        receipt_not_sent: "The SMS could not be sent, so the link was destroyed at once.",
        receipt_refused: "The SMS company's answer: {answer}",
        receipt_opens_until: "Opens until {at}, then destroys itself",
        receipt_closed: "Destroyed {at}; it can never be opened again",
        receipt_opened: "Opened {n} time(s), last {at}",
        receipt_not_opened_yet: "Not opened yet",
        receipt_never_opened: "Never opened",
        receipt_note: "The customer's link shows this sale only and opens for 3 days. The link itself is kept nowhere, not even here; this record and the sale stay.",
        receipt_link_hint: "the customer's private receipt page with every product and quantity; it destroys itself after 3 days",
    },
    bn: {
        reverse_sale: "বিক্রি রিভার্স",
        change_method: "পেমেন্ট মেথড বদল",
        reversed: "রিভার্স করা",
        reversed_banner: "এই বিক্রি রিভার্স করা হয়েছে। এর টাকা, স্টক ও সব রিপোর্ট থেকে ফেরত নেওয়া হয়েছে; রেকর্ড হিসেবে এখানে থাকবে।",
        reverse_help: "পুরো বিক্রি সব জায়গা থেকে ফেরত যাবে: টাকা ড্রয়ার থেকে (বা দিনের কার্ড / MFS বিক্রি থেকে) বাদ যাবে, পণ্য এই শাখার স্টকে ফিরবে, আর বিক্রিটি সব রিপোর্ট থেকে বাদ যাবে। এটা আর ফেরানো যায় না - ভুল করে রিভার্স হলে বিক্রিটি আবার করুন।",
        method_help: "যে বিক্রির টাকা টিলে বাছাই করা মেথডের বদলে অন্যভাবে দেওয়া হয়েছে তার জন্য। টাকা সঠিক জায়গায় সরে যাবে; বিক্রি যেমন ছিল তেমনই থাকবে।",
        paid_now: "এখন পরিশোধ দেখাচ্ছে",
        new_method: "আসলে পরিশোধ",
        reason: "কারণ",
        reason_placeholder: "কেন করা হচ্ছে?",
        branch_pin: "শাখার পিন",
        method_pin: "পেমেন্ট মেথড পিন",
        cancel: "বাতিল",
        reversed_ok: "বিক্রি রিভার্স হয়েছে।",
        method_ok: "পেমেন্ট মেথড বদলানো হয়েছে।",
        history: "এই বিক্রিতে করা পরিবর্তন",
        history_reverse: "রিভার্স",
        history_method: "পেমেন্ট মেথড বদল",
        by: "করেছেন",
        locked_note: "দুটোতেই পিন লাগে। প্রতিটি পরিবর্তন আপনার নামে রেকর্ড হয় আর মালিকের কাছে যায়।",
        split_incomplete: "অংশগুলো এমনভাবে লিখুন যেন মোট বিক্রির সমান হয়।",
        receipt_title: "রিসিট লিংক (SMS)",
        receipt_state_open: "চালু",
        receipt_state_destroyed: "মুছে গেছে",
        receipt_state_failed: "SMS যায়নি",
        receipt_sent: "SMS গেছে {at}, নম্বর {phone}",
        receipt_not_sent: "SMS পাঠানো যায়নি, তাই লিংকটি সাথে সাথেই মুছে ফেলা হয়েছে।",
        receipt_refused: "SMS কোম্পানির উত্তর: {answer}",
        receipt_opens_until: "{at} পর্যন্ত খুলবে, তারপর নিজে থেকেই মুছে যাবে",
        receipt_closed: "মুছে গেছে {at}; আর কখনো খুলবে না",
        receipt_opened: "{n} বার খোলা হয়েছে, শেষবার {at}",
        receipt_not_opened_yet: "এখনো খোলা হয়নি",
        receipt_never_opened: "কখনো খোলা হয়নি",
        receipt_note: "কাস্টমারের লিংকে শুধু এই বিক্রিটিই দেখা যায় এবং ৩ দিন খোলা থাকে। লিংকটি কোথাও রাখা হয় না, এখানেও না; এই রেকর্ড আর বিক্রিটি থেকে যায়।",
        receipt_link_hint: "কাস্টমারের নিজস্ব রিসিট পেজ, সব পণ্য ও পরিমাণসহ; ৩ দিন পর নিজে থেকেই মুছে যায়",
    },
};

export function tr(key, params = {}) {
    const locale = i18n.global.locale.value;
    let value = (text[locale] && text[locale][key]) || text.en[key] || key;

    Object.keys(params).forEach((name) => {
        value = value.replace("{" + name + "}", params[name]);
    });

    return value;
}
