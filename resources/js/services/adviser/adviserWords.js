/**
 * The mascot's name and first message, by site language (2026-12-05).
 *
 * Both are typed by the owner in Admin -> AI Helper, once in Bangla and once
 * in English, and reach the shop with the other settings (adviser_name_bn,
 * adviser_greeting_en ...). Bangla is shown on the Bangla site; every other
 * language gets the English pair. The fallbacks are the server's starting
 * words (App\Support\Adviser\AdviserSettings::DEFAULTS), for the moment
 * before settings have loaded.
 */
const STARTING = {
    name_bn: "আভা",
    name_en: "Abha",
    greeting_bn: "হ্যালো! আমি Suglow-এর AI স্কিনকেয়ার অ্যাডভাইজার। আপনার ত্বক বা চুলের জন্য কী খুঁজছেন?",
    greeting_en: "Hi! I'm Suglow's AI skincare adviser. What are you looking for today?",
};

function word(setting, what, locale) {
    const key = what + "_" + (locale === "bn" ? "bn" : "en");
    const typed = String(setting?.["adviser_" + key] ?? "").trim();

    return typed !== "" ? typed : STARTING[key];
}

export function adviserName(setting, locale) {
    return word(setting, "name", locale);
}

export function adviserGreeting(setting, locale) {
    return word(setting, "greeting", locale);
}
