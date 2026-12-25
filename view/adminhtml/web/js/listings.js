define(['mage/translate'], function ($t) {
    'use strict';

    return function (config, root) {
        const get = selector => root.querySelector(selector);
        const sku = get('[data-sku]');
        const output = get('[data-output]');
        const message = get('[data-message]');
        const approval = get('[data-approval]');
        const agree = get('[data-confirm]');
        const advance = get('[data-op="advance"]');
        const guidance = get('[data-guidance]');
        const terms = get('[data-terms]');
        const steps = {
            submit_listing: $t('Submit this offer to Amazon. It may become buyable after processing.'),
            create_inventory_item: $t('Create the eBay inventory item for the reserved SKU.'),
            ebay_create_offer_next: $t('Create a fixed-price offer for the verified inventory item.'),
            ebay_publish_offer_next: $t('Publish the verified offer on eBay.'),
            submit_item_feed: $t('Submit the item to Walmart for processing.'),
            walmart_listing_inventory_required: $t('Send this inventory quantity to the configured Walmart ship node.'),
            create_inactive_offer: $t('Create an inactive Allegro draft for review.'),
            allegro_draft_verified: $t('Activate the verified Allegro draft.'),
            submit_product_data_or_create_unit: $t('Submit missing product data or create the Kaufland unit for a matching product.'),
            kaufland_product_ready_for_unit: $t('Create the Kaufland unit for the verified product.')
        };
        const hints = {
            not_started: $t('Check the seller requirements and review the command to start.'),
            ready: $t('Seller checks passed. Review the command to continue.'),
            pending: $t('Wait for processing, then refresh the seller status.'),
            submitting: $t('Refresh the seller status before attempting another step.'),
            action_required: $t('Review the command again to approve the next step.'),
            unconfirmed: $t('Verify the result with the seller and refresh the status. Avoid resubmitting.'),
            rejected: $t('Review seller diagnostics and correct the rejected data before preparing another publication.'),
            conflict: $t('Check for an existing seller SKU or a product mismatch before continuing.'),
            active: $t('Creation was verified. Use the price and stock profile for subsequent changes.')
        };
        let review = null;
        let busy = false;

        function clear() {
            review = null;
            guidance.hidden = terms.hidden = true;
            guidance.textContent = '';
            if (approval) {
                approval.hidden = true;
                agree.checked = false;
                advance.disabled = true;
            }
            message.textContent = '';
            output.textContent = '';
            output.hidden = true;
        }

        async function run(operation) {
            if (busy || !sku.value || operation === 'advance' && (!review || !agree?.checked || review.sku !== sku.value)) {
                return;
            }
            const body = new URLSearchParams({
                form_key: window.FORM_KEY, profile: root.dataset.profile, connection: root.dataset.connection,
                sku: sku.value, operation
            });
            if (operation === 'advance') {
                body.set('confirm', review.confirm);
                body.set('acknowledge', '1');
            }
            busy = true;
            clear();
            sku.disabled = true;
            root.querySelectorAll('button').forEach(button => { button.disabled = true; });
            message.textContent = $t('Processing the selected SKU…');
            try {
                const response = await fetch(root.dataset.url, {
                    method: 'POST', credentials: 'same-origin', redirect: 'error', cache: 'no-store',
                    headers: {'X-Requested-With': 'XMLHttpRequest'}, body
                });
                const data = await response.json();
                if (!response.ok || !data.ok) {
                    message.textContent = $t('Check the listing settings and status.') + ' ' + (data.code || '');
                    return;
                }
                const item = data.listing;
                message.textContent = [item.sku, item.state, item.code].filter(Boolean).join(' · ');
                guidance.textContent = steps[item.next_action] || hints[item.state] || '';
                guidance.hidden = !guidance.textContent;
                if (operation === 'plan' && item.command) {
                    get('[data-account]').textContent = item.account;
                    get('[data-price]').textContent = item.command.price;
                    get('[data-units]').textContent = item.command.quantity;
                    get('[data-run]').textContent = item.run_id;
                    terms.hidden = false;
                }
                output.textContent = JSON.stringify(item, null, 2);
                output.hidden = false;
                if (operation === 'plan' && approval && item.writes_enabled && item.confirm && item.sku === sku.value) {
                    review = item;
                    approval.hidden = false;
                }
            } catch (error) {
                message.textContent = $t('No confirmed response. Refresh seller status before trying another step.');
            } finally {
                busy = false;
                sku.disabled = false;
                root.querySelectorAll('button').forEach(button => { button.disabled = button === advance; });
            }
        }
        sku.addEventListener('input', clear);
        if (agree) {
            agree.addEventListener('change', () => { advance.disabled = !review || !agree.checked || busy; });
        }
        root.querySelectorAll('[data-op]').forEach(button => {
            button.addEventListener('click', () => run(button.dataset.op));
        });
        root.querySelectorAll('[data-select-sku]').forEach(button => {
            button.addEventListener('click', () => {
                sku.value = button.dataset.selectSku;
                run('status');
            });
        });
    };
});
