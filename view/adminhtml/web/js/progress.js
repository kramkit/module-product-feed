define(['mage/translate'], function ($t) {
    'use strict';

    return function (config, root) {
        const label = root.querySelector('[data-progress-state]');
        const meter = root.querySelector('progress');
        const form = root.querySelector('form');
        const phases = {
            starting: $t('Starting'), preparing: $t('Preparing'), extracting: $t('Reading catalog'),
            comparing: $t('Loading the previous publication'), processing: $t('Processing products'),
            verifying: $t('Checking the generated file')
        };

        async function refresh() {
            if (!root.isConnected) {
                return;
            }
            try {
                const response = await fetch(root.dataset.url, {
                    credentials: 'same-origin', redirect: 'error', cache: 'no-store', headers: {'X-Requested-With': 'XMLHttpRequest'}
                });
                const data = await response.json();
                if (!response.ok || !Object.hasOwn(data, 'progress')) {
                    throw new Error();
                }
                const item = data.progress;
                if (!item || String(item.run_id) !== root.dataset.run) {
                    if (form) form.hidden = true;
                    meter.hidden = true;
                    label.textContent = $t('This run has ended. Reload the profile to review its history.');
                    return;
                }
                if (form) form.hidden = item.stop_requested;
                if (item.total > 0) {
                    meter.max = item.total;
                    meter.value = item.processed;
                } else {
                    meter.removeAttribute('value');
                }
                label.textContent = item.stop_requested ? $t('Stopping after the current batch…') :
                    (phases[item.phase] || item.phase) + ' · ' + item.processed + (item.total ? ' / ' + item.total : '');
                setTimeout(refresh, 4000);
            } catch (error) {
                if (form) form.hidden = true;
                meter.hidden = true;
                label.textContent = $t('Progress unavailable. Reload to check the current run.');
            }
        }
        refresh();
    };
});
