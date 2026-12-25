define(['mage/translate'], function ($t) {
    'use strict';
    const number = new Intl.NumberFormat(undefined, {maximumFractionDigits: 4});
    const amount = (value, unit = '') => value == null ? '—' : number.format(value) + unit;

    function node(tag, text) {
        const element = document.createElement(tag);
        if (text !== undefined) {
            element.textContent = text;
        }
        return element;
    }

    function render(panel, report) {
        const labels = {all: $t('All offers'), control: $t('Control'), variant: $t('Variant')};
        const table = node('table');
        const row = node('tr');
        for (const label of [$t('Group'), $t('Offers with data'), $t('Impressions'), $t('Clicks'), $t('CTR'), $t('Revenue / spend / ROAS')]) {
            row.append(node('th', label));
        }
        const head = node('thead');
        head.append(row);
        const body = node('tbody');
        for (const [key, cohort] of Object.entries(report.cohorts)) {
            const line = node('tr');
            line.append(node('th', labels[key]), node('td', amount(cohort.offers_with_metrics) + ' / ' + amount(cohort.offers)),
                node('td', amount(cohort.impressions)), node('td', amount(cohort.clicks)), node('td', amount(cohort.ctr_percent, '%')));
            const money = node('td');
            const currencies = Object.entries(cohort.money_by_currency);
            if (!currencies.length) {
                money.textContent = '—';
            }
            for (const [currency, totals] of currencies) {
                const values = [amount(totals.revenue), amount(totals.spend), amount(totals.roas, '×')];
                money.append(node('div', currency + ' · ' + values.join(' / ')));
            }
            line.append(money);
            body.append(line);
        }
        table.append(head, body);
        const frame = node('div');
        frame.className = 'kkfeed-metrics-table';
        frame.append(table);
        panel.replaceChildren(node('p', $t('Unmatched metric SKUs') + ' · ' + amount(report.unmatched_metric_offers)), frame);
        if (report.ctr_gap_percentage_points != null) {
            panel.append(node('p', $t('Variant CTR minus control CTR in percentage points') + ' · ' + amount(report.ctr_gap_percentage_points)));
        }
        for (const note of report.notes) {
            panel.append(node('p', note));
        }
    }

    function init(config, element) {
        const button = element.querySelector('button');
        const metrics = element.querySelector('textarea');
        const panel = element.querySelector('[aria-live]');
        let generation = 0;
        metrics.addEventListener('input', () => {
            ++generation;
            panel.replaceChildren();
        });
        button.addEventListener('click', async () => {
            const current = ++generation;
            button.disabled = true;
            panel.textContent = $t('Calculating campaign results…');
            try {
                const response = await fetch(button.dataset.url, {
                    method: 'POST',
                    body: new URLSearchParams({
                        form_key: window.FORM_KEY, campaign_profile: button.dataset.profile,
                        publication: button.dataset.publication, metrics: metrics.value
                    }),
                    headers: {'X-Requested-With': 'XMLHttpRequest'}
                });
                const result = await response.json();
                if (current !== generation) {
                    return;
                }
                if (result.ok) {
                    render(panel, result.report);
                } else {
                    panel.textContent = result.message;
                }
            } catch (error) {
                if (current === generation) {
                    panel.textContent = $t('Could not calculate campaign performance. Reload the page and try again.');
                }
            } finally {
                button.disabled = false;
            }
        });
    }
    return init;
});
