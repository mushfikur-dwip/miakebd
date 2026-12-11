/**
 * Fits the mascot's bottom sheet to a phone with its keyboard open
 * (2026-12-05).
 *
 * The sheet is `position: fixed` at 85% of the screen. A phone keyboard
 * shrinks only the part of the screen you can see (the visual viewport), not
 * the page: left alone, the text box would sit under the keyboard, or the
 * browser would push the whole sheet up and her portrait off the top - and
 * nobody would see her write. With the keyboard up, the sheet is lifted onto
 * it and takes exactly the space that is left.
 *
 * Returns the inline style for the sheet; {} means "as the stylesheet says".
 */
// An address bar sliding away is some 60 px; a keyboard is 250 or more.
const KEYBOARD_MIN_PX = 120;
const DESKTOP_MIN_PX = 1024;

export function sheetStyle({ innerWidth, innerHeight, viewport } = {}) {
    if (!viewport || !(innerWidth < DESKTOP_MIN_PX)) {
        return {};
    }

    const covered = Math.round(innerHeight - viewport.height - (viewport.offsetTop || 0));

    if (!(covered >= KEYBOARD_MIN_PX)) {
        return {};
    }

    return { bottom: covered + "px", height: Math.round(viewport.height) + "px" };
}
