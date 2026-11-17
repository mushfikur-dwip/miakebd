/**
 * How one receipt link reads in the history on a till sale's page.
 *
 * A till sale's SMS ends in a private link to its receipt, which destroys
 * itself after three days (App\Support\PosReceipt). The link is gone then;
 * this record of it is what stays. `link` is one row of the API's
 * `receipt_links` (PosReceiptLinkResource) and `tr` is posSaleText's tr() -
 * passed in, so the wording stays in one place and this stays plain logic.
 *
 * Returns the heading, its colour, and the lines under it.
 */
const tones = {
    open: "text-green-700",
    destroyed: "text-gray-600",
    failed: "text-red-600",
};

export function describe(link, tr) {
    const state = tones[link.state] ? link.state : "destroyed";
    const shown = { title: tr("receipt_state_" + state), tone: tones[state], lines: [] };

    // Its SMS never left, so nobody ever held it. When the SMS company said
    // why - "1007: Balance Insufficient" - that is the one thing worth adding.
    if (state === "failed") {
        shown.lines.push(tr("receipt_not_sent"));
        if (link.failure) {
            shown.lines.push(tr("receipt_refused", { answer: link.failure }));
        }
        return shown;
    }

    if (link.sent_at) {
        shown.lines.push(tr("receipt_sent", { at: link.sent_at, phone: link.phone || "-" }));
    }

    // A link past its time that the hourly sweep has not reached yet closed
    // when its time ran out.
    shown.lines.push(state === "open"
        ? tr("receipt_opens_until", { at: link.expires_at })
        : tr("receipt_closed", { at: link.destroyed_at || link.expires_at }));

    if (Number(link.open_count) > 0) {
        shown.lines.push(tr("receipt_opened", { n: link.open_count, at: link.last_opened_at }));
    } else {
        shown.lines.push(tr(state === "open" ? "receipt_not_opened_yet" : "receipt_never_opened"));
    }

    return shown;
}
