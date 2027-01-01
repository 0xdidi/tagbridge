(function () {
    'use strict';
    const categories = ['functional', 'preferences', 'statistics', 'marketing'];
    const positions = ['bottom-center', 'top-center', 'bottom-left', 'bottom-right', 'top-left', 'top-right', 'center'];
    const cornerPositions = positions.filter(p => /-(left|right)$/.test(p));
    const light = { background: '#ffffff', text: '#17212b', primary: '#1c4a72', primary_text: '#ffffff', border: '#707d8c' };
    const dark = { background: '#20262f', text: '#f3f5f8', primary: '#9dc9ff', primary_text: '#152336', border: '#8491a0' };
    const declarations = {
        'letter-spacing': /^(?:normal|0|[01](?:\.[0-9]+)?px)$/,
        'line-height': /^(?:1\.[2-9][0-9]?|2(?:\.0)?)$/,
        'font-weight': /^(?:normal|400|500|600|700)$/,
        'text-align': /^(?:left|right|center|start|end)$/,
        padding: /^(?:1[2-9]|[23][0-9]|40)px$/,
        'border-width': /^[0-3]px$/
    };
    function appearance(root, panel, a) {
        const pick = (value, allowed, fallback) => allowed.includes(value) ? value : fallback;
        root.dataset.layout = pick(a.layout, ['card', 'bar', 'modal'], 'card');
        root.dataset.position = pick(a.position, positions, 'bottom-center');
        root.dataset.managePosition = pick(a.manage_position, cornerPositions, 'bottom-right');
        root.dataset.font = pick(a.font, ['system', 'inherit'], 'system');
        root.dataset.shadow = pick(a.shadow, ['none', 'subtle'], 'subtle');
        const colors = a.theme === 'dark' ? dark : a.theme === 'custom' ? a : light;
        Object.keys(light).forEach(key => {
            const value = /^#[0-9a-f]{6}$/i.test(colors[key]) ? colors[key] : light[key];
            root.style.setProperty('--tb-consent-' + key.replace('_', '-'), value);
        });
        const ranges = { font_size: [12, 20, 14], radius: [0, 24, 12], button_radius: [0, 24, 6], width: [320, 800, 560] };
        Object.entries(ranges).forEach(([key, [min, max, fallback]]) => {
            const n = /^\d{1,4}$/.test(a[key]) ? Math.min(max, Math.max(min, Number(a[key]))) : fallback;
            root.style.setProperty('--tb-consent-' + key.replace('_', '-'), n + 'px');
        });
        if (typeof a.custom_css === 'string' && a.custom_css.length <= 1000) {
            a.custom_css.split(';').forEach(entry => {
                const [key, value, ...rest] = entry.toLowerCase().split(':').map(s => s.trim());
                if (!rest.length && Object.prototype.hasOwnProperty.call(declarations, key) && declarations[key].test(value)) {
                    panel.style.setProperty(key, value);
                }
            });
        }
    }
    function mount(container, cfg, options = {}) {
        const preview = options.preview === true;
        const strings = cfg.strings;
        const a = cfg.appearance || {};
        let demoChoice = null;
        function read() {
            if (preview) return demoChoice;
            const matches = document.cookie.split(';').map(s => s.trim()).filter(s => s.startsWith(cfg.cookie + '='));
            if (matches.length !== 1) return null;
            const value = matches[0].slice(cfg.cookie.length + 1);
            return /^1\.[01]{4}$/.test(value) && value.length === 6 ? value : null;
        }
        function announce() {
            if (preview) return;
            const detail = {};
            [...categories, 'statistics-anonymous'].forEach(cat => {
                detail[cat] = window.tagbridgeHasConsent(cat) ? 'allow' : 'deny';
            });
            document.dispatchEvent(new CustomEvent('tagbridge_consent_change', { detail }));
        }
        const make = (tag, text, className) => {
            const el = document.createElement(tag);
            if (text) el.textContent = text;
            if (className) el.className = className;
            return el;
        };
        const root = make('div', '', 'tagbridge-consent' + (preview ? ' tagbridge-consent--preview' : ''));
        root.id = preview ? 'tagbridge-consent-preview' : 'tagbridge-consent';
        const isModal = a.layout === 'modal';
        const dialog = make('dialog');
        const nativeModal = isModal && !preview && typeof dialog.showModal === 'function';
        const panel = nativeModal ? dialog : make('section');
        panel.className = 'tagbridge-consent-panel';
        panel.setAttribute('aria-labelledby', root.id + '-heading');
        panel.hidden = true;
        appearance(root, panel, a);
        const title = make('h2', strings.title);
        title.id = root.id + '-heading';
        title.tabIndex = -1;
        panel.append(title, make('p', strings.description), make('p', strings.essential, 'tagbridge-consent-muted'));
        if (cfg.privacyUrl && /^https?:\/\//i.test(cfg.privacyUrl)) {
            const link = make('a', strings.policy);
            link.href = cfg.privacyUrl;
            if (preview) link.addEventListener('click', e => e.preventDefault());
            panel.append(link);
        }
        const fields = make('fieldset', '', 'tagbridge-consent-fields');
        fields.hidden = true;
        fields.append(make('legend', strings.manage));
        const boxes = categories.map(cat => {
            const input = make('input');
            input.type = 'checkbox';
            const label = make('label');
            label.append(input, document.createTextNode(strings[cat]));
            fields.append(label);
            return input;
        });
        panel.append(fields);
        const status = make('p', '', 'tagbridge-consent-error');
        status.setAttribute('role', 'status');
        status.hidden = true;
        panel.append(status);
        const actions = make('div', '', 'tagbridge-consent-actions');
        function button(text, cb, primary) {
            const item = make('button', text, primary ? 'tagbridge-consent-primary' : '');
            item.type = 'button';
            item.addEventListener('click', cb);
            return item;
        }
        const manage = button(strings.manage, () => open(true));
        manage.className = 'tagbridge-consent-manage';
        function open(focus) {
            const saved = read();
            boxes.forEach((box, i) => { box.checked = !!saved && saved.charAt(2 + i) === '1'; });
            fields.hidden = true;
            save.hidden = true;
            status.hidden = true;
            panel.hidden = false;
            manage.hidden = true;
            root.dataset.open = 'true';
            if (nativeModal && !panel.open) panel.showModal();
            if (focus) title.focus();
        }
        function close() {
            if (nativeModal && panel.open) panel.close();
            panel.hidden = true;
            root.dataset.open = 'false';
            manage.hidden = false;
            manage.focus();
        }
        if (nativeModal) panel.addEventListener('cancel', e => { e.preventDefault(); close(); });
        function choose(bits) {
            const value = '1.' + bits;
            if (preview) demoChoice = value;
            else document.cookie = cfg.cookie + '=' + value + '; Path=' + cfg.path + '; Max-Age=15552000; SameSite=Lax' + (location.protocol === 'https:' ? '; Secure' : '');
            if (read() !== value) {
                status.textContent = strings.error;
                status.hidden = false;
                announce();
                return;
            }
            previous = value;
            announce();
            close();
        }
        const reject = button(strings.reject, () => choose('0000'));
        const accept = button(strings.accept, () => choose('1111'), true);
        const save = button(strings.save, () => choose(boxes.map(b => b.checked ? '1' : '0').join('')), true);
        save.hidden = true;
        const customize = button(strings.customize, () => {
            fields.hidden = false;
            save.hidden = false;
            boxes[0].focus();
        });
        actions.append(reject, customize, accept, save);
        panel.append(actions);
        root.append(panel, manage);
        container.append(root);
        let previous = read();
        if (previous === null) open(false);
        else manage.hidden = false;
        function refresh() {
            const next = read();
            if (next === previous) return;
            previous = next;
            announce();
            if (next === null) open(false);
        }
        let interval;
        if (!preview) {
            document.addEventListener('visibilitychange', refresh);
            window.addEventListener('pageshow', refresh);
            interval = window.setInterval(refresh, 2000);
        }
        return {
            destroy() {
                if (nativeModal && panel.open) panel.close();
                if (!preview) {
                    document.removeEventListener('visibilitychange', refresh);
                    window.removeEventListener('pageshow', refresh);
                    window.clearInterval(interval);
                }
                root.remove();
            }
        };
    }
    window.tagbridgeConsentUI = { mount };
    const cfg = window.tagbridgeConsentConfig;
    if (!cfg || !cfg.cookie || !cfg.strings || typeof window.tagbridgeHasConsent !== 'function') return;
    function init() {
        if (!document.getElementById('tagbridge-consent')) mount(document.body, cfg);
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
    else init();
})();
