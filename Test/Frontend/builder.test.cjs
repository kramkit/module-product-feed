'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

let builder;
const script = path.resolve(__dirname, '../../view/adminhtml/web/js/builder.js');
vm.runInNewContext(fs.readFileSync(script, 'utf8'), {
    define: (dependencies, factory) => {
        assert.deepEqual([...dependencies], ['mage/translate']);
        builder = factory(value => value);
    },
    FormData: class {
        constructor(form) {
            return form.fields;
        }
    },
    URLSearchParams
}, {filename: script});
const plain = value => JSON.parse(JSON.stringify(value));

test('existing mapping order and fixed value survive a drag or keyboard insertion', () => {
    const original = 'name|parent.name|=Étoile';
    assert.deepEqual(plain(builder.parseMapping(original)), {sources: ['name', 'parent.name'], fallback: 'Étoile'});
    assert.equal(builder.addSource(original, 'parent.short_description', 1), 'name|parent.short_description|parent.name|=Étoile');
    assert.equal(builder.addSource(original, 'name'), original);
    assert.equal(builder.addSource('', 'color'), 'color');
    assert.equal(builder.preferSource('color|custom_tone|=Blue', 'custom_tone'), 'custom_tone|color|=Blue');
    assert.equal(builder.serializeMapping({sources: ['parent.color'], fallback: '  '}), 'parent.color');
});

test('sample diagnostics promote a custom color axis ahead of an existing default', () => {
    const attributes = {color: 'Color', custom_finish: 'Finish', size: 'Size', stock_size: 'Stock size', vendor: 'Maker'};
    const mapping = {color: 'color|=Blue', brand: '', size: 'size'};
    const samples = [{
        issues: [{code: 'unmapped_variant_axis', field: 'custom_finish'}], variant_options: {custom_finish: 'Navy Blue'}
    }];
    const detected = plain(builder.suggestions(attributes, mapping, samples));
    assert.deepEqual(detected.map(({target, code, fromVariant}) => [target, code, fromVariant]), [
        ['brand', 'vendor', false], ['color', 'custom_finish', true]
    ]);
    assert.equal(builder.addSource(mapping.color, detected[1].code, 0), 'custom_finish|color|=Blue');
    assert.deepEqual(plain(builder.suggestions(attributes, mapping, [])).map(item => item.target), ['brand']);
});

test('ambiguous suggestions leave the field available for manual selection', () => {
    assert.deepEqual(plain(builder.suggestions({outer_tone: 'Color', lining_tone: 'Color'}, {color: ''}, [])), []);
    assert.deepEqual(plain(builder.suggestions({shade: 'Couleur'}, {color: 'existing'}, [])), []);
    assert.deepEqual(plain(builder.suggestions({shade: 'Couleur'}, {color: ''}, []))[0].code, 'shade');
});

test('taxonomy preserves precedence, Unicode and existing IDs while expanding store paths', () => {
    const definition = '44=服飾 > 上着\r\n25=417\r\n49=Type = Department';
    assert.deepEqual(plain(builder.parseTaxonomy(definition)), [
        {id: '44', taxonomy: '服飾 > 上着'}, {id: '25', taxonomy: '417'}, {id: '49', taxonomy: 'Type = Department'}
    ]);
    assert.equal(builder.parseTaxonomy('25=A\n25=B'), null);
    assert.equal(builder.parseTaxonomy('025=A'), null);
    assert.deepEqual(plain(builder.parseTaxonomy('25=')), [{id: '25', taxonomy: ''}]);
    const paths = builder.taxonomyPaths([
        {id: 2, parent_id: 1, label: 'Default', depth: 0},
        {id: 25, parent_id: 2, label: '服飾', depth: 1},
        {id: 44, parent_id: 25, label: '上着', depth: 2}
    ]);
    assert.equal(paths.get('44').path, '服飾 › 上着');
});

test('nested conditions and transformations retain their definition after reopening an editor', () => {
    const sku = {kind: 'source', ref: 'product.sku'};
    const filter = {mode: 'all', children: [{mode: 'any', children: [
        {left: sku, op: 'starts_with', right: {kind: 'text', value: 'VAR-'}},
        {left: {kind: 'source', ref: 'parent.fabric'}, op: 'not_empty'}
    ]}]};
    const transforms = [
        {field: 'custom_label_0', type: 'math', operator: 'multiply', left: {kind: 'source', ref: 'field.price'}, right: {kind: 'text', value: '2.5'}, decimals: 1},
        {field: 'title', type: 'if', when: filter, then: sku}
    ];
    const raw = JSON.stringify({filter, transforms});
    assert.equal(builder.serializeRules(builder.parseRules(raw, 4)), raw);
    assert.equal(builder.serializeRules(builder.parseRules('', 4)), '');
    assert.equal(builder.parseRules(raw, 1), null);
    assert.equal(builder.parseRules('{"unknown":[]}', 4), null);
    assert.equal(builder.parseRules('{"transforms":[{"type":"exec","field":"title"}]}', 4), null);
});

test('the Preview action receives current unsaved settings while regular Save submits normally', () => {
    const form = new EventTarget();
    form.fields = [
        ['form_key', 'session-key'],
        ['definition[mapping][color]', 'color'],
        ['definition[category_map]', '44=417'],
        ['definition[rules]', ''],
        ['preview_sku', 'VAR-1']
    ];
    const previews = [];
    builder.bindPreview(form, (trigger, body) => previews.push({trigger, body}));
    form.fields[1][1] = 'custom_color|color';
    const submit = action => {
        const event = new Event('submit', {cancelable: true});
        event.submitter = {matches: selector => action === 'preview' && selector.includes('data-kk-live-preview')};
        return form.dispatchEvent(event);
    };
    assert.equal(submit('save'), true);
    assert.equal(submit('copy'), true);
    assert.equal(submit('preview'), false);
    assert.equal(previews.length, 1);
    const {body} = previews[0];
    assert.equal(body.get('form_key'), 'session-key');
    assert.equal(body.get('definition[mapping][color]'), 'custom_color|color');
    assert.equal(body.get('definition[category_map]'), '44=417');
    assert.equal(body.get('definition[rules]'), '');
    assert.equal(body.get('preview_sku'), 'VAR-1');
});
