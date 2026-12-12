/**
 * Google Auth Tests - UI and in-browser tests.
 * Server tests run one by one through AJAX (task=tests.run); browser tests run here,
 * inside a hidden same-origin iframe that loads the site's login page.
 */
(function () {
    'use strict';

    const opts = Joomla.getOptions('com_googleauthtests') || {};
    const $ = (id) => document.getElementById(id);
    const state = { results: {}, running: false, stop: false, frame: null };
    const STATUS_ICON = { pass: '✓', fail: '✗', error: '✗', warn: '!', skip: '–', running: '', idle: '' };
    const STATUS_LABEL = { pass: 'passed', fail: 'failed', error: 'error', warn: 'warning', skip: 'skipped' };

    const el = (tag, attrs, children) => {
        const node = document.createElement(tag);
        Object.entries(attrs || {}).forEach(([k, v]) => {
            if (k === 'class') node.className = v;
            else if (k === 'text') node.textContent = v;
            else node.setAttribute(k, v);
        });
        (children || []).forEach((c) => node.appendChild(c));
        return node;
    };

    const allTests = () => opts.groups.flatMap((g) => g.tests.map((t) => Object.assign({ group: g.title }, t)));

    /* ---------- environment ---------- */
    function renderEnv() {
        const grid = $('gat-env-grid');
        (opts.env || []).forEach((section) => {
            const table = el('table');
            section.rows.forEach(([label, value, level]) => {
                const tr = el('tr', {}, [el('td', { text: label }), el('td', { class: level ? 'lvl-' + level : '', text: value })]);
                table.appendChild(tr);
            });
            grid.appendChild(el('div', { class: 'gat-env-section' }, [el('h4', { text: section.title }), table]));
        });
    }

    /* ---------- test list ---------- */
    function renderTests() {
        const root = $('gat-tests');
        opts.groups.forEach((group) => {
            const groupBox = el('input', { type: 'checkbox', checked: 'checked', 'aria-label': group.title });
            const count = el('span', { class: 'gat-count', text: group.tests.length + ' tests' });
            const head = el('div', { class: 'gat-group-head' }, [groupBox, el('span', { text: group.title }), count]);
            const wrap = el('section', { class: 'gat-group', 'data-group': group.id }, [head]);

            groupBox.addEventListener('change', () => {
                wrap.querySelectorAll('.gat-test input[type=checkbox]').forEach((c) => { c.checked = groupBox.checked; });
            });

            group.tests.forEach((test) => {
                const cb = el('input', { type: 'checkbox', checked: 'checked', 'aria-label': test.title });
                const badge = el('span', { class: 'gat-badge idle' });
                const title = el('span', { class: 'gat-title', text: test.title });
                if (test.write) title.appendChild(el('span', { class: 'gat-tag', text: 'writes data' }));
                if (test.risky) title.appendChild(el('span', { class: 'gat-tag', text: 'risky' }));
                if (test.mode === 'browser') title.appendChild(el('span', { class: 'gat-tag', text: 'browser' }));
                const run = el('button', { type: 'button', class: 'btn btn-outline-secondary btn-sm', text: '▶', title: 'Run only this test' });
                const time = el('span', { class: 'gat-time' });
                const row = el('div', { class: 'gat-test-row' }, [cb, badge, title, time, run]);
                if (test.desc) row.appendChild(el('div', { class: 'gat-desc', text: test.desc }));
                const details = el('div', { class: 'gat-details' });
                const box = el('div', { class: 'gat-test', 'data-id': test.id }, [row, details]);

                row.addEventListener('click', (e) => {
                    if (e.target === cb || e.target === run) return;
                    box.classList.toggle('open');
                });
                run.addEventListener('click', () => runQueue([test.id]));
                wrap.appendChild(box);
            });

            root.appendChild(wrap);
        });
    }

    const testBox = (id) => document.querySelector('.gat-test[data-id="' + id + '"]');

    function paint(id, result) {
        const box = testBox(id);
        if (!box) return;
        const badge = box.querySelector('.gat-badge');
        badge.className = 'gat-badge ' + result.status;
        badge.textContent = STATUS_ICON[result.status] || '';
        badge.title = STATUS_LABEL[result.status] || '';
        box.querySelector('.gat-time').textContent = result.duration != null ? result.duration + ' ms' : '';
        const details = box.querySelector('.gat-details');
        details.textContent = '';
        const ul = el('ul');
        (result.messages || []).forEach((m) => ul.appendChild(el('li', { class: m.level, text: m.text })));
        details.appendChild(ul);
        if (['fail', 'error', 'warn'].includes(result.status)) box.classList.add('open');
    }

    function markRunning(id) {
        const box = testBox(id);
        if (!box) return;
        const badge = box.querySelector('.gat-badge');
        badge.className = 'gat-badge running';
        badge.textContent = '';
        box.querySelector('.gat-time').textContent = '';
    }

    function summarize(total) {
        const counts = { pass: 0, fail: 0, error: 0, warn: 0, skip: 0 };
        let ms = 0;
        Object.values(state.results).forEach((r) => { counts[r.status] = (counts[r.status] || 0) + 1; ms += r.duration || 0; });
        const done = Object.keys(state.results).length;
        const box = $('gat-summary');
        box.textContent = '';
        [['✓ passed', counts.pass], ['✗ failed', counts.fail + counts.error], ['! warnings', counts.warn], ['– skipped', counts.skip]].forEach(([label, n]) => {
            box.appendChild(el('b', { text: label + ': ' + n }));
        });
        box.appendChild(el('span', { text: 'Completed ' + done + (total ? ' of ' + total : '') + ', ' + (ms / 1000).toFixed(1) + ' s' }));
    }

    /* ---------- server tests ---------- */
    async function runServer(id) {
        const body = new FormData();
        body.append('id', id);
        body.append('write', false ? '1' : '0');
        body.append('risky', false ? '1' : '0');
        body.append(opts.token, '1');
        const started = performance.now();

        try {
            const response = await fetch(opts.runUrl, { method: 'POST', body: body, credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } });
            const text = await response.text();
            try {
                const data = JSON.parse(text);
                if (!data.status) throw new Error('missing status field');
                return data;
            } catch (e) {
                return { id: id, status: 'error', duration: Math.round(performance.now() - started), messages: [{ level: 'fail', text: 'Server returned non-JSON data (HTTP ' + response.status + '). This test most likely caused a fatal PHP error. Start of response: ' + text.replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 300) }] };
            }
        } catch (e) {
            return { id: id, status: 'error', duration: Math.round(performance.now() - started), messages: [{ level: 'fail', text: 'Network error: ' + e.message }] };
        }
    }

    /* ---------- browser tests ---------- */
    class Ctx {
        constructor() { this.messages = []; this.failed = false; this.warned = false; }
        ok(cond, pass, fail) { if (cond) { this.messages.push({ level: 'ok', text: pass }); } else { this.fail(fail || pass); } return cond; }
        info(t) { this.messages.push({ level: 'info', text: t }); }
        warn(t) { this.warned = true; this.messages.push({ level: 'warn', text: t }); }
        fail(t) { this.failed = true; this.messages.push({ level: 'fail', text: t }); }
        skip(t) { const e = new Error(t); e.skip = true; throw e; }
        status() { return this.failed ? 'fail' : (this.warned ? 'warn' : 'pass'); }
    }

    const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

    async function loadFrame(fresh) {
        const frame = $('gat-frame');
        if (state.frame && !fresh) return state.frame;
        await new Promise((resolve, reject) => {
            const timer = setTimeout(() => reject(new Error('login page did not load within 20 seconds')), 20000);
            frame.onload = () => { clearTimeout(timer); resolve(); };
            frame.src = opts.loginUrl + (opts.loginUrl.includes('?') ? '&' : '?') + 'gat=' + Date.now();
        });
        await sleep(700);
        let doc = null;
        try { doc = frame.contentDocument; } catch (e) { doc = null; }
        if (!doc || !doc.body) throw Object.assign(new Error('The login page could not open in the embedded frame (X-Frame-Options/CSP may block iframes).'), { skip: true });
        state.frame = { frame: frame, doc: doc, win: frame.contentWindow };
        return state.frame;
    }

    const findSubmit = (form) => form && form.querySelector('button[type="submit"], input[type="submit"], button:not([type])');
    const containerForm = (c) => c.closest('form') || (c.previousElementSibling && c.previousElementSibling.tagName === 'FORM' ? c.previousElementSibling : null);

    function requireConfigured(ctx) {
        if (!opts.plugin.enabled) ctx.skip('The plugin is disabled.');
        if (opts.plugin.offline) ctx.skip('The site is offline: visitors see the offline page instead of the login form. Enable the site and try again.');
        if (!opts.plugin.configured) ctx.skip('Client ID is not set: the button is hidden.');
    }

    const BROWSER = {
        async 'browser.js_syntax'(ctx) {
            requireConfigured(ctx);
            const response = await fetch(opts.loginUrl, { credentials: 'omit' });
            const html = await response.text();
            const doc = new DOMParser().parseFromString(html, 'text/html');
            const scripts = Array.from(doc.querySelectorAll('script')).filter((s) => s.textContent.includes('google-auth-container'));
            if (!scripts.length) { ctx.fail('Plugin script not found on the login page (the button is not rendered).'); return; }
            scripts.forEach((s) => {
                try { new Function(s.textContent); ctx.ok(true, 'Plugin script (' + s.textContent.length + ' characters) compiles without errors'); }
                catch (e) { ctx.fail('Syntax error in the plugin script: ' + e.message); }
            });
        },

        async 'browser.placed'(ctx) {
            requireConfigured(ctx);
            const { doc } = await loadFrame(true);
            const containers = Array.from(doc.querySelectorAll('.google-auth-container'));
            if (!ctx.ok(containers.length > 0, 'Buttons found: ' + containers.length, 'The Google button did not appear on the login page after the script ran')) return;
            containers.forEach((c, i) => {
                const a = c.querySelector('a');
                const rect = a ? a.getBoundingClientRect() : { width: 0, height: 0 };
                ctx.ok(rect.width > 0 && rect.height > 0, 'Button #' + (i + 1) + ' is visible (' + Math.round(rect.width) + '×' + Math.round(rect.height) + ' px)', 'Button #' + (i + 1) + ' exists in the DOM but is invisible (zero size)');
                const form = containerForm(c);
                if (!form) { ctx.warn('Button #' + (i + 1) + ' is neither next to nor inside the login form'); return; }
                const submit = findSubmit(form);
                if (submit && !c.contains(submit)) {
                    ctx.ok(Boolean(submit.compareDocumentPosition(c) & Node.DOCUMENT_POSITION_FOLLOWING), 'Button #' + (i + 1) + ' follows the login button', 'Button #' + (i + 1) + ' precedes the login button');
                }
            });
        },

        async 'browser.single'(ctx) {
            requireConfigured(ctx);
            const { doc, win } = await loadFrame(false);
            const count = () => doc.querySelectorAll('.google-auth-container').length;
            const before = count();
            if (before === 0) ctx.skip('No button found (see the "Button placement in the login form" test).');
            win.dispatchEvent(new win.Event('resize'));
            doc.body.dispatchEvent(new win.MouseEvent('click', { bubbles: true }));
            await sleep(600);
            ctx.ok(count() === before, 'After resizing and clicking, the button count remains ' + before, 'After resizing/clicking, the button count is ' + count() + ' instead of ' + before);
            const forms = new Set();
            doc.querySelectorAll('.google-auth-container').forEach((c) => {
                const f = containerForm(c);
                if (f) { ctx.ok(!forms.has(f), 'No more than one button per form', 'Multiple Google buttons in one form'); forms.add(f); }
            });
        },

        async 'browser.link'(ctx) {
            requireConfigured(ctx);
            const { doc } = await loadFrame(false);
            const a = doc.querySelector('.google-auth-container a');
            if (!a) ctx.skip('No button found.');
            const url = new URL(a.href);
            ctx.ok(url.origin === 'https://accounts.google.com' && url.pathname === '/o/oauth2/v2/auth', 'The link points to accounts.google.com', 'The link does not point to Google: ' + a.href.slice(0, 80));
            ctx.ok(Boolean(url.searchParams.get('client_id')), 'The link includes client_id', 'The link has no client_id');
            ctx.ok(/^[a-f0-9]{64}$/.test(url.searchParams.get('state') || ''), 'The link includes a 64-character hexadecimal state', 'Unexpected state format');
            ctx.ok(url.searchParams.get('redirect_uri') && url.searchParams.get('redirect_uri').startsWith('https://'), 'redirect_uri starts with https://', 'redirect_uri does not use HTTPS');
        },

        async 'browser.size'(ctx) {
            requireConfigured(ctx);
            const { doc } = await loadFrame(false);
            const container = doc.querySelector('.google-auth-container');
            if (!container) ctx.skip('No button found.');
            const a = container.querySelector('a');
            const rect = a.getBoundingClientRect();
            const form = containerForm(container);
            const submit = findSubmit(form);
            const submitHeight = submit ? submit.getBoundingClientRect().height : 0;

            if (opts.plugin.button_type === 'icon') {
                const expected = opts.plugin.icon_match_height && submitHeight > 0 ? Math.round(submitHeight) : 40;
                ctx.ok(Math.abs(rect.height - expected) <= 1.5, 'Icon height: ' + Math.round(rect.height) + ' px (expected ' + expected + ')', 'Icon height: ' + Math.round(rect.height) + ' px, expected ' + expected);
                ctx.ok(Math.abs(rect.width - rect.height) <= 1.5, 'The icon is square (' + Math.round(rect.width) + '×' + Math.round(rect.height) + ')', 'The icon is not square: ' + Math.round(rect.width) + '×' + Math.round(rect.height));
            } else {
                ctx.ok(rect.height >= 32, 'Button height: ' + Math.round(rect.height) + ' px', 'The button is too short: ' + Math.round(rect.height) + ' px');
                if (form) ctx.ok(rect.width >= form.getBoundingClientRect().width * 0.8, 'Button width is close to the form width (' + Math.round(rect.width) + ' px)', 'The button is much narrower than the form: ' + Math.round(rect.width) + ' px');
            }
        },

        async 'browser.match_submit'(ctx) {
            requireConfigured(ctx);
            if (!opts.plugin.match_submit) ctx.skip('Submit style matching is disabled in the settings.');
            const { doc } = await loadFrame(false);
            const container = doc.querySelector('.google-auth-container');
            if (!container) ctx.skip('No button found.');
            const submit = findSubmit(containerForm(container));
            if (!submit) ctx.skip('Login button not found in the form.');
            const a = container.querySelector('a');
            const missing = Array.from(submit.classList).filter((c) => !c.includes('webauthn') && !a.classList.contains(c));
            ctx.ok(missing.length === 0, 'The Google button has all login button classes (' + Array.from(submit.classList).join(' ') + ')', 'Classes not copied: ' + missing.join(', '));
        },

        async 'browser.hover_css'(ctx) {
            requireConfigured(ctx);
            if (opts.plugin.match_submit) ctx.skip('Submit style matching is enabled: the template controls hover styles.');
            const { doc } = await loadFrame(false);
            const rules = [];
            Array.from(doc.styleSheets).forEach((sheet) => {
                try { Array.from(sheet.cssRules).forEach((r) => { if (r.selectorText && r.selectorText.includes('google-login-btn')) rules.push(r); }); } catch (e) { /* cross-origin sheet */ }
            });
            if (!ctx.ok(rules.length > 0, 'Hover CSS rules on the page: ' + rules.length, 'Plugin hover CSS not found on the page')) return;
            const hover = rules.filter((r) => r.selectorText.includes(':hover'));
            ctx.ok(hover.some((r) => r.selectorText.includes('google-login-btn')), 'Hover rule exists', 'No :hover rule');
            const theme = opts.plugin.button_theme;
            if (['light', 'dark', 'neutral'].includes(theme)) {
                ctx.ok(hover.some((r) => r.selectorText.includes('google-login-btn--' + theme)), 'Hover rule exists for theme ' + theme, 'No hover rule for theme ' + theme);
            }
            ctx.ok(!hover.some((r) => /transform/i.test(r.cssText)), 'The button does not move on hover (no transform)', 'Hover rules contain transform');
        },
    };

    async function runBrowser(id) {
        const ctx = new Ctx();
        const started = performance.now();
        let status;
        try {
            if (!BROWSER[id]) throw new Error('no implementation for test ' + id);
            await BROWSER[id](ctx);
            status = ctx.status();
        } catch (e) {
            if (e && e.skip) { status = 'skip'; ctx.info(e.message); }
            else { status = 'error'; ctx.fail('Exception: ' + (e && e.message ? e.message : e)); }
        }
        return { id: id, status: status, duration: Math.round(performance.now() - started), messages: ctx.messages };
    }

    /* ---------- queue ---------- */
    async function runQueue(ids) {
        if (state.running) return;
        state.running = true;
        state.stop = false;
        state.frame = null;
        $('gat-run-all').disabled = $('gat-run-selected').disabled = true;
        $('gat-stop').disabled = false;
        const tests = allTests();
        const byId = Object.fromEntries(tests.map((t) => [t.id, t]));
        ids.forEach((id) => { delete state.results[id]; });
        const total = ids.length;
        let done = 0;

        for (const id of ids) {
            if (state.stop) break;
            markRunning(id);
            const test = byId[id];
            const result = test.mode === 'browser' ? await runBrowser(id) : await runServer(id);
            state.results[id] = result;
            paint(id, result);
            done++;
            $('gat-progress-bar').style.width = Math.round((done / total) * 100) + '%';
            summarize(total);
            if ($('gat-opt-stop').checked && ['fail', 'error'].includes(result.status)) {
                state.stop = true;
                $('gat-summary').appendChild(el('span', { text: ' — stopped on first failure' }));
            }
        }

        // Leftover test data is removed after every run, even an interrupted one.
        try {
            const body = new FormData();
            body.append(opts.token, '1');
            await fetch(opts.cleanUrl, { method: 'POST', body: body, credentials: 'same-origin' });
        } catch (e) { /* ignore */ }

        state.running = false;
        $('gat-run-all').disabled = $('gat-run-selected').disabled = false;
        $('gat-stop').disabled = true;
        summarize(total);
    }

    const selectedIds = () => Array.from(document.querySelectorAll('.gat-test')).filter((b) => b.querySelector('.gat-test-row input').checked).map((b) => b.getAttribute('data-id'));

    /* ---------- report ---------- */
    function reportText() {
        const lines = ['Google Auth Tests ' + opts.tool, new Date().toISOString(), ''];
        (opts.env || []).forEach((s) => { lines.push('## ' + s.title); s.rows.forEach(([l, v]) => lines.push(l + ': ' + v)); lines.push(''); });
        lines.push('## Results');
        allTests().forEach((t) => {
            const r = state.results[t.id];
            if (!r) return;
            lines.push('[' + (STATUS_LABEL[r.status] || r.status).toUpperCase() + '] ' + t.id + ' — ' + t.title + ' (' + r.duration + ' ms)');
            (r.messages || []).filter((m) => m.level !== 'ok').forEach((m) => lines.push('    ' + m.level + ': ' + m.text));
        });
        return lines.join('\n');
    }

    async function copyReport() {
        const text = reportText();
        try { await navigator.clipboard.writeText(text); } catch (e) {
            const area = el('textarea'); area.value = text; document.body.appendChild(area); area.select(); document.execCommand('copy'); area.remove();
        }
        $('gat-copy').textContent = 'Copied ✓';
        setTimeout(() => { $('gat-copy').textContent = 'Copy report'; }, 1800);
    }

    function downloadJson() {
        const blob = new Blob([JSON.stringify({ tool: opts.tool, date: new Date().toISOString(), environment: opts.env, results: state.results }, null, 2)], { type: 'application/json' });
        const a = el('a', { href: URL.createObjectURL(blob), download: 'google-auth-tests-' + Date.now() + '.json' });
        document.body.appendChild(a); a.click(); a.remove();
    }

    async function cleanupNow() {
        const body = new FormData();
        body.append(opts.token, '1');
        const response = await fetch(opts.cleanUrl, { method: 'POST', body: body, credentials: 'same-origin' });
        const data = await response.json().catch(() => null);
        $('gat-summary').textContent = data && data.messages ? data.messages.map((m) => m.text).join(' ') : 'Cleanup failed';
    }

    function init() {
        renderEnv();
        renderTests();
        $('gat-run-all').addEventListener('click', () => runQueue(allTests().map((t) => t.id)));
        $('gat-run-selected').addEventListener('click', () => { const ids = selectedIds(); if (ids.length) runQueue(ids); });
        $('gat-stop').addEventListener('click', () => { state.stop = true; });
        const setAll = (value) => document.querySelectorAll('.gat-group input[type=checkbox]').forEach((c) => { c.checked = value; });
        $('gat-select-all').addEventListener('click', () => setAll(true));
        $('gat-select-none').addEventListener('click', () => setAll(false));
        $('gat-select-failed').addEventListener('click', () => {
            setAll(false);
            Object.entries(state.results).forEach(([id, r]) => {
                if (['fail', 'error', 'warn'].includes(r.status)) { const box = testBox(id); if (box) box.querySelector('.gat-test-row input').checked = true; }
            });
        });
        $('gat-copy').addEventListener('click', copyReport);
        $('gat-download').addEventListener('click', downloadJson);
        $('gat-cleanup').addEventListener('click', cleanupNow);
        summarize(0);
    }

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init); else init();
})();
