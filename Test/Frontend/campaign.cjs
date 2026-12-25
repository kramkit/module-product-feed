const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

function fixture() {
    class Element {
        children = [];
        events = {};
        append(...nodes) { this.children.push(...nodes); }
        replaceChildren(...nodes) { this.textContent = ''; this.children = nodes; }
        addEventListener(event, callback) { this.events[event] = callback; }
        text() { return [this.textContent, ...this.children.map(child => child.text())].join(' '); }
    }
    const button = new Element(), input = new Element(), panel = new Element();
    button.dataset = {url: '/preview', profile: '4', publication: '12'};
    input.value = 'sku,clicks\nS,2';
    let finish;
    let init;
    const file = path.resolve(__dirname, '../../view/adminhtml/web/js/campaign.js');
    vm.runInNewContext(fs.readFileSync(file, 'utf8'), {
        define: (deps, factory) => { init = factory(value => value); },
        window: {FORM_KEY: 'test'}, document: {createElement: () => new Element()}, URLSearchParams,
        fetch: async (url, request) => {
            assert.equal(url, '/preview');
            assert.equal(request.body.get('publication'), '12');
            assert.equal(request.body.get('metrics'), input.value);
            return new Promise(resolve => { finish = result => resolve({json: async () => result}); });
        }
    }, {filename: file});
    init({}, {querySelector: key => key === 'button' ? button : key === 'textarea' ? input : panel});
    return {input, button, panel, resolve: result => finish(result)};
}

test('campaign view keeps zeroes distinct from missing values and groups money by currency', async () => {
    const {button, panel, resolve} = fixture();
    const pending = button.events.click();
    assert.equal(button.disabled, true);
    resolve({ok: true, report: {
        cohorts: {all: {offers: 2, offers_with_metrics: 1, impressions: 10, clicks: 0, ctr_percent: 0,
            money_by_currency: {EUR: {revenue: 200, spend: 20, roas: 10}, USD: {revenue: 0, spend: null, roas: null}}}},
        unmatched_metric_offers: 1, notes: ['Review the window'], ctr_gap_percentage_points: null
    }});
    await pending;
    assert.match(panel.text(), /0%/);
    assert.match(panel.text(), /EUR · 200 \/ 20 \/ 10×/);
    assert.match(panel.text(), /USD · 0 \/ — \/ —/);
    assert.doesNotMatch(panel.text(), /percentage points/);
    assert.equal(button.disabled, false);
});

test('editing pasted metrics discards a late response', async () => {
    const {button, input, panel, resolve} = fixture();
    const pending = button.events.click();
    input.value = '';
    input.events.input();
    resolve({ok: false, message: 'Late error'});
    await pending;
    assert.equal(panel.text().trim(), '');
    assert.equal(button.disabled, false);
});
