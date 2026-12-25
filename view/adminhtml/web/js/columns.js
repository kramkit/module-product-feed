define(['mage/translate'], function ($t) {
    'use strict';

    const noField = '';
    const omitField = 'omit:column';
    const aliases = {
        id: ['sku', 'offer_id', 'product_id', 'retailer_id'],
        title: ['name', 'product_name', 'product_title'],
        description: ['product_description'],
        link: ['url', 'product_url', 'product_link', 'landing_page'],
        image_link: ['image', 'image_url', 'main_image', 'main_image_url'],
        price: ['regular_price'],
        sale_price: ['discounted_price'],
        availability: ['stock_status'],
        item_group_id: ['parent_sku', 'group_id', 'variant_group_id'],
        brand: ['manufacturer', 'maker'],
        gtin: ['ean', 'upc', 'barcode'],
        mpn: ['part_number', 'manufacturer_part_number'],
        color: ['colour'],
        quantity: ['stock_quantity'],
        product_type: ['product_path'],
        google_product_category: ['google_category']
    };

    function fail(phrase, ...values) {
        throw new Error(phrase.replace(/%([1-9][0-9]*)/g, (token, index) => values[index - 1] ?? token));
    }

    function parseHeader(value, format, maxColumns) {
        if (!['csv', 'tsv', 'semicolon', 'pipe'].includes(format) || value.length > 20000) {
            fail($t('Choose a header separator and enter up to 20,000 characters.'));
        }
        const header = value.replace(/^\uFEFF/, '').replace(/[\r\n]+$/, '');
        if (header.trim() === '' || /[\r\n]/.test(header)) {
            fail($t('Paste one header row without product records.'));
        }
        const cells = [];
        const seen = new Set();
        const separator = {csv: ',', tsv: '\t', semicolon: ';', pipe: '|'}[format];
        const pattern = {
            tsv: /(?:"((?:[^"]|"")*)"|([^"\t]*))(\t|$)/y,
            csv: /(?:"((?:[^"]|"")*)"|([^",]*))(,|$)/y,
            semicolon: /(?:"((?:[^"]|"")*)"|([^";]*))(;|$)/y,
            pipe: /(?:"((?:[^"]|"")*)"|([^"|]*))(\||$)/y
        }[format];
        let match;
        do {
            match = pattern.exec(header);
            if (!match || cells.length >= maxColumns) {
                fail($t('Check the header separators and double quotes. Use at most %1 columns.'), maxColumns);
            }
            const name = match[1] === undefined ? match[2] : match[1].replace(/""/g, '"');
            if (name.trim() === '' || /[\x00-\x08\x0b-\x1f\x7f]/.test(name)) {
                fail($t('Enter a valid header for column %1.'), cells.length + 1);
            }
            const key = name.trim().toLowerCase();
            if (seen.has(key)) {
                fail($t('The header repeats the column %1.'), name);
            }
            seen.add(key);
            cells.push(name);
        } while (match[3] === separator);
        return cells;
    }

    function fieldKey(value) {
        return value.trim().toLowerCase().replace(/[ .-]+/g, '_');
    }

    function matchField(name, fields, preset) {
        const key = fieldKey(name);
        const channelMatches = Object.entries(preset.aliases ?? {})
            .filter(([source, output]) => Object.hasOwn(fields, source) && fieldKey(output) === key);
        if (channelMatches.length === 1) {
            return channelMatches[0][0];
        }
        if (channelMatches.length > 1) {
            return noField;
        }
        if (Object.hasOwn(fields, key)) {
            return key;
        }
        return Object.keys(aliases).find(field => Object.hasOwn(fields, field) && aliases[field].includes(key)) ?? noField;
    }

    function safeName(value, xml) {
        if (typeof value !== 'string' || value.trim() !== value) {
            return false;
        }
        return xml ? /^(?!xml)[a-z_][a-z0-9_.-]{0,79}$/i.test(value) : /^[a-z_][a-z0-9_. -]{0,79}$/i.test(value);
    }

    function buildLayout(current, columns, fields, channel, preset, format) {
        if (channel === 'chatgpt') {
            throw new Error($t('The ChatGPT discovery format uses fixed columns. Choose another channel to import a custom layout.'));
        }
        const xml = format === 'xml';
        const output = Object.create(null);
        const names = new Set();
        for (const {name, field} of columns) {
            if (field === omitField) {
                continue;
            }
            if (!Object.hasOwn(fields, field)) {
                fail($t('Choose a feed field for %1 or mark the column for omission.'), name);
            }
            if (!safeName(name, xml)) {
                fail($t('Use a valid name for column %1 in the selected output format.'), name);
            }
            if (Object.hasOwn(output, field) || names.has(name.toLowerCase())) {
                fail($t('Use each feed field and output column once. Check column %1.'), name);
            }
            output[field] = name;
            names.add(name.toLowerCase());
        }
        if (names.size === 0) {
            fail($t('Map at least one output column.'));
        }
        const missing = preset.required.filter(field => !Object.hasOwn(output, field));
        if (missing.length) {
            fail($t('Include the required feed fields %1.'), missing.map(field => fields[field] ?? field).join(', '));
        }
        if (['meta', 'meta_apparel'].includes(channel) && !['brand', 'gtin', 'mpn'].some(field => Object.hasOwn(output, field))) {
            fail($t('Include brand, GTIN or manufacturer part number in a Meta retail layout.'));
        }

        let existing;
        try {
            existing = current.trim() === '' ? {} : JSON.parse(current);
        } catch (error) {
            fail($t('Correct the current custom output layout JSON before applying new columns.'));
        }
        if (!existing || Array.isArray(existing) || typeof existing !== 'object'
            || Object.keys(existing).some(key => !['root', 'item', 'fields', 'delimiter'].includes(key))) {
            fail($t('Correct the current custom output layout JSON before applying new columns.'));
        }
        const next = {};
        if (Object.hasOwn(existing, 'delimiter')) {
            if (format !== 'csv' || ![',', ';', '|'].includes(existing.delimiter)) {
                fail($t('Check the current CSV separator before applying new columns.'));
            }
            next.delimiter = existing.delimiter;
        }
        for (const key of ['root', 'item']) {
            if (Object.hasOwn(existing, key)) {
                if (!xml || !safeName(existing[key], true)) {
                    fail($t('Correct the existing XML element name for %1 before applying new columns.'), key);
                }
                next[key] = existing[key];
            }
        }
        next.fields = output;
        return JSON.stringify(next, null, 2);
    }

    function init(config, element) {
        const form = element.closest('form');
        const layout = form?.querySelector('#kkfeed-layout');
        const channel = form?.querySelector('#kkfeed-channel');
        const format = form?.querySelector('#kkfeed-format');
        if (!layout || !channel || !format) {
            return;
        }
        const header = element.querySelector('[data-role="header-row"]');
        const headerFormat = element.querySelector('[data-role="header-format"]');
        const review = element.querySelector('[data-role="review-columns"]');
        const apply = element.querySelector('[data-role="apply-columns"]');
        const choicesPanel = element.querySelector('[data-role="column-choices"]');
        const status = element.querySelector('[data-role="columns-status"]');
        const fields = config.fields;
        let choices = [];

        function clear() {
            choices = [];
            choicesPanel.replaceChildren();
            choicesPanel.hidden = true;
            apply.disabled = true;
            status.textContent = '';
        }

        review.addEventListener('click', () => {
            clear();
            try {
                const names = parseHeader(header.value, headerFormat.value, Object.keys(fields).length);
                const preset = config.presets[channel.value];
                choices = names.map(name => {
                    const label = document.createElement('label');
                    const caption = document.createElement('span');
                    const select = document.createElement('select');
                    label.className = 'kkbuilder-field';
                    caption.className = 'kkbuilder-label';
                    caption.textContent = name;
                    select.append(new Option($t('Choose a feed field'), noField), new Option($t('Omit column'), omitField));
                    for (const [field, text] of Object.entries(fields)) {
                        select.append(new Option(text, field));
                    }
                    select.value = matchField(name, fields, preset);
                    label.append(caption, select);
                    choicesPanel.append(label);
                    return {name, select};
                });
                choicesPanel.hidden = false;
                apply.disabled = false;
                status.textContent = $t('Review the suggested matches and choose a feed field or omit each unmatched column.');
            } catch (error) {
                status.textContent = error.message;
            }
        });
        apply.addEventListener('click', () => {
            if (choices.length === 0) {
                return;
            }
            try {
                const columns = choices.map(({name, select}) => ({name, field: select.value}));
                const next = buildLayout(layout.value, columns, fields, channel.value, config.presets[channel.value], format.value);
                const delimiter = {pipe: '|', semicolon: ';'}[headerFormat.value];
                layout.value = format.value === 'csv' && delimiter
                    ? JSON.stringify({...JSON.parse(next), delimiter}, null, 2) : next;
                layout.dispatchEvent(new Event('input', {bubbles: true}));
                status.textContent = $t('Columns applied to the draft. Preview or save the profile to use this layout.');
            } catch (error) {
                status.textContent = error.message;
            }
        });
        element.hidden = false;
        headerFormat.value = format.value === 'tsv' ? 'tsv' : 'csv';
        header.addEventListener('input', clear);
        headerFormat.addEventListener('change', clear);
        channel.addEventListener('change', clear);
    }

    return Object.assign(init, {parseHeader, matchField, buildLayout, omitField});
});
