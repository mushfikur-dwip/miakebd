import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import vm from 'node:vm';
import { transform } from 'esbuild';
import { parse } from '@vue/compiler-sfc';

// What a picture inside a link is called on the home page (2026-11-11, the two
// naming items on PageSpeed's accessibility list).
//
// 1. A tile that prints its name under its picture - the category tiles, the
//    brand logos - gave the picture the same name again as alt text, so a
//    screen reader said "Sunscreen, Sunscreen" for one link (PageSpeed: "image
//    elements have [alt] attributes that are redundant text", 29 pictures).
//    The picture says nothing the words do not: it is alt="" now and the link
//    is named once, by its words.
//
// 2. A hero slide without a title was called "Suglow" - the name of the two
//    logo links, which lead to the home page while the slide leads to a
//    category (PageSpeed: "identical links have the same purpose"). The
//    slide's picture is the whole link, so its alt text is the link's name:
//    it says where the slide leads now.

const folder = new URL('../../resources/js/components/frontend/home/', import.meta.url);
const ELEMENT = 1, TEXT = 2, INTERPOLATION = 5, ATTRIBUTE = 6, DIRECTIVE = 7;

function* below(node) {
    for (const child of node.children ?? []) {
        yield child;
        yield* below(child);
    }
}

const fixed = (element, name) => element.props.find(prop => prop.type === ATTRIBUTE && prop.name === name);
const bound = (element, name) => element.props.find(prop => prop.type === DIRECTIVE && prop.name === 'bind' && prop.arg?.content === name);

// Every link in the home page's templates: what it prints, and its pictures
// with what they are called (:alt="..." -> says, alt="..." -> reads).
const links = [];

for (const name of (await fs.readdir(folder)).filter(name => name.endsWith('.vue')).sort()) {
    const { descriptor } = parse(await fs.readFile(new URL(name, folder), 'utf8'));

    for (const node of below(descriptor.template.ast)) {
        if (node.type !== ELEMENT || !['a', 'router-link', 'component'].includes(node.tag)) continue;
        const inside = [...below(node)];
        links.push({
            file: name,
            where: `${name}:${node.loc.start.line}`,
            words: [
                ...inside.filter(part => part.type === INTERPOLATION).map(part => part.content.content.trim()),
                ...inside.filter(part => part.type === TEXT && part.content.trim()).map(part => part.content.trim()),
            ],
            labelled: Boolean(fixed(node, 'aria-label') || bound(node, 'aria-label')),
            pictures: inside.filter(part => part.type === ELEMENT && part.tag === 'img').map(img => ({
                line: img.loc.start.line,
                says: bound(img, 'alt')?.exp.content.trim() ?? null,
                reads: fixed(img, 'alt')?.value?.content ?? (fixed(img, 'alt') ? '' : null),
            })),
        });
    }
}

test('a tile that prints its name does not say it a second time through its picture', () => {
    assert.deepEqual(
        links.flatMap(link => link.pictures
            .filter(picture => picture.says && link.words.includes(picture.says))
            .map(picture => `${link.file}:${picture.line} the picture is called {{ ${picture.says} }}, which the link prints as well`)),
        [],
    );

    // The two tiles PageSpeed listed: the picture is silent, the words name the link.
    const silent = links.filter(link => link.words.length > 0 && link.pictures.some(picture => picture.reads === '')).map(link => link.file);
    for (const file of ['CategoryComponent.vue', 'ProductBrandComponent.vue']) {
        assert.ok(silent.includes(file), `${file}: the tile's picture is alt=""`);
    }
});

test('a picture that is all a link has gives the link its name', () => {
    const pictureOnly = links.filter(link => link.words.length === 0 && !link.labelled && link.pictures.length > 0);
    assert.ok(pictureOnly.some(link => link.file === 'SliderComponent.vue'), 'the hero slide is such a link');
    assert.deepEqual(
        pictureOnly.filter(link => !link.pictures.some(picture => picture.says || picture.reads)).map(link => `${link.where} has no name`),
        [],
    );
});

// ------------------------------------------------------------ the hero slide

async function script(file, modules, globals = {}) {
    const source = await fs.readFile(file, 'utf8');
    const code = file.pathname.endsWith('.vue') ? parse(source).descriptor.script.content : source;
    const module = { exports: {} };
    vm.runInNewContext((await transform(code, { format: 'cjs' })).code, {
        module, exports: module.exports, require: modules, URL, ...globals,
    });
    return module.exports.default;
}

// The shop's own link reader, on the shop's own address.
const linkService = await script(new URL('../../resources/js/services/linkService.js', import.meta.url), () => ({}), {
    window: { location: { origin: 'https://suglow.com' } },
});
const slider = await script(new URL('SliderComponent.vue', folder), request => (request.endsWith('/linkService') ? linkService : {}));
const called = slide => slider.methods.slideName.call({ safeLink: slider.methods.safeLink }, slide);

test('the hero picture is called what slideName() says', () => {
    const hero = links.find(link => link.file === 'SliderComponent.vue' && link.pictures.length > 0);
    assert.equal(hero.pictures[0].says, 'slideName(slider)');
});

test('a hero slide is called by its title, or else by where it leads', () => {
    assert.equal(called({ title: 'Winter glow sale', link: '/product-category/baby-care' }), 'Winter glow sale');
    assert.equal(called({ title: '', link: '/product-category/baby-care' }), 'Baby care');
    assert.equal(called({ title: null, link: 'https://suglow.com/product-category/baby-care/' }), 'Baby care');
    assert.equal(called({ link: '/brand/dot-key?sort=new#top' }), 'Dot key');
    assert.equal(called({ link: 'https://example.com/offers/eid_sale' }), 'Eid sale');
});

test('a slide that leads nowhere in particular keeps the shop name', () => {
    for (const link of [undefined, null, '', '/', 'https://suglow.com', 'example.com', 'javascript:alert(1)']) {
        assert.equal(called({ link }), 'Suglow', `link ${JSON.stringify(link)}`);
    }
});

test('a link typed with a stray percent sign still names the slide', () => {
    assert.equal(called({ link: '/product-category/100%-pure' }), '100% pure');
});
