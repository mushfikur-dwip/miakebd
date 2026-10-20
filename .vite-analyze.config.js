// Temporary analysis config (not shipped): same chunking, no write, logs module sizes per chunk.
import base from './vite.config.js';
import { writeFileSync } from 'node:fs';
import zlib from 'node:zlib';
export default (env) => {
    const cfg = base(env);
    cfg.build.write = false;
    cfg.plugins.push({
        name: 'analyze',
        generateBundle(_, bundle) {
            const out = {};
            for (const [name, c] of Object.entries(bundle)) {
                if (c.type !== 'chunk') continue;
                out[name] = {
                    isEntry: c.isEntry,
                    imports: c.imports,
                    dynamicImports: c.dynamicImports.length,
                    modules: Object.entries(c.modules)
                        .map(([id, m]) => [id.replace(/^.*miakebd[\\/]/, ''), m.renderedLength, zlib.gzipSync(m.code || '', { level: 9 }).length])
                        .sort((a, b) => b[2] - a[2]),
                };
            }
            writeFileSync(process.env.ANALYZE_OUT, JSON.stringify(out));
        },
    });
    return cfg;
};
