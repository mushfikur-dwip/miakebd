import { test } from 'node:test';
import assert from 'node:assert/strict';
import requestQuery from '../../resources/js/services/requestQuery.js';

test('query filters preserve reserved characters and Bengali text as one value', () => {
    const search = 'Face & Body + SPF #50 বাংলা';
    const query = requestQuery({ search, email: 'user+shop@example.com' });
    const params = new URLSearchParams(query);
    assert.equal(params.get('search'), search);
    assert.equal(params.get('email'), 'user+shop@example.com');
    assert.equal([...params.keys()].length, 2);
});

test('empty filters do not create a leading ampersand or undefined values', () => {
    assert.equal(requestQuery({ search: '', state: null, sort: undefined, page: 2, active: false, count: 0 }), '?page=2&active=false&count=0');
    assert.equal(requestQuery(), '');
    assert.equal(requestQuery({ search: '' }), '');
});
