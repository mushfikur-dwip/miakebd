import { test } from 'node:test';
import assert from 'node:assert/strict';
import phoneService from '../../resources/js/services/phoneService.js';

// The shop's helpline is saved as "1709786330" with "+880" apart, and the
// footer and checkout printed exactly that. Bangladeshi numbers read with
// the trunk 0 in front.
test('a Bangladeshi mobile number is shown with its leading 0', () => {
    assert.equal(phoneService.display('1709786330', '+880'), '01709786330');
    assert.equal(phoneService.display('01709786330', '+880'), '01709786330');
    assert.equal(phoneService.display('+8801709786330', '+880'), '01709786330');
    assert.equal(phoneService.display('880 1709-786330'), '01709786330');
    assert.equal(phoneService.display('১৭০৯৭৮৬৩৩০', '+880'), '01709786330');
    assert.equal(phoneService.display('1709786330', null), '01709786330');
    assert.equal(phoneService.display('1709786330', ''), '01709786330');
});

test('numbers that are not Bangladeshi mobiles keep their country code', () => {
    assert.equal(phoneService.display('5551234567', '+1'), '+1 5551234567');
    assert.equal(phoneService.display('+15551234567', '+1'), '+15551234567');
    assert.equal(phoneService.display('29876543', '+880'), '+880 29876543');
    assert.equal(phoneService.display('029876543', '+880'), '029876543');
});

test('nothing in, nothing out', () => {
    assert.equal(phoneService.display('', '+880'), '');
    assert.equal(phoneService.display(null, '+880'), '');
    assert.equal(phoneService.display(undefined), '');
    assert.equal(phoneService.dial('', '+880'), '');
    assert.equal(phoneService.dial(null), '');
});

// "tel:1709786330" is what the helpline links dialled: no 0 and no country
// code, so a tap reached nobody.
test('tel: links carry the full international number', () => {
    assert.equal(phoneService.dial('1709786330', '+880'), 'tel:+8801709786330');
    assert.equal(phoneService.dial('01709786330', '+880'), 'tel:+8801709786330');
    assert.equal(phoneService.dial('+880 1709-786330', '+880'), 'tel:+8801709786330');
    assert.equal(phoneService.dial('1709786330'), 'tel:+8801709786330');
    assert.equal(phoneService.dial('5551234567', '+1'), 'tel:+15551234567');
    assert.equal(phoneService.dial('15551234567', '+1'), 'tel:+15551234567');
});
