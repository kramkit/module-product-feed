'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

class Element extends EventTarget {
    children = [];
    value = '';
    textContent = '';
    hidden = true;
    disabled = false;

    append(...children) {
        this.children.push(...children);
    }

    replaceChildren(...children) {
        this.children = children;
    }

    click() {
        this.dispatchEvent(new Event('click'));
    }
}

let columns;
const script = path.resolve(__dirname, '../../view/adminhtml/web/js/columns.js');
vm.runInNewContext(fs.readFileSync(script, 'utf8'), {
    define(dependencies, factory) {
        assert.deepEqual([...dependencies], ['mage/translate']);
        columns = factory(value => value);
    },
    document: {createElement: () => new Element()},
    Option: class {
        constructor(text, value) {
            this.text = text;
            this.value = value;
        }
    },
    Event
}, {filename: script});
const plain = value => JSON.parse(JSON.stringify(value));
const fields = {id: 'Offer ID', title: 'Title', price: 'Price', gtin: 'GTIN', product_type: 'Product type', category_id: 'Category ID'};
const preset = {required: ['id', 'title', 'price'], aliases: {}};

test('reads one CSV or TSV header with quoting, BOM and original output names', () => {
    assert.deepEqual(plain(columns.parseHeader('\ufeffSKU,"Product Title",Price\r\n', 'csv', 5)),
        ['SKU', 'Product Title', 'Price']);
    assert.deepEqual(plain(columns.parseHeader('SKU\t"Client ""Item"""\tPrice', 'tsv', 5)),
        ['SKU', 'Client "Item"', 'Price']);
    assert.deepEqual(plain(columns.parseHeader('SKU,"Label, extra",Price', 'csv', 5)),
        ['SKU', 'Label, extra', 'Price']);
});

test('rejects duplicate, empty, malformed and multirow headers', () => {
    for (const header of ['SKU,Sku', 'SKU,', 'SKU,"Title"x', 'SKU,"Title', 'SKU\nrow', 'SKU,\u0000Title', '']) {
        assert.throws(() => columns.parseHeader(header, 'csv', 5));
    }
    assert.throws(() => columns.parseHeader('SKU,Title,Price', 'csv', 2), /at most 2 columns/);
    assert.throws(() => columns.parseHeader('a'.repeat(20001), 'csv', 5), /20,000/);
});

test('matches canonical, common and channel-specific aliases while leaving unknowns for review', () => {
    assert.equal(columns.matchField('SKU', fields, preset), 'id');
    assert.equal(columns.matchField('Product Title', fields, preset), 'title');
    assert.equal(columns.matchField('PRICE', fields, preset), 'price');
    assert.equal(columns.matchField('product_type', fields, preset), 'product_type');
    assert.equal(columns.matchField('product_type', fields, {aliases: {category_id: 'product_type'}}), 'category_id');
    assert.equal(columns.matchField('product_type', fields, {aliases: {title: 'product_type', category_id: 'product_type'}}), '');
    assert.equal(columns.matchField('Client code', fields, preset), '');
    assert.equal(columns.matchField('__proto__', fields, preset), '');
});

test('preserves valid XML wrappers, column order and reviewed names', () => {
    const next = columns.buildLayout('{"root":"Catalog","item":"Item","fields":{"id":"Old"}}', [
        {name: 'Amount', field: 'price'},
        {name: 'SKU', field: 'id'},
        {name: 'ClientTitle', field: 'title'},
        {name: 'Ignored Notes', field: columns.omitField}
    ], fields, 'custom', preset, 'xml');
    assert.deepEqual(JSON.parse(next), {root: 'Catalog', item: 'Item', fields: {price: 'Amount', id: 'SKU', title: 'ClientTitle'}});
    assert.deepEqual(Object.keys(JSON.parse(next).fields), ['price', 'id', 'title']);
});

test('rejects unresolved, duplicate, unsafe and missing selections', () => {
    const required = [{name: 'SKU', field: 'id'}, {name: 'Name', field: 'title'}, {name: 'Price', field: 'price'}];
    const layout = (mapping, format = 'csv', current = '{}', channel = 'custom') =>
        columns.buildLayout(current, mapping, fields, channel, preset, format);
    assert.throws(() => layout([...required, {name: 'Extra', field: ''}]), /Choose a feed field/);
    assert.throws(() => layout([...required, {name: 'Extra', field: 'price'}]), /only once|column once/);
    assert.throws(() => layout([...required, {name: 'sku', field: 'gtin'}]), /column once/);
    assert.throws(() => layout([...required, {name: '<img>', field: 'gtin'}]), /valid name/);
    assert.throws(() => layout([...required, {name: 'EAN code', field: 'gtin'}], 'xml'), /valid name/);
    assert.throws(() => layout([...required, {name: 'XMLProduct', field: 'gtin'}], 'xml'), /valid name/);
    assert.throws(() => layout(required.slice(0, 2)), /required feed fields Price/);
    assert.throws(() => layout(required, 'csv', '{}', 'meta'), /Meta retail layout/);
    assert.throws(() => layout(required, 'csv', '{"root":"Catalog"}'), /existing XML element/);
    assert.throws(() => layout(required, 'csv', '{???}'), /current custom output layout JSON/);
    assert.throws(() => layout(required, 'xml', '{"root":"Catalog\\n"}'), /existing XML element/);
});

test('applying a bad import leaves the draft intact and applying a reviewed import changes it once', () => {
    const layout = new Element();
    const channel = new Element();
    const format = new Element();
    const header = new Element();
    const headerFormat = new Element();
    const review = new Element();
    const apply = new Element();
    const choices = new Element();
    const status = new Element();
    const section = new Element();
    const formControls = {'#kkfeed-layout': layout, '#kkfeed-channel': channel, '#kkfeed-format': format};
    const sectionControls = {
        'header-row': header, 'header-format': headerFormat, 'review-columns': review,
        'apply-columns': apply, 'column-choices': choices, 'columns-status': status
    };
    section.closest = () => ({querySelector: selector => formControls[selector]});
    section.querySelector = selector => sectionControls[/\[data-role="([^"]+)"\]/.exec(selector)[1]];
    const original = '{"fields":{"id":"Old"}}';
    layout.value = original;
    channel.value = 'custom';
    format.value = 'csv';
    header.value = 'SKU,Title,Price,Unknown code';
    let changes = 0;
    layout.addEventListener('input', () => ++changes);

    columns({fields, presets: {custom: preset}}, section);
    review.click();
    apply.click();
    assert.equal(layout.value, original);
    assert.equal(changes, 0);
    assert.match(status.textContent, /Choose a feed field for Unknown code/);
    choices.children[3].children[1].value = columns.omitField;
    apply.click();
    assert.deepEqual(JSON.parse(layout.value), {fields: {id: 'SKU', title: 'Title', price: 'Price'}});
    assert.equal(changes, 1);
    assert.match(status.textContent, /Columns applied to the draft/);

    header.dispatchEvent(new Event('input'));
    assert.equal(apply.disabled, true);
    apply.click();
    assert.equal(changes, 1);
});

test('accepts semicolons and pipes and protects the fixed discovery layout', () => {
    assert.deepEqual(plain(columns.parseHeader('SKU;"Product Title";Price', 'semicolon', 5)), ['SKU', 'Product Title', 'Price']);
    assert.deepEqual(plain(columns.parseHeader('SKU|"Item|Name"|Price', 'pipe', 5)), ['SKU', 'Item|Name', 'Price']);
    assert.throws(() => columns.buildLayout('', [], fields, 'chatgpt', preset, 'jsonl'), /fixed columns/);
});
