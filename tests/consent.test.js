const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const scriptPath = [
    path.join(__dirname, '../media/js/consent.js'),
    path.join(__dirname, 'release/system/media/js/consent.js'),
].find(candidate => fs.existsSync(candidate));
const script = fs.readFileSync(scriptPath, 'utf8');

function fixture() {
    const submissions = [];
    const classList = () => {
        const classes = new Set();
        return { add: value => classes.add(value), remove: value => classes.delete(value), contains: value => classes.has(value) };
    };
    function element(tagName) {
        const listeners = new Map();
        const styles = new Map();
        return {
            tagName, inert: false, classList: classList(),
            style: {
                getPropertyValue: name => styles.get(name) || '',
                getPropertyPriority: () => '',
                setProperty: (name, value) => styles.set(name, value),
                removeProperty: name => styles.delete(name),
            },
            getAttribute: () => null, setAttribute() {}, removeAttribute() {}, focus() {},
            addEventListener(name, callback) { listeners.set(name, callback); },
            emit(name, event) { listeners.get(name)?.(event); },
        };
    }
    const overlay = element('DIV');
    const card = element('DIV');
    const checkbox = element('INPUT');
    const link = element('A');
    const confirm = element('BUTTON');
    const cancel = { ...element('BUTTON'), name: 'cancel', value: '1', formNoValidate: true };
    const form = { requestSubmit: submitter => submissions.push(submitter) };
    overlay.querySelector = selector => selector === 'form' ? form : selector === '[name="cancel"]' ? cancel : card;
    overlay.querySelectorAll = () => [];
    overlay.contains = target => target === overlay || target === card;
    const document = {
        activeElement: element('BODY'), documentElement: { classList: classList() },
        body: { children: [element('MAIN'), overlay], classList: classList(), appendChild() {} },
        getElementById: () => overlay, addEventListener: (...args) => document.events.set(...args),
        events: new Map(),
    };
    vm.runInNewContext(script, {
        document, window: { addEventListener() {} },
        getComputedStyle: () => ({ getPropertyValue: () => '8px' }),
    });
    return { overlay, card, checkbox, link, confirm, cancel, submissions, document };
}

test('clicking the backdrop submits token-checked cancellation without checkbox validation', () => {
    const state = fixture();
    state.overlay.emit('click', { target: state.overlay });
    assert.deepEqual(state.submissions, [state.cancel]);
    assert.equal(state.cancel.name, 'cancel');
    assert.equal(state.cancel.value, '1');
    assert.equal(state.cancel.formNoValidate, true);
});

for (const target of ['card', 'checkbox', 'link', 'confirm']) {
    test(`clicking the ${target} inside the dialog does not cancel consent`, () => {
        const state = fixture();
        state.overlay.emit('click', { target: state[target] });
        assert.equal(state.submissions.length, 0);
    });
}

test('Escape and backdrop clicks use the same server cancellation submitter', () => {
    const state = fixture();
    let prevented = false;
    state.document.events.get('keydown')({ key: 'Escape', preventDefault() { prevented = true; } });
    assert.equal(prevented, true);
    assert.deepEqual(state.submissions, [state.cancel]);
});
