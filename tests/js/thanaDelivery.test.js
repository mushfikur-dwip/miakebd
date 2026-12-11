import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import vm from 'node:vm';
import { transform } from 'esbuild';
import { areaCost, areaThanas } from '../../resources/js/services/deliveryArea.js';

// Thana and delivery charges (2026-11-15). The charge follows the thana first
// (Rangpur city 50), then the district (Rangpur 70, Dhaka 95), then the
// default (130) - the same rule as App\Support\OrderTotals::deliveryCharge,
// which refuses an order whose total disagrees with its own.

const root = new URL('../../', import.meta.url);
const read = file => fs.readFile(new URL(file, root), 'utf8');

const CITY = 'Haragach, Hazirhat, Kotwali, Mahiganj, Parshuram, Rangpur Sadar, Tajhat';
const areas = [
    { country: 'Bangladesh', state: 'Dhaka', city: null, shipping_cost: '95' },
    { country: 'Bangladesh', state: 'Rangpur', city: '', shipping_cost: '70' },
    { country: 'Bangladesh', state: 'Rangpur', city: CITY, shipping_cost: '50' },
];
const to = (state, city) => ({ country: 'Bangladesh', state, city });

test('the four charges the owner asked for', () => {
    assert.equal(areaCost(areas, to('Rangpur', 'Kotwali'), 130), 50, 'Rangpur city');
    assert.equal(areaCost(areas, to('Rangpur', 'Rangpur Sadar'), 130), 50, 'Rangpur city');
    assert.equal(areaCost(areas, to('Rangpur', 'Pirganj'), 130), 70, 'the rest of Rangpur district');
    assert.equal(areaCost(areas, to('Dhaka', 'Mirpur'), 130), 95, 'Dhaka');
    assert.equal(areaCost(areas, to('Sylhet', 'Kotwali'), 130), 130, 'everywhere else - Kotwali of Sylhet is not Kotwali of Rangpur');
});

test('an address saved before the thana box pays the district charge, never the city one', () => {
    assert.equal(areaCost(areas, to('Rangpur', ''), 130), 70);
    assert.equal(areaCost(areas, to('Rangpur', undefined), 130), 70);
});

test('the order of the areas does not matter, and a city area alone leaves the rest on the default', () => {
    assert.equal(areaCost([...areas].reverse(), to('Rangpur', 'Tajhat'), 130), 50);
    assert.equal(areaCost([...areas].reverse(), to('Rangpur', 'Badarganj'), 130), 70);

    const cityOnly = [areas[2]];
    assert.equal(areaCost(cityOnly, to('Rangpur', 'Tajhat'), 130), 50);
    assert.equal(areaCost(cityOnly, to('Rangpur', 'Badarganj'), 130), 130);
    assert.equal(areaCost([], to('Rangpur', 'Tajhat'), 130), 130);
    assert.equal(areaCost(undefined, to('Rangpur', 'Tajhat'), 130), 130);
});

test('an area lists its thanas comma-separated; none means the whole district', () => {
    assert.deepEqual(areaThanas(' Kotwali ,Tajhat,, '), ['Kotwali', 'Tajhat']);
    assert.deepEqual(areaThanas(''), []);
    assert.deepEqual(areaThanas(null), []);
});

test('every district has thanas, the big cities have their own, and each name is listed once', async () => {
    const thanas = JSON.parse(await read('public/data/bd-thanas.json'));
    const districts = JSON.parse(await read('public/data/bd-districts.json')).districts.map(d => d.name);

    assert.equal(Object.keys(thanas).length, 64);
    for (const district of districts) {
        assert.ok(Array.isArray(thanas[district]) && thanas[district].length >= 3, district + ' has thanas');
        const names = thanas[district].map(pair => pair[0]);
        assert.equal(new Set(names).size, names.length, district + ' lists no thana twice');
        for (const thana of names) {
            assert.ok(!thana.includes(','), 'a comma would split it in a delivery area: ' + thana);
            assert.equal(thana, thana.trim());
        }
    }
    for (const thana of ['Mirpur', 'Dhanmondi', 'Uttara East', 'Savar']) {
        assert.ok(thanas.Dhaka.some(pair => pair[0] === thana), 'Dhaka has ' + thana);
    }
    for (const thana of CITY.split(', ').concat(['Pirganj', 'Badarganj'])) {
        assert.ok(thanas.Rangpur.some(pair => pair[0] === thana), 'Rangpur has ' + thana);
    }
});

test('every thana has an English name that reads as a name and a Bangla name that is Bangla', async () => {
    const thanas = JSON.parse(await read('public/data/bd-thanas.json'));
    const wrong = [];
    for (const [district, list] of Object.entries(thanas)) {
        for (const pair of list) {
            assert.equal(pair.length, 2, district + ': a thana is [English, Bangla]');
            const [english, bangla] = pair;
            // The source file had '{{198}}', 'Upazilla', 'Police I.C', 'S' and 'angni'.
            if (!/^[A-Z][A-Za-z' ()-]*[A-Za-z)]$/.test(english) || /Upazil|Police|\{|\bS$|-S\b/.test(english)) wrong.push(district + '/' + english);
            if (!/^[\u0980-\u09FF ]+$/.test(bangla)) wrong.push(district + '/' + english + ' = ' + bangla);
        }
    }
    assert.deepEqual(wrong, []);

    const bangla = (district, english) => thanas[district].find(pair => pair[0] === english)?.[1];
    assert.equal(bangla('Rangpur', 'Kotwali'), 'কোতোয়ালী');
    assert.equal(bangla('Rangpur', 'Rangpur Sadar'), 'রংপুর সদর');
    assert.equal(bangla('Dhaka', 'Mirpur'), 'মিরপুর');
    assert.equal(bangla('Mymensingh', 'Mymensingh Sadar'), 'ময়মনসিংহ সদর');
    assert.equal(bangla("Cox's Bazar", "Cox's Bazar Sadar"), 'কক্সবাজার সদর');
    assert.equal(bangla('Netrokona', 'Netrokona Sadar'), 'নেত্রকোণা সদর');
});

test('the Thana dropdown shows English and Bangla, and saves the English name', async () => {
    const thanaFile = await read('public/data/bd-thanas.json');
    // The module imports the JSON the way Vite does; run it with the file's data.
    const module = { exports: {} };
    vm.runInNewContext((await transform(await read('resources/js/data/bdThanas.js'), { format: 'cjs', loader: 'js' })).code, {
        module, exports: module.exports, require: () => ({ __esModule: true, default: JSON.parse(thanaFile) }),
    });
    const { thanaOptions, thanasOf } = module.exports;
    const options = thanaOptions('Rangpur').map(option => ({ ...option }));
    assert.deepEqual(options.find(option => option.name === 'Kotwali'), { name: 'Kotwali', bn_name: 'কোতোয়ালী', label: 'Kotwali (কোতোয়ালী)' });
    assert.deepEqual(options.map(option => option.name), [...thanasOf('Rangpur')], 'the saved values are the English names');
    assert.deepEqual([...thanaOptions(null)], []);
    assert.deepEqual([...thanasOf('Nowhere')], []);

    const fields = await read('resources/js/components/frontend/checkout/checkout/DeliveryAddressFields.vue');
    assert.match(fields, /:value="thana\.name">\{\{ thana\.label \}\}/);
    const account = await read('resources/js/components/frontend/account/address/AddressCreateComponent.vue');
    assert.match(account, /:value="thana\.name">\{\{ thana\.label \}\}/);
});

test('a missing thana does not push the box down: the site-wide .invalid rule\'s empty ::before is switched off', async () => {
    const fields = await read('resources/js/components/frontend/checkout/checkout/DeliveryAddressFields.vue');
    // app.css sets `content` with !important for every .invalid::before, so the override needs it too.
    assert.match(fields, /\.daf-select\.invalid::before,\s*\.daf-input--group\.invalid::before \{[^}]*content: none !important;/);
    assert.match(await read('resources/css/app.css'), /\.invalid \{ @apply !border-red-300 before:!bg-red-300 \}/, 'the rule this works around is still there');
    // Red stays red while the box has focus.
    assert.match(fields, /\.daf \.daf-select\.invalid \.daf-input:focus-within/);
});

test('the storefront cart prices by the shared rule, with the thana of the address', async () => {
    const cart = await read('resources/js/store/modules/frontend/frontendCart.js');
    assert.match(cart, /import \{ areaCost \} from "[.\/]+services\/deliveryArea"/);
    assert.match(cart, /areaCost\(payload\.area, state\.shippingAddress,/);
});

test('the three forms ask for the thana and send it', async () => {
    const fields = await read('resources/js/components/frontend/checkout/checkout/DeliveryAddressFields.vue');
    assert.match(fields, /v-model="form\.city"/);
    assert.match(fields, /thanasOf\(this\.form\.state\)/);

    const service = await read('resources/js/services/deliveryFormService.js');
    assert.match(service, /errors\.city = t\("message\.thana_required"\)/);
    assert.match(service, /city: form\.city \|\| ""/);

    const account = await read('resources/js/components/frontend/account/address/AddressCreateComponent.vue');
    assert.match(account, /v-model="props\.form\.city"/);

    const checkout = await read('resources/js/components/frontend/checkout/checkout/CheckoutComponent.vue');
    assert.match(checkout, /message\.thana_missing/);

    const admin = await read('resources/js/components/admin/onlineOrders/OnlineOrderCreateComponent.vue');
    assert.match(admin, /id="manual-order-thana"/);
    assert.match(admin, /thana: this\.form\.thana \|\| null/);

    // The delivery area form keeps an area's thanas when it is edited: it
    // used to blank the field on every save.
    const area = await read('resources/js/components/admin/settings/ShippingSetup/OrderArea/OrderAreaCreateComponent.vue');
    assert.doesNotMatch(area, /this\.props\.form\.city = '';\s*\n\s*const tempId/);
    assert.match(area, /this\.props\.form\.city = this\.chosenThanas\.join\(', '\)/);
});

test('every language the forms are shown in has the thana wording', async () => {
    for (const lang of ['en', 'bn']) {
        const text = JSON.parse(await read(`resources/js/languages/${lang}.json`));
        for (const key of ['thana', 'select_thana', 'select_district_first', 'area_thanas', 'area_thanas_all', 'area_thanas_help']) {
            assert.ok(text.label[key], `${lang} label.${key}`);
        }
        assert.ok(text.message.thana_required && text.message.thana_missing, lang + ' messages');
        assert.ok(text.manual_order.thana && text.manual_order.select_thana && text.manual_order.select_district_first, lang + ' Add Order');
    }
});
