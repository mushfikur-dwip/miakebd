/**
 * What a typed PIN is allowed to be, in one place for the pad and the boxes.
 *
 * The server takes 4 to 8 of the digits 0-9 and nothing else. Staff type on
 * Bangla keyboards as well, where the number keys give ০-৯, so those (and the
 * Arabic numerals) are read as the digits they stand for instead of being
 * refused as letters - which would cost the employee one of their two tries.
 *
 * No imports on purpose: tests/js/attendance.test.js loads this file directly
 * with `node --test`, which cannot resolve i18n or a .vue file.
 */

export const PIN_MIN = 4;
export const PIN_MAX = 8;

// The first digit of each numeral block a keyboard here can produce.
const ZEROES = [0x09e6, 0x0660, 0x06f0];

/** One character as 0-9, or "" when it is not a digit at all. */
function digit(character) {
    if (character >= "0" && character <= "9") {
        return character;
    }

    const code = character.charCodeAt(0);
    for (const zero of ZEROES) {
        if (code >= zero && code <= zero + 9) {
            return String(code - zero);
        }
    }

    return "";
}

/** Only the digits of what was typed, as 0-9, never more than `max`. */
export function digitsOnly(value, max = PIN_MAX) {
    return Array.from(String(value === null || value === undefined ? "" : value))
        .map(digit)
        .join("")
        .slice(0, max);
}
