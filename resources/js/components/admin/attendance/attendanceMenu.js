import { watch } from "vue";
import i18n from "../../../i18n";
import { mergeLabel } from "./attendanceMenuLabel";

/**
 * Puts `menu.attendance` into vue-i18n for the sidebar
 * (`$t("menu." + menu.language)`) and the breadcrumb
 * (`$t('menu.' + meta.breadcrumb)`).
 *
 * Imported for its side effect by BackendMenuComponent.vue, which is part of
 * the admin chunk, so no shopper downloads any of this. English is merged at
 * once (it always ships with the bundle); another locale is merged the moment
 * it becomes active, because that is when its messages exist - merging it
 * earlier would stop i18n.js from ever fetching the file. See
 * attendanceMenuLabel.js for the whole trap.
 */
mergeLabel(i18n.global, "en");

if (i18n.global.locale.value !== "en") {
    mergeLabel(i18n.global, i18n.global.locale.value);
}

watch(i18n.global.locale, (locale) => {
    mergeLabel(i18n.global, locale);
});
