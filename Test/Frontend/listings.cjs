'use strict';

const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '../../view/adminhtml/web/js/listings.js'), 'utf8');
const endpoint = 'https://shop.example/admin/kramkitfeed/listing/action';
const sku = 'Café/Kit-42';
const digest = 'a'.repeat(64);

function element(properties = {}) {
    const events = {};
    return {
        disabled: false,
        hidden: false,
        textContent: '',
        addEventListener: (event, handler) => { events[event] = handler; },
        trigger: event => events[event]?.(),
        set innerHTML(value) { throw new Error('Unexpected HTML insertion: ' + value); },
        ...properties
    };
}

function page(...results) {
    const fields = {
        '[data-sku]': element({value: ''}),
        '[data-output]': element({hidden: true}),
        '[data-message]': element(),
        '[data-guidance]': element(), '[data-terms]': element({hidden: true}),
        '[data-account]': element(), '[data-price]': element(), '[data-units]': element(), '[data-run]': element(),
        '[data-approval]': element({hidden: true}),
        '[data-confirm]': element({checked: false})
    };
    const actions = {};
    for (const op of ['plan', 'check', 'observe', 'status', 'advance']) {
        actions[op] = element({dataset: {op}, disabled: op === 'advance'});
    }
    fields['[data-op="advance"]'] = actions.advance;
    const previous = element({dataset: {selectSku: 'Earlier SKU'}});
    const buttons = [...Object.values(actions), previous];
    const selectors = {'button': buttons, '[data-op]': Object.values(actions), '[data-select-sku]': [previous]};
    const root = {
        dataset: {profile: '27', connection: 'allegro-sandbox', url: endpoint},
        querySelector: name => fields[name],
        querySelectorAll: name => selectors[name]
    };
    const requests = [];
    const timers = [];
    vm.runInNewContext(source, {
        define: (_, factory) => factory(text => text)({}, root),
        window: {FORM_KEY: 'example-form-key'},
        URLSearchParams,
        setTimeout: callback => { timers.push(callback); return timers.length; },
        fetch: async (url, options) => {
            requests.push({url, options});
            const next = results.shift();
            if (typeof next !== 'function') {
                throw new Error('Unexpected network request');
            }
            return next();
        }
    });
    return {
        actions, buttons, previous, requests, timers, fields,
        sku: fields['[data-sku]'], approval: fields['[data-approval]'], agree: fields['[data-confirm]'],
        output: fields['[data-output]'], message: fields['[data-message]']
    };
}

function listing(item) {
    return () => ({ok: true, json: async () => ({ok: true, listing: item})});
}

function plan(overrides = {}) {
    return listing({sku, state: 'planned', code: 'review_command', writes_enabled: true, confirm: digest, ...overrides});
}

function approve(panel, checked = true) {
    panel.agree.checked = checked;
    panel.agree.trigger('change');
}

test('sends one write only after a reviewed plan and explicit approval', async () => {
    const panel = page(plan(), listing({sku, state: 'pending', code: 'submitted'}));
    await panel.actions.plan.trigger('click');
    assert.equal(panel.requests.length, 0);
    panel.sku.value = sku;
    await panel.actions.advance.trigger('click');
    assert.equal(panel.requests.length, 0);

    await panel.actions.plan.trigger('click');
    assert.equal(panel.approval.hidden, false);
    assert.equal(panel.actions.advance.disabled, true);
    await panel.actions.advance.trigger('click');
    assert.equal(panel.requests.length, 1);
    approve(panel);
    assert.equal(panel.actions.advance.disabled, false);
    approve(panel, false);
    assert.equal(panel.actions.advance.disabled, true);
    approve(panel);
    await panel.actions.advance.trigger('click');
    await panel.actions.advance.trigger('click');

    assert.equal(panel.requests.length, 2);
    const {url, options} = panel.requests[1];
    assert.equal(url, endpoint);
    assert.equal(options.method, 'POST');
    assert.equal(options.credentials, 'same-origin');
    assert.equal(options.redirect, 'error');
    assert.equal(options.cache, 'no-store');
    assert.equal(options.headers['X-Requested-With'], 'XMLHttpRequest');
    assert.deepEqual(Object.fromEntries(options.body), {
        form_key: 'example-form-key', profile: '27', connection: 'allegro-sandbox', sku,
        operation: 'advance', confirm: digest, acknowledge: '1'
    });
    assert.equal(panel.approval.hidden, true);
    assert.equal(panel.agree.checked, false);
    assert.equal(panel.actions.advance.disabled, true);
    assert.equal(panel.timers.length, 0);
    assert.match(panel.message.textContent, /pending/);
});

test('typing or selecting another SKU invalidates the previous approval and clears the output', async () => {
    const panel = page(plan(), plan(), listing({sku: 'Earlier SKU', state: 'active', code: 'verified'}));
    panel.sku.value = sku;
    await panel.actions.plan.trigger('click');
    approve(panel);
    assert.equal(panel.actions.advance.disabled, false);

    panel.sku.value = 'New SKU';
    panel.sku.trigger('input');
    assert.equal(panel.approval.hidden, true);
    assert.equal(panel.agree.checked, false);
    assert.equal(panel.actions.advance.disabled, true);
    assert.equal(panel.message.textContent, '');
    assert.equal(panel.output.textContent, '');
    assert.equal(panel.output.hidden, true);
    panel.sku.value = sku;
    approve(panel);
    await panel.actions.advance.trigger('click');
    assert.equal(panel.requests.length, 1);

    await panel.actions.plan.trigger('click');
    approve(panel);
    await panel.previous.trigger('click');
    assert.equal(panel.sku.value, 'Earlier SKU');
    assert.equal(panel.requests[2].options.body.get('sku'), 'Earlier SKU');
    assert.equal(panel.requests[2].options.body.get('operation'), 'status');
    assert.equal(panel.requests[2].options.body.has('confirm'), false);
    assert.equal(panel.approval.hidden, true);
    assert.equal(panel.actions.advance.disabled, true);
});

test('blocks approval for another SKU, a disabled write connection, a missing digest or a read result', async () => {
    const panel = page(
        plan({sku: 'Other SKU'}), plan({writes_enabled: false}), plan({confirm: null}), plan()
    );
    panel.sku.value = sku;
    for (const operation of ['plan', 'plan', 'plan', 'check']) {
        await panel.actions[operation].trigger('click');
        assert.equal(panel.approval.hidden, true);
        approve(panel);
        assert.equal(panel.actions.advance.disabled, true);
        await panel.actions.advance.trigger('click');
    }
    assert.deepEqual(panel.requests.map(request => request.options.body.get('operation')), ['plan', 'plan', 'plan', 'check']);
});

test('renders server text and command JSON as literal text', async () => {
    const markup = '<img src=x onerror=alert(1)>';
    const item = {sku, state: 'pending', code: markup, command: {title: markup}};
    const panel = page(listing(item));
    panel.sku.value = sku;
    await panel.actions.status.trigger('click');
    assert.equal(panel.message.textContent, `${sku} · pending · ${markup}`);
    assert.equal(panel.output.textContent, JSON.stringify(item, null, 2));
    assert.equal(panel.output.hidden, false);
});

test('disables inputs while awaiting a response and suppresses repeated requests', async () => {
    let complete;
    const held = new Promise(resolve => { complete = resolve; });
    const panel = page(() => held);
    panel.sku.value = sku;
    const running = panel.actions.plan.trigger('click');
    assert.equal(panel.sku.disabled, true);
    assert.ok(panel.buttons.every(button => button.disabled));
    assert.equal(panel.approval.hidden, true);
    assert.match(panel.message.textContent, /Processing/);
    await panel.actions.plan.trigger('click');
    await panel.actions.status.trigger('click');
    await panel.actions.advance.trigger('click');
    assert.equal(panel.requests.length, 1);

    complete(plan()());
    await running;
    assert.equal(panel.sku.disabled, false);
    assert.equal(panel.actions.advance.disabled, true);
    assert.ok(panel.buttons.filter(button => button !== panel.actions.advance).every(button => !button.disabled));
    assert.equal(panel.agree.checked, false);
});

test('a lost write response consumes the approval and awaits a manual status check', async () => {
    const panel = page(plan(), () => Promise.reject(new Error('Lost response')),
        listing({sku, state: 'unconfirmed', code: 'submission_unknown'}));
    panel.sku.value = sku;
    await panel.actions.plan.trigger('click');
    approve(panel);
    await panel.actions.advance.trigger('click');
    await panel.actions.advance.trigger('click');

    assert.match(panel.message.textContent, /No confirmed response/);
    assert.equal(panel.requests.length, 2);
    assert.equal(panel.timers.length, 0);
    assert.equal(panel.actions.advance.disabled, true);
    assert.equal(panel.agree.checked, false);
    await panel.actions.observe.trigger('click');
    assert.equal(panel.requests.length, 3);
    assert.equal(panel.requests[2].options.body.get('operation'), 'observe');
    assert.equal(panel.requests[2].options.body.has('acknowledge'), false);
    assert.match(panel.message.textContent, /unconfirmed/);
});

test('clears approval on denied responses and read errors without retrying', async () => {
    const markup = '<svg onload=alert(1)>';
    const denied = (status, allowed) => () => ({ok: status, json: async () => ({ok: allowed, code: markup})});
    for (const [failure, expected] of [
        [denied(false, true), `Check the listing settings and status. ${markup}`],
        [denied(true, false), `Check the listing settings and status. ${markup}`],
        [() => Promise.reject(new Error('Network error')), 'No confirmed response. Refresh seller status before trying another step.'],
        [() => ({ok: false, json: async () => { throw new Error('HTML response'); }}),
            'No confirmed response. Refresh seller status before trying another step.']
    ]) {
        const panel = page(plan(), failure);
        panel.sku.value = sku;
        await panel.actions.plan.trigger('click');
        approve(panel);
        await panel.actions.observe.trigger('click');
        assert.equal(panel.message.textContent, expected);
        assert.equal(panel.sku.disabled, false);
        assert.equal(panel.approval.hidden, true);
        assert.equal(panel.agree.checked, false);
        assert.equal(panel.actions.advance.disabled, true);
        assert.equal(panel.output.hidden, true);
        await panel.actions.advance.trigger('click');
        assert.equal(panel.requests.length, 2);
        assert.equal(panel.timers.length, 0);
    }
});

test('summarizes the exact commercial terms and next write while the plan is current', async () => {
    const panel = page(plan({
        next_action: 'ebay_publish_offer_next', account: 'seller-42', run_id: 4, command: {price: '19.99 EUR', quantity: 3}
    }));
    panel.sku.value = sku;
    await panel.actions.plan.trigger('click');
    assert.match(panel.fields['[data-guidance]'].textContent, /Publish.*eBay/);
    assert.equal(panel.fields['[data-account]'].textContent, 'seller-42');
    assert.equal(panel.fields['[data-price]'].textContent, '19.99 EUR');
    assert.equal(panel.fields['[data-units]'].textContent, 3);
    assert.equal(panel.fields['[data-run]'].textContent, 4);
    assert.equal(panel.fields['[data-terms]'].hidden, false);
    panel.sku.trigger('input');
    assert.equal(panel.fields['[data-guidance]'].hidden, true);
    assert.equal(panel.fields['[data-terms]'].hidden, true);
});
