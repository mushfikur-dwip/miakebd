import fs from 'node:fs/promises';
import vm from 'node:vm';
import { parse } from '@vue/compiler-sfc';
import { transform } from 'esbuild';
import * as quantityControls from '../../../resources/js/components/frontend/components/quantityControl.js';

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
        require(path) {
            if (path.endsWith('/quantityControl')) return quantityControls;
            if (path.endsWith('/alertService')) return { error() {} };
            return {};
        },
    });
    return module.exports.default;
}
