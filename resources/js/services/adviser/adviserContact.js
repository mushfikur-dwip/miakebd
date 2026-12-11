import phoneService from "../phoneService.js";

/**
 * "Talk to a person" in the mascot's panel (2026-12-05): the shop's WhatsApp
 * and phone, by the rules OrderHelpComponent.vue uses for the same two
 * buttons. Unlike that box, the WhatsApp message here is one fixed line: it
 * never carries the address of the page the shopper is on.
 */
const FALLBACK_PHONE = "01709786330";
const FALLBACK_CALLING_CODE = "880";

// Admins type numbers with spaces, dashes and brackets, none of which
// belong in a tel: or wa.me target.
const digitsOf = (value) => String(value ?? "").replace(/\D/g, "");

/**
 * whatsapp  the full international number, no plus and no trunk zero
 *           (01709786330 has to arrive as 8801709786330); a number saved
 *           with its country code already in front is left alone
 * call      the dialer link, international so it also works from abroad
 * display   the number as people here read it: 01709786330
 */
export function contactNumbers(setting) {
    const phone = digitsOf(setting?.company_phone) || FALLBACK_PHONE;
    const code = digitsOf(setting?.company_calling_code) || FALLBACK_CALLING_CODE;
    const whatsapp = phone.startsWith(code) && phone.length > code.length
        ? phone
        : code + phone.replace(/^0+/, "");

    return {
        whatsapp: whatsapp,
        call: "tel:+" + whatsapp,
        display: phoneService.display(phone, code),
    };
}

/** wa.me is WhatsApp's own short link: the app on a phone, the web on a PC. */
export function whatsappLink(setting, text) {
    const link = "https://wa.me/" + contactNumbers(setting).whatsapp;

    return text ? link + "?text=" + encodeURIComponent(text) : link;
}
