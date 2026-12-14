'use strict';
const { test } = require('node:test');
const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { join } = require('node:path');
const css = readFileSync(join(__dirname, '../../public/css/app.css'), 'utf8');
const colors = Object.fromEntries([...css.matchAll(/--([\w-]+):\s*(#[0-9a-f]{3,6});/gi)].map(match => [match[1], match[2]]));
function luminance(hex) {
    const value = hex.length === 4 ? hex.slice(1).split('').map(c => c + c).join('') : hex.slice(1);
    const channels = [0, 2, 4].map(offset => parseInt(value.slice(offset, offset + 2), 16) / 255)
        .map(c => c <= .04045 ? c / 12.92 : ((c + .055) / 1.055) ** 2.4);
    return channels[0] * .2126 + channels[1] * .7152 + channels[2] * .0722;
}
for (const [foreground, background] of [
    ['ink', 'panel'], ['ink', 'page'], ['ink', 'yellow'], ['ink', 'head'],
    ['ink-soft', 'panel'], ['ink-soft', 'page'], ['muted', 'panel'], ['muted', 'page'],
    ['danger', 'panel'], ['ink', 'success-bg'], ['ink', 'danger-bg'], ['ink', 'yellow-soft'],
]) {
    test(`${foreground} / ${background} : contrast >= 4.5`, () => {
        const values = [luminance(colors[foreground]), luminance(colors[background])].sort((a, b) => b - a);
        const ratio = (values[0] + .05) / (values[1] + .05);
        console.log(`${foreground}/${background}: ${ratio.toFixed(2)}:1`);
        assert.ok(ratio >= 4.5);
    });
}
