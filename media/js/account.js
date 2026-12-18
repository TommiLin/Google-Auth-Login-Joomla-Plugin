(function () {
    'use strict';

    function startPendingLink() {
        const form = document.querySelector('form[data-googleauth-autostart="1"]');

        if (!form) {
            return;
        }

        // Guard against a reload loop if the browser restores the page from history.
        try {
            const key = 'googleauth.pendingLinkStartedAt';
            const now = Date.now();
            const last = Number(window.sessionStorage.getItem(key) || 0);

            if (last && now - last < 30000) {
                return;
            }

            window.sessionStorage.setItem(key, String(now));
        } catch (error) {
            // Storage can be disabled by privacy settings; the explicit button still works.
        }

        if (typeof form.requestSubmit === 'function') {
            form.requestSubmit();
        } else {
            form.submit();
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', startPendingLink, { once: true });
    } else {
        startPendingLink();
    }
})();
