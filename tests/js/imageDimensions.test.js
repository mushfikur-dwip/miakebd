import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';

// Layout shift (PageSpeed Insights mobile, 11 Nov): the images that are in the
// page before anything is scrolled carried no width/height, so the browser had
// nothing to reserve and the header, the drawers and the empty cart jumped once
// the files arrived. The attributes only state the natural ratio - the CSS
// classes keep deciding the drawn size.
const root = new URL('../../', import.meta.url);
const read = file => fs.readFile(new URL(file, root), 'utf8');
const layouts = 'resources/js/components/layouts/frontend/';

// Every <img> tag of a file, as its attribute text.
const images = source => [...source.matchAll(/<img\b([\s\S]*?)>/g)].map(match => match[1].replace(/\s+/g, ' ').trim());
const withClass = (source, needle) => images(source).filter(attrs => {
    const found = attrs.match(/class="([^"]*)"/);
    return found && found[1].includes(needle);
});

test('the shop logo reserves its 800x450 box in the header and both drawers', async () => {
    const files = ['FrontendNavBarComponent', 'FrontendMobileSideBarComponent', 'FrontendMobileAccountComponent'];
    let seen = 0;
    for (const name of files) {
        const source = await read(`${layouts}${name}.vue`);
        const logos = withClass(source, 'w-28 sm:w-32');
        assert.ok(logos.length > 0, `${name} has the logo`);
        for (const attrs of logos) {
            assert.match(attrs, /width="800"/, `${name}: ${attrs}`);
            assert.match(attrs, /height="450"/, `${name}: ${attrs}`);
            // The class sets only the width, so the height must stay free or
            // the 800x450 attributes would stretch the logo. object-contain
            // keeps a re-uploaded logo of another shape letterboxed inside
            // the reserved box instead of stretched, as the footer's is.
            assert.match(attrs, /class="[^"]*\bh-auto\b/, `${name}: ${attrs}`);
            assert.match(attrs, /class="[^"]*\bobject-contain\b/, `${name}: ${attrs}`);
            seen++;
        }
    }
    assert.equal(seen, 4, 'header, phone search sheet, menu drawer, account drawer');
});

test('the footer logo reserves the same box', async () => {
    const [logo] = withClass(await read(`${layouts}FrontendFooterComponent.vue`), 'w-32 h-auto');
    assert.match(logo, /width="800"/);
    assert.match(logo, /height="450"/);
});

test('the language flags reserve their 16x16 box', async () => {
    for (const name of ['FrontendNavBarComponent', 'FrontendMobileSideBarComponent']) {
        const source = await read(`${layouts}${name}.vue`);
        const flags = images(source).filter(attrs => /alt="(language|flags)"/.test(attrs));
        assert.equal(flags.length, 2, `${name} has both flags`);
        for (const attrs of flags) {
            assert.match(attrs, /width="16"/, `${name}: ${attrs}`);
            assert.match(attrs, /height="16"/, `${name}: ${attrs}`);
        }
    }
});

test('the empty-cart art reserves its square box', async () => {
    const [art] = withClass(await read(`${layouts}FrontendCartComponent.vue`), 'art-float');
    assert.match(art, /width="420"/);
    assert.match(art, /height="420"/);
    assert.match(art, /class="[^"]*\bh-auto\b/);
});
