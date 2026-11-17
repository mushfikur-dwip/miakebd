import fs from 'node:fs/promises';
import vm from 'node:vm';
import { transform } from 'esbuild';
import { parse, compileTemplate } from '@vue/compiler-sfc';

// Helpers for testing an admin screen without a browser: its template
// compiles, every icon it names has a glyph, every label it prints exists in
// every language, and its methods run against stand-ins for the store and the
// services. (adminSectionsAudit.test.js does the same for the screens of the
// 2026-10-31 audit; these are the shared version for screens built since.)

const root = new URL('../../../', import.meta.url);

export const read = (file) => fs.readFile(new URL(file, root), 'utf8');

/** Compile errors of the screen's template; an empty list means it compiles. */
export async function templateErrors(file) {
    const { descriptor } = parse(await read(file));
    const compiled = compileTemplate({ filename: file, id: 'screen', source: descriptor.template.content, ssr: true, ssrCssVars: [] });

    return compiled.errors;
}

/** Icon classes the screen names that neither icon font has a glyph for. */
export async function missingIcons(file) {
    const iconly = await read('public/themes/default/fonts/iconly/iconly.min.css');
    const awesome = await read('public/themes/default/fonts/fontawesome/fontawesome.css');
    const families = new Set(['fa-solid', 'fa-regular', 'fa-brands', 'fa', 'fas', 'far', 'fab', 'fa-spin', 'fa-fw']);
    const source = await read(file);
    const missing = [];

    for (const cls of new Set(source.match(/\blab-[a-z0-9-]+/g) || [])) {
        // lab-font-size-* are sizing utilities from custom.css, not glyphs.
        if (/^lab-font-/.test(cls)) continue;
        if (!iconly.includes('.' + cls + ':')) missing.push(cls);
    }
    for (const cls of new Set(source.match(/\bfa-[a-z0-9-]+/g) || [])) {
        if (families.has(cls)) continue;
        if (!awesome.includes('.' + cls + ':') && !awesome.includes('.' + cls + ',')) missing.push(cls);
    }

    return missing;
}

/** Every `section.key` the screen passes to $t() for the given sections. */
export async function labelsUsed(file, sections) {
    const source = await read(file);
    const pattern = new RegExp(`["'\`]((?:${sections.join('|')})\\.[a-z0-9_]+)["'\`]`, 'g');

    return [...new Set([...source.matchAll(pattern)].map((match) => match[1]))];
}

/** The labels of that list which a language file does not have. */
export async function missingLabels(language, labels) {
    const json = JSON.parse(await read(`resources/js/languages/${language}.json`));

    return labels.filter((label) => {
        const [section, key] = label.split('.');
        return typeof json[section]?.[key] !== 'string' || json[section][key] === '';
    });
}

/**
 * The component's script, with its imports replaced by `modules` (keyed by
 * the imported file's base name). Anything not listed is a stub component.
 */
export async function loadScript(file, modules = {}) {
    const { descriptor } = parse(await read(file));
    const module = { exports: {} };

    vm.runInNewContext((await transform(descriptor.script.content, { format: 'cjs', loader: 'js' })).code, {
        module,
        exports: module.exports,
        // A screen's short timers (a "Saved" tick that fades, a search that
        // waits for the typing to stop) must not hold a finished test open.
        setTimeout: (fn, ms) => {
            const timer = globalThis.setTimeout(fn, ms);
            timer.unref?.();
            return timer;
        },
        clearTimeout: globalThis.clearTimeout,
        require(path) {
            const name = path.split('/').pop().replace(/[.](js|vue)$/, '');
            if (name in modules) {
                const found = modules[name];
                return found && found.__esModule ? found : { __esModule: true, default: found, ...found };
            }

            return { __esModule: true, default: { render: () => null } };
        },
    });

    return module.exports.default;
}

/** A component instance without Vue: data, methods, live computed getters, recorded emits. */
export function instance(component, { store, props = {}, route = { query: {} } } = {}) {
    const emitted = [];
    const ctx = {
        $t: (key, values) => (values ? `${key} ${JSON.stringify(values)}` : key),
        $store: store,
        $route: route,
        $emit: (name, ...args) => emitted.push([name, ...args]),
        $nextTick: (fn) => (fn ? fn() : Promise.resolve()),
        emitted,
    };

    Object.assign(ctx, props);
    Object.assign(ctx, component.data ? component.data.call(ctx) : {});
    for (const [name, fn] of Object.entries(component.methods || {})) {
        ctx[name] = fn.bind(ctx);
    }
    for (const [name, fn] of Object.entries(component.computed || {})) {
        Object.defineProperty(ctx, name, { get: () => fn.call(ctx), configurable: true });
    }

    return ctx;
}

/** A store stand-in: getters by name, and every dispatch recorded and answered by `answer(name, payload)`. */
export function fakeStore(getters = {}, answer = () => ({ data: { data: null } })) {
    const dispatched = [];
    const committed = [];

    return {
        getters,
        dispatched,
        committed,
        dispatch(name, payload) {
            dispatched.push([name, payload]);
            try {
                return Promise.resolve(answer(name, payload));
            } catch (error) {
                return Promise.reject(error);
            }
        },
        commit(name, payload) {
            committed.push([name, payload]);
        },
    };
}

/** Lets every pending promise callback run. */
export const settle = () => new Promise((resolve) => setTimeout(resolve, 0));
