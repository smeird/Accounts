// Starts the existing Save-and-next classification review (transaction_review.php)
// from any page. Callers pass the IDs to review, or omit them to review the
// untagged, non-transfer backlog (the same queue the phone's Review card uses).
(function () {
    'use strict';
    const api = '../php_backend/public/';
    async function requestJson(url, options) {
        const response = await fetch(url, { cache: 'no-store', credentials: 'same-origin', ...options });
        const payload = await response.json().catch(() => ({}));
        if (!response.ok) throw new Error(payload.error || 'The review could not be started.');
        return payload;
    }
    function notify(message, tone) {
        if (typeof window.showMessage === 'function') window.showMessage(message, tone);
        else window.alert(message);
    }
    // Same shape as TransactionNavigation.detailUrl, which these pages do not load.
    function reviewUrl(id, token) {
        const url = new URL('transaction.html', location.href);
        url.search = new URLSearchParams({ id: String(id), return: location.href, review: token, position: '0' }).toString();
        return url.href;
    }
    async function start(options = {}) {
        const button = options.button || null;
        if (button) button.disabled = true;
        try {
            let ids = Array.isArray(options.ids) ? options.ids : null;
            if (!ids) ids = (await requestJson(api + 'phone_transaction.php?review=1')).ids || [];
            ids = ids.map(Number).filter(id => Number.isInteger(id) && id > 0).slice(0, 250);
            if (!ids.length) { notify('Nothing needs a tag right now.', 'success'); return; }
            const result = await requestJson(api + 'transaction_review.php', {
                method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ ids })
            });
            if (!result.first_id) { notify('These transactions no longer need a tag.', 'success'); return; }
            location.assign(reviewUrl(result.first_id, result.token));
        } catch (error) {
            notify(error.message || 'The review could not be started.', 'error');
        } finally {
            if (button) button.disabled = false;
        }
    }
    window.ReviewLauncher = { start };
})();
