'use strict';

(() => {
    const main = document.getElementById('main-content');
    if (!main) return;
    const context = main.dataset.returnPath;
    const status = document.getElementById('navigation-status');
    const base = new URL('.', document.querySelector('link[rel="stylesheet"]').href.replace(/css\/app\.css$/, ''));
    if (context) {
        const section = context.split('?')[0];
        main.querySelectorAll('a[href]').forEach(link => {
            const url = new URL(link.href, location.href);
            if (url.origin === location.origin && url.pathname.startsWith(base.pathname + section + '/')) {
                url.searchParams.set('return_to', context);
                link.href = url.href;
            }
        });
    }

    // Keep non-secret draft fields across refresh/back. Passwords and tokens are excluded.
    main.querySelectorAll('form[method="post"]').forEach(form => {
        const fields = () => [...form.elements].filter(field => field.name && !field.disabled &&
            (field.tagName === 'TEXTAREA' || field.tagName === 'SELECT' ||
                (field.tagName === 'INPUT' && ['text', 'email', 'tel', 'number', 'date'].includes(field.type))));
        if (!fields().length) return;
        const network = form.hasAttribute('data-network-order');
        const key = (network ? 'papeterie.draft:owner=' + form.dataset.networkOrder + ':' : 'papeterie.draft:') + location.pathname + ':' + new URL(form.getAttribute('action') || location.href, location.href).pathname + ':' + (context || '');
        try {
            const saved = JSON.parse(sessionStorage.getItem(key) || 'null');
            if (Array.isArray(saved) && !main.querySelector('.alert.error, .order-alert.error')) {
                const lastLine = Math.min(99, Math.max(-1, ...saved.map(item => Number(/^lines\[(\d+)\]/.exec(item[0])?.[1] ?? -1))));
                const add = form.querySelector('#add-line');
                for (let attempt = 0; add && attempt < 100 && form.querySelectorAll('.order-line').length <= lastLine && !add.disabled; attempt++) add.click();
                (network ? [...fields(), form.elements.namedItem('request_key')] : fields()).forEach(field => {
                    const entry = saved.find(item => item[0] === field.name);
                    if (entry && typeof entry[1] === 'string' && (field.tagName !== 'SELECT' || [...field.options].some(option => option.value === entry[1]))) field.value = entry[1];
                });
                form.dispatchEvent(new Event('input', { bubbles: true }));
            }
        } catch { /* Storage can be unavailable in private browsing. */ }
        const save = () => {
            const draft = fields().map(field => [field.name, field.value]);
            if (network) draft.push(['request_key', form.elements.namedItem('request_key').value]);
            try { sessionStorage.setItem(key, JSON.stringify(draft)); } catch { }
        };
        form.addEventListener('input', save);
        form.addEventListener('draft:save', save);
        form.addEventListener('draft:clear', () => { try { sessionStorage.removeItem(key); } catch { } });
        form.addEventListener('change', () => form.dispatchEvent(new Event('input', { bubbles: true })));
        form.addEventListener('submit', event => {
            queueMicrotask(() => {
                if (!network && !event.defaultPrevented) {
                    try { sessionStorage.removeItem(key); } catch { }
                }
            });
        });
    });

    document.addEventListener('submit', event => {
        const action = event.target.getAttribute?.('action') || '';
        if (!event.defaultPrevented && /\/deconnexion$/.test(action)) {
            try { Object.keys(sessionStorage).filter(key => (key.startsWith('papeterie.draft:') || key.startsWith('papeterie.pending-order:'))).forEach(key => sessionStorage.removeItem(key)); } catch { }
        }
        if (!event.defaultPrevented && event.target.method?.toLowerCase() === 'get' && status) {
            status.hidden = false;
            main.setAttribute('aria-busy', 'true');
        }
    });
    window.addEventListener('pageshow', () => {
        if (status) status.hidden = true;
        main.removeAttribute('aria-busy');
    });
})();
