import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

// Every admin sidebar link must open a page the browser app knows. Customer
// Follow-up went live with its menu row and its API but without its page in
// the JavaScript: clicking it showed the app's own "404 not found".

const root = fileURLToPath(new URL('../../', import.meta.url));

/** Sidebar urls written by MenuTableSeeder and every migration that inserts menus. */
function menuUrls(phpSources) {
    const urls = new Set();
    for (const source of phpSources) {
        for (const match of source.matchAll(/'url'\s*=>\s*'([^']+)'/g)) {
            if (match[1] !== '#') {
                urls.add(match[1]);
            }
        }
    }

    return [...urls];
}

/** Top-level admin paths declared by the router. */
function adminPaths(jsSources) {
    const paths = new Set();
    for (const source of jsSources) {
        for (const match of source.matchAll(/path:\s*["'`](\/admin\/[^"'`]+)["'`]/g)) {
            paths.add(match[1]);
        }
    }

    return paths;
}

function missingPages(phpSources, jsSources) {
    const paths = adminPaths(jsSources);

    return menuUrls(phpSources).filter((url) => !paths.has('/admin/' + url));
}

function repoSources() {
    const migrations = path.join(root, 'database/migrations');
    const php = [path.join(root, 'database/seeders/MenuTableSeeder.php'), ...fs.readdirSync(migrations).map((file) => path.join(migrations, file))]
        .map((file) => fs.readFileSync(file, 'utf8'))
        .filter((source) => /DB::table\('menus'\)|class MenuTableSeeder/.test(source));

    // The modules, and index.js itself: the dashboard route is declared there.
    const modules = path.join(root, 'resources/js/router/modules');
    const js = [
        ...fs.readdirSync(modules).map((file) => fs.readFileSync(path.join(modules, file), 'utf8')),
        fs.readFileSync(path.join(root, 'resources/js/router/index.js'), 'utf8'),
    ];

    return { php, js };
}

test('a sidebar link without a page is caught', () => {
    const php = ["DB::table('menus')->insert(['url' => 'customer-follow-up', 'parent' => 3]);", "['url' => '#']"];
    const js = ['export default [{ path: "/admin/customer", component: X }];'];

    assert.deepEqual(missingPages(php, js), ['customer-follow-up']);
});

test('every admin sidebar link opens a page the router knows', () => {
    const { php, js } = repoSources();

    assert.ok(menuUrls(php).length > 20, 'the menu sources were found');
    assert.deepEqual(missingPages(php, js), []);
});

test('the router registers every route module it is given', () => {
    const index = fs.readFileSync(path.join(root, 'resources/js/router/index.js'), 'utf8');
    const modules = fs.readdirSync(path.join(root, 'resources/js/router/modules')).map((file) => file.replace(/\.js$/, ''));

    for (const name of modules) {
        assert.match(index, new RegExp(`import ${name} from "\\./modules/${name}"`), `${name} is imported`);
        assert.match(index, new RegExp(`^\\s*${name},?$`, 'm'), `${name} is in the route list`);
    }
});
