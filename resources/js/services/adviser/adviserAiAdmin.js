import axios from "axios";

/**
 * Admin -> AI Helper, the AI part (2026-12-06): everything that page asks
 * the server, and the small decisions it makes that are worth a test.
 *
 * The Claude API key passes through saveKey() and nowhere else. This file
 * keeps nothing: no store, no browser storage. The page holds what it shows
 * in its own data and empties the key box the moment the key is sent.
 */

const BASE = "admin/adviser/ai";

/** A model request can take 20 seconds; these calls wait longer than that. */
const SLOW = { timeout: 45000 };

/** Requests one question may take: the server allows three model requests, plus a little room. */
export const ROUNDS = 5;

export const QUESTION_MAX = 200;
export const ANSWER_MAX = 600;

export function createAdviserAiAdmin(http) {
    const data = (response) => response.data.data;
    const chat = (response) => data(response).chat;

    return {
        page: function () {
            return http.get(BASE).then(data);
        },
        save: function (settings) {
            return http.put(BASE, settings).then(data);
        },
        saveKey: function (key) {
            return http.put(BASE + "/key", { key: key }).then(data);
        },
        forgetKey: function () {
            return http.delete(BASE + "/key").then(data);
        },
        check: function () {
            return http.post(BASE + "/check").then(data);
        },
        teach: function (lesson) {
            return http.post(BASE + "/lessons", lesson).then(data);
        },
        reteach: function (id, lesson) {
            return http.put(BASE + "/lessons/" + whole(id), lesson).then(data);
        },
        unteach: function (id) {
            return http.delete(BASE + "/lessons/" + whole(id)).then(data);
        },
        ask: function (message, conversation, lang) {
            return http.post(BASE + "/ask", { message: message, conversation: conversation || null, lang: lang }, SLOW).then(chat);
        },
        askMore: function (conversation) {
            return http.post(BASE + "/ask/more", { conversation: conversation }, SLOW).then(chat);
        },
        chats: function (page, unanswered) {
            return http.get(BASE + "/chats", { params: { page: whole(page) || 1, unanswered: unanswered ? 1 : 0 } }).then(data);
        },
        chat: function (token) {
            return http.get(BASE + "/chats/" + encodeURIComponent(String(token ?? ""))).then(data);
        },
    };
}

/** An id as a whole number, so it can only ever be one part of an address. */
function whole(value) {
    const number = Number(value);

    return Number.isInteger(number) && number > 0 ? number : 0;
}

/**
 * One question to her from the try-box, followed to its end. She may ask
 * to look things up first ("more"): each of those is another request.
 *
 * Always resolves. A request that failed is `state: "error"` with the
 * server's message when it sent one; a question that never finished is
 * `state: "fallback", kind: "stuck"`.
 */
export async function askHer(api, message, conversation, lang) {
    let chat;

    try {
        chat = await api.ask(message, conversation, lang);

        for (let round = 1; round < ROUNDS && chat && chat.state === "more" && chat.conversation; round++) {
            chat = await api.askMore(chat.conversation);
        }
    } catch (err) {
        return {
            state: "error",
            conversation: (chat && chat.conversation) || conversation || null,
            error: (err && err.response && err.response.data && err.response.data.message) || null,
        };
    }

    if (!chat || chat.state === "more") {
        return { ...(chat || {}), state: "fallback", kind: "stuck" };
    }

    return chat;
}

/** Millionths of a US dollar, as the owner reads money. */
export function money(micro) {
    const dollars = (Number(micro) || 0) / 1000000;

    if (dollars <= 0) {
        return "$0.00";
    }
    if (dollars >= 0.01) {
        return "$" + dollars.toFixed(2);
    }
    if (dollars < 0.0001) {
        return "<$0.0001";
    }

    return "$" + (Math.round(dollars * 10000) / 10000).toFixed(4);
}

/** The settings form: the five values the server saves. The key is not one of them. */
export function settingsOf(ai) {
    const saved = ai || {};

    return {
        ai_status: saved.ai_status ?? 10,
        ai_model: saved.ai_model ?? null,
        ai_budget: saved.ai_budget ?? "",
        ai_signin: saved.ai_signin ?? 10,
        ai_notes: saved.ai_notes ?? "",
    };
}

/** What is still missing before she may be switched on: "key", "model", "budget", or null. */
export function lockedBy(ai, form) {
    if (!ai || !ai.has_key) {
        return "key";
    }
    if (!form || !form.ai_model) {
        return "model";
    }
    if (!(Number(form.ai_budget) > 0)) {
        return "budget";
    }

    return null;
}

/**
 * The line under the AI's switch: which label, in which colour. Green only
 * when customers are really being answered: her switch on AND the mascot
 * shown on the shop. With the mascot hidden nobody can ask her (the server
 * refuses too), so "on" alone is amber and names the other switch.
 */
export function statusOf(state) {
    const { on, shown, locked } = state || {};

    if (on) {
        return shown
            ? { label: "ai_on_hint", tone: "text-green-600" }
            : { label: "ai_on_hidden", tone: "text-amber-600" };
    }

    return { label: locked ? "ai_locked_" + locked : "ai_off_hint", tone: "text-gray-500" };
}

function cut(value, max) {
    return Array.from(String(value ?? "").trim()).slice(0, max).join("");
}

/** A new lesson, started from a question and (maybe) what she answered. */
export function lessonDraft(question, answer) {
    return { id: null, question: cut(question, QUESTION_MAX), answer: cut(answer, ANSWER_MAX), quick: false };
}

/**
 * In a chat, the question and the answer that belong to the message at
 * `index`: a question with the answer that followed it, or an answer with
 * the question before it.
 */
export function teachFrom(messages, index) {
    const list = Array.isArray(messages) ? messages : [];
    const at = list[index];

    if (!at) {
        return { question: "", answer: "" };
    }

    if (at.role === "user") {
        const next = list[index + 1];

        return { question: String(at.text ?? ""), answer: next && next.role === "assistant" ? String(next.text ?? "") : "" };
    }

    let before = index - 1;
    while (before >= 0 && list[before].role !== "user") {
        before--;
    }

    return { question: before >= 0 ? String(list[before].text ?? "") : "", answer: String(at.text ?? "") };
}

/** Why she could not answer, as one of the page's labels (adviser_admin.*). */
export function failLabel(kind) {
    switch (kind) {
        case "bad_key":
        case "permission":
            return "ai_fail_key";
        case "billing":
            return "ai_fail_billing";
        case "no_model":
            return "ai_fail_model";
        case "rate":
        case "busy":
            return "ai_fail_busy";
        // No answer in time: it may still be billed, and a faster model is the cure.
        case "timeout":
            return "ai_fail_slow";
        case "down":
            return "ai_fail_down";
        case "refusal":
            return "ai_fail_refused";
        default:
            return "ai_fail_other";
    }
}

export default createAdviserAiAdmin(axios);
