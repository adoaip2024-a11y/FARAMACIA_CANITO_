import { initializePackPrices, initializeProductPackaging, protectProductForm } from './product-form.js';

document.querySelectorAll('[data-password-toggle]').forEach((button) => {
    const input = document.getElementById(button.getAttribute('aria-controls'));

    if (!input) {
        return;
    }

    button.addEventListener('click', () => {
        const visible = input.type === 'password';

        input.type = visible ? 'text' : 'password';
        button.setAttribute('aria-pressed', String(visible));
        button.setAttribute('aria-label', visible ? 'Ocultar contraseña' : 'Mostrar contraseña');
        button.querySelector('[data-eye-visible]').hidden = visible;
        button.querySelector('[data-eye-hidden]').hidden = !visible;
    });
});

document.querySelectorAll('[data-print]').forEach((button) => {
    button.addEventListener('click', () => window.print());
});

document.querySelectorAll('[data-login-form]').forEach((form) => {
    form.addEventListener('submit', () => {
        const button = form.querySelector('[data-login-submit]');

        button.disabled = true;
        button.setAttribute('aria-busy', 'true');
        button.querySelector('[data-submit-label]').textContent = 'Ingresando…';
    });
});

window.addEventListener('pageshow', () => {
    document.querySelectorAll('[data-login-submit]').forEach((button) => {
        button.disabled = false;
        button.removeAttribute('aria-busy');
        button.querySelector('[data-submit-label]').textContent = 'Iniciar sesión';
    });
});

const invalidField = document.querySelector('[aria-invalid="true"]');
if (invalidField) {
    invalidField.focus();
} else {
    document.querySelector('[data-product-errors]')?.focus();
}

import { initializePurchaseForm, initializeReceptionForm } from './compras.js';

document.querySelectorAll('[data-purchase-form]').forEach(initializePurchaseForm);
document.querySelectorAll('[data-reception-form]').forEach(initializeReceptionForm);

import { initializeSaleForm, announceSavedClient } from './ventas.js';

document.querySelectorAll('[data-sale-form]').forEach(initializeSaleForm);
document.querySelectorAll('[data-client-saved]').forEach(announceSavedClient);

// Después de cargar las líneas iniciales, para que la foto del formulario las incluya y no marque cambios inexistentes.
document.querySelectorAll('[data-product-form]').forEach((form) => {
    initializeProductPackaging(form);
    initializePackPrices(form);
    protectProductForm(form);
});
