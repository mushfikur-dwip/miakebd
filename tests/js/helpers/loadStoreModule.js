import { build } from 'esbuild';
import { fileURLToPath } from 'node:url';
import vm from 'node:vm';

// Bundle the real Vuex module, substituting only browser/API dependencies.
// This exercises actions and mutations together without a browser or database.
export async function loadStoreModule(url, dependencies = {}, globals = {}) {
    const result = await build({
        entryPoints: [fileURLToPath(url)],
        bundle: true,
        platform: 'node',
        format: 'cjs',
        write: false,
        logLevel: 'silent',
        plugins: [{
            name: 'store-test-dependencies',
            setup(builder) {
                builder.onResolve({ filter: /(?:^|\/)(?:axios|appService|alertService|i18n)(?:\.js)?$/ }, (args) => ({
                    path: args.path.split('/').pop().replace(/\.js$/, ''),
                    namespace: 'test-dependency',
                }));
                builder.onLoad({ filter: /.*/, namespace: 'test-dependency' }, (args) => ({
                    contents: `export default globalThis.testDependencies[${JSON.stringify(args.path)}];`,
                    loader: 'js',
                }));
            },
        }],
    });

    const module = { exports: {} };
    vm.runInNewContext(result.outputFiles[0].text, {
        module,
        exports: module.exports,
        ...globals,
        testDependencies: {
            axios: {},
            appService: { requestHandler: () => '' },
            alertService: { warning() {} },
            i18n: { global: { t: (key) => key } },
            ...dependencies,
        },
    });
    return module.exports;
}

export function storeContext(module, rootState = {}) {
    const state = structuredClone(module.state);
    const context = {
        state,
        rootState,
        commit(name, payload) {
            module.mutations[name](state, payload);
        },
        dispatch(name, payload) {
            return Promise.resolve(module.actions[name](context, payload));
        },
    };
    return context;
}
