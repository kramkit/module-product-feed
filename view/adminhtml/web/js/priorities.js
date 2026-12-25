define(['mage/translate'], function ($t) {
    'use strict';
    return function (config, element) {
        const button = element.querySelector('button');
        const panel = element.querySelector('[aria-live]');
        button.addEventListener('click', async () => {
            button.disabled = true;
            panel.textContent = $t('Calculating priorities…');
            try {
                const response = await fetch(button.dataset.url, {
                    method: 'POST',
                    body: new URLSearchParams({form_key: window.FORM_KEY, priorities: button.dataset.profile}),
                    headers: {'X-Requested-With': 'XMLHttpRequest'}
                });
                const result = await response.json();
                if (!result.ok) {
                    panel.textContent = result.message;
                    return;
                }
                panel.textContent = result.report.items.length ? '' : $t('No errors or warnings on this run.');
                result.report.items.forEach(item => {
                    const line = document.createElement('p');
                    const title = document.createElement('strong');
                    title.textContent = [item.sku, item.sales, result.report.currency, item.level].join(' · ');
                    line.append(title, document.createElement('br'), item.message);
                    panel.append(line);
                });
            } catch (error) {
                panel.textContent = $t('Could not calculate priorities. Refresh this page and try again.');
            } finally {
                button.disabled = false;
            }
        });
    };
});
