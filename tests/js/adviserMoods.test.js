import { test } from 'node:test';
import assert from 'node:assert/strict';
import { createMoods, NOTING_MS, TICK_MS, ONCE_MS, STILL_MS } from '../../resources/js/services/adviser/adviserMoods.js';

// What the mascot's portrait is doing (2026-12-05), walked through the
// design's situations table on a fake clock. One pose at a time; a newer
// event replaces the running one; the animation never decides anything.

function machine(options = {}) {
    const clock = { at: 1000 };
    const moods = createMoods({ now: () => clock.at, ...options });

    return { moods, clock, after: (ms, event = 'tick', detail) => { clock.at += ms; return moods.send(event, detail); } };
}

test('she stands by until something happens', () => {
    const { moods } = machine();

    assert.deepEqual(moods.state(), { pose: 'idle', loop: true, still: false, tick: false });
});

test('the first open of a visit waves hello once, then stands by', () => {
    const { moods, after } = machine();

    assert.deepEqual(moods.send('open'), { pose: 'hello', loop: false, still: false, tick: false });
    assert.equal(after(0, 'ended', 'hello').pose, 'idle');
    assert.equal(moods.state().loop, true);

    // A second open in the same visit does not wave again.
    assert.equal(moods.send('open').pose, 'idle');
});

test('a hello whose clip never reports its end still goes back to standing by', () => {
    const { moods, after } = machine();

    moods.send('open');
    assert.equal(after(ONCE_MS - 1).pose, 'hello');
    assert.equal(after(1).pose, 'idle');
});

test('typing makes her write, until 1.5 seconds after the last key', () => {
    const { moods, after } = machine();

    moods.send('key');
    assert.deepEqual(after(400, 'key'), { pose: 'noting', loop: true, still: false, tick: false });
    assert.equal(NOTING_MS, 1500);
    assert.equal(after(1499).pose, 'noting');
    assert.equal(after(1).pose, 'idle');
});

test('a sent message pops the gold tick for one beat', () => {
    const { moods, after } = machine();

    moods.send('key');
    const sent = moods.send('sent');

    assert.equal(sent.tick, true);
    assert.equal(sent.pose, 'idle');
    assert.equal(after(TICK_MS - 1).tick, true);
    assert.equal(after(1).tick, false);
});

test('she thinks while an answer is fetched, for as long as it takes', () => {
    const { moods, after } = machine();

    assert.deepEqual(moods.send('waiting'), { pose: 'thinking', loop: true, still: false, tick: false });
    assert.equal(after(60000).pose, 'thinking');
});

test('an answer with products is presented once, then she stands by', () => {
    const { moods, after } = machine();

    moods.send('waiting');
    assert.deepEqual(moods.send('answer', 'found'), { pose: 'found', loop: false, still: false, tick: false });
    assert.equal(after(0, 'ended', 'found').pose, 'idle');
});

test('showing the way to a person plays once and then holds', () => {
    for (const mood of ['handover', 'caring']) {
        const { moods, after } = machine();

        moods.send('waiting');
        assert.deepEqual(moods.send('answer', mood), { pose: mood, loop: false, still: false, tick: false });
        assert.deepEqual(after(0, 'ended', mood), { pose: mood, loop: false, still: true, tick: false });
        assert.equal(after(120000).pose, mood, 'she holds it');
    }
});

test('a mood the server never sends is not played', () => {
    const { moods } = machine();

    moods.send('waiting');
    assert.equal(moods.send('answer', 'dance').pose, 'idle');
});

test('adding one of her products to the cart gets a thumbs-up, once', () => {
    const { moods, after } = machine();

    assert.deepEqual(moods.send('added'), { pose: 'celebrate', loop: false, still: false, tick: false });
    assert.equal(after(0, 'ended', 'celebrate').pose, 'idle');
});

test('no connection shows the puzzled still until something else happens', () => {
    const { moods, after } = machine();

    moods.send('waiting');
    assert.deepEqual(moods.send('offline'), { pose: 'oops', loop: false, still: true, tick: false });
    assert.equal(after(120000).pose, 'oops');
    assert.equal(moods.send('key').pose, 'noting');
});

test('an answer that arrives mid-animation replaces it at once', () => {
    const { moods, after } = machine();

    moods.send('open');
    assert.equal(after(500, 'answer', 'found').pose, 'found');

    // ...and it gets its own full length, not what was left of the hello.
    assert.equal(after(ONCE_MS - 1).pose, 'found');
    assert.equal(after(1).pose, 'idle');
});

test('typing while an answer is on its way goes back to thinking, not to standing by', () => {
    const { moods, after } = machine();

    moods.send('waiting');
    assert.equal(moods.send('key').pose, 'noting');
    assert.equal(after(NOTING_MS).pose, 'thinking');
    assert.equal(moods.send('answer', 'found').pose, 'found');
});

test('the end of a clip that is no longer playing changes nothing', () => {
    const { moods, after } = machine();

    moods.send('open');
    moods.send('answer', 'found');
    assert.equal(after(0, 'ended', 'hello').pose, 'found');
});

test('reduced motion shows the matching still for every situation, never a clip', () => {
    const { moods, after } = machine({ reduced: true });
    const seen = [
        moods.state(), moods.send('open'), moods.send('key'), moods.send('sent'), moods.send('waiting'),
        moods.send('answer', 'found'), moods.send('added'), moods.send('answer', 'handover'),
        moods.send('answer', 'caring'), moods.send('offline'),
    ];

    assert.deepEqual(seen.map((state) => state.pose), ['idle', 'hello', 'noting', 'idle', 'thinking', 'found', 'celebrate', 'handover', 'caring', 'oops']);
    for (const state of seen) {
        assert.equal(state.still, true, state.pose);
    }

    // A still that stands for a once-only moment steps back after a beat.
    moods.send('added');
    assert.equal(after(STILL_MS - 1).pose, 'celebrate');
    assert.equal(after(1).pose, 'idle');
});

test('a phone that refuses to play clips is switched to stills for the rest of the visit', () => {
    const { moods } = machine();

    moods.send('open');
    assert.equal(moods.send('stills').still, true);
    assert.equal(moods.send('waiting').still, true);
});
