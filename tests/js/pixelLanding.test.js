import { test } from 'node:test';
import assert from 'node:assert/strict';
import { build } from 'esbuild';
import { fileURLToPath } from 'node:url';
import vm from 'node:vm';

// The real pixelService, with axios swapped for a recorder and a stand-in
// window carrying the two pixels and what master.blade.php prints.
const bundle = (await build({
    entryPoints: [fileURLToPath(new URL('../../resources/js/services/pixelService.js', import.meta.url))],
    bundle: true,
    platform: 'node',
    format: 'cjs',
    write: false,
    logLevel: 'silent',
    plugins: [{
        name: 'axios-recorder',
        setup(builder) {
            builder.onResolve({ filter: /^axios$/ }, () => ({ path: 'axios', namespace: 'stub' }));
            builder.onLoad({ filter: /.*/, namespace: 'stub' }, () => ({
                contents: 'export default { post: (url, body) => { globalThis.posts.push({ url, body }); return Promise.resolve(); } };',
                loader: 'js',
            }));
        },
    }],
})).outputFiles[0].text;

function load(landing) {
    const sandbox = { posts: [], fbq: [], ttq: [] };
    const window = {
        __BOOT_PIXEL__: { id: '1234567890123456', currency: 'BDT', content_id: 'id' },
        __LANDING_EVENTS__: landing,
        fbq: (...args) => sandbox.fbq.push(args),
        ttq: { track: (...args) => sandbox.ttq.push(args) },
        crypto: { randomUUID: () => 'browser-' + (sandbox.fbq.length + 1) },
        location: { href: 'https://suglow.com/product/serum' },
    };
    const module = { exports: {} };
    vm.runInNewContext(bundle, { module, exports: module.exports, window, globalThis: sandbox, posts: sandbox.posts });
    sandbox.service = module.exports.default;

    return sandbox;
}

const serum = { id: 7, sku: 'SERUM1', flat_price: 500 };

test('the landing product reuses the id the server reported it under, and is not mirrored again', () => {
    const run = load({ view_content: { id: 'vc-server-1', product_id: 7 } });

    run.service.viewContent(serum);

    assert.equal(run.fbq[0][1], 'ViewContent');
    assert.equal(run.fbq[0][3].eventID, 'vc-server-1');
    assert.equal(run.ttq[0][2].event_id, 'vc-server-1');
    assert.equal(run.posts.length, 0, 'the server already has this one');
});

test('later product views are the browser\'s own events, mirrored as before', () => {
    const run = load({ view_content: { id: 'vc-server-1', product_id: 7 } });

    run.service.viewContent(serum);
    run.service.viewContent(serum);
    run.service.viewContent({ id: 9, flat_price: 300 });

    assert.notEqual(run.fbq[1][3].eventID, 'vc-server-1', 'the landing id is used once');
    assert.notEqual(run.fbq[2][3].eventID, 'vc-server-1');
    assert.equal(run.posts.length, 2);
    assert.equal(run.posts[0].body.event, 'ViewContent');
    assert.equal(run.posts[0].body.event_id, run.fbq[1][3].eventID);
});

test('a landing id for another product is not taken', () => {
    const run = load({ view_content: { id: 'vc-server-1', product_id: 99 } });

    run.service.viewContent(serum);

    assert.notEqual(run.fbq[0][3].eventID, 'vc-server-1');
    assert.equal(run.posts.length, 1);
});

test('without a landing plan nothing changes', () => {
    const run = load(undefined);

    run.service.viewContent(serum);

    assert.equal(run.fbq.length, 1);
    assert.equal(run.posts.length, 1);
    assert.equal(run.posts[0].body.product_id, 7);
});
