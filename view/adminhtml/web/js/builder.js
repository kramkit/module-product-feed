define(['mage/translate'], function ($t) {
    'use strict';

    const primaryFields = [
        'title', 'description', 'condition', 'availability', 'brand', 'gtin', 'mpn', 'color', 'size', 'material', 'pattern',
        'gender', 'age_group', 'google_product_category', 'product_type',
        'custom_label_0', 'custom_label_1', 'custom_label_2', 'custom_label_3', 'custom_label_4'
    ];
    const aliases = {
        brand: ['brand', 'manufacturer', 'maker', 'marque'],
        gtin: ['gtin', 'ean', 'upc', 'barcode', 'isbn'],
        mpn: ['mpn', 'manufacturer part number', 'part number'],
        color: ['color', 'colour', 'shade', 'hue', 'tone', 'couleur', 'farbe', 'kleur', 'colore'],
        size: ['size', 'sizing', 'taille', 'grosse', 'maat', 'taglia'],
        material: ['material', 'fabric', 'composition'],
        pattern: ['pattern', 'print'],
        gender: ['gender', 'sex'],
        age_group: ['age group', 'age range'],
        product_type: ['product type', 'product category']
    };
    const variantFields = ['color', 'size', 'material', 'pattern', 'gender', 'age_group'];
    const colorWord = /\b(?:black|white|gray|grey|red|green|blue|navy|brown|beige|yellow|orange|purple|pink|teal|cyan|maroon|olive|indigo)\b/;
    const emptyOperators = ['empty', 'not_empty'];
    const customLabel = /^custom_label_[0-4]$/;

    function message(phrase, ...values) {
        return phrase.replace(/%([1-9][0-9]*)/g, (token, index) => values[index - 1] ?? token);
    }

    function node(tag, className, content) {
        const result = document.createElement(tag);
        if (className) {
            result.className = className;
        }
        if (content !== undefined) {
            result.textContent = content;
        }
        return result;
    }

    function button(label, onClick, className = 'kkbuilder-button') {
        const result = node('button', className, label);
        result.type = 'button';
        result.addEventListener('click', onClick);
        return result;
    }

    function field(label, control) {
        const wrapper = node('label', 'kkbuilder-field');
        wrapper.append(node('span', 'kkbuilder-label', label), control);
        return wrapper;
    }

    function textInput(value, onInput, maxLength = 500) {
        const input = node('input');
        input.type = 'text';
        input.value = value;
        input.maxLength = maxLength;
        input.addEventListener('input', () => onInput(input.value));
        return input;
    }

    function select(options, value, onChange) {
        const input = node('select');
        for (const choice of options) {
            if (choice.options) {
                const group = node('optgroup');
                group.label = choice.label;
                for (const [key, label] of choice.options) {
                    group.append(new Option(label, key));
                }
                input.append(group);
            } else {
                input.append(new Option(choice[1], choice[0]));
            }
        }
        if (![...input.options].some(option => option.value === value)) {
            input.append(new Option(value, value));
        }
        input.value = value;
        input.addEventListener('change', () => onChange(input.value));
        return input;
    }

    function searchText(value) {
        return String(value).normalize('NFKD').replace(/[\u0300-\u036f]/g, '').toLowerCase();
    }

    function parseMapping(expression) {
        const parts = expression === '' ? [] : expression.split('|').map(part => part.trim());
        const fallback = parts.at(-1)?.startsWith('=') ? parts.pop().slice(1) : null;
        return {sources: parts, fallback};
    }

    function serializeMapping(mapping) {
        const parts = [...mapping.sources];
        if (mapping.fallback !== null && mapping.fallback.trim() !== '') {
            parts.push('=' + mapping.fallback.trim());
        }
        return parts.join('|');
    }

    function addSource(expression, source, index) {
        const mapping = parseMapping(expression);
        if (!mapping.sources.includes(source)) {
            mapping.sources.splice(index ?? mapping.sources.length, 0, source);
        }
        return serializeMapping(mapping);
    }

    function preferSource(expression, source) {
        const mapping = parseMapping(expression);
        mapping.sources = [source, ...mapping.sources.filter(value => value !== source)];
        return serializeMapping(mapping);
    }

    function move(items, from, to) {
        if (from < 0 || from >= items.length || to < 0 || to >= items.length || from === to) {
            return;
        }
        items.splice(to, 0, items.splice(from, 1)[0]);
    }

    function parseTaxonomy(source) {
        const rows = [];
        const used = new Set();
        for (const line of source.split(/\r\n|[\n\r\v\f\u0085\u2028\u2029]/)) {
            if (line.trim() === '') {
                continue;
            }
            const match = /^(\d{1,10})\s*=\s*(.*)$/.exec(line.trim());
            if (!match || match[1].startsWith('0') || used.has(match[1])) {
                return null;
            }
            used.add(match[1]);
            rows.push({id: match[1], taxonomy: match[2].trim()});
        }
        return rows;
    }

    function taxonomyPaths(categories) {
        const result = new Map();
        for (const entry of categories) {
            const parent = result.get(String(entry.parent_id));
            const path = parent && parent.depth > 0 ? parent.path + ' › ' + entry.label : entry.label;
            result.set(String(entry.id), {...entry, path});
        }
        return result;
    }

    function suggestions(attributes, mapping, samples, axisCounts = {}) {
        const axes = new Set(Object.keys(axisCounts));
        const colorOptions = new Set();
        for (const sample of samples) {
            for (const issue of sample.issues ?? []) {
                if (issue.code === 'unmapped_variant_axis') {
                    axes.add(issue.field);
                    const value = sample.variant_options?.[issue.field];
                    if (typeof value === 'string' && colorWord.test(searchText(value))) {
                        colorOptions.add(issue.field);
                    }
                }
            }
        }
        const currentSources = new Map(Object.entries(mapping).map(([field, value]) => [field, parseMapping(value).sources]));
        const used = new Set([...currentSources.values()].flat());
        const result = [];
        for (const [target, names] of Object.entries(aliases)) {
            if (!Object.hasOwn(mapping, target)) {
                continue;
            }
            let best = null;
            let tied = false;
            for (const [code, label] of Object.entries(attributes)) {
                if (!/^[a-z][a-z0-9_]*$/.test(code)) {
                    continue;
                }
                const fromVariant = axes.has(code) && variantFields.includes(target);
                const priority = currentSources.get(target).indexOf(code);
                if (used.has(code) && !(fromVariant && priority > 0)) {
                    continue;
                }
                if (mapping[target] && !fromVariant) {
                    continue;
                }
                const words = searchText(code.replace(/_/g, ' '));
                const caption = searchText(label);
                const exactCode = names.includes(words);
                const exactLabel = names.includes(caption);
                const contains = names.some(name => (' ' + words + ' ' + caption + ' ').includes(' ' + name + ' '));
                const optionLooksLikeColor = target === 'color' && fromVariant && colorOptions.has(code);
                if (!contains && !optionLooksLikeColor) {
                    continue;
                }
                const score = (fromVariant ? 10 : 0) + (exactCode ? 3 : (exactLabel ? 2 : Number(contains)));
                if (best === null || score > best.score) {
                    best = {target, code, score, fromVariant};
                    tied = false;
                } else if (score === best.score) {
                    tied = true;
                }
            }
            if (best !== null && !tied) {
                result.push(best);
                used.add(best.code);
            }
        }
        return result;
    }

    function bindPreview(form, runPreview) {
        form.addEventListener('submit', event => {
            const trigger = event.submitter;
            if (trigger?.matches('[data-kk-live-preview], button[name="action"][value="preview"]')) {
                event.preventDefault();
                runPreview(trigger, new URLSearchParams(new FormData(form)));
            }
        });
    }

    function emptyGroup() {
        return {mode: 'all', children: []};
    }

    function source(ref) {
        return {kind: 'source', ref};
    }

    function literal(value = '') {
        return {kind: 'text', value};
    }

    function newCondition() {
        return {left: source('product.sku'), op: 'equal', right: literal()};
    }

    function serializeRules(rules) {
        const result = {};
        if (rules.filter?.children.length) {
            result.filter = rules.filter;
        }
        if (rules.transforms?.length) {
            result.transforms = rules.transforms;
        }
        return Object.keys(result).length ? JSON.stringify(result) : '';
    }

    function validOperand(operand) {
        return operand?.kind === 'source' && typeof operand.ref === 'string'
            || operand?.kind === 'text' && typeof operand.value === 'string';
    }

    function validGroup(group, depth, limit) {
        return depth <= limit && ['all', 'any'].includes(group?.mode) && Array.isArray(group.children)
            && group.children.every(child => child?.mode
                ? validGroup(child, depth + 1, limit)
                : validOperand(child?.left) && typeof child.op === 'string'
                    && (emptyOperators.includes(child.op) || validOperand(child.right)));
    }

    function validTransform(step, depth) {
        if (typeof step?.field !== 'string') {
            return false;
        }
        switch (step.type) {
            case 'trim':
            case 'lower':
            case 'upper':
                return true;
            case 'set':
                return validOperand(step.value);
            case 'concat':
                return Array.isArray(step.parts) && step.parts.every(validOperand);
            case 'math':
                return validOperand(step.left) && validOperand(step.right) && typeof step.operator === 'string';
            case 'if':
                return validGroup(step.when, 1, depth) && validOperand(step.then)
                    && (step.otherwise === undefined || validOperand(step.otherwise));
            default:
                return false;
        }
    }

    function parseRules(raw, depth) {
        try {
            const rules = raw.trim() ? JSON.parse(raw) : {};
            if (!rules || Array.isArray(rules) || typeof rules !== 'object'
                || Object.keys(rules).some(key => !['filter', 'transforms'].includes(key))
                || ('filter' in rules && !validGroup(rules.filter, 1, depth))
                || ('transforms' in rules && (!Array.isArray(rules.transforms)
                    || !rules.transforms.every(step => validTransform(step, depth))))
            ) {
                return null;
            }
            return {filter: rules.filter ?? emptyGroup(), transforms: rules.transforms ?? []};
        } catch (error) {
            return null;
        }
    }

    function builder(config, root) {
        const form = root.closest('form');
        if (!form) {
            return;
        }
        const role = name => root.querySelector('[data-role="' + name + '"]');
        const inputs = Object.fromEntries([...root.querySelectorAll('[data-mapping]')]
            .map(input => [input.dataset.mapping, input]));
        const mappingEditor = role('mapping-editor');
        const taxonomyEditor = role('taxonomy-editor');
        const taxonomySource = root.querySelector('#kkbuilder-taxonomy');
        const rulesSource = root.querySelector('#kkbuilder-rules');
        const labels = config.fields;
        const fields = Object.entries(labels);
        const transformTargets = fields.filter(([key]) => !Object.hasOwn(config.offerFields, key));
        const attributeList = Object.entries(config.attributes);
        const primary = fields.filter(([key]) => primaryFields.includes(key));
        const advanced = fields.filter(([key]) => !primaryFields.includes(key));
        let mappingRows;
        let targetSelect;
        let mappingStatus;
        let drag;
        let mapQuery = '';
        let showAdvanced = false;
        let selectedTarget = fields[0]?.[0];
        let paletteScope = '';
        let paletteQuery = '';
        let previewSamples = [];
        let previewAxes = {};
        let categoryRequest;
        let categoryStore = '';
        let categoryPaths = new Map();
        let categoryRows = parseTaxonomy(taxonomySource.value);
        let categoryError = '';
        let categoryQuery = '';
        let pendingCategory = '';
        let browseCategories = false;
        let previewUpdate = 0;
        let workingPreview = false;
        const preview = role('preview');
        const previewStatus = role('preview-status');
        const previewResult = role('preview-result');
        const storeSelect = form.elements.namedItem('definition[store_id]');
        let rules = parseRules(rulesSource.value, config.limits.depth);

        function dirty() {
            previewUpdate++;
            if (!preview.hidden && !workingPreview) {
                previewStatus.textContent = $t('Settings changed. Refresh the preview to see the latest results.');
            }
        }

        function updateMapping(target, value) {
            if (inputs[target].value !== value) {
                inputs[target].value = value;
                dirty();
            }
        }

        function describeSource(value) {
            const parent = value.startsWith('parent.');
            const code = parent ? value.slice(7) : value;
            const label = Object.hasOwn(config.attributes, code) ? config.attributes[code] : code;
            return parent ? message($t('Parent · %1'), label) : label;
        }

        function focusKey(container, key) {
            const control = [...container.querySelectorAll('[data-focus]')].find(item => item.dataset.focus === key);
            control?.focus();
        }

        function addMapping(target, value, index) {
            updateMapping(target, addSource(inputs[target].value, value, index));
            renderMappings();
            mappingStatus.textContent = message($t('%1 is mapped to %2.'), describeSource(value), labels[target]);
        }

        function mappingRow(target, label) {
            const row = node('article', 'kkbuilder-mapping');
            const heading = node('div', 'kkbuilder-mapping-heading');
            heading.append(node('strong', '', label), node('code', '', target));
            row.append(heading);
            const current = parseMapping(inputs[target].value);
            const sourceList = node('ol', 'kkbuilder-sources');
            current.sources.forEach((value, index) => {
                const chip = node('li', 'kkbuilder-chip');
                const name = value || $t('Empty source');
                const handle = node('span', 'kkbuilder-grip');
                const grip = node('span', 'kkbuilder-grip-icon', '⠿');
                grip.setAttribute('aria-hidden', 'true');
                handle.append(grip, node('span', '', describeSource(name)));
                handle.title = name;
                handle.draggable = true;
                handle.addEventListener('dragstart', event => {
                    drag = {type: 'chip', target, index};
                    event.dataTransfer.setData('text/plain', name);
                    event.dataTransfer.effectAllowed = 'move';
                });
                const order = (delta, icon, caption) => {
                    const action = button(icon, () => {
                        move(current.sources, index, index + delta);
                        updateMapping(target, serializeMapping(current));
                        renderMappings();
                        focusKey(mappingRows, target + '-' + (index + delta) + '-remove');
                        mappingStatus.textContent = message($t('%1 moved to position %2.'), describeSource(name), index + delta + 1);
                    }, 'kkbuilder-icon');
                    action.title = message(caption, describeSource(name));
                    action.setAttribute('aria-label', action.title);
                    action.disabled = index + delta < 0 || index + delta >= current.sources.length;
                    return action;
                };
                const remove = button('×', () => {
                    current.sources.splice(index, 1);
                    updateMapping(target, serializeMapping(current));
                    renderMappings();
                    focusKey(mappingRows, current.sources.length ? target + '-' + Math.min(index, current.sources.length - 1) + '-remove' : target);
                    mappingStatus.textContent = message($t('%1 was removed from %2.'), describeSource(name), label);
                }, 'kkbuilder-icon');
                remove.title = message($t('Remove %1 from %2'), describeSource(name), label);
                remove.setAttribute('aria-label', remove.title);
                remove.dataset.focus = target + '-' + index + '-remove';
                chip.dataset.index = String(index);
                chip.append(handle, order(-1, '←', $t('Move %1 earlier')), order(1, '→', $t('Move %1 later')), remove);
                sourceList.append(chip);
            });
            if (current.sources.length) {
                row.append(sourceList);
            }
            const actions = node('div', 'kkbuilder-actions');
            const pick = button($t('Choose source'), () => {
                selectedTarget = target;
                targetSelect.value = target;
                mappingEditor.querySelector('[data-role="attribute-search"]').focus();
            });
            pick.dataset.focus = target;
            pick.setAttribute('aria-label', message($t('Choose a source for %1'), label));
            actions.append(pick);
            row.append(actions);
            const fixed = node('details', 'kkbuilder-fixed');
            fixed.open = current.fallback !== null;
            fixed.append(node('summary', '', $t('Fixed fallback')));
            const fallback = textInput(current.fallback ?? '', value => {
                fallback.setCustomValidity(value.includes('|') ? $t('The fixed fallback cannot contain |.') : '');
                current.fallback = value;
                updateMapping(target, serializeMapping(current));
            }, 499);
            fixed.append(field(message($t('Fixed fallback for %1'), label), fallback));
            row.append(fixed);
            row.addEventListener('dragover', event => {
                if (drag && (drag.type === 'attribute' || drag.target === target)) {
                    event.preventDefault();
                    row.classList.add('kkbuilder-drop');
                    event.dataTransfer.dropEffect = drag.type === 'attribute' ? 'copy' : 'move';
                }
            });
            row.addEventListener('dragleave', event => {
                if (!row.contains(event.relatedTarget)) {
                    row.classList.remove('kkbuilder-drop');
                }
            });
            row.addEventListener('drop', event => {
                if (!drag) {
                    return;
                }
                event.preventDefault();
                const chip = event.target.closest('[data-index]');
                const index = chip ? Number(chip.dataset.index) : current.sources.length;
                if (drag.type === 'attribute') {
                    addMapping(target, drag.value, index);
                } else if (drag.target === target) {
                    move(current.sources, drag.index, Math.min(index, current.sources.length - 1));
                    updateMapping(target, serializeMapping(current));
                    renderMappings();
                }
                drag = undefined;
            });
            return row;
        }

        function renderMappings() {
            const query = searchText(mapQuery.trim());
            const visibleRows = [...primary, ...advanced.filter(([key]) => Boolean(inputs[key].value) || showAdvanced || query)];
            const matches = visibleRows.filter(([key, label]) => searchText(key + ' ' + label).includes(query));
            mappingRows.replaceChildren(...matches.map(([key, label]) => mappingRow(key, label)));
            if (!matches.length) {
                mappingRows.append(node('p', 'kkbuilder-muted', $t('No feed fields match this search.')));
            }
        }

        function setupMappings() {
            const layout = node('div', 'kkbuilder-split');
            const palette = node('div', 'kkbuilder-palette');
            const choices = node('div', 'kkbuilder-attributes');
            const summary = node('p', 'kkbuilder-muted');
            mappingStatus = node('p', 'kkbuilder-muted');
            mappingStatus.setAttribute('role', 'status');
            const renderChoices = () => {
                const query = searchText(paletteQuery.trim());
                const matching = attributeList.filter(([code, label]) => searchText(code + ' ' + label).includes(query));
                choices.replaceChildren(...matching.slice(0, 30).map(([code, label]) => {
                    const choice = button(label, () => addMapping(selectedTarget, paletteScope + code), 'kkbuilder-attribute');
                    choice.append(node('code', '', code));
                    choice.draggable = true;
                    choice.title = $t('Click to add to the selected feed field, or drag onto a field.');
                    choice.addEventListener('dragstart', event => {
                        drag = {type: 'attribute', value: paletteScope + code};
                        event.dataTransfer.setData('text/plain', drag.value);
                        event.dataTransfer.effectAllowed = 'copy';
                    });
                    return choice;
                }));
                summary.textContent = matching.length
                    ? message($t('Showing %1 of %2 attributes.'), Math.min(30, matching.length), matching.length)
                    : $t('No matching attributes.');
            };
            const attributeSearch = textInput('', value => {
                paletteQuery = value;
                renderChoices();
            }, 100);
            attributeSearch.dataset.role = 'attribute-search';
            attributeSearch.type = 'search';
            targetSelect = select(fields, selectedTarget, value => { selectedTarget = value; });
            palette.append(
                node('h3', '', $t('Magento attributes')),
                field($t('Add to feed field'), targetSelect),
                field($t('Source applies to'), select([
                    ['', $t('Product')], ['parent.', $t('Configurable parent')]
                ], paletteScope, value => { paletteScope = value; })),
                field($t('Search attributes'), attributeSearch),
                summary,
                choices
            );
            renderChoices();
            const main = node('div', 'kkbuilder-mapping-main');
            const toolbar = node('div', 'kkbuilder-toolbar');
            const search = textInput('', value => {
                mapQuery = value;
                renderMappings();
            }, 100);
            search.type = 'search';
            const extra = node('input');
            extra.type = 'checkbox';
            extra.addEventListener('change', () => {
                showAdvanced = extra.checked;
                renderMappings();
            });
            const extraLabel = node('label', 'kkbuilder-check');
            extraLabel.append(extra, node('span', '', $t('Show empty advanced fields')));
            toolbar.append(field($t('Find a feed field'), search), extraLabel);
            mappingRows = node('div', 'kkbuilder-mappings');
            const suggested = node('div', 'kkbuilder-suggestions');
            const detect = button($t('Suggest mappings'), () => {
                const current = Object.fromEntries(Object.entries(inputs).map(([key, input]) => [key, input.value]));
                const proposed = suggestions(config.attributes, current, previewSamples, previewAxes);
                suggested.replaceChildren();
                if (!proposed.length) {
                    mappingStatus.textContent = $t('No new mappings were found. A preview can reveal more variant sources.');
                } else {
                    mappingStatus.textContent = message($t('%1 mapping suggestions available.'), proposed.length);
                    for (const item of proposed) {
                        const line = node('div', 'kkbuilder-suggestion');
                        line.append(
                            node('span', '', message($t('%1 → %2'), describeSource(item.code), labels[item.target])),
                            item.fromVariant ? node('small', '', $t('Variant option from the preview')) : node('small', '', $t('Matching attribute name')),
                            button($t('Apply'), () => {
                                if (item.fromVariant) {
                                    updateMapping(item.target, preferSource(inputs[item.target].value, item.code));
                                    renderMappings();
                                    mappingStatus.textContent = message($t('%1 is the first source for %2.'), describeSource(item.code), labels[item.target]);
                                } else {
                                    addMapping(item.target, item.code);
                                }
                                line.remove();
                                (suggested.querySelector('button') ?? detect).focus();
                            })
                        );
                        line.lastElementChild.setAttribute('aria-label', message($t('Apply %1 to %2'), describeSource(item.code), labels[item.target]));
                        suggested.append(line);
                    }
                }
            });
            toolbar.append(detect);
            main.append(
                node('p', 'kkbuilder-muted', $t('Drag an attribute onto a field or select a destination and click the attribute. The first non-empty source is used.')),
                toolbar, mappingStatus, suggested, mappingRows
            );
            layout.append(palette, main);
            mappingEditor.append(layout);
            renderMappings();
            mappingEditor.hidden = false;
            role('mapping-source').hidden = true;
        }

        async function post(body, signal) {
            const response = await fetch(config.previewUrl, {
                method: 'POST', credentials: 'same-origin', signal,
                headers: {'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json'},
                body
            });
            let data;
            try {
                data = await response.json();
            } catch (error) {
                throw new Error($t('The server did not return feed data. Reload the page and try again.'));
            }
            if (!data.ok) {
                throw new Error(typeof data.message === 'string' ? data.message : '');
            }
            return data;
        }

        function saveTaxonomy() {
            taxonomySource.value = categoryRows.map(row => row.id + '=' + row.taxonomy.trim()).join('\n');
            dirty();
        }

        function categoryBrowser(choose) {
            const browser = node('details', 'kkbuilder-category-browser');
            browser.open = browseCategories;
            browser.append(node('summary', '', $t('Browse category tree')));
            if (!categoryPaths.size) {
                browser.hidden = true;
                return browser;
            }
            const byParent = new Map();
            for (const entry of categoryPaths.values()) {
                const siblings = byParent.get(entry.parent_id) ?? [];
                siblings.push(entry);
                byParent.set(entry.parent_id, siblings);
            }
            const assigned = new Set(categoryRows.map(row => row.id));
            const branch = parent => {
                const list = node('ul');
                for (const entry of byParent.get(parent) ?? []) {
                    const item = node('li');
                    const id = String(entry.id);
                    const chooseButton = button(assigned.has(id) ? $t('Mapped') : $t('Add category'), () => choose(id));
                    chooseButton.disabled = assigned.has(id);
                    chooseButton.setAttribute('aria-label', message($t('Add %1 to category mapping'), entry.path));
                    const actions = node('span', 'kkbuilder-actions');
                    actions.append(chooseButton);
                    if (byParent.has(entry.id)) {
                        const nested = node('details');
                        nested.append(node('summary', '', entry.label), actions);
                        nested.addEventListener('toggle', () => {
                            if (nested.open && !nested.querySelector('ul')) {
                                nested.append(branch(entry.id));
                            }
                        });
                        item.append(nested);
                    } else {
                        item.append(node('span', '', entry.label), actions);
                    }
                    list.append(item);
                }
                return list;
            };
            const open = () => {
                if (browser.open && !browser.querySelector('ul')) {
                    browser.append(branch(1));
                }
            };
            browser.addEventListener('toggle', () => {
                browseCategories = browser.open;
                open();
            });
            open();
            return browser;
        }

        async function loadCategories() {
            const storeId = storeSelect?.value ?? '';
            if (storeId === categoryStore) {
                return;
            }
            categoryStore = storeId;
            categoryPaths = new Map();
            pendingCategory = '';
            categoryError = '';
            categoryRequest?.abort();
            const request = new AbortController();
            categoryRequest = request;
            renderTaxonomy();
            try {
                const response = await post(new URLSearchParams({
                    form_key: form.elements.namedItem('form_key').value,
                    category_store_id: storeId
                }), request.signal);
                if (!request.signal.aborted) {
                    categoryPaths = taxonomyPaths(response.categories);
                }
            } catch (error) {
                if (!request.signal.aborted) {
                    categoryError = error.message || $t('The category tree could not be loaded.');
                }
            } finally {
                if (!request.signal.aborted) {
                    categoryRequest = undefined;
                    renderTaxonomy();
                }
            }
        }

        function renderTaxonomy() {
            taxonomyEditor.replaceChildren();
            if (!categoryRows) {
                role('taxonomy-source').hidden = false;
                taxonomyEditor.append(node('p', 'kkbuilder-muted', $t('Correct the category mapping below to reopen the visual editor.')));
                return;
            }
            role('taxonomy-source').hidden = true;
            taxonomyEditor.append(node('p', 'kkbuilder-muted', $t('Match a Magento category to an official channel taxonomy ID or path. The first matching category on the product or its configurable parent takes priority.')));
            const toolbar = node('div', 'kkbuilder-toolbar');
            const query = textInput(categoryQuery, value => {
                categoryQuery = value;
                updateCategoryOptions();
            }, 100);
            query.type = 'search';
            const picker = node('select');
            const choose = id => {
                if (!id || categoryRows.some(row => row.id === id)) {
                    return;
                }
                categoryRows.push({id, taxonomy: ''});
                pendingCategory = '';
                saveTaxonomy();
                renderTaxonomy();
                focusKey(taxonomyEditor, id);
            };
            const add = button($t('Add category'), () => choose(pendingCategory));
            const notice = node('p', 'kkbuilder-muted');
            notice.setAttribute('role', 'status');
            const updateCategoryOptions = () => {
                const term = searchText(categoryQuery.trim());
                const assigned = new Set(categoryRows.map(row => row.id));
                const available = [...categoryPaths.entries()].filter(([id, info]) => !assigned.has(id)
                    && searchText(id + ' ' + info.path).includes(term));
                const shown = available.slice(0, 60);
                picker.replaceChildren(new Option($t('Select a category'), ''), ...shown.map(([id, info]) => new Option(
                    message($t('%1 (ID %2)'), info.path, id), id
                )));
                if (!shown.some(([id]) => id === pendingCategory)) {
                    pendingCategory = '';
                }
                picker.value = pendingCategory;
                add.disabled = pendingCategory === '';
                picker.disabled = !shown.length;
                query.disabled = categoryPaths.size === 0;
                notice.textContent = categoryError || (categoryRequest
                    ? $t('Loading categories for the selected store view…')
                    : message($t('Showing %1 of %2 available categories.'), shown.length, available.length));
            };
            picker.addEventListener('change', () => {
                pendingCategory = picker.value;
                add.disabled = pendingCategory === '';
            });
            updateCategoryOptions();
            toolbar.append(field($t('Search categories'), query), field($t('Magento category'), picker), add);
            if (categoryError) {
                toolbar.append(button($t('Reload categories'), () => {
                    categoryStore = '';
                    loadCategories();
                }));
            }
            taxonomyEditor.append(toolbar, notice, categoryBrowser(choose));
            const mappings = node('ol', 'kkbuilder-taxonomy');
            categoryRows.forEach((entry, index) => {
                const row = node('li', 'kkbuilder-taxonomy-row');
                const info = categoryPaths.get(entry.id);
                const caption = info ? message($t('%1 (ID %2)'), info.path, entry.id) : message($t('Category ID %1'), entry.id);
                const taxonomy = textInput(entry.taxonomy, value => {
                    entry.taxonomy = value;
                    saveTaxonomy();
                }, 750);
                taxonomy.required = true;
                taxonomy.dataset.focus = entry.id;
                const order = (delta, label) => {
                    const action = button(label, () => {
                        move(categoryRows, index, index + delta);
                        saveTaxonomy();
                        renderTaxonomy();
                        focusKey(taxonomyEditor, entry.id);
                    });
                    action.disabled = index + delta < 0 || index + delta >= categoryRows.length;
                    action.setAttribute('aria-label', label + ' ' + caption);
                    return action;
                };
                const remove = button($t('Remove'), () => {
                    categoryRows.splice(index, 1);
                    saveTaxonomy();
                    renderTaxonomy();
                    const next = categoryRows[Math.min(index, categoryRows.length - 1)];
                    if (next) {
                        focusKey(taxonomyEditor, next.id);
                    } else {
                        taxonomyEditor.querySelector('select:not(:disabled)')?.focus();
                    }
                });
                remove.setAttribute('aria-label', message($t('Remove %1'), caption));
                const actions = node('div', 'kkbuilder-actions');
                actions.append(order(-1, $t('Earlier')), order(1, $t('Later')), remove);
                row.append(node('strong', '', caption), field($t('Channel taxonomy ID or path'), taxonomy), actions);
                mappings.append(row);
            });
            taxonomyEditor.append(mappings);
        }

        function writeRules() {
            rulesSource.value = serializeRules(rules);
            dirty();
        }

        const referenceOptions = [
            {label: $t('Feed field'), options: Object.entries({...config.offerFields, ...labels}).map(([key, label]) => ['field.' + key, label])},
            {label: $t('Product information'), options: Object.entries(config.productFields).map(([key, label]) => ['product.' + key, label])},
            {label: $t('Product attribute'), options: attributeList.map(([key, label]) => ['attribute.' + key, label + ' (' + key + ')'])},
            {label: $t('Configurable parent attribute'), options: attributeList.map(([key, label]) => ['parent.' + key, label + ' (' + key + ')'])}
        ];
        const referenceLabels = new Map(referenceOptions.flatMap(group => group.options));

        function referenceSelect(ref, onChange) {
            const control = select([[ref, referenceLabels.get(ref) ?? ref]], ref, onChange);
            control.addEventListener('focus', () => {
                const options = select(referenceOptions, control.value, () => {});
                const value = control.value;
                control.replaceChildren(...options.children);
                control.value = value;
            }, {once: true});
            return control;
        }
        const operators = [
            ['equal', $t('equals')], ['not_equal', $t('does not equal')], ['contains', $t('contains')],
            ['starts_with', $t('starts with')], ['empty', $t('is empty')], ['not_empty', $t('is not empty')],
            ['greater', $t('is greater than')], ['at_least', $t('is at least')],
            ['less', $t('is less than')], ['at_most', $t('is at most')]
        ];
        const transformTypes = [
            ['trim', $t('Trim whitespace')], ['lower', $t('Lowercase')], ['upper', $t('Uppercase')],
            ['set', $t('Set value')], ['concat', $t('Concatenate')], ['math', $t('Arithmetic formula')], ['if', $t('If/then')]
        ];

        function operand(label, model, update, onlySource = false) {
            const wrap = node('div', 'kkbuilder-operand');
            const render = () => {
                wrap.replaceChildren();
                if (!onlySource) {
                    const kind = select([['text', $t('Fixed value')], ['source', $t('Source')]], model.kind, value => {
                        model = value === 'source' ? source('product.sku') : literal();
                        update(model);
                        render();
                        wrap.lastElementChild.querySelector('input,select').focus();
                    });
                    wrap.append(field(label + ' · ' + $t('Value type'), kind));
                }
                const value = model.kind === 'source'
                    ? referenceSelect(model.ref, ref => { update(model = source(ref)); })
                    : textInput(model.value, value => { update(model = literal(value)); });
                wrap.append(field(label, value));
            };
            render();
            return wrap;
        }

        function countConditions(group) {
            return group.children.reduce((total, item) => total + 1 + (item.children ? countConditions(item) : 0), 0);
        }

        function conditionTotal() {
            return countConditions(rules.filter) + rules.transforms.reduce((total, step) => total
                + (step.when ? countConditions(step.when) : 0), 0);
        }

        function groupEditor(group, depth, title, rerender, key) {
            const container = node('fieldset', 'kkbuilder-group');
            const heading = node('legend', '', title);
            const header = node('div', 'kkbuilder-toolbar');
            const mode = select([['all', $t('All conditions (AND)')], ['any', $t('Any condition (OR)')]], group.mode, value => {
                group.mode = value;
                writeRules();
            });
            mode.dataset.focus = key;
            header.append(field($t('Match'), mode));
            const newChild = (child, label, isGroup) => {
                const action = button(label, () => {
                    group.children.push(child);
                    writeRules();
                    rerender(key + '-' + (group.children.length - 1));
                });
                action.disabled = conditionTotal() >= config.limits.conditions || (isGroup && depth >= config.limits.depth);
                return action;
            };
            header.append(newChild(newCondition(), $t('Add condition'), false), newChild(emptyGroup(), $t('Add group'), true));
            container.append(heading, header);
            if (!group.children.length) {
                container.append(node('p', 'kkbuilder-muted', title === $t('Include offers when')
                    ? $t('All offers pass this rule until you add a condition.') : $t('Add a condition to this group.')));
            }
            group.children.forEach((child, index) => {
                const childKey = key + '-' + index;
                const row = node('div', 'kkbuilder-condition');
                const remove = button($t('Remove'), () => {
                    group.children.splice(index, 1);
                    writeRules();
                    rerender(key);
                });
                remove.setAttribute('aria-label', child.children ? $t('Remove group') : $t('Remove condition'));
                if (child.children) {
                    row.append(groupEditor(child, depth + 1, $t('Condition group'), rerender, childKey));
                } else {
                    const sequence = node('div', 'kkbuilder-condition-fields');
                    const left = operand($t('Source'), child.left, value => { child.left = value; writeRules(); }, true);
                    left.querySelector('select').dataset.focus = childKey;
                    sequence.append(left, field($t('Comparison'), select(operators, child.op, value => {
                        child.op = value;
                        if (emptyOperators.includes(value)) {
                            delete child.right;
                        } else if (!child.right) {
                            child.right = literal();
                        }
                        writeRules();
                        renderRight();
                    })));
                    const right = node('div');
                    function renderRight() {
                        right.replaceChildren();
                        if (child.right && !emptyOperators.includes(child.op)) {
                            right.append(operand($t('Compare with'), child.right, value => { child.right = value; writeRules(); }));
                        }
                    }
                    renderRight();
                    sequence.append(right);
                    row.append(sequence);
                }
                row.append(remove);
                container.append(row);
            });
            return container;
        }

        function createStep(type, fieldName) {
            const step = {type, field: fieldName};
            switch (type) {
                case 'set':
                    return {...step, value: literal()};
                case 'concat':
                    return {...step, parts: [source('field.' + fieldName), literal()], separator: ' '};
                case 'math':
                    return {...step, operator: 'multiply', left: source('product.effective_price'), right: literal('1'), decimals: 2};
                case 'if':
                    return {...step, when: {mode: 'all', children: [newCondition()]}, then: literal()};
                default:
                    return step;
            }
        }

        function stepEditor(step, index, rerender) {
            const key = 'step-' + index;
            const card = node('fieldset', 'kkbuilder-step');
            const tools = node('div', 'kkbuilder-toolbar');
            card.append(node('legend', '', message($t('Transformation %1'), index + 1)), tools);
            const targets = step.type === 'math' ? transformTargets.filter(([name]) => customLabel.test(name)) : transformTargets;
            const destination = select(targets, step.field, value => { step.field = value; writeRules(); });
            destination.dataset.focus = key;
            const typeChoice = select(transformTypes, step.type, type => {
                let target = step.field;
                if (type === 'math' && !customLabel.test(target)) {
                    target = transformTargets.find(([name]) => customLabel.test(name))?.[0] ?? target;
                }
                rules.transforms[index] = createStep(type, target);
                writeRules();
                rerender(key + '-operation');
            });
            typeChoice.dataset.focus = key + '-operation';
            tools.append(field($t('Feed field'), destination), field($t('Operation'), typeChoice));
            const shift = (delta, label) => {
                const action = button(label, () => {
                    move(rules.transforms, index, index + delta);
                    writeRules();
                    rerender('step-' + (index + delta));
                });
                action.disabled = index + delta < 0 || index + delta >= rules.transforms.length;
                return action;
            };
            const remove = button($t('Remove'), () => {
                rules.transforms.splice(index, 1);
                writeRules();
                rerender('add-step');
            });
            remove.setAttribute('aria-label', message($t('Remove transformation %1'), index + 1));
            const actions = node('div', 'kkbuilder-actions');
            actions.append(shift(-1, $t('Earlier')), shift(1, $t('Later')), remove);
            tools.append(actions);
            const binding = (property, updateLabel) => operand(updateLabel, step[property], value => {
                step[property] = value;
                writeRules();
            });
            if (step.type === 'set') {
                card.append(binding('value', $t('New value')));
            } else if (step.type === 'concat') {
                card.append(field($t('Separator'), textInput(step.separator ?? '', value => { step.separator = value; writeRules(); }, 40)));
                step.parts.forEach((part, partIndex) => {
                    const row = node('div', 'kkbuilder-part');
                    const partKey = key + '-part-' + partIndex;
                    const control = operand(message($t('Part %1'), partIndex + 1), part, value => { step.parts[partIndex] = value; writeRules(); });
                    control.querySelector('select,input').dataset.focus = partKey;
                    const removePart = button($t('Remove part'), () => {
                        step.parts.splice(partIndex, 1);
                        writeRules();
                        rerender(key + '-part-' + Math.min(partIndex, step.parts.length - 1));
                    });
                    removePart.disabled = step.parts.length < 2;
                    row.append(control, removePart);
                    card.append(row);
                });
                const add = button($t('Add part'), () => {
                    step.parts.push(literal());
                    writeRules();
                    rerender(key + '-part-' + (step.parts.length - 1));
                });
                add.disabled = step.parts.length >= config.limits.parts;
                card.append(add);
            } else if (step.type === 'math') {
                const arithmetic = [
                    ['add', $t('Add (+)')], ['subtract', $t('Subtract (−)')],
                    ['multiply', $t('Multiply (×)')], ['divide', $t('Divide (÷)')]
                ];
                const decimals = Array.from({length: 7}, (item, i) => [String(i), String(i)]);
                const row = node('div', 'kkbuilder-formula');
                row.append(binding('left', $t('First number')), field($t('Arithmetic operation'), select(arithmetic, step.operator, value => {
                    step.operator = value;
                    writeRules();
                })), binding('right', $t('Second number')), field($t('Decimal places'), select(decimals, String(step.decimals ?? 2), value => {
                    step.decimals = Number(value);
                    writeRules();
                })));
                card.append(row, node('p', 'kkbuilder-muted', $t('Missing numbers and division by zero leave the existing value in place.')));
            } else if (step.type === 'if') {
                card.append(groupEditor(step.when, 1, $t('If'), rerender, key + '-condition'), binding('then', $t('Then set value to')));
                if (step.otherwise) {
                    card.append(binding('otherwise', $t('Otherwise set value to')), button($t('Remove otherwise value'), () => {
                        delete step.otherwise;
                        writeRules();
                        rerender(key + '-else');
                    }));
                } else {
                    const addElse = button($t('Add otherwise value'), () => {
                        step.otherwise = literal();
                        writeRules();
                        rerender(key + '-else');
                    });
                    addElse.dataset.focus = key + '-else';
                    card.append(addElse);
                }
            }
            return card;
        }

        function renderRules(focus) {
            const filterPanel = role('filter-panel');
            const transformPanel = role('transform-panel');
            const fallback = role('rules-source');
            filterPanel.hidden = transformPanel.hidden = !rules;
            fallback.hidden = Boolean(rules);
            if (!rules) {
                fallback.open = true;
                return;
            }
            const filterEditor = role('filter-editor');
            const transformEditor = role('transform-editor');
            filterEditor.replaceChildren(
                node('p', 'kkbuilder-muted', $t('Filter offers before transformations run. Sources can be product attributes, parent attributes or mapped feed values.')),
                groupEditor(rules.filter, 1, $t('Include offers when'), renderRules, 'filter')
            );
            const add = button($t('Add transformation'), () => {
                rules.transforms.push(createStep('trim', transformTargets[0][0]));
                writeRules();
                renderRules('step-' + (rules.transforms.length - 1) + '-operation');
            });
            add.disabled = rules.transforms.length >= config.limits.transforms || !transformTargets.length;
            add.dataset.focus = 'add-step';
            transformEditor.replaceChildren(
                node('p', 'kkbuilder-muted', $t('Transformations run from top to bottom. Later steps can use the output of earlier steps.')),
                ...rules.transforms.map((step, index) => stepEditor(step, index, renderRules)),
                add
            );
            if (focus) {
                focusKey(focus.startsWith('filter') ? filterEditor : transformEditor, focus);
            }
        }

        function renderPreview(result) {
            const fragment = document.createDocumentFragment();
            const labelsByStatus = {
                eligible: $t('Eligible'), rejected: $t('Rejected'), filtered: $t('Filtered'), parent: $t('Parent'),
                warning: $t('Warning'), error: $t('Error'), info: $t('Information')
            };
            if (result.reason) {
                fragment.append(node('p', 'kkbuilder-preview-reason', result.reason));
            }
            const metrics = node('dl', 'kkbuilder-metrics');
            for (const [key, label] of [
                ['scanned', $t('Scanned')], ['eligible', $t('Eligible')], ['rejected', $t('Rejected')],
                ['filtered', $t('Filtered')], ['parents', $t('Parents')], ['warnings', $t('Warnings')], ['errors', $t('Errors')]
            ]) {
                const metric = node('div');
                metric.append(node('dt', '', label), node('dd', '', Number(result.counts?.[key] ?? 0)));
                metrics.append(metric);
            }
            fragment.append(metrics);
            const codes = Object.entries(result.codes ?? {});
            if (codes.length) {
                const issues = node('details', 'kkbuilder-issues');
                const list = node('ul');
                issues.append(node('summary', '', $t('Issue counts')), list);
                for (const [code, count] of codes) {
                    const example = result.examples?.[code];
                    list.append(node('li', '', message($t('%1 · %2'), example?.message ?? code, count)));
                }
                fragment.append(issues);
            }
            const samples = node('div', 'kkbuilder-samples');
            for (const sample of result.samples ?? []) {
                const item = node('details', 'kkbuilder-sample');
                const heading = node('summary');
                heading.append(node('strong', '', sample.sku), node('span', 'kkbuilder-status-tag', labelsByStatus[sample.status] ?? sample.status));
                item.append(heading);
                const issues = node('ul', 'kkbuilder-preview-issues');
                for (const issue of sample.issues ?? []) {
                    issues.append(node('li', '', message($t('%1 · %2'), labelsByStatus[issue.severity] ?? issue.severity, issue.message)));
                }
                if (issues.children.length) {
                    item.append(issues);
                }
                const offer = node('dl', 'kkbuilder-offer');
                for (const [fieldName, value] of Object.entries(sample.row ?? {})) {
                    if (value !== '') {
                        offer.append(node('dt', '', labels[fieldName] ?? config.offerFields[fieldName] ?? fieldName), node('dd', '', value));
                    }
                }
                if (offer.children.length) {
                    item.append(offer);
                }
                samples.append(item);
            }
            if (samples.children.length) {
                fragment.append(node('h4', '', $t('Sample offers')), samples);
            }
            if (result.supplement?.rows) {
                const join = result.supplement;
                fragment.append(node('p', '', message($t('Supplement · %1 matched · %2 updated · %3 unused'), join.matched, join.changed, join.unused)));
            }
            if (result.quality?.offers) {
                const coverage = node('details', 'kkbuilder-issues');
                const list = node('ul', 'kkfeed-coverage');
                coverage.append(node('summary', '', $t('Valid values by field')), list);
                Object.entries(result.quality.valid).forEach(([field, valid]) => {
                    list.append(node('li', '', message($t('%1 · %2 of %3'), field, valid, result.quality.offers)));
                });
                fragment.append(coverage);
            }
            if (result.output) {
                const output = node('details', 'kkbuilder-issues');
                output.append(node('summary', '', $t('Sample file with up to three eligible offers')), node('pre', 'kkfeed-output', result.output));
                fragment.append(output);
            }
            previewResult.replaceChildren(fragment);
        }

        async function showPreview(trigger, previewBody) {
            if (workingPreview) {
                return;
            }
            workingPreview = true;
            const started = previewUpdate;
            preview.hidden = false;
            previewStatus.classList.remove('kkbuilder-error');
            previewStatus.textContent = $t('Checking the unsaved profile…');
            previewResult.replaceChildren();
            trigger.setAttribute('aria-busy', 'true');
            try {
                const response = await post(previewBody);
                if (started !== previewUpdate) {
                    previewStatus.textContent = $t('Settings changed during the preview. Refresh it to see the latest results.');
                    return;
                }
                previewSamples = response.preview.samples ?? [];
                previewAxes = response.preview.axes ?? {};
                previewStatus.textContent = response.preview.sku
                    ? message($t('Preview for SKU %1. No changes were saved.'), response.preview.sku)
                    : $t('Sample of up to 50 products. No changes were saved.');
                renderPreview(response.preview);
            } catch (error) {
                previewStatus.textContent = error.message || $t('The preview could not be loaded. Try again.');
                previewStatus.classList.add('kkbuilder-error');
            } finally {
                workingPreview = false;
                trigger.removeAttribute('aria-busy');
                if (document.activeElement === trigger) {
                    preview.querySelector('h3').focus();
                }
            }
        }

        if (fields.length) {
            setupMappings();
        }
        root.addEventListener('dragend', () => {
            drag = undefined;
            root.querySelectorAll('.kkbuilder-drop').forEach(row => row.classList.remove('kkbuilder-drop'));
        });
        taxonomyEditor.hidden = false;
        renderTaxonomy();
        taxonomySource.addEventListener('change', () => {
            categoryRows = parseTaxonomy(taxonomySource.value);
            renderTaxonomy();
        });
        const taxonomyPanel = role('taxonomy-panel');
        taxonomyPanel.addEventListener('toggle', () => {
            if (taxonomyPanel.open) {
                loadCategories();
            }
        });
        storeSelect?.addEventListener('change', () => {
            previewSamples = [];
            previewAxes = {};
            if (taxonomyPanel.open) {
                loadCategories();
            } else {
                categoryStore = '';
            }
        });
        renderRules();
        rulesSource.addEventListener('change', () => {
            rules = parseRules(rulesSource.value, config.limits.depth);
            renderRules();
        });
        form.addEventListener('input', event => {
            if (event.target.name && !event.target.name.startsWith('form_key')) {
                dirty();
            }
        });
        form.addEventListener('invalid', event => {
            if (root.contains(event.target)) {
                for (let detail = event.target.closest('details'); detail; detail = detail.parentElement?.closest('details')) {
                    detail.open = true;
                }
            }
        }, true);
        bindPreview(form, showPreview);
    }

    builder.parseMapping = parseMapping;
    builder.serializeMapping = serializeMapping;
    builder.addSource = addSource;
    builder.preferSource = preferSource;
    builder.parseTaxonomy = parseTaxonomy;
    builder.taxonomyPaths = taxonomyPaths;
    builder.suggestions = suggestions;
    builder.parseRules = parseRules;
    builder.serializeRules = serializeRules;
    builder.bindPreview = bindPreview;
    return builder;
});
