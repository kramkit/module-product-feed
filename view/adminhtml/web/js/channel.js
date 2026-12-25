define(['mage/translate'], function ($t) {
    'use strict';
    function normalize(value) {
        return String(value).normalize('NFKD').replace(/\p{M}/gu, '').toLowerCase();
    }

    function matches(rows, query, scope, format, passed, comparison, group = false, kind = '') {
        const terms = normalize(query).split(/\s+/).filter(Boolean);
        const score = row => comparison?.templates[row.key];
        const results = rows.filter(row => (!scope || scope === row.scope)
            && (!kind || kind === row.kind || (kind === 'commerce' && row.commerce))
            && (!format || row.formats.includes(format))
            && terms.every(word => row.search.includes(word))
            && (!passed || (comparison?.offers > 0 && score(row)?.passing === comparison.offers)));
        if (comparison?.offers) {
            results.sort((a, b) => score(b).passing - score(a).passing
                || Number(score(a).confirm_condition) - Number(score(b).confirm_condition)
                || score(a).warnings - score(b).warnings);
        }
        if (terms.length) {
            const rank = row => {
                const label = normalize(row.label);
                return terms.filter(word => label.includes(word)).length;
            };
            results.sort((a, b) => rank(b) - rank(a));
        }
        if (group) {
            const priority = {channel: 0, collection: 0, supplemental: 1, api: 2, starter: 3};
            results.sort((a, b) => priority[a.scope] - priority[b.scope]);
            const seen = new Set();
            return results.filter(row => {
                if (!row.destination || seen.has(row.destination)) {
                    return false;
                }
                seen.add(row.destination);
                return true;
            });
        }
        return results;
    }

    function comparisonCsv(rows, comparison) {
        const cell = text => {
            let value = String(text);
            if (/^[\s\p{Cf}]*[=+@\-＝＋＠－]/u.test(value)) {
                value = "'" + value;
            }
            return '"' + value.replace(/"/g, '""') + '"';
        };
        const header = 'template,destination,label,type,default_format,sample,passing,warnings,confirm_condition,blocking_fields,category,currency,guide';
        return header + '\r\n' + rows.map(row => {
            const fit = comparison.templates[row.key];
            return [row.key, row.destination || '', row.label, row.scope, row.preferred, comparison.offers, fit.passing, fit.warnings,
                fit.confirm_condition, Object.entries(fit.gaps).map(([key, value]) => key + '=' + value.count).join(' '),
                row.kind || '', row.currency || '', row.guide?.href || '']
                .map(cell).join(',');
        }).join('\r\n') + '\r\n';
    }

    function node(tag, text, className = '') {
        const child = document.createElement(tag);
        child.className = className;
        child.textContent = text;
        return child;
    }

    function init(config, element) {
        const form = element.closest('form');
        const channel = form.querySelector('#kkfeed-channel');
        const format = form.querySelector('#kkfeed-format');
        const panels = [...element.querySelectorAll('[data-channel]')];
        channel.addEventListener('change', () => {
            const listing = channel.value.endsWith('_listing');
            const source = form.querySelector('[data-listing-source]');
            if (source) {
                source.hidden = !channel.value.endsWith('_sync') && !source.querySelector('input').value;
            }
            const options = form.querySelector('[data-listing-options]');
            if (options) {
                options.hidden = !listing && !options.querySelector('textarea').value;
            }
            if (listing || channel.value.endsWith('_sync')) {
                const settings = {strict: '1', stock: listing ? 'in_stock' : 'all', refresh_minutes: '0'};
                if (listing) {
                    settings.review_required = '1';
                    settings.limit_to_salable = '1';
                }
                for (const [key, value] of Object.entries(settings)) {
                    const field = form.querySelector('#kkfeed-' + key);
                    if (field) field.value = value;
                }
            }
            for (const panel of panels) {
                panel.hidden = channel.value !== panel.dataset.channel;
                if (!panel.hidden) {
                    format.value = panel.dataset.format;
                    format.dispatchEvent(new Event('change', {bubbles: true}));
                }
            }
        });
        const root = form.querySelector('[data-library]');
        if (!root) {
            return;
        }
        const get = selector => root.querySelector(selector);
        const search = get('[data-filter="search"]');
        const scope = get('[data-filter="scope"]');
        const type = get('[data-filter="format"]');
        const kind = get('[data-filter="kind"]');
        const kinds = Object.fromEntries([...kind.options].map(option => [option.value, option.textContent]));
        const group = get('[data-destinations]');
        const passed = get('[data-compatible]');
        const sku = get('[data-compare-sku]');
        const status = get('[data-status]');
        const compare = get('[data-compare]');
        const download = get('[data-export]');
        const more = get('[data-more]');
        const cards = get('[data-cards]');
        const rows = panels.map(panel => ({
            key: panel.dataset.channel,
            destination: panel.dataset.destination,
            kind: panel.dataset.kind,
            commerce: panel.dataset.commerce === '1',
            currency: panel.dataset.currency,
            guide: panel.querySelector('[data-guide]'),
            label: panel.querySelector('strong').textContent,
            scope: panel.dataset.scope,
            description: panel.querySelector('p').textContent,
            required: panel.querySelector('small').textContent,
            search: normalize([panel.dataset.channel, panel.dataset.fields, panel.dataset.destination, panel.textContent].join(' ')),
            preferred: panel.dataset.format,
            formats: panel.dataset.formats.split(',')
        }));
        const categories = Object.fromEntries([...scope.options].map(option => [option.value, option.textContent]));
        let version = 0, comparison, limit = 6;
        function filtered() {
            return matches(rows, search.value, scope.value, type.value, passed.checked, comparison, group.checked, kind.value);
        }
        function display() {
            const results = filtered();
            const label = group.checked ? $t('Matching destinations') : $t('Matching templates');
            get('[data-count]').textContent = label + ' · ' + results.length;
            more.hidden = results.length <= limit;
            download.hidden = !comparison?.offers || !results.length;
            const fragment = document.createDocumentFragment();
            for (const row of results.slice(0, limit)) {
                const card = node('article', '', 'kkfeed-template');
                const title = node('strong', row.label);
                const selectedFormat = type.value || row.preferred;
                const subtitle = [row.kind ? kinds[row.kind] : categories[row.scope], selectedFormat.toUpperCase(), row.currency].filter(Boolean).join(' · ');
                card.append(node('small', subtitle), title, node('p', row.description));
                const fit = comparison?.templates[row.key];
                if (fit && comparison.offers) {
                    const summary = fit.passing + ' / ' + comparison.offers + ' ' + $t('pass field checks')
                        + ' · ' + fit.warnings + ' ' + $t('warnings');
                    card.append(node('strong', summary, fit.passing === comparison.offers ? 'kkfeed-ok' : 'kkfeed-gap'));
                    if (fit.confirm_condition) {
                        card.append(node('p', $t('Confirm the new condition fallback before publishing.')));
                    }
                    const gaps = Object.entries(fit.gaps);
                    if (gaps.length) {
                        const details = node('details', '');
                        details.append(node('summary', $t('Blocking fields') + ' · ' + gaps.length));
                        for (const [name, problem] of gaps) {
                            details.append(node('p', name + ' (' + problem.count + ') · ' + problem.message));
                        }
                        card.append(details);
                    }
                }
                const button = node('button', $t('Use in draft'), 'action-secondary');
                button.type = 'button';
                button.addEventListener('click', () => {
                    channel.value = row.key;
                    channel.dispatchEvent(new Event('change', {bubbles: true}));
                    format.value = selectedFormat;
                    format.dispatchEvent(new Event('change', {bubbles: true}));
                    channel.dispatchEvent(new Event('input', {bubbles: true}));
                    root.open = false;
                    channel.focus();
                });
                card.append(node('small', row.required), button);
                if (row.guide) {
                    card.append(row.guide.cloneNode(true));
                }
                fragment.append(card);
            }
            cards.replaceChildren(fragment);
        }
        function clear() {
            if (comparison || compare.disabled) {
                ++version;
                comparison = null;
                passed.disabled = true;
                passed.checked = false;
                status.textContent = $t('Settings changed. Recalculate the comparison.');
                display();
            }
        }
        for (const event of ['input', 'change']) {
            form.addEventListener(event, e => {
                if (e.target === sku || (e.target.name && e.target.name.startsWith('definition['))) {
                    clear();
                }
            });
        }
        root.addEventListener('keydown', event => {
            if (event.key === 'Enter' && event.target.matches('input[type="search"], [data-compare-sku]')) {
                event.preventDefault();
                if (event.target === sku) {
                    compare.click();
                }
            }
        });
        for (const control of [search, scope, type, kind, passed, group]) {
            control.addEventListener(control === search ? 'input' : 'change', () => {
                if (control === scope) {
                    group.checked = scope.value === 'channel';
                    if (['starter', 'custom'].includes(scope.value)) {
                        kind.value = '';
                    }
                }
                limit = 6;
                display();
            });
        }
        compare.addEventListener('click', async () => {
            clear();
            const current = ++version;
            status.textContent = $t('Checking the same sample against every template…');
            compare.disabled = true;
            try {
                const body = new URLSearchParams(new FormData(form));
                body.set('compare_templates', '1');
                body.set('preview_sku', sku.value);
                body.set('form_key', window.FORM_KEY);
                const response = await fetch(root.dataset.url, {
                    method: 'POST', body, headers: {'X-Requested-With': 'XMLHttpRequest'}
                });
                const data = await response.json();
                if (current !== version) {
                    return;
                }
                if (!data.ok) {
                    status.textContent = data.message;
                    return;
                }
                comparison = data.comparison;
                passed.disabled = !comparison.offers;
                status.textContent = comparison.offers
                    ? $t('Mapped sample') + ' · ' + comparison.offers + ' ' + $t('offers') + ' · ' + comparison.scanned + ' ' + $t('scanned')
                    : $t('No offers in this sample. Check filters or try a specific SKU.');
                limit = 6;
                display();
            } catch (error) {
                if (current === version) {
                    status.textContent = $t('Could not compare these templates. Reload the page and try again.');
                }
            } finally {
                compare.disabled = false;
            }
        });
        more.addEventListener('click', () => {
            limit += 12;
            display();
        });
        download.addEventListener('click', () => {
            if (!comparison?.offers) {
                return;
            }
            const url = URL.createObjectURL(new Blob([comparisonCsv(filtered(), comparison)], {type: 'text/csv;charset=UTF-8'}));
            const link = document.createElement('a');
            link.href = url;
            link.download = 'feed-template-comparison.csv';
            link.click();
            setTimeout(() => URL.revokeObjectURL(url), 1000);
        });
        root.hidden = false;
        display();
    }
    return Object.assign(init, {normalize, matches, comparisonCsv});
});
