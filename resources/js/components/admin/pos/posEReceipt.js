import phoneService from "../../../services/phoneService.js";

/**
 * E-receipt at the till.
 *
 * In the payment box the cashier chooses, sale by sale, how the customer gets
 * the bill: printed, or as an SMS with the total and a private link to the
 * whole bill (App\Support\PosReceipt). This is the logic of that choice, kept
 * apart from the components so it stays plain and testable: who an e-receipt
 * can go to, how the till learns whether the SMS went, and how that reads on
 * the receipt on screen.
 *
 * The SMS is sent after the till has its answer (the sale never waits for the
 * SMS company), so "did it go?" is read afterwards from the sale's own
 * history: `receipt_links` of admin/pos-order/show/{id}.
 */

// The first look, the looks after it, and how many in all. The SMS company
// gets 20 seconds to answer (Bulksmsbd); the till waits a little longer than
// that before saying it does not know.
export const POLL = { first: 1500, every: 2500, tries: 10 };

/**
 * Who the e-receipt of a sale to `customer` goes to: their name and their
 * number as it is read here ("01712345678"), or null when there is nobody to
 * send it to. The same rule as PosOrderSmsNotificationBuilder::canReach() -
 * never the Walking Customer, whose number is a placeholder.
 */
export function recipient(customer) {
    if (!customer || customer.username === "default-customer") {
        return null;
    }

    const name = String(customer.name ?? "").trim();
    const phone = String(customer.phone ?? "").trim();

    if (name === "" || phone === "") {
        return null;
    }

    return { name: name, phone: phoneService.display(phone, customer.country_code || "+880") };
}

/**
 * Where the sale's SMS stands, from its receipt links (oldest first, so the
 * last one is this sale's): still going, sent, or failed with the reason.
 * No link yet, or one whose SMS has no answer yet, is still going.
 */
export function progress(links) {
    const link = Array.isArray(links) && links.length > 0 ? links[links.length - 1] : null;

    if (link && link.state === "failed") {
        return { state: "failed", reason: link.failure || "" };
    }

    if (link && link.sent_at) {
        return { state: "sent", reason: "" };
    }

    return { state: "sending", reason: "" };
}

/**
 * Looks at the sale until its SMS has an answer, then says so once through
 * `tell` - "sent", "failed" with the reason, or "unknown" when no answer came
 * in time. `load` fetches the sale's receipt links; one that fails is a try
 * used, not the end. Returns a function that stops the looking: an answer
 * that arrives after it is dropped, so it never lands on the next sale.
 */
export function follow({ load, tell, wait = (fn, ms) => setTimeout(fn, ms), cancel = (timer) => clearTimeout(timer) }) {
    let stopped = false;
    let timer = null;
    let tries = 0;

    const settle = (status) => {
        if (stopped) {
            return;
        }

        if (status.state !== "sending") {
            stopped = true;
            tell(status);
        } else if (tries >= POLL.tries) {
            stopped = true;
            tell({ state: "unknown", reason: "" });
        } else {
            timer = wait(look, POLL.every);
        }
    };

    const look = () => {
        timer = null;
        tries++;
        Promise.resolve()
            .then(load)
            .then((links) => settle(progress(links)), () => settle({ state: "sending", reason: "" }));
    };

    timer = wait(look, POLL.first);

    return () => {
        stopped = true;
        if (timer !== null) {
            cancel(timer);
            timer = null;
        }
    };
}

// Font Awesome throughout: the Iconly set has no glyph for these.
const looks = {
    sending: { tone: "border-amber-200 bg-amber-50 text-amber-800", icon: "fa-solid fa-spinner fa-spin" },
    sent: { tone: "border-emerald-200 bg-emerald-50 text-emerald-800", icon: "fa-solid fa-circle-check" },
    failed: { tone: "border-red-200 bg-red-50 text-red-700", icon: "fa-solid fa-triangle-exclamation" },
    unknown: { tone: "border-amber-200 bg-amber-50 text-amber-800", icon: "fa-solid fa-circle-question" },
};

/**
 * How the e-receipt reads on the receipt on screen: its colours, its icon,
 * a heading and the lines under it. `status` is { state, phone, reason } and
 * `tr` is posSaleText's tr().
 */
export function notice(status, tr) {
    const state = looks[status.state] ? status.state : "unknown";
    const shown = { ...looks[state], title: "", lines: [] };

    if (state === "unknown") {
        // Not knowing is not success: the cashier is sent to the sale's page.
        shown.title = tr("e_receipt_unknown");
        shown.lines.push(tr("e_receipt_unknown_detail"));
        return shown;
    }

    shown.title = tr("e_receipt_" + state, { phone: status.phone || "-" });

    if (state === "sent") {
        shown.lines.push(tr("e_receipt_sent_detail"));
    }

    if (state === "failed") {
        if (status.reason) {
            shown.lines.push(tr("receipt_refused", { answer: status.reason }));
        }
        shown.lines.push(tr("e_receipt_print_instead"));
    }

    return shown;
}
