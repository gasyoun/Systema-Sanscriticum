import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

const view = readFileSync(new URL('../../resources/views/schedule/groups.blade.php', import.meta.url), 'utf8');

function color(selector, property) {
    const rule = view.match(new RegExp('\\.' + selector + '\\s*\\{([^}]+)}'));
    assert.ok(rule, 'Missing ' + selector + ' style');
    const value = rule[1].match(new RegExp('(?:^|;)\\s*' + property + ':\\s*(#[0-9a-f]{6}|#[0-9a-f]{3})(?:\\s*;|\\s*$)', 'i'));
    assert.ok(value, 'Missing ' + property + ' on ' + selector);
    return value[1];
}

function luminance(hex) {
    let rgb = hex.slice(1);
    if (rgb.length === 3) rgb = rgb.replace(/./g, c => c + c);
    const weight = [0.2126, 0.7152, 0.0722];
    return [...rgb.matchAll(/../g)].reduce((sum, [pair], i) => {
        const s = parseInt(pair, 16) / 255;
        return sum + weight[i] * (s <= 0.04045 ? s / 12.92 : ((s + 0.055) / 1.055) ** 2.4);
    }, 0);
}

function contrast(a, b) {
    const values = [luminance(a), luminance(b)].sort((x, y) => y - x);
    return (values[0] + 0.05) / (values[1] + 0.05);
}

test('Kochergina group CTA and as-of date have AA text contrast', () => {
    const fg = color('kg-cta', 'color');
    assert.ok(contrast(fg, color('kg-cta', 'background')) >= 4.5, 'CTA');
    assert.ok(contrast(fg, color('kg-cta:hover', 'background')) >= 4.5, 'CTA hover');
    assert.ok(contrast(color('kg-asof', 'color'), color('kg-card', 'background')) >= 4.5, 'As-of date');
});
