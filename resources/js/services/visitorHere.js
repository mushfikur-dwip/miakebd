/**
 * Runs `callback` once the visitor is here: their first touch, scroll, key
 * press or mouse movement - or ten seconds after the page has loaded, for
 * someone who only looks.
 *
 * For things that move on their own and nobody has asked for yet. The home
 * page's banner turned every 2.5 seconds from the moment it was drawn, and
 * on PageSpeed that kept the screen changing for the whole recording: most of
 * the home page's Speed Index (5.6 s), the last score under 100. A real
 * visitor touches or scrolls within a second or two and sees no difference.
 *
 * The same rule as the Meta and TikTok pixels follow
 * (views/partials/pixel-start.blade.php). Returns a cancel function.
 */
const SIGNS = ['pointerdown', 'touchstart', 'keydown', 'wheel', 'scroll', 'mousemove'];
const HOW = { capture: true, passive: true };

export default function whenVisitorIsHere(callback, { win = globalThis.window, doc = globalThis.document, wait = 10000 } = {}) {
    let over = false;
    let timer = null;

    const stop = () => {
        over = true;
        for (const sign of SIGNS) win.removeEventListener(sign, here, HOW);
        win.removeEventListener('load', loaded);
        if (timer !== null) win.clearTimeout(timer);
        timer = null;
    };
    function here() {
        if (over) return;
        stop();
        callback();
    }
    function loaded() {
        win.removeEventListener('load', loaded);
        if (!over) timer = win.setTimeout(here, wait);
    }

    if (!win || !doc) {
        callback();
        return () => {};
    }

    for (const sign of SIGNS) win.addEventListener(sign, here, HOW);
    if (doc.readyState === 'complete') loaded();
    else win.addEventListener('load', loaded);

    return stop;
}
