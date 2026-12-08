/**
 * The sidebar and breadcrumb label for the Attendance page.
 *
 * The label cannot go in resources/js/languages/*.json: en.json is part of the
 * entry chunk every shopper downloads, and attendance is staff-only. So it is
 * merged into vue-i18n from the admin chunk instead (see attendanceMenu.js).
 *
 * The trap this module exists for: locales are loaded on demand, and
 * `loadLocale()` decides a locale is already loaded by looking at
 * `availableLocales`. Merging a label into a locale that has not been fetched
 * yet puts its code in that list, so the real file is never fetched and the
 * whole admin panel loses its language. `mergeLabel` therefore refuses any
 * locale that is not loaded; attendanceMenu.js calls it again whenever the
 * locale changes, by which time the file is there.
 *
 * No imports on purpose: tests/js/attendance.test.js loads this file directly
 * with `node --test`, which cannot resolve i18n, a .vue file or a JSON import.
 */

export const labels = {
    en: "Attendance",
    bn: "হাজিরা",
    ar: "الحضور",
};

/**
 * Merge `menu.attendance` into one locale, but only when that locale's
 * messages are already loaded. Returns whether anything was merged.
 *
 * `global` is `i18n.global`; it is passed in rather than imported so this
 * module stays import-free and testable.
 */
export function mergeLabel(global, locale) {
    if (!global || !locale || !labels[locale]) {
        return false;
    }

    const loaded = global.availableLocales || [];
    if (!loaded.includes(locale)) {
        return false;
    }

    global.mergeLocaleMessage(locale, { menu: { attendance: labels[locale] } });

    return true;
}
