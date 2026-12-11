/**
 * What a failed server test means (Admin -> AI Helper, 2026-12-05).
 *
 * The owner reads one line from that page and the AI chat of stage 2 is
 * designed from it, so "the hosting cut the request" must not be said for
 * anything else. Three things can go wrong, and they mean different things:
 *
 *   refused  the server answered, at once, with a no: signed out (401), no
 *            permission (403), an expired page (419), a bad request (422),
 *            too many tests in a minute (429). Nothing was measured.
 *   stopped  an error page came back after the wait: the hosting's own
 *            time-out page (408, 502, 503, 504) or a crash (500). That is a
 *            ceiling, and the seconds until it came are the measurement.
 *   cut      no answer at all: the connection was dropped. A hosting that
 *            cuts long requests looks like this - and so does lost Wi-Fi,
 *            which is why the page asks for a second run.
 */
export function probeFailure(err) {
    const status = Number(err?.response?.status) || 0;

    if (status === 0) {
        return { kind: "cut", status: 0 };
    }

    return { kind: status === 408 || status >= 500 ? "stopped" : "refused", status: status };
}
