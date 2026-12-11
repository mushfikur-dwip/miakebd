// The Price Sheet's rules that need no screen: what a typed box means, when a
// box has really changed, and what a pasted column holds. Kept apart from the
// component so they can be tested as plain functions (tests/js/priceSheet.test.js).

const BANGLA_DIGITS = "০১২৩৪৫৬৭৮৯";

/**
 * What was typed in a box, as a price.
 *
 * "" for an empty box, null for something that is not a price, otherwise the
 * amount as a plain number string to two places ("499", "499.5"). Takes the
 * ways a price gets typed or pasted here: "৳1,250.00", "Tk 450", "৪৯৯".
 */
export function cleanPrice(text) {
    const typed = String(text ?? "")
        .replace(/[০-৯]/g, (digit) => String(BANGLA_DIGITS.indexOf(digit)))
        .replace(/[৳,\s]/g, "")
        .replace(/^(tk|bdt)\.?/i, "")
        .replace(/\/-$/, "");

    if (typed === "") {
        return "";
    }

    if (!/^\d+(\.\d+)?$/.test(typed)) {
        return null;
    }

    const price = Math.round(parseFloat(typed) * 100) / 100;

    return price > 0 ? String(price) : null;
}

/** Whether two box values are the same price: "499" and "499.00" are, "" and "499" are not. */
export function sameBox(a, b) {
    const empty = (value) => value === "" || value === null || value === undefined;

    if (empty(a) || empty(b)) {
        return empty(a) && empty(b);
    }

    return Number(a) === Number(b);
}

/** A saved price as the box shows it: "499.00" reads "499". */
export function boxText(saved) {
    return saved === "" || saved === null || saved === undefined ? "" : String(Number(saved));
}

/** The saving as a whole percent of the regular price; null when there is nothing to work out. */
export function percentOff(regular, special) {
    const price = cleanPrice(special);
    const full = Number(regular);

    if (!(full > 0) || price === "" || price === null) {
        return null;
    }

    return Math.round(((full - Number(price)) / full) * 100);
}

/**
 * What to say beside a box before it is sent.
 *
 * "not_lower": a shop-wide special price has to be below the regular price
 * (a campaign's may be anything above zero). "steep": more than half off,
 * which is far more often a slipped digit than a real price.
 */
export function boxWarning(regular, special, forCampaign) {
    const price = cleanPrice(special);
    const full = Number(regular);

    if (price === "" || price === null) {
        return "";
    }

    if (!forCampaign && Number(price) >= full) {
        return "not_lower";
    }

    return full > 0 && Number(price) < full / 2 ? "steep" : "";
}

/**
 * A column pasted from a sheet: one entry per row, in order.
 *
 * Each entry is the cleaned price, null for a cell that is not a price, or
 * undefined for a blank cell (that row is skipped, not emptied). Only the
 * first column of a pasted block counts. A single value returns [] and is
 * left to the browser as an ordinary paste.
 */
export function parsePaste(text) {
    const lines = String(text ?? "").replace(/\r/g, "").split("\n");

    while (lines.length && lines[lines.length - 1].trim() === "") {
        lines.pop();
    }

    if (lines.length < 2) {
        return [];
    }

    return lines.map((line) => {
        const cell = line.split("\t")[0];

        return cell.trim() === "" ? undefined : cleanPrice(cell);
    });
}

export default { cleanPrice, sameBox, boxText, percentOff, boxWarning, parsePaste };
