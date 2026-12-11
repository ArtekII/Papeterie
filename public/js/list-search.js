'use strict';

(() => {
    const input = document.querySelector('[data-list-search]');

    if (!input || !input.form) return;

    const form = input.form;
    const initialSearch = input.value.trim();
    let timer;

    input.addEventListener('input', (event) => {
        clearTimeout(timer);

        if (event.isComposing) return;

        timer = setTimeout(() => {
            if (input.value.trim() !== initialSearch) {
                form.requestSubmit();
            }
        }, 300);
    });

    input.addEventListener('compositionstart', () => {
        clearTimeout(timer);
    });

    form.addEventListener('submit', () => {
        clearTimeout(timer);
    });
})();