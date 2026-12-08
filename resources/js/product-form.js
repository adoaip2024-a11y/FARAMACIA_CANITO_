import { formatMoney, moneyUnits, quantity } from './compras.js';

export function initializePackPrices(form) {
    const section = form.querySelector('[data-pack-prices]');
    if (!section) { return; }
    const price = form.elements.namedItem('precio_venta');
    const outputs = section.querySelectorAll('[data-price-factor]');
    const update = () => {
        for (const output of outputs) {
            try {
                const base = moneyUnits(price.value.trim());
                output.textContent = base > 0n ? 'Bs ' + formatMoney(base * quantity(output.dataset.priceFactor)) : 'Introduce un precio mayor que cero';
            } catch {
                output.textContent = price.value.trim() ? 'Revisa el importe' : 'Escribe el precio por unidad';
            }
        }
    };
    price.addEventListener('input', update);
    update();
}

export function productFormSnapshot(form) {
    return JSON.stringify([...new FormData(form).entries()].filter(([key]) => !['_token', '_method'].includes(key)));
}

export function initializeProductPackaging(form) {
    const section = form.querySelector('[data-product-packaging]');
    if (!section) { return; }

    const kind = section.querySelector('[data-packaging-kind]');
    const preview = section.querySelector('[data-packaging-preview]');
    const groups = [...section.querySelectorAll('[data-packaging-fields]')];
    const value = (field) => form.elements.namedItem('empaque[' + field + ']').value.trim();
    const integer = (text) => /^[1-9][0-9]{0,19}$/.test(text) ? BigInt(text) : null;

    const update = () => {
        groups.forEach((group) => {
            const enabled = group.dataset.packagingFields === kind.value;
            const input = group.querySelector('input');
            group.hidden = !enabled;
            input.disabled = !enabled;
            input.required = enabled;
        });
        let text = '';
        if (kind.value === 'caja') {
            const total = integer(value('unidades_por_caja'));
            if (total !== null) { text = 'Cada caja contiene ' + total + ' unidades base.'; }
        } else if (kind.value === 'caja_blister') {
            const strips = integer(value('blisteres_por_caja'));
            const units = integer(value('unidades_por_blister'));
            if (strips !== null && units !== null) {
                text = strips + ' blísteres × ' + units + ' = ' + (strips * units) + ' unidades base por caja.';
            }
        }
        preview.textContent = text;
        preview.hidden = !text;
    };
    kind.addEventListener('change', update);
    section.addEventListener('input', update);
    update();
}

export function protectProductForm(form) {
    const document = form.ownerDocument;
    const window = document.defaultView;
    const initial = productFormSnapshot(form);
    const restoredDraft = form.dataset.unsaved === 'true';
    const status = form.querySelector('[data-product-form-status]');
    const button = form.querySelector('[data-product-submit]');
    const buttonLabel = button?.textContent;
    let submitting = false;
    let leaving = false;

    const hasChanges = () => restoredDraft || productFormSnapshot(form) !== initial;
    const updateStatus = () => {
        const dirty = hasChanges();
        form.dataset.dirty = String(dirty);
        if (status) {
            status.textContent = dirty ? 'Cambios sin guardar' : 'Sin cambios pendientes';
        }
    };
    const confirmDeparture = (event) => {
        if (!hasChanges() || submitting || leaving) {
            return;
        }
        if (!window.confirm('Tienes cambios sin guardar. ¿Quieres salir y descartarlos?')) {
            event.preventDefault();
        } else {
            leaving = true;
        }
    };

    form.addEventListener('input', updateStatus);
    form.addEventListener('change', updateStatus);
    form.addEventListener('submit', (event) => {
        if (event.defaultPrevented) {
            return;
        }
        if (submitting) {
            event.preventDefault();
            return;
        }
        if (!form.checkValidity()) {
            event.preventDefault();
            form.reportValidity();
            return;
        }
        submitting = true;
        if (button) {
            button.disabled = true;
            button.setAttribute('aria-busy', 'true');
            button.textContent = 'Guardando…';
        }
        if (status) {
            status.textContent = 'Guardando cambios…';
        }
    });
    document.addEventListener('click', (event) => {
        const link = event.target.closest?.('a[href]');
        if (!link || event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey
            || event.shiftKey || event.altKey || link.target === '_blank' || link.hasAttribute('download')) {
            return;
        }
        const destination = new URL(link.href, window.location.href);
        if (destination.origin === window.location.origin && destination.pathname === window.location.pathname
            && destination.search === window.location.search) {
            return;
        }
        confirmDeparture(event);
    });
    document.addEventListener('submit', (event) => {
        if (event.target !== form && !event.defaultPrevented) {
            confirmDeparture(event);
        }
    });
    window.addEventListener('beforeunload', (event) => {
        if (hasChanges() && !submitting && !leaving) {
            event.preventDefault();
            event.returnValue = '';
        }
    });
    window.addEventListener('pageshow', () => {
        submitting = false;
        leaving = false;
        if (button) {
            button.disabled = false;
            button.removeAttribute('aria-busy');
            button.textContent = buttonLabel;
        }
        updateStatus();
    });
    updateStatus();
}
