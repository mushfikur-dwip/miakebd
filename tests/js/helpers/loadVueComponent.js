import fs from 'node:fs/promises';
import vm from 'node:vm';
import { parse } from '@vue/compiler-sfc';
import { transform } from 'esbuild';
import * as quantityControls from '../../../resources/js/components/frontend/components/quantityControl.js';
import couponHoldModule from '../../../resources/js/composables/couponHold.js';

// The real hold, so a test can watch a code survive one component and reach the
// next. Flagged as an ES module, so esbuild's interop hands the component the
// default export itself rather than wrapping it again.
const couponHold = { __esModule: true, default: couponHoldModule };

// Exercise the real component methods. Browser-only imports are substituted;
// the shared quantity rules remain the production implementation.
export async function loadVueComponent(url) {
    const source = await fs.readFile(url, 'utf8');
    const { descriptor, errors } = parse(source, { filename: url.pathname });
    if (errors.length) throw errors[0];
    const { code } = await transform(descriptor.script.content, { format: 'cjs', loader: 'js' });
    const module = { exports: {} };
    vm.runInNewContext(code, {
        module,
        exports: module.exports,
        // Browser globals a method may build a request from.
        FormData: globalThis.FormData,
        File: globalThis.File,
        URL: globalThis.URL,
        // A fresh vm context has no timers; the short feedback states (the
        // "Added" button, the quantity pop) set one.
        setTimeout: globalThis.setTimeout,
        clearTimeout: globalThis.clearTimeout,
        require(path) {
            if (path.endsWith('/quantityControl')) return quantityControls;
            if (path.endsWith('/couponHold')) return couponHold;
            if (path.endsWith('/alertService')) return { error() {}, success() {}, warning() {} };
            return {};
        },
    });
    return module.exports.default;
}
