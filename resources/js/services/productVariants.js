/**
 * The variants of a product being added (Add Product form, 2026-12-11).
 *
 * The owner ticks values per variant type - sizes, colours - and every
 * combination becomes one row with its own price and SKU. Everything here is
 * plain data in, plain data out, so the rules can be tested without a browser:
 * which rows exist, what each shows, what is sent, and which row a server
 * error belongs to.
 *
 * A row's key is its option ids joined with "-", types in attribute-id order.
 * That is the order the server lays the variation tree out in, so "S / Red"
 * here is Size > Color there.
 */

/** The server's cap (ProductRequest::MAX_VARIATIONS). */
export const MAX_VARIANTS = 100;

/**
 * Values this shop sells in all the time, offered as chips even before they
 * exist in Settings > Product Attributes (owner, 2026-12-11: "in
 * recommendation keep 50 ml, 100 ml, 200 ml"). Ticking one saves it to
 * Settings first, then ticks it.
 *
 * "aliases" are the type names the values belong under, first match wins:
 * a shop with a Volume type gets them there, otherwise under Size.
 */
export const SUGGESTED_TYPES = [
    { name: 'Size', aliases: ['volume', 'size', 'sizes', 'সাইজ'], values: ['50 ml', '100 ml', '200 ml'] },
];

/** "50 ML", "50ml" and "50 ml" are one value. */
export function sameName(a, b) {
    const plain = text => String(text ?? '').toLowerCase().replace(/\s+/g, '');
    return plain(a) === plain(b);
}

/**
 * What to recommend, given the types Settings has: per recommended type, the
 * values its home type lacks. attributeId is null when no such type exists
 * yet (ticking a value then makes the type too). Types with nothing left to
 * offer are left out.
 *
 * @returns {Array<{type:string, attributeId:?number, values:string[]}>}
 */
export function suggestions(attributes, suggested = SUGGESTED_TYPES) {
    const list = attributes || [];

    return suggested.map(type => {
        let home = null;
        for (const alias of type.aliases) {
            home = list.find(attribute => sameName(attribute.name, alias)) || null;
            if (home) break;
        }
        const has = home ? (home.options || []) : [];
        return {
            type: type.name,
            attributeId: home ? home.id : null,
            values: type.values.filter(value => !has.some(option => sameName(option.name, value))),
        };
    }).filter(entry => entry.values.length > 0);
}

/** A price the server will take: above zero, up to 13 digits and 6 decimals (App\Rules\IniAmount). */
export function validPrice(value) {
    const text = String(value ?? '').trim();
    return /^\d{1,13}(\.\d{1,6})?$/.test(text) && Number(text) > 0;
}

/**
 * The types that have at least one ticked value, oldest type first, each with
 * its ticked values in Settings order.
 *
 * @param {Array<{id:number,name:string,options:Array<{id:number,name:string}>}>} attributes
 * @param {Object<string, number[]>} ticked option ids per attribute id
 */
export function chosenGroups(attributes, ticked) {
    return [...(attributes || [])]
        .sort((a, b) => a.id - b.id)
        .map(attribute => {
            const ids = new Set((ticked?.[attribute.id] || []).map(Number));
            return { id: attribute.id, name: attribute.name, options: (attribute.options || []).filter(option => ids.has(Number(option.id))) };
        })
        .filter(group => group.options.length > 0);
}

/** Every combination of the chosen groups, first type outermost: S/Red, S/Blue, M/Red ... */
export function combinations(groups) {
    if (!groups || groups.length === 0) return [];

    let rows = [{ options: [], parts: [] }];
    for (const group of groups) {
        rows = rows.flatMap(row => group.options.map(option => ({
            options: [...row.options, Number(option.id)],
            parts: [...row.parts, option.name],
        })));
    }

    return rows.map(row => ({ key: row.options.join('-'), options: row.options, parts: row.parts, label: row.parts.join(' / ') }));
}

/**
 * A row's typed price, or the nearest one it grew out of: after prices were
 * typed for S and M, ticking a colour turns "S" into "S / Red" and
 * "S / Blue", and both keep what was typed for S.
 */
function typedPrice(combination, state) {
    const own = state[combination.key];
    if (own && own.price !== null && own.price !== undefined) return own.price;

    let best = null;
    for (const [key, entry] of Object.entries(state)) {
        if (entry.price === null || entry.price === undefined || key === combination.key) continue;
        const ids = key.split('-').map(Number);
        if (ids.length < combination.options.length && ids.every(id => combination.options.includes(id))
            && (best === null || ids.length > best.size)) {
            best = { size: ids.length, price: entry.price };
        }
    }
    return best ? best.price : null;
}

/**
 * The rows to show: every combination with what was typed for it.
 *
 * @param {Array} combos from combinations()
 * @param {Object<string,{price:?string, sku:?string, removed:?boolean}>} state what the owner typed, by row key
 * @param {string|number} basePrice the form's Selling price: a row follows it until its own price is typed
 */
export function variantRows(combos, state, basePrice) {
    return combos.map(combination => {
        const entry = state[combination.key] || {};
        const typed = typedPrice(combination, state);
        return {
            ...combination,
            price: typed !== null ? String(typed) : String(basePrice ?? ''),
            typed: typed !== null,
            sku: String(entry.sku ?? ''),
            removed: entry.removed === true,
        };
    });
}

/** The rows that will be saved. */
export function activeRows(rows) {
    return rows.filter(row => !row.removed);
}

/** What the form sends as "variations". */
export function variantPayload(rows) {
    return activeRows(rows).map(row => ({ options: row.options, price: String(row.price).trim(), sku: String(row.sku).trim() }));
}

/** The price the website will list the product from, or null while no row has a usable price. */
export function lowestPrice(rows) {
    const prices = activeRows(rows).filter(row => validPrice(row.price)).map(row => Number(String(row.price).trim()));
    return prices.length ? Math.min(...prices) : null;
}

/**
 * What stops a save before it is sent, or null. One problem at a time, the
 * first the owner should fix: { code, keys } where keys are the rows to mark.
 */
export function variantProblem(rows, productSku) {
    const active = activeRows(rows);
    if (active.length === 0) return { code: 'pick_first', keys: [] };
    if (active.length > MAX_VARIANTS) return { code: 'too_many', keys: [] };

    const unpriced = active.filter(row => !validPrice(row.price)).map(row => row.key);
    if (unpriced.length) return { code: 'price_needed', keys: unpriced };

    const own = String(productSku ?? '').trim();
    const sameAsProduct = active.filter(row => own !== '' && String(row.sku).trim() === own).map(row => row.key);
    if (sameAsProduct.length) return { code: 'sku_is_product', keys: sameAsProduct };

    const seen = new Map();
    const repeated = new Set();
    for (const row of active) {
        const sku = String(row.sku).trim();
        if (sku === '') continue;
        if (seen.has(sku)) {
            repeated.add(seen.get(sku));
            repeated.add(row.key);
        }
        seen.set(sku, row.key);
    }
    if (repeated.size) return { code: 'sku_repeated', keys: [...repeated] };

    return null;
}

/**
 * Server errors for the variants, sorted to their rows.
 *
 * Laravel names them by position in what was sent ("variations.2.sku"), which
 * is the position among the rows still in the list, not among all of them.
 *
 * "fields" says which box of the row each error is about ("price", "sku",
 * "options"), so only that box is outlined.
 *
 * @returns {{byKey: Object<string,string[]>, fields: Object<string,string[]>, general: string[]}}
 */
export function variantErrors(errors, rows) {
    const active = activeRows(rows);
    const byKey = {};
    const fields = {};
    const general = [];

    for (const [field, messages] of Object.entries(errors || {})) {
        if (field !== 'variations' && !field.startsWith('variations.')) continue;
        const list = (Array.isArray(messages) ? messages : [messages]).filter(message => typeof message === 'string' && message !== '');
        const index = field.split('.')[1];
        const row = /^\d+$/.test(index ?? '') ? active[Number(index)] : undefined;
        if (row) {
            byKey[row.key] = [...(byKey[row.key] || []), ...list];
            fields[row.key] = [...new Set([...(fields[row.key] || []), field.split('.')[2] || 'options'])];
        } else {
            general.push(...list);
        }
    }

    return { byKey, fields, general };
}
