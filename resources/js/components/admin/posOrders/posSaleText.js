import i18n from "../../../i18n";

/**
 * Wording for putting a POS sale right - Reverse and Change payment method -
 * for the history of its receipt link, and for the e-receipt choice in the
 * till's payment box, in English and Bangla. Kept beside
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
        receipt_state_locked: "Locked",
        receipt_refused: "Reason: {answer}",
        receipt_opens_until: "Opens until {at}, then destroys itself",
        receipt_closed: "Destroyed {at}; it can never be opened again",
        receipt_locked: "Locked {at} after {n} wrong numbers; it can never be opened again",
        receipt_wrong_tries: "Wrong number typed {n} time(s)",
        receipt_opened: "Opened {n} time(s), last {at}",
        receipt_not_opened_yet: "Not opened yet",
        receipt_never_opened: "Never opened",
        receipt_note: "The customer's link shows this sale only, opens for 3 days and first asks for the last 4 digits of the mobile number the SMS went to; 5 wrong tries lock it for good. The link itself is kept nowhere, not even here; this record and the sale stay.",
        receipt_link_hint: "the customer's private receipt page with every product and quantity; it opens with the last 4 digits of their mobile number and destroys itself after 3 days",
        // The receipt choice in the till's payment box, and what became of
        // the e-receipt, on the receipt on screen (pos/posEReceipt.js).
        receipt_e: "E-receipt (SMS)",
        receipt_e_needs_customer: "needs a saved customer with a mobile number",
        receipt_e_goes_to: "bill by SMS to {phone} ({name})",
        confirm_send_e_receipt: "Confirm & Send E-receipt",
        e_receipt_sending: "Sending the e-receipt to {phone}...",
        e_receipt_sent: "E-receipt sent to {phone}",
        e_receipt_sent_detail: "The customer opens the bill with the last 4 digits of this number.",
        e_receipt_failed: "E-receipt NOT sent to {phone}",
        e_receipt_print_instead: "Print the receipt for the customer instead.",
        e_receipt_unknown: "E-receipt not confirmed yet",
        e_receipt_unknown_detail: "Open this sale under POS Orders to see whether the SMS went. The receipt can still be printed.",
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
        receipt_state_locked: "লক হয়ে গেছে",
        receipt_refused: "কারণ: {answer}",
        receipt_opens_until: "{at} পর্যন্ত খুলবে, তারপর নিজে থেকেই মুছে যাবে",
        receipt_closed: "মুছে গেছে {at}; আর কখনো খুলবে না",
        receipt_locked: "লক হয়েছে {at}, {n} বার ভুল নম্বর দেওয়ায়; আর কখনো খুলবে না",
        receipt_wrong_tries: "{n} বার ভুল নম্বর দেওয়া হয়েছে",
        receipt_opened: "{n} বার খোলা হয়েছে, শেষবার {at}",
        receipt_not_opened_yet: "এখনো খোলা হয়নি",
        receipt_never_opened: "কখনো খোলা হয়নি",
        receipt_note: "কাস্টমারের লিংকে শুধু এই বিক্রিটিই দেখা যায়, ৩ দিন খোলা থাকে, আর খোলার আগে যে নম্বরে SMS গেছে তার শেষ ৪ সংখ্যা চায়; ৫ বার ভুল দিলে চিরতরে লক হয়ে যায়। লিংকটি কোথাও রাখা হয় না, এখানেও না; এই রেকর্ড আর বিক্রিটি থেকে যায়।",
        receipt_link_hint: "কাস্টমারের নিজস্ব রিসিট পেজ, সব পণ্য ও পরিমাণসহ; মোবাইল নম্বরের শেষ ৪ সংখ্যা দিয়ে খোলে, ৩ দিন পর নিজে থেকেই মুছে যায়",
        receipt_e: "ই-রিসিট (SMS)",
        receipt_e_needs_customer: "মোবাইল নম্বরসহ সেভ করা কাস্টমার লাগবে",
        receipt_e_goes_to: "বিল SMS-এ যাবে {phone} নম্বরে ({name})",
        confirm_send_e_receipt: "কনফার্ম ও ই-রিসিট পাঠান",
        e_receipt_sending: "{phone} নম্বরে ই-রিসিট পাঠানো হচ্ছে...",
        e_receipt_sent: "ই-রিসিট গেছে {phone} নম্বরে",
        e_receipt_sent_detail: "কাস্টমার এই নম্বরের শেষ ৪ সংখ্যা দিয়ে বিলটি খুলবেন।",
        e_receipt_failed: "{phone} নম্বরে ই-রিসিট যায়নি",
        e_receipt_print_instead: "কাস্টমারকে রিসিট প্রিন্ট করে দিন।",
        e_receipt_unknown: "ই-রিসিট এখনো নিশ্চিত হয়নি",
        e_receipt_unknown_detail: "SMS গেছে কিনা দেখতে POS Orders-এ এই বিক্রিটি খুলুন। রিসিট প্রিন্টও করা যাবে।",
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
