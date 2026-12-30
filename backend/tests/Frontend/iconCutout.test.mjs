import assert from 'node:assert/strict';
import test from 'node:test';
import { cutoutPixels } from '../../resources/js/lib/iconCutout.ts';

function picture(width, height, paint) {
    const data = new Uint8ClampedArray(width * height * 4);
    for (let y = 0; y < height; y++) {
        for (let x = 0; x < width; x++) {
            const [r, g, b] = paint(x, y);
            data.set([r, g, b, 255], (y * width + x) * 4);
        }
    }
    return data;
}

test('the studio background goes transparent, the bike stays', () => {
    const data = picture(10, 10, (x, y) =>
        x >= 3 && x <= 6 && y >= 3 && y <= 6 ? [20, 80, 200] : [20, 25, 35],
    );
    cutoutPixels(data, 10, 10);
    assert.equal(data[3], 0);
    assert.equal(data[(5 * 10 + 5) * 4 + 3], 255);
});

test('a dark bike next to the dark background is kept when the edge is sharp', () => {
    const data = picture(10, 10, (x, y) =>
        x >= 3 && x <= 6 && y >= 3 && y <= 6 ? [45, 48, 55] : [20, 25, 35],
    );
    cutoutPixels(data, 10, 10);
    assert.equal(data[(4 * 10 + 4) * 4 + 3], 255);
});

test('an already transparent icon is left as it is', () => {
    const data = new Uint8ClampedArray(4 * 4 * 4);
    cutoutPixels(data, 4, 4);
    assert.ok(data.every((value) => value === 0));
});
