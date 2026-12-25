'use strict';

const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const code = fs.readFileSync(path.join(__dirname, '../../view/frontend/web/js/attribution.js'), 'utf8');
const token = 'claim.' + 'a'.repeat(43);
const endpoint = 'https://shop.example/kramkitfeedexport/attribution/capture';
const flush = () => new Promise(resolve => setImmediate(resolve));

function page(settings = {}) {
    const handlers = {};
    const requests = [];
    const document = {
        prerendering: settings.prerendering || false,
        cookie: settings.cookie || '',
        addEventListener: (event, callback) => { handlers[event] = callback; }
    };
    const window = {location: {href: settings.url || 'https://shop.example/product?kk_feed=' + token + '#size=3'}};
    vm.runInNewContext(code, {
        window, navigator: settings.navigator || {}, document, URL, URLSearchParams,
        fetch: (target, options) => {
            requests.push({target, options});
            return Promise.resolve({ok: true});
        },
        define: (_, factory) => factory()({
            parameter: 'kk_feed', endpoint: settings.endpoint || endpoint, cookie: 'measurement', value: 'yes'
        })
    });
    return {document, requests, handlers};
}

test('sends a single same-origin POST after consent and removes attribution after withdrawal', async () => {
    const {document, requests, handlers} = page();
    await flush();
    assert.equal(requests.length, 0);
    document.cookie = 'other=a; measurement=yes';
    handlers['kramkit:feed:consent-changed']();
    handlers['kramkit:feed:consent-changed']();
    await flush();
    assert.equal(requests.length, 1);
    assert.equal(requests[0].target, endpoint);
    const {options} = requests[0];
    assert.equal(options.body.get('token'), token);
    assert.equal(options.method, 'POST');
    assert.equal(options.credentials, 'same-origin');
    assert.equal(options.redirect, 'error');
    document.cookie = '';
    handlers['kramkit:feed:consent-changed']();
    await flush();
    assert.equal(requests.length, 2);
    assert.equal(requests[1].options.body.get('token'), '');
});

test('skips malformed tokens, privacy signals and non-HTTPS or cross-origin requests', async () => {
    for (const override of [
        {url: 'https://shop.example/p?kk_feed=invalid'},
        {url: 'http://shop.example/p?kk_feed=' + token},
        {endpoint: 'https://different.example/endpoint'},
        {navigator: {globalPrivacyControl: true}},
        {navigator: {doNotTrack: '1'}},
        {cookie: 'other_measurement=yes'}
    ]) {
        const {requests} = page({cookie: 'measurement=yes', ...override});
        await flush();
        assert.deepEqual(requests, []);
    }
});

test('does not count prerendered links before activation', async () => {
    const {requests, handlers} = page({prerendering: true, cookie: 'measurement=yes'});
    await flush();
    assert.equal(requests.length, 0);
    handlers.prerenderingchange();
    await flush();
    assert.equal(requests.length, 1);
});
