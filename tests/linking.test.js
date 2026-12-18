const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

function findScript(relative) {
    return [
        path.join(__dirname, '../media/js', relative),
        path.join(__dirname, 'release/system/media/js', relative),
    ].find(candidate => fs.existsSync(candidate));
}

function classList() {
    const classes = new Set();
    return {
        add: value => classes.add(value),
        remove: value => classes.delete(value),
        contains: value => classes.has(value),
    };
}

function styleFixture() {
    const styles = new Map();
    return {
        styles,
        style: {
            getPropertyValue: name => styles.get(name) || '',
            getPropertyPriority: () => '',
            setProperty: (name, value) => styles.set(name, value),
            removeProperty: name => styles.delete(name),
        },
    };
}

function overlayFixture() {
    const listeners = new Map();
    const winListeners = new Map();
    const documentListeners = new Map();
    const cancel = { href: 'https://example.test/index.php?googleauth_link_cancel=1' };
    const linkButton = { tagName: 'A', href: '#login', disabled: false, getClientRects: () => [{}], focus() { this.focused = true; } };
    const closeButton = { tagName: 'A', href: '#close', disabled: false, getClientRects: () => [{}], focus() { this.focused = true; } };
    const modal = {
        tagName: 'DIV', focused: false, focus() { this.focused = true; },
        listeners: new Map(),
    };
    const overlay = {
        tagName: 'DIV', listeners: new Map(),
        querySelector(selector) {
            if (selector === '.googleauth-modal') return modal;
            if (selector === '.googleauth-cancel') return cancel;
            return null;
        },
        querySelectorAll(selector) {
            if (selector.includes('a[href]')) return [linkButton, closeButton];
            return [];
        },
        contains(target) { return target === overlay || target === modal || target === linkButton || target === closeButton || target === cancel; },
        addEventListener(name, callback) { listeners.set(name, callback); },
        emit(name, event) { listeners.get(name)?.(event); },
    };
    const headerClasses = classList();
    const headerStyle = styleFixture();
    const header = {
        tagName: 'HEADER', inert: false, attrs: {}, classes: headerClasses, classList: headerClasses, styles: headerStyle.styles, style: headerStyle.style, focused: false,
        getAttribute(name) { return this.attrs[name] ?? null; },
        setAttribute(name, value) { this.attrs[name] = value; },
        removeAttribute(name) { delete this.attrs[name]; },
        focus() { this.focused = true; },
    };
    const mainClasses = classList();
    const mainStyle = styleFixture();
    const main = {
        tagName: 'MAIN', inert: false, attrs: {}, classes: mainClasses, classList: mainClasses, style: mainStyle.style,
        getAttribute(name) { return this.attrs[name] ?? null; },
        setAttribute(name, value) { this.attrs[name] = value; },
        removeAttribute(name) { delete this.attrs[name]; },
    };
    const body = {
        children: [header, main], classes: classList(),
        appendChild(node) { this.children = this.children.filter(child => child !== node); this.children.push(node); },
        classList: null,
    };
    body.classList = body.classes;
    const document = {
        activeElement: header, documentElement: { classList: classList() }, body,
        getElementById: id => id === 'googleauth-link-overlay' ? overlay : null,
        addEventListener(name, callback) { documentListeners.set(name, callback); },
        listeners: documentListeners,
    };
    const location = { assigned: '', assign(url) { this.assigned = url; } };
    vm.runInNewContext(fs.readFileSync(findScript('link_required.js'), 'utf8'), {
        document, window: {
            location,
            addEventListener(name, callback) { winListeners.set(name, callback); },
        },
        getComputedStyle: () => ({ getPropertyValue: () => '8px' }),
    });
    return { overlay, modal, cancel, header, main, body, document, location, winListeners };
}

test('link-required overlay moves to body, locks scroll and makes background inert', () => {
    const state = overlayFixture();
    assert.equal(state.body.children.at(-1), state.overlay);
    assert.equal(state.document.documentElement.classList.contains('googleauth-locked'), true);
    assert.equal(state.body.classes.contains('googleauth-locked'), true);
    assert.equal(state.header.inert, true);
    assert.equal(state.main.inert, true);
    assert.equal(state.header.getAttribute('aria-hidden'), 'true');
    assert.equal(state.header.classes.contains('googleauth-background'), true);
    assert.equal(state.header.styles.get('--googleauth-background-blur'), '8px');
    assert.equal(state.modal.focused, true);
});

test('backdrop click cancels through the token-checked cancel link', () => {
    const state = overlayFixture();
    state.overlay.emit('click', { target: state.overlay });
    assert.equal(state.location.assigned, state.cancel.href);
});

for (const target of ['modal', 'header']) {
    test(`clicking ${target} does not dismiss the warning overlay`, () => {
        const state = overlayFixture();
        const eventTarget = target === 'modal' ? state.modal : state.header;
        state.overlay.emit('click', { target: eventTarget });
        assert.equal(state.location.assigned, '');
    });
}

test('Escape cancels, outside focus is trapped, and Tab cycles dialog controls', () => {
    const state = overlayFixture();
    let prevented = false;
    state.document.listeners.get('keydown')({ key: 'Escape', preventDefault() { prevented = true; } });
    assert.equal(prevented, true);
    assert.equal(state.location.assigned, state.cancel.href);

    state.modal.focused = false;
    state.document.listeners.get('focusin')({ target: state.header });
    assert.equal(state.modal.focused, true);

    state.document.activeElement = state.modal;
    let tabPrevented = false;
    state.document.listeners.get('keydown')({ key: 'Tab', shiftKey: false, preventDefault() { tabPrevented = true; } });
    assert.equal(tabPrevented, true);
});

test('pagehide restores background state and pagehide/pageshow cancel stale navigation safely', () => {
    const state = overlayFixture();
    state.winListeners.get('pagehide')();
    assert.equal(state.header.inert, false);
    assert.equal(state.header.getAttribute('aria-hidden'), null);
    assert.equal(state.header.classes.contains('googleauth-background'), false);
    assert.equal(state.header.styles.has('--googleauth-background-blur'), false);
    assert.equal(state.document.documentElement.classList.contains('googleauth-locked'), false);
    assert.equal(state.body.classes.contains('googleauth-locked'), false);
    state.location.assigned = '';
    state.overlay.emit('click', { target: state.overlay });
    assert.equal(state.location.assigned, state.cancel.href);
});

test('account panel autostart submits the pending link form once and prevents a reload loop', () => {
    const storage = new Map();
    let calls = 0;
    const form = { requestSubmit() { calls++; } };
    const listeners = new Map();
    const document = {
        readyState: 'complete',
        querySelector: selector => selector === 'form[data-googleauth-autostart="1"]' ? form : null,
        addEventListener(name, callback) { listeners.set(name, callback); },
    };
    const window = {
        sessionStorage: {
            getItem: key => storage.has(key) ? storage.get(key) : null,
            setItem: (key, value) => storage.set(key, value),
        },
    };
    const script = fs.readFileSync(findScript('account.js'), 'utf8');
    vm.runInNewContext(script, { document, window });
    assert.equal(calls, 1);
    vm.runInNewContext(script, { document, window });
    assert.equal(calls, 1);
});

test('account panel autostart still works with storage disabled and form.submit fallback', () => {
    let submitted = 0;
    const form = { submit() { submitted++; } };
    const document = {
        readyState: 'loading',
        querySelector: () => form,
        addEventListener(name, callback) { if (name === 'DOMContentLoaded') callback(); },
    };
    const window = {
        sessionStorage: {
            getItem() { throw new Error('disabled'); },
            setItem() { throw new Error('disabled'); },
        },
    };
    vm.runInNewContext(fs.readFileSync(findScript('account.js'), 'utf8'), { document, window });
    assert.equal(submitted, 1);
});
