(() => {
    'use strict';
    const overlay = document.getElementById('googleauth-overlay');
    if (!overlay) return;
    // Move outside transformed template containers so the overlay covers the viewport.
    document.body.appendChild(overlay);
    const previous = document.activeElement;
    const changed = [];
    const blur = getComputedStyle(overlay).getPropertyValue('--googleauth-blur').trim() || '8px';
    document.documentElement.classList.add('googleauth-locked');
    document.body.classList.add('googleauth-locked');
    for (const element of document.body.children) {
        if (element === overlay || ['SCRIPT', 'STYLE', 'LINK'].includes(element.tagName)) continue;
        changed.push([element, element.inert, element.getAttribute('aria-hidden'),
            element.classList.contains('googleauth-background'),
            element.style.getPropertyValue('--googleauth-background-blur'),
            element.style.getPropertyPriority('--googleauth-background-blur')]);
        if (parseFloat(blur) > 0) {
            element.style.setProperty('--googleauth-background-blur', blur);
            element.classList.add('googleauth-background');
        }
        element.inert = true;
        element.setAttribute('aria-hidden', 'true');
    }
    const focusable = () => [...overlay.querySelectorAll('a[href],button,input,[tabindex="0"]')]
        .filter(el => !el.disabled && el.getClientRects().length);
    const form = overlay.querySelector('form');
    const cancel = overlay.querySelector('[name="cancel"]');
    overlay.addEventListener('click', event => {
        if (event.target === overlay) {
            // Use the same token-checked server cancellation as the explicit Cancel button.
            form.requestSubmit(cancel);
        }
    });
    overlay.querySelector('.googleauth-modal').focus();
    document.addEventListener('focusin', event => {
        if (!overlay.contains(event.target)) overlay.querySelector('.googleauth-modal').focus();
    });
    document.addEventListener('keydown', event => {
        if (event.key === 'Escape') {
            event.preventDefault();
            form.requestSubmit(cancel);
        } else if (event.key === 'Tab') {
            const items = focusable();
            const first = items[0];
            const last = items[items.length - 1];
            if (event.shiftKey && (document.activeElement === first || !items.includes(document.activeElement))) {
                event.preventDefault(); last?.focus();
            } else if (!event.shiftKey && (document.activeElement === last || !items.includes(document.activeElement))) {
                event.preventDefault(); first?.focus();
            }
        }
    });
    // Navigation performs the server-side cancellation; never hide consent while it remains pending.
    window.addEventListener('pagehide', () => {
        for (const [element, inert, hidden, hadClass, blurValue, blurPriority] of changed) {
            element.inert = inert;
            if (hidden === null) element.removeAttribute('aria-hidden');
            else element.setAttribute('aria-hidden', hidden);
            if (!hadClass) element.classList.remove('googleauth-background');
            if (blurValue) element.style.setProperty('--googleauth-background-blur', blurValue, blurPriority);
            else element.style.removeProperty('--googleauth-background-blur');
        }
        document.documentElement.classList.remove('googleauth-locked');
        document.body.classList.remove('googleauth-locked');
        previous?.focus?.();
    });
    window.addEventListener('pageshow', event => {
        if (event.persisted) window.location.reload();
    });
})();
