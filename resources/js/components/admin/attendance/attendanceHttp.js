import axios from "axios";

/**
 * The Attendance page's only way to the server.
 *
 * Every call resolves - nothing throws - with either `{ok: true, data}` or
 * `{ok: false, status, reason, message, data}` (plus `errors` when Laravel
 * answered with field errors). The page then words the `reason` itself from
 * attendanceText.js, because admin API routes set no locale and the server's
 * `message` is English only.
 *
 * Only POST bodies, never a query string: every admin call carries the PIN,
 * and a query string would put it in the server's access log, in the browser's
 * history and in any proxy in between.
 */
const BASE = "admin/attendance/";

// Long enough for a slow mobile line, short enough that a dead one is noticed
// instead of the button spinning for minutes.
export const READ_TIMEOUT = 20000;
export const WRITE_TIMEOUT = 30000;

function answer(response) {
    const body = (response && response.data) || {};

    return { ok: true, data: body.data };
}

/**
 * The refusal, read out of whatever the server sent. `body` may be a Blob when
 * the call asked for one (an export that failed), so the caller reads it to
 * text first and hands the parsed object in here.
 */
function refusal(status, body) {
    const result = {
        ok: false,
        status: status || 0,
        reason: body && body.reason ? body.reason : null,
        message: body && body.message ? body.message : "",
        data: (body && body.data) || {},
    };

    if (body && body.errors) {
        result.errors = body.errors;
    }

    return result;
}

function failed(error) {
    const response = error && error.response;

    return refusal(response ? response.status : 0, response ? response.data : null);
}

export function get(path) {
    return axios.get(BASE + path, { timeout: READ_TIMEOUT }).then(answer).catch(failed);
}

export function post(path, body) {
    return axios.post(BASE + path, body, { timeout: WRITE_TIMEOUT }).then(answer).catch(failed);
}

/**
 * The month as an xlsx. A POST, because it carries the PIN, so it cannot be a
 * link the browser follows.
 *
 * When it fails, the body is a Blob holding the JSON refusal - `.message` on a
 * Blob is undefined, which is how other export screens here used to show
 * "undefined" - so it is read back to text and parsed before being worded.
 */
export function download(path, body, filename) {
    return axios.post(BASE + path, body, { timeout: WRITE_TIMEOUT, responseType: "blob" }).then((response) => {
        const file = new Blob([response.data], {
            type: "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet",
        });
        const link = document.createElement("a");
        link.href = URL.createObjectURL(file);
        link.download = filename;
        link.click();
        URL.revokeObjectURL(link.href);

        return { ok: true, data: null };
    }).catch((error) => {
        const response = error && error.response;
        const blob = response && response.data;

        if (blob && typeof blob.text === "function") {
            return blob.text().then((raw) => {
                try {
                    return refusal(response.status, JSON.parse(raw));
                } catch (e) {
                    // An HTML error page rather than JSON: nothing to word.
                    return refusal(response.status, null);
                }
            }).catch(() => refusal(response.status, null));
        }

        return failed(error);
    });
}
