'use strict';

(() => {
    const pending = new Map();

    function unlock(form) {
        const state = pending.get(form);
        if (!state) return;
        state.buttons.forEach(button => { button.disabled = false; });
        if (state.hidden) state.hidden.remove();
        state.status.remove();
        if (state.busy === null) form.removeAttribute('aria-busy');
        else form.setAttribute('aria-busy', state.busy);
        pending.delete(form);
    }

    document.addEventListener('submit', event => {
        const form = event.target;
        if (!(form instanceof HTMLFormElement) || form.method.toLowerCase() !== 'post' || event.defaultPrevented) return;
        if (pending.has(form)) {
            event.preventDefault();
            return;
        }

        const submitter = event.submitter;
        let hidden = null;
        // Disabled buttons are omitted from POST data. Preserve actions such as
        // action=save and action=add_line before disabling the clicked button.
        if (submitter && submitter.name && !submitter.disabled) {
            hidden = document.createElement('input');
            hidden.type = 'hidden';
            hidden.name = submitter.name;
            hidden.value = submitter.value;
            form.appendChild(hidden);
        }
        const buttons = [...form.elements].filter(element =>
            (element.type === 'submit' || element.type === 'image') && !element.disabled
        );
        const status = document.createElement('p');
        status.className = 'form-status';
        status.setAttribute('role', 'status');
        status.textContent = 'Envoi en cours…';
        form.appendChild(status);
        pending.set(form, { buttons, hidden, status, busy: form.getAttribute('aria-busy') });
        form.setAttribute('aria-busy', 'true');
        buttons.forEach(button => { button.disabled = true; });

        // Another submit listener may cancel this request after this listener.
        queueMicrotask(() => {
            if (event.defaultPrevented) unlock(form);
        });
    });

    // Browsers may restore a disabled form from their back/forward cache.
    window.addEventListener('pageshow', () => {
        [...pending.keys()].forEach(unlock);
    });
})();
