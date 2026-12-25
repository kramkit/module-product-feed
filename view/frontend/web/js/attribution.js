define([], function () {
    'use strict';

    return function (config) {
        const page = new URL(window.location.href);
        const target = new URL(config.endpoint, page);
        const token = page.searchParams.get(config.parameter);
        let recorded = false;
        let pending = Promise.resolve();

        if (page.protocol !== 'https:' || target.origin !== page.origin) {
            return;
        }

        function allowed() {
            const expected = config.cookie + '=' + config.value;
            return navigator.globalPrivacyControl !== true && navigator.doNotTrack !== '1'
                && document.cookie.split(/;\s*/).includes(expected);
        }

        function send(value) {
            return fetch(target.href, {
                method: 'POST',
                mode: 'same-origin',
                credentials: 'same-origin',
                cache: 'no-store',
                redirect: 'error',
                referrerPolicy: 'strict-origin',
                headers: {'X-Requested-With': 'XMLHttpRequest'},
                body: new URLSearchParams({token: value})
            }).catch(function () {
                return null;
            });
        }

        async function capture() {
            if (!recorded && allowed()) {
                const response = await send(token);
                recorded = response !== null && response.ok;
            }
        }

        function schedule(action) {
            if (navigator.locks) {
                navigator.locks.request('kramkit-feed-attribution', action).catch(function () {
                    return null;
                });
            } else {
                pending = pending.then(action).catch(function () {
                    return null;
                });
            }
        }

        function visit() {
            if (token && /^[A-Za-z0-9_-]{1,600}\.[A-Za-z0-9_-]{43}$/.test(token) && allowed()) {
                schedule(capture);
            }
        }

        if (document.prerendering) {
            document.addEventListener('prerenderingchange', visit, {once: true});
        } else {
            visit();
        }
        document.addEventListener('kramkit:feed:consent-changed', function () {
            if (allowed()) {
                visit();
            } else {
                schedule(function () {
                    recorded = false;
                    return allowed() ? null : send('');
                });
            }
        });
    };
});
