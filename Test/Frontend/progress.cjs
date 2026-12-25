'use strict';

const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const filename = path.join(__dirname, '../../view/adminhtml/web/js/progress.js');
const source = fs.readFileSync(filename, 'utf8');
const endpoint = '/admin/kramkitfeed/profile/progress/id/4';
const settle = () => new Promise(resolve => setImmediate(resolve));

function page(responses, canStop = true) {
    const label = {textContent: 'starting · 0'};
    const form = canStop ? {hidden: false} : null;
    const meter = {
        max: 1,
        hidden: false,
        removeAttribute(name) {
            assert.equal(name, 'value');
            delete this.value;
        }
    };
    const elements = {'[data-progress-state]': label, progress: meter, form};
    const root = {
        dataset: {url: endpoint, run: '12'},
        isConnected: true,
        querySelector: selector => elements[selector]
    };
    const requests = [];
    const timers = [];

    vm.runInNewContext(source, {
        define: (_, factory) => factory(text => text)({}, root),
        fetch: async (url, options) => {
            requests.push({url, options});
            const next = responses.shift();
            if (!next) {
                throw new Error('Unexpected progress request');
            }
            return next();
        },
        setTimeout: (callback, delay) => timers.push({callback, delay})
    }, {filename});

    return {
        root, label, meter, form, requests, timers,
        poll() {
            assert.equal(timers.length, 1);
            const {callback, delay} = timers.shift();
            assert.equal(delay, 4000);
            return callback();
        }
    };
}

function reply(progress, ok = true) {
    return () => ({ok, json: async () => ({progress})});
}

function running(overrides = {}) {
    return {
        run_id: 12, phase: 'processing', processed: 0, total: 50, stop_requested: false,
        ...overrides
    };
}

test('loads current progress immediately and polls with the correct request options', async () => {
    const panel = page([
        reply(running()),
        reply(running({phase: 'verifying', total: 0, processed: 46}))
    ]);
    assert.equal(panel.requests.length, 1);
    const {url, options} = panel.requests[0];
    assert.equal(url, endpoint);
    assert.equal(options.credentials, 'same-origin');
    assert.equal(options.redirect, 'error');
    assert.equal(options.cache, 'no-store');
    assert.equal(options.headers['X-Requested-With'], 'XMLHttpRequest');
    assert.equal(options.method, undefined);
    assert.equal(panel.timers.length, 0);

    await settle();
    assert.equal(panel.label.textContent, 'Processing products · 0 / 50');
    assert.equal(panel.meter.max, 50);
    assert.equal(panel.meter.value, 0);
    assert.equal(panel.meter.hidden, false);
    assert.equal(panel.form.hidden, false);

    await panel.poll();
    assert.equal(panel.label.textContent, 'Checking the generated file · 46');
    assert.equal(Object.hasOwn(panel.meter, 'value'), false);
    assert.equal(panel.requests.length, 2);
    assert.equal(panel.timers.length, 1);
});

test('hides the stop control after a stop request and keeps polling until the run ends', async () => {
    const panel = page([
        reply(running({processed: 21})),
        reply(running({processed: 22, stop_requested: true})),
        reply(null)
    ]);
    await settle();
    assert.equal(panel.form.hidden, false);

    await panel.poll();
    assert.equal(panel.form.hidden, true);
    assert.equal(panel.meter.hidden, false);
    assert.equal(panel.meter.value, 22);
    assert.equal(panel.label.textContent, 'Stopping after the current batch…');

    await panel.poll();
    assert.equal(panel.form.hidden, true);
    assert.equal(panel.meter.hidden, true);
    assert.match(panel.label.textContent, /This run has ended/);
    assert.equal(panel.timers.length, 0);
});

test('reads progress when the user has no stop form', async () => {
    const panel = page([reply(running({phase: 'extracting', processed: 9})), reply(null)], false);
    await settle();
    assert.equal(panel.form, null);
    assert.equal(panel.label.textContent, 'Reading catalog · 9 / 50');
    assert.equal(panel.meter.value, 9);

    await panel.poll();
    assert.equal(panel.meter.hidden, true);
    assert.match(panel.label.textContent, /This run has ended/);
    assert.equal(panel.timers.length, 0);
});

test('a different run ID ends polling without showing the new run in the old card', async () => {
    const panel = page([reply(running({processed: 13})), reply(running({run_id: 13, processed: 34}))]);
    await settle();

    await panel.poll();
    assert.equal(panel.form.hidden, true);
    assert.equal(panel.meter.hidden, true);
    assert.equal(panel.meter.value, 13);
    assert.match(panel.label.textContent, /This run has ended/);
    assert.equal(panel.timers.length, 0);
});

test('failed polling displays a reload message and clears the polling loop', async t => {
    const failures = {
        'non-success HTTP response': reply(running({processed: 34}), false),
        'missing progress property': () => ({ok: true, json: async () => ({message: 'Invalid response'})}),
        'invalid JSON': () => ({ok: true, json: async () => { throw new SyntaxError('Invalid JSON'); }}),
        'network failure': () => { throw new Error('Network error'); }
    };
    for (const [name, failure] of Object.entries(failures)) {
        await t.test(name, async () => {
            const panel = page([reply(running({processed: 13})), failure]);
            await settle();

            await panel.poll();
            assert.equal(panel.label.textContent, 'Progress unavailable. Reload to check the current run.');
            assert.equal(panel.meter.value, 13);
            assert.equal(panel.meter.hidden, true);
            assert.equal(panel.form.hidden, true);
            assert.equal(panel.timers.length, 0);
            assert.equal(panel.requests.length, 2);
        });
    }
});

test('stops making requests after the card leaves the page', async () => {
    const panel = page([reply(running())]);
    await settle();
    panel.root.isConnected = false;

    await panel.poll();
    assert.equal(panel.requests.length, 1);
    assert.equal(panel.timers.length, 0);
});
