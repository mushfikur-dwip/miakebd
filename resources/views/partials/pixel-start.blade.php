{{-- When the Meta and TikTok pixel scripts are fetched. Printed once by
     master.blade.php, as  window.__pixelStart = <this function>(window, document, <wait>);
     each pixel snippet then hands it the function that inserts its <script>.

     The rule: never while the page is still loading (the load event, or 3.5
     seconds for a page that is slow to finish - as it has always been), and
     then as soon as the visitor does something: a touch, a key, the mouse.
     Someone who only reads gets them ten seconds after the load. Both
     scripts used to start with the load itself; measured on the home page
     they were two thirds of the time the page could not answer a tap while
     starting up, for work nobody was waiting for. `fbq` and `ttq` queue every
     call from the first line of the page, so no event is lost - only the two
     downloads move.

     Two visitors keep the old timing, straight after the load:
       - one who arrives from an ad (?fbclid= or ?ttclid= in the address): the
         pixel reads the click id from the address of the page it starts on,
         so it must start before the visitor moves on to another page;
       - everyone, when PIXELS_WAIT_FOR_VISITOR=false (`wait` is false).

     Plain script on purpose: no Blade in it, and nothing that could end the
     <script> it is printed into. tests/js/pixelStart.test.js runs this file
     as it stands; keep this comment the only Blade here.

     Tailwind reads this file for class names like every other view. A
     variable that shared its name with one of the shop's CSS classes, negated
     with an exclamation mark, read to it as that class marked important, and
     it wrote a second copy of every rule of the class into the stylesheet
     (3.5 KB). Keep the names words that are not classes of the shop - and
     that is why the name itself is not spelled out here. --}}
function (w, d, wait) {
    var jobs = [], loaded = false, started = false,
        visitor = !wait || /[?&](fbclid|ttclid)=/.test(w.location.search),
        signs = ['pointerdown', 'touchstart', 'keydown', 'wheel', 'mousemove'],
        how = { capture: true, passive: true };
    function go() {
        if (started || !loaded || !visitor) { return; }
        started = true;
        for (var i = 0; i < jobs.length; i++) {
            try { jobs[i](); } catch (e) {}
        }
        jobs = [];
    }
    function seen() {
        for (var i = 0; i < signs.length; i++) { w.removeEventListener(signs[i], seen, how); }
        visitor = true;
        go();
    }
    function ready() {
        if (loaded) { return; }
        loaded = true;
        if (!visitor) { w.setTimeout(seen, 10000); }
        go();
    }
    if (!visitor) {
        for (var i = 0; i < signs.length; i++) { w.addEventListener(signs[i], seen, how); }
    }
    if (d.readyState === 'complete') { ready(); } else { w.addEventListener('load', ready); w.setTimeout(ready, 3500); }
    return function (job) {
        if (started) {
            try { job(); } catch (e) {}
        } else {
            jobs.push(job);
        }
    };
}
