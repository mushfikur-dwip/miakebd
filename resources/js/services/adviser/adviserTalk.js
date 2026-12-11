/**
 * The customer's chat with the AI adviser (2026-12-06), the browser's side.
 * No DOM and no network here: the panel hands in adviserApi and
 * adviserMemory.
 *
 * Three stages, cheapest first:
 *
 *   1. a quick question (the owner's own list, Admin -> AI Helper -> Improve
 *      her brain) is answered from that list, with no AI;
 *   2. anything else typed goes to the AI (POST frontend/adviser/chat, then
 *      chat/more while she looks things up);
 *   3. whenever the AI did not answer - off, over the day's limit, busy,
 *      failed, no connection - the panel runs the shop's own search on the
 *      same words. A person (WhatsApp, a call) is the last stage.
 *
 * What goes to the server is the typed words, two random tokens it issued
 * itself and the language. Never the page, never earlier messages: the
 * conversation is the server's.
 */

/** Requests one question may take (the server makes at most three to the model). */
export const ROUNDS = 5;

const STATES = ["ok", "more", "off", "signin", "limit", "busy", "fallback"];
// The reply's `mood`, as adviserMoods plays it.
const MOODS = ["found", "handover", "caring"];
// AdviserLesson::QUICK_MAX.
const QUICK_MAX = 8;

const failed = () => ({ state: "fallback" });

/**
 * Asks her one question and follows it to its answer.
 *
 * Resolves, never rejects, with the server's own answer ({ state, reply,
 * products, mood, ... }) or exactly { state: "fallback" } for anything
 * that is not one.
 */
export async function talk(api, memory, message, lang) {
    try {
        let chat = await api.chat({
            message: message,
            visitor: memory.visitor(),
            conversation: memory.conversation(),
            lang: lang,
        });

        for (let round = 1; ; round++) {
            if (chat === null || typeof chat !== "object" || !STATES.includes(chat.state)) {
                return failed();
            }

            // The visitor token is kept whatever the answer: it is what the
            // day's allowance is counted on.
            if (typeof chat.visitor === "string") {
                memory.setVisitor(chat.visitor);
            }

            if (chat.state !== "more") {
                break;
            }

            if (typeof chat.conversation === "string") {
                memory.setConversation(chat.conversation);
            }

            if (round >= ROUNDS) {
                // Stuck: the next question starts a new chat.
                memory.setConversation(null);

                return failed();
            }

            chat = await api.more({ visitor: memory.visitor(), conversation: memory.conversation() });
        }

        if (chat.state === "ok") {
            if (typeof chat.reply !== "string" || chat.reply.trim() === "") {
                memory.setConversation(null);

                return failed();
            }

            if (typeof chat.conversation === "string") {
                memory.setConversation(chat.conversation);
            }
        } else if (chat.state === "fallback") {
            // She failed on this one. A busy moment, a limit or a switch
            // leave the chat as it is.
            memory.setConversation(null);
        }

        return chat;
    } catch (_) {
        return failed();
    }
}

/** Her answer as one message of the panel. `mood` is for her portrait and is not saved. */
export function aiMessage(chat) {
    const products = Array.isArray(chat?.products) ? chat.products : [];
    let mood = MOODS.includes(chat?.mood) ? chat.mood : "caring";

    // "Found" with nothing to show is not a find.
    if (mood === "found" && !products.length) {
        mood = "caring";
    }

    return {
        kind: "ai",
        text: String(chat?.reply ?? "").trim(),
        products: products,
        handover: mood === "handover",
        mood: mood,
    };
}

/** Admin -> AI Helper -> "AI answers" (Activity::ENABLE is 5). */
export function usesAi(setting) {
    return Number(setting?.adviser_ai) === 5;
}

/** Only signed-in customers may ask the AI. */
export function signinOnly(setting) {
    return Number(setting?.adviser_ai_signin) === 5;
}

// Case, spacing and punctuation do not make a different question.
const plain = (text) => String(text ?? "")
    .normalize("NFC")
    .toLowerCase()
    .replace(/['’‘`]/g, "")
    .replace(/[?？!।॥.,;:"“”()\[\]\-–—]/g, " ")
    .replace(/\s+/g, " ")
    .trim();

/**
 * The quick question these typed words are, or null. Only a question typed
 * as it is written counts: anything else is the AI's, not a guess.
 */
export function quickAnswer(faq, typed) {
    const asked = plain(typed);

    if (asked === "" || !Array.isArray(faq)) {
        return null;
    }

    return faq.find((entry) => plain(entry.question) === asked) ?? null;
}

/** GET frontend/adviser/faq as the panel keeps it: questions that have answers. */
export function quickList(data) {
    if (!Array.isArray(data)) {
        return [];
    }

    return data
        .filter((entry) => entry !== null && typeof entry === "object"
            && Number.isInteger(entry.id) && entry.id > 0
            && typeof entry.question === "string" && entry.question.trim() !== ""
            && typeof entry.answer === "string" && entry.answer.trim() !== "")
        .slice(0, QUICK_MAX)
        .map((entry) => ({ id: entry.id, question: entry.question.trim(), answer: entry.answer.trim() }));
}
