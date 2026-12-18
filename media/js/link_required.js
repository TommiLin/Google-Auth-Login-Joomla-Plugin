(() => {
    'use strict';
    const overlay = document.getElementById('googleauth-link-overlay');
    if (!overlay) return;
    // Move outside transformed template containers so the overlay covers the viewport.
    document.body.appendChild(overlay);
    const modal = overlay.querySelector('.googleauth-modal');
    const cancel = overlay.querySelector('.googleauth-cancel');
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
    let leaving = false;
    const cancelNow = () => {
        if (leaving || !cancel) return;
        leaving = true;
        window.location.assign(cancel.href);
    };
    overlay.addEventListener('click', event => {
        if (event.target === overlay) cancelNow();
    });
    modal.focus();
    document.addEventListener('focusin', event => {
        if (!overlay.contains(event.target)) modal.focus();
    });
    document.addEventListener('keydown', event => {
        if (event.key === 'Escape') {
            event.preventDefault();
            cancelNow();
        } else if (event.key === 'Tab') {
            const items = focusable();
            const first = items[0];
            const last = items[items.length - 1];
            if (!items.length) {
                event.preventDefault();
                modal.focus();
            } else if (event.shiftKey && (document.activeElement === first || !items.includes(document.activeElement))) {
                event.preventDefault(); last.focus();
            } else if (!event.shiftKey && (document.activeElement === last || !items.includes(document.activeElement))) {
                event.preventDefault(); first.focus();
            }
        }
    });
    // Restore the page if the browser keeps it in the back/forward cache.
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
