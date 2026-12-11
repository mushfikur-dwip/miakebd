/**
 * What the mascot's panel remembers in this browser (2026-12-05): the last
 * 30 messages for 24 hours, so a chat survives a reload; the day the teaser
 * bubble was last shown; and that the honesty line has been seen.
 *
 * Since the AI chat (2026-12-06) also two random tokens the server issued:
 * the visitor's, which the day's allowance is counted on, and the open
 * conversation's, so a chat with her goes on after a reload. Neither says
 * who the visitor is. They are the only things here that are sent anywhere;
 * the messages are not, and there is no endpoint that returns a stored
 * conversation. Private windows and some in-app browsers refuse
 * localStorage (reading it can throw, writing it can throw): every method
 * survives that, and what could not be stored is kept for this page only.
 */
export const CHAT_KEY = "suglow_adviser_chat";
export const TEASER_KEY = "suglow_adviser_teaser";
export const NOTICE_KEY = "suglow_adviser_notice";
export const VISITOR_KEY = "suglow_adviser_visitor";
export const TALK_KEY = "suglow_adviser_talk";

export const MAX_MESSAGES = 30;
export const MAX_AGE_MS = 24 * 60 * 60 * 1000;
// The server's tokens are far shorter. Anything longer is not one.
export const MAX_TOKEN = 128;

/** window.localStorage, or null where even asking for it throws. */
export function browserStorage(win = globalThis.window) {
    try {
        return win?.localStorage ?? null;
    } catch (_) {
        return null;
    }
}

export function createMemory(storage, now = () => Date.now()) {
    // Stands in for a storage that refuses, for as long as the page lives.
    const page = {};

    const read = (key) => {
        try {
            const value = storage.getItem(key);

            if (value !== null && value !== undefined) {
                return value;
            }
        } catch (_) {
            // Refused: fall through to what this page remembers.
        }

        return key in page ? page[key] : null;
    };

    const write = (key, value) => {
        page[key] = value;
        try {
            storage.setItem(key, value);
        } catch (_) {
            // Refused or full: this page still remembers.
        }
    };

    // The visitor's own calendar day.
    const today = () => {
        const date = new Date(now());

        return [date.getFullYear(), date.getMonth() + 1, date.getDate()].join("-");
    };

    const recent = (messages) => {
        const oldest = now() - MAX_AGE_MS;

        return (Array.isArray(messages) ? messages : [])
            .filter((message) => message !== null && typeof message === "object"
                && typeof message.at === "number" && message.at >= oldest)
            .slice(-MAX_MESSAGES);
    };

    const token = (value) => (typeof value === "string" && value !== "" && value.length <= MAX_TOKEN ? value : null);

    return {
        load: function () {
            try {
                return recent(JSON.parse(read(CHAT_KEY)));
            } catch (_) {
                return [];
            }
        },
        save: function (messages) {
            try {
                write(CHAT_KEY, JSON.stringify(recent(messages)));
            } catch (_) {
                // A message that cannot be serialised is not worth a broken panel.
            }
        },
        teaserDue: function () {
            return read(TEASER_KEY) !== today();
        },
        teaserShown: function () {
            write(TEASER_KEY, today());
        },
        noticeSeen: function () {
            return read(NOTICE_KEY) === "1";
        },
        markNotice: function () {
            write(NOTICE_KEY, "1");
        },
        visitor: function () {
            return token(read(VISITOR_KEY));
        },
        setVisitor: function (value) {
            if (token(value) !== null) {
                write(VISITOR_KEY, value);
            }
        },
        conversation: function () {
            return token(read(TALK_KEY));
        },
        // null ends the chat: the next question starts a new one.
        setConversation: function (value) {
            write(TALK_KEY, token(value) ?? "");
        },
    };
}
