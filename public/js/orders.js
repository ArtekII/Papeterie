'use strict';
(() => {
    const form = document.getElementById('order-form');
    if (!form) return;
    const snapshots = JSON.parse(form.dataset.prices || '{}');
    const body = document.getElementById('order-lines');
    const add = document.getElementById('add-line');
    const format = new Intl.NumberFormat('fr-FR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    function update() {
        let total = 0;
        const rows = [...body.querySelectorAll('.order-line')];
        rows.forEach((row, index) => {
            const select = row.querySelector('select');
            const input = row.querySelector('input');
            select.name = `lines[${index}][product_id]`;
            input.name = `lines[${index}][quantity]`;
            select.id = `product-${index}`;
            input.id = `quantity-${index}`;
            const productError = row.querySelector('[data-product-error]');
            const quantityError = row.querySelector('[data-quantity-error]');
            if (productError) {
                productError.id = `product-${index}-error`;
                productError.textContent = productError.textContent.replace(/^Ligne \d+ : /, `Ligne ${index + 1} : `);
                select.setAttribute('aria-describedby', productError.id);
            }
            if (quantityError) {
                quantityError.id = `quantity-${index}-error`;
                quantityError.textContent = quantityError.textContent.replace(/^Ligne \d+ : /, `Ligne ${index + 1} : `);
                input.setAttribute('aria-describedby', quantityError.id);
            }
            row.querySelectorAll('label')[0].htmlFor = select.id;
            row.querySelectorAll('label')[0].textContent = `Produit ligne ${index + 1}`;
            row.querySelectorAll('label')[1].htmlFor = input.id;
            row.querySelectorAll('label')[1].textContent = `Quantité ligne ${index + 1}`;
            const remove = row.querySelector('.remove-line');
            remove.hidden = false;
            remove.value = String(index);
            remove.disabled = rows.length === 1;
            remove.setAttribute('aria-label', `Retirer la ligne ${index + 1}`);
            const price = Number(snapshots[select.value] ?? select.selectedOptions[0]?.dataset.price);
            const quantity = Number(input.value);
            const valid = select.value && Number.isFinite(price) && price >= 0;
            const amount = valid && Number.isInteger(quantity) && quantity > 0 ? Math.round(price * 100) * quantity : 0;
            row.querySelector('.unit-preview').textContent = valid ? `${format.format(price)} Ar` : '—';
            row.querySelector('.line-preview').textContent = valid ? `${format.format(amount / 100)} Ar` : '—';
            total += amount;
        });
        document.getElementById('order-total').textContent = `${format.format(total / 100)} Ar`;
        add.disabled = rows.length >= 100;
    }
    add.addEventListener('click', (event) => {
        event.preventDefault();
        if (body.children.length >= 100) return;
        const row = body.firstElementChild.cloneNode(true);
        row.querySelectorAll('.field-error').forEach(error => error.remove());
        row.querySelectorAll('.has-error').forEach(field => field.classList.remove('has-error'));
        row.querySelectorAll('[aria-invalid]').forEach(field => field.removeAttribute('aria-invalid'));
        row.querySelectorAll('[aria-describedby]').forEach(field => field.removeAttribute('aria-describedby'));
        row.querySelector('select').value = '';
        row.querySelector('input').value = '1';
        body.appendChild(row);
        update();
        row.querySelector('select').focus();
    });
    body.addEventListener('click', (event) => {
        const button = event.target.closest('.remove-line');
        if (button) {
            event.preventDefault();
            if (body.children.length > 1) { button.closest('tr').remove(); update(); }
        }
    });
    form.addEventListener('input', update);
    form.addEventListener('change', update);
    update();
    document.querySelector('.order-alert.error')?.focus();
})();
