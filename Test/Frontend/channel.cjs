'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');
let api;
vm.runInNewContext(fs.readFileSync(path.join(__dirname, '../../view/adminhtml/web/js/channel.js'), 'utf8'), {
    define: (dependencies, create) => { api = create(text => text); }
});
const rows = [
    {key: 'a', label: 'Zboží', search: api.normalize('Zboží.cz · Czechia price'), scope: 'channel', preferred: 'xml', formats: ['xml']},
    {key: 'b', label: 'Footwear', search: 'google footwear price', scope: 'collection', preferred: 'xml', formats: ['xml', 'tsv']},
    {key: 'c', label: 'Price', search: 'google price', scope: 'supplemental', preferred: 'tsv', formats: ['tsv']}
];
const data = {offers: 3, templates: {
    a: {passing: 1, warnings: 0, gaps: {price: {count: 2}}, confirm_condition: false},
    b: {passing: 3, warnings: 1, gaps: {}, confirm_condition: true},
    c: {passing: 3, warnings: 0, gaps: {}, confirm_condition: false}
}};
const keys = (...args) => api.matches(rows, ...args).map(row => row.key);

test('Accented channel name, tokens and alternative file format', () => {
    assert.deepEqual(keys('ZBOZI cz', '', ''), ['a']);
    assert.deepEqual(keys('footwear GOOGLE', 'collection', 'tsv'), ['b']);
    assert.deepEqual(keys('price', 'supplemental', 'xml'), []);
    assert.deepEqual(keys('price', '', 'tsv'), ['c', 'b']);
});
test('Complete samples precede incomplete ones and keep fallback warnings', () => {
    assert.deepEqual(keys('', '', '', false, data), ['c', 'b', 'a']);
    assert.deepEqual(keys('', '', '', true, data), ['c', 'b']);
    assert.deepEqual(keys('', '', '', true, {offers: 0}), []);
    assert.deepEqual(keys('', '', ''), ['a', 'b', 'c']);
});
test('Comparison CSV contains counts but excludes merchant values and formulas', () => {
    const csv = api.comparisonCsv([{...rows[0], label: '=SUM(1,2)"'}], data);
    assert.ok(csv.includes('"price=2"'));
    assert.ok(csv.includes('"\u0027=SUM(1,2)"""'));
    assert.equal(csv.trim().split('\r\n').length, 2);
});

test('Group ranked matches by destination and omit generic files', () => {
    const catalog = rows.map(row => ({...row, destination: row.key === 'a' ? '' : 'google'}));
    const matches = api.matches(catalog, '', '', '', false, data, true);
    assert.deepEqual(matches.map(row => row.key), ['b']);
    assert.deepEqual(api.matches(catalog, 'footwear', '', '', false, data, true).map(row => row.key), ['b']);
});

test('A direct title match wins over a mention in the description', () => {
    const entries = [
        {key: 'google_apparel', label: 'Google Apparel', search: 'google apparel footwear', scope: 'channel', destination: 'google'},
        {key: 'google_footwear', label: 'Google Footwear variants', search: 'google footwear variants', scope: 'collection', destination: 'google'}
    ];
    const results = api.matches(entries, 'Google footwear', '', '', false, null, true);
    assert.deepEqual(results.map(row => row.key), ['google_footwear']);
});

test('Direct category filters preserve alternate layouts and export their receiving guide', () => {
    const direct = {...rows[0], kind: 'comparison', commerce: true, currency: 'CZK', destination: 'zbozi',
        guide: {href: 'https://example.test/contract'}};
    const list = [direct, {...direct, key: 'b'}, {...direct, key: 'c', scope: 'starter', kind: ''}];
    assert.equal(api.matches(list, '', 'channel', '', false, null, true, 'comparison').length, 1);
    assert.equal(api.matches(list, '', 'channel', '', false, null, false, 'comparison').length, 2);
    assert.equal(api.matches(list, '', 'channel', '', false, null, true, 'shopping').length, 0);
    assert.equal(api.matches(list, '', 'channel', '', false, null, true, 'commerce').length, 1);
    assert.match(api.comparisonCsv([direct], data), /"comparison","CZK","https:\/\/example.test\/contract"/);
});
