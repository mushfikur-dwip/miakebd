import { test } from 'node:test';
import assert from 'node:assert/strict';
import { build } from 'esbuild';
import { fileURLToPath } from 'node:url';
import vm from 'node:vm';

// The settings the page carries (window.__BOOT_SETTING__) answer every plain
// request for them while the page is starting (2026-11-13).
//
// They used to answer the first one only. The layout asks for the settings
// four or five times as it starts (DefaultComponent, the nav bar, the mobile
// account menu...), so the later ones went to the network - on PageSpeed at
// 2.8 s - and the language requests waited for that answer before they could
// even start. An explicit request (a language switch, with a payload) still
// goes to the network, and so does a plain one made long after the start (the
// admin saving the site settings).

const bundle = (await build({
    entryPoints: [fileURLToPath(new URL('../../resources/js/store/modules/frontend/frontendSetting.js', import.meta.url))],
    bundle: true,
    platform: 'node',
    format: 'cjs',
    write: false,
    logLevel: 'silent',
    plugins: [{
        name: 'stubs',
        setup(builder) {
            builder.onResolve({ filter: /^axios$|appService/ }, (args) => ({ path: args.path, namespace: 'stub' }));
            builder.onLoad({ filter: /.*/, namespace: 'stub' }, (args) => ({
                contents: args.path === 'axios'
                    ? 'export default { get: (url) => { globalThis.asked.push(url); return Promise.resolve({ data: { data: { from: "network" } } }); } };'
                    : 'export default { requestHandler: (p) => "?" + Object.keys(p).map((k) => k + "=" + p[k]).join("&") };',
                loader: 'js',
            }));
        },
    }],
})).outputFiles[0].text;

function page({ boot = { site_name: 'Suglow', site_default_language: '1' } } = {}) {
    const run = { asked: [], now: 0, committed: [] };
    const module = { exports: {} };
    vm.runInNewContext(bundle, {
        module, exports: module.exports, globalThis: run,
        window: { __BOOT_SETTING__: boot },
        performance: { now: () => run.now },
        Promise,
    });
    const store = module.exports.frontendSetting;
    run.dispatch = (payload) => store.actions.lists({ commit: (name, value) => run.committed.push(value) }, payload);
    return run;
}

test('every plain request while the page starts is answered by the settings the page carries', async () => {
    const p = page();

    const answers = [];
    for (let i = 0; i < 5; i++) {
        p.now = i * 400;
        answers.push(await p.dispatch());
    }

    assert.deepEqual(p.asked, [], 'nothing went to the network');
    for (const answer of answers) assert.equal(answer.data.data.site_name, 'Suglow');
    assert.equal(p.committed.length, 5);
});

test('a request with a payload - a language switch - still goes to the network', async () => {
    const p = page();

    await p.dispatch();
    await p.dispatch({ language: 2 });

    assert.deepEqual(p.asked, ['frontend/setting?language=2']);
});

test('a plain request long after the start - the admin saving the settings - goes to the network', async () => {
    const p = page();

    await p.dispatch();
    p.now = 30000;
    const answer = await p.dispatch();

    assert.deepEqual(p.asked, ['frontend/setting']);
    assert.equal(answer.data.data.from, 'network');
});

test('without settings in the page, the first request goes to the network and the others share it', async () => {
    const p = page({ boot: null });

    await Promise.all([p.dispatch(), p.dispatch(), p.dispatch()]);

    assert.deepEqual(p.asked, ['frontend/setting']);
});
