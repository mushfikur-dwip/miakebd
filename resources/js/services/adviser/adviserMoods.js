/**
 * What the mascot's portrait is doing (2026-12-05): the design's situations
 * table as a small state machine, with no DOM in it.
 *
 *   open            first time in a visit: waves hello once, then stands by
 *   key             writes on her clipboard until NOTING_MS after the last key
 *   sent            the gold "noted" tick for one beat (TICK_MS)
 *   waiting         thinks, for as long as the answer takes
 *   answer <mood>   found: presents once, then stands by
 *                   handover / caring: plays once, then holds its still
 *   added           thumbs-up once
 *   offline         the puzzled still, until something else happens
 *   ended <pose>    the clip for <pose> finished playing
 *   stills          this browser will not play clips: stills from now on
 *   tick            nothing happened; let the timers run
 *
 * One pose at a time, and a newer event replaces the running one. The
 * animation is decoration: nothing here delays or decides an answer.
 *
 * state() is { pose, loop, still, tick }:
 *   pose   which picture (adviserArt.js has a clip and a still per pose)
 *   loop   the clip repeats
 *   still  show the still, not the clip
 *   tick   show the gold tick
 */
export const NOTING_MS = 1500;
export const TICK_MS = 900;
// A clip is 4 seconds. Its own "ended" event is what normally moves her on;
// this is for a clip that never loads or never reports its end.
export const ONCE_MS = 6000;
// How long a still stands in for a once-only moment.
export const STILL_MS = 2500;

const LOOPS = ["idle", "noting", "thinking"];
const HOLDS = ["handover", "caring"];
// The reply's `mood`, decided by the server (App\Support\Adviser\AdviserReply).
const ANSWERS = ["found", "handover", "caring"];

export function createMoods({ now = () => Date.now(), reduced = false } = {}) {
    let stills = Boolean(reduced);
    let pose = "idle";
    let since = now();
    // A once-only clip that has finished and now shows its still.
    let held = false;
    let lastKey = 0;
    let tickAt = null;
    let waiting = false;
    let greeted = false;

    const play = (next) => {
        pose = next;
        held = false;
        since = now();
    };
    const rest = () => play(waiting ? "thinking" : "idle");
    const finish = () => {
        if (HOLDS.includes(pose)) {
            held = true;
        } else {
            rest();
        }
    };
    const playsOnce = () => !LOOPS.includes(pose) && pose !== "oops" && !held;

    // Lets the clock catch up before anything is read or changed.
    const settle = () => {
        const at = now();

        if (tickAt !== null && at - tickAt >= TICK_MS) {
            tickAt = null;
        }

        if (pose === "noting") {
            if (at - lastKey >= NOTING_MS) {
                rest();
            }
        } else if (playsOnce() && at - since >= (stills ? STILL_MS : ONCE_MS)) {
            finish();
        }
    };

    const state = () => {
        settle();

        return {
            pose: pose,
            loop: LOOPS.includes(pose),
            still: stills || held || pose === "oops",
            tick: tickAt !== null,
        };
    };

    const send = (event, detail) => {
        settle();

        switch (event) {
            case "open":
                if (greeted) {
                    rest();
                } else {
                    greeted = true;
                    play("hello");
                }
                break;
            case "key":
                lastKey = now();
                if (pose !== "noting") {
                    play("noting");
                }
                break;
            case "sent":
                tickAt = now();
                rest();
                break;
            case "waiting":
                waiting = true;
                play("thinking");
                break;
            case "answer":
                waiting = false;
                play(ANSWERS.includes(detail) ? detail : "idle");
                break;
            case "added":
                play("celebrate");
                break;
            case "offline":
                waiting = false;
                play("oops");
                break;
            case "ended":
                // A clip that was already replaced reports its end late.
                if (playsOnce() && (detail === undefined || detail === pose)) {
                    finish();
                }
                break;
            case "stills":
                stills = true;
                break;
            default:
                break;
        }

        return state();
    };

    return { state, send };
}
