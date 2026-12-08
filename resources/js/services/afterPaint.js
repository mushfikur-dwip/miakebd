/**
 * Runs `callback` once the browser has painted the frame it is about to draw.
 *
 * requestAnimationFrame callbacks run just before a frame is painted; a
 * timeout queued from there runs just after it. Used to start Swiper only
 * once the slides it enhances are already on screen: Swiper measures itself
 * as it starts, and before the first paint that forced a full-page layout
 * (and its own setup) in front of the page's largest picture.
 *
 * Returns a cancel function.
 */
export default function afterPaint(callback, { raf = globalThis.requestAnimationFrame, timeout = globalThis.setTimeout } = {}) {
    let cancelled = false;
    const run = () => {
        if (!cancelled) {
            callback();
        }
    };

    if (typeof raf === "function") {
        raf(() => timeout(run, 0));
    } else {
        timeout(run, 0);
    }

    return () => {
        cancelled = true;
    };
}
