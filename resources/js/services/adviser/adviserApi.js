import axios from "axios";
import { quickList } from "./adviserTalk.js";

// A model request can take 20 seconds, and the shop's own requests give up
// sooner than that.
const CHAT_TIMEOUT_MS = 45000;

/**
 * Everything the mascot's panel asks the server (2026-12-05; the chat and
 * the quick questions 2026-12-06). Seven addresses, and none of them is
 * told which page the shopper is on.
 *
 *   routine / find   the quiz answers (Frontend\AdviserController). Public
 *                    and cached: the parameters are the chips' values only.
 *   search           typed text runs the shop's own Bangla/Banglish search,
 *                    exactly as the search box in the header does.
 *   event            one of the daily counters (AdviserEvents::NAMES). The
 *                    body is the counter's name and nothing else, and a
 *                    counter that cannot be sent is never the shopper's
 *                    problem.
 *   faq              the owner's quick questions with their answers. Public
 *                    and cached, so nothing about the visitor goes with it;
 *                    a list that cannot be fetched is an empty one.
 *   chat / more      a typed question for the AI (adviserTalk.js): the
 *                    words, two random tokens the server issued and the
 *                    language. The answer is always a `state`, never an
 *                    error status.
 */
export function createAdviserApi(http) {
    const data = (response) => response.data.data;

    return {
        routine: function (params) {
            return http.get("frontend/adviser/routine", { params: params }).then(data);
        },
        find: function (params) {
            return http.get("frontend/adviser/find", { params: params }).then(data);
        },
        search: function (term) {
            return http.get("frontend/product", { params: { name: String(term ?? "").trim(), limit: 8 } }).then(data);
        },
        event: function (name) {
            try {
                return Promise.resolve(http.post("frontend/adviser/event", { event: name })).then(() => true, () => false);
            } catch (_) {
                return Promise.resolve(false);
            }
        },
        faq: function () {
            try {
                return Promise.resolve(http.get("frontend/adviser/faq")).then((response) => quickList(data(response)), () => []);
            } catch (_) {
                return Promise.resolve([]);
            }
        },
        chat: function (body) {
            return http.post("frontend/adviser/chat", body, { timeout: CHAT_TIMEOUT_MS }).then(data);
        },
        more: function (body) {
            return http.post("frontend/adviser/chat/more", body, { timeout: CHAT_TIMEOUT_MS }).then(data);
        },
    };
}

export default createAdviserApi(axios);
