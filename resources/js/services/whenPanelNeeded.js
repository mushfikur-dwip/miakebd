/**
 * Calls `render` once, the first time an off-canvas panel can be needed:
 * when `element` first gets `openClass` (targetService.showTarget and
 * useCanvas().openCanvas add it), or, failing that, in an idle moment after
 * the page's load event.
 *
 * The storefront keeps its cart drawer, mobile menu, category sheet, account
 * menu and search sheet in the page from the start, invisible. On a phone,
 * Vue building them and the browser laying out their text sat in the one long
 * task in front of the first paint, for panels most visitors never open. The
 * panels now keep only their outer element (which showTarget looks up by id)
 * and the box that slides in, so the open transition still runs on the first
 * open; what is inside is rendered by this callback.
 *
 * The idle render after load keeps the first open instant for most visitors
 * and fetches the panels' pictures (cart art, category icons) once the page's
 * own pictures are in. `prerender` returning false leaves a panel to its first
 * open (the account menu for guests, who have no button to open it).
 *
 * Returns a stop function.
 */
export default function whenPanelNeeded(element, openClass, render, {
    MutationObserver = globalThis.MutationObserver,
    win = globalThis.window,
    prerender = () => true,
} = {}) {
    let done = false;
    let observer = null;
    const stop = () => {
        done = true;
        observer?.disconnect();
    };
    const run = () => {
        if (!done) {
            stop();
            render();
        }
    };

    // Nothing to watch: render as before rather than never.
    if (!element || typeof MutationObserver !== "function" || !win) {
        run();
        return stop;
    }

    // Observer callbacks run before the browser draws the next frame, so the
    // contents are in place when the slide-in starts.
    observer = new MutationObserver(() => {
        if (element.classList.contains(openClass)) {
            run();
        }
    });
    observer.observe(element, { attributes: true, attributeFilter: ["class"] });

    const idle = () => {
        if (!done && prerender()) {
            run();
        }
    };
    const schedule = () => {
        if (done) {
            return;
        }
        if (typeof win.requestIdleCallback === "function") {
            win.requestIdleCallback(idle, { timeout: 3000 });
        } else {
            win.setTimeout(idle, 300);
        }
    };

    if (win.document?.readyState === "complete") {
        schedule();
    } else {
        win.addEventListener("load", schedule, { once: true });
    }

    return stop;
}
