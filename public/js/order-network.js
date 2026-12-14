'use strict';

// Only order creation opts into network retries; ordinary POSTs retain their fallback.
document.addEventListener('DOMContentLoaded', () => {
    const form = document.querySelector('form[data-network-order]');
    if (!form || !window.fetch || !window.AbortController) return;
    const box = document.getElementById('order-network-status');
    const message = document.getElementById('order-network-message');
    const retry = document.getElementById('order-retry');
    const reload = document.getElementById('order-reload');
    const connectivity = document.getElementById('order-connectivity');
    const key = form.elements.namedItem('request_key').value;
    if (!/^[a-f0-9]{64}$/.test(key)) return;
    const storageKey = 'papeterie.pending-order:' + form.dataset.networkOrder + ':' + key;
    let pending = null;
    let sending = false;
    let completed = false;
    const disabled = new Map();
    const allowed = name => ['client_id', 'request_key', 'return_to', 'action'].includes(name) || /^lines\[\d+\]\[(product_id|quantity)\]$/.test(name);
    function freeze() {
        [...form.elements].forEach(field => {
            if (field.type === 'hidden' || field === retry) return;
            if (!disabled.has(field)) disabled.set(field, field.disabled);
            field.disabled = true;
        });
    }
    function unlock() {
        disabled.forEach((value, field) => { field.disabled = value; });
        disabled.clear();
    }
    function show(text, canRetry = false, canReload = false) {
        box.hidden = false;
        connectivity.hidden = true;
        message.textContent = text;
        retry.hidden = !canRetry;
        retry.disabled = sending;
        reload.hidden = !canReload;
    }
    function clearPending() {
        pending = null;
        try { sessionStorage.removeItem(storageKey); } catch { }
    }
    function online() {
        connectivity.hidden = !box.hidden;
        connectivity.textContent = navigator.onLine ? 'Connexion réseau disponible.' : 'Vous êtes hors ligne. Votre saisie est conservée dans cet onglet.';
    }
    window.addEventListener('online', online);
    window.addEventListener('offline', online);
    online();
    try {
        const saved = JSON.parse(sessionStorage.getItem(storageKey) || 'null');
        if (Array.isArray(saved) && saved.length <= 205 && saved.every(item => Array.isArray(item) && item.length === 2 && typeof item[0] === 'string' && typeof item[1] === 'string' && allowed(item[0])) && saved.some(item => item[0] === 'request_key' && item[1] === key)) {
            pending = saved;
            freeze();
            show('Une tentative précédente attend confirmation. Réessayez pour vérifier son enregistrement sans créer de doublon.', true);
        }
    } catch { }

    async function send() {
        if (sending || !pending) return;
        if (!navigator.onLine) {
            show('Envoi impossible : vous êtes hors ligne. Reconnectez-vous puis cliquez sur Réessayer. La saisie est conservée.', true);
            return;
        }
        sending = true;
        show('Envoi en cours…');
        form.setAttribute('aria-busy', 'true');
        const controller = new AbortController();
        const timeout = setTimeout(() => controller.abort(), 15000);
        const body = new URLSearchParams(pending);
        body.set('csrf_token', form.elements.namedItem('csrf_token').value);
        body.set('_response', 'json');
        try {
            const response = await fetch(form.action, { method: 'POST', body, credentials: 'same-origin', headers: { Accept: 'application/json' }, signal: controller.signal });
            let result = null;
            if (!response.redirected && response.headers.get('content-type')?.includes('application/json')) {
                try { result = await response.json(); } catch { }
            }
            if (response.ok && result?.ok === true && typeof result.redirect === 'string') {
                const target = new URL(result.redirect, location.href);
                if (target.origin !== location.origin) throw new Error('Invalid redirect');
                clearPending();
                form.dispatchEvent(new Event('draft:clear'));
                completed = true;
                location.assign(target.href);
                return;
            }
            if (response.status === 422 && result?.ok === false) {
                clearPending();
                unlock();
                const errors = Array.isArray(result.errors) ? result.errors.filter(error => typeof error === 'string') : [];
                show(errors.join(' ') || 'Vérifiez les données du formulaire.');
                form.dispatchEvent(new Event('draft:save'));
            } else {
                const text = response.redirected || response.status === 401 || response.status === 403
                    ? 'Votre session ou vos droits doivent être vérifiés. Reconnectez-vous si nécessaire, puis rechargez le formulaire : votre saisie est conservée.'
                    : response.status === 409 ? (result?.errors?.[0] || 'Cette demande existe déjà. Consultez la liste des commandes.')
                    : 'Le serveur n’a pas confirmé l’enregistrement. Votre saisie est conservée ; vous pouvez réessayer sans créer de doublon.';
                show(text, response.status !== 409, true);
            }
        } catch {
            show('La connexion a été interrompue ou le délai a été dépassé. La commande a peut-être été enregistrée. Cliquez sur Réessayer pour vérifier sans créer de doublon.', true);
        } finally {
            clearTimeout(timeout);
            sending = false;
            retry.disabled = false;
            form.removeAttribute('aria-busy');
        }
    }
    form.addEventListener('submit', event => {
        if (event.submitter?.value === 'add_line') return;
        event.preventDefault();
        if (pending || sending || completed) return;
        form.dispatchEvent(new Event('draft:save'));
        pending = [...new FormData(form).entries()].filter(([name]) => allowed(name));
        pending.push(['action', 'save']);
        try { sessionStorage.setItem(storageKey, JSON.stringify(pending)); } catch { }
        freeze();
        send();
    });
    retry.addEventListener('click', send);
    window.addEventListener('pageshow', event => { if (event.persisted && completed) location.reload(); });
});
