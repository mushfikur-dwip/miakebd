import { test } from 'node:test';
import assert from 'node:assert/strict';
import { targetSize } from '../../resources/js/services/reviewPhotoService.js';

// A camera photo (3-6 MB) is shrunk in the browser before a review is sent,
// so it no longer fails the whole submit at the server's 2 MB limit.

test('a large photo is scaled so its longer side is 1600, keeping the ratio', () => {
    assert.deepEqual(targetSize(4000, 3000), { width: 1600, height: 1200 });
    assert.deepEqual(targetSize(3000, 4000), { width: 1200, height: 1600 });
});

test('a photo that is already small enough keeps its size', () => {
    assert.deepEqual(targetSize(800, 600), { width: 800, height: 600 });
});
