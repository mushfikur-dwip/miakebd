import { test } from 'node:test';
import assert from 'node:assert/strict';
import afterPaint from '../../resources/js/services/afterPaint.js';

// A fake frame loop: rAF callbacks run "before the paint", timeouts after.
function frames() {
    const log = [];
    const rafs = [];
    const timeouts = [];
    return {
        log,
        raf: (cb) => rafs.push(cb),
        timeout: (cb) => timeouts.push(cb),
        frame() {
            rafs.splice(0).forEach((cb) => cb());
            log.push('paint');
            timeouts.splice(0).forEach((cb) => cb());
        },
    };
}

test('runs the callback after the next paint, not before', () => {
    const f = frames();
    afterPaint(() => f.log.push('swiper'), f);
    assert.deepEqual(f.log, []);
    f.frame();
    assert.deepEqual(f.log, ['paint', 'swiper']);
});

test('a cancelled callback never runs', () => {
    const f = frames();
    const cancel = afterPaint(() => f.log.push('swiper'), f);
    cancel();
    f.frame();
    assert.deepEqual(f.log, ['paint']);
});

test('without requestAnimationFrame it still runs, on the next task', () => {
    const queued = [];
    afterPaint(() => queued.push('ran'), { raf: undefined, timeout: (cb) => cb() });
    assert.deepEqual(queued, ['ran']);
});
