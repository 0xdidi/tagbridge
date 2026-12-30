(function () {
    'use strict';
    const cfg = window.tagbridgeConsentConfig;
    if (!cfg || !cfg.cookie || !cfg.strings || typeof window.tagbridgeHasConsent !== 'function') return;
    const categories = ['functional', 'preferences', 'statistics', 'marketing'];
    const strings = cfg.strings;
    function read() {
        const matches = document.cookie.split(';').map(s => s.trim()).filter(s => s.startsWith(cfg.cookie + '='));
        if (matches.length !== 1) return null;
        const value = matches[0].slice(cfg.cookie.length + 1);
        return value.length === 6 && /^1\.[01]{4}$/.test(value) ? value : null;
    }
    function announce() {
        const detail = {};
        [...categories, 'statistics-anonymous'].forEach(cat => {
            detail[cat] = window.tagbridgeHasConsent(cat) ? 'allow' : 'deny';
        });
        document.dispatchEvent(new CustomEvent('tagbridge_consent_change', { detail }));
    }
    function init() {
        if (document.getElementById('tagbridge-consent')) return;
        const make = (tag, text, className) => {
            const el = document.createElement(tag);
            if (text) el.textContent = text;
            if (className) el.className = className;
            return el;
        };
        const root = make('div', '', 'tagbridge-consent');
        root.id = 'tagbridge-consent';
        const panel = make('section', '', 'tagbridge-consent-panel');
        panel.setAttribute('aria-labelledby', 'tagbridge-consent-heading');
        panel.hidden = true;
        const title = make('h2', strings.title);
        title.id = 'tagbridge-consent-heading';
        title.tabIndex = -1;
        panel.append(title, make('p', strings.description), make('p', strings.essential, 'tagbridge-consent-muted'));
        if (cfg.privacyUrl) {
            const link = make('a', strings.policy);
            link.href = cfg.privacyUrl;
            panel.append(link);
        }
        const fields = make('fieldset', '', 'tagbridge-consent-fields');
        fields.hidden = true;
        const legend = make('legend', strings.manage);
        fields.append(legend);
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
            if (focus) title.focus();
        }
        function choose(bits) {
            const value = '1.' + bits;
            // Host-only cookie, scoped to the WordPress site.
            document.cookie = cfg.cookie + '=' + value + '; Path=' + cfg.path + '; Max-Age=15552000; SameSite=Lax' + (location.protocol === 'https:' ? '; Secure' : '');
            if (read() !== value) {
                status.textContent = strings.error;
                status.hidden = false;
                announce();
                return;
            }
            previous = value;
            announce();
            panel.hidden = true;
            manage.hidden = false;
            manage.focus();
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
        document.body.append(root);
        if (read() === null) open(false);
        else manage.hidden = false;
        let previous = read();
        // Refresh permission on other-tab edits, cookie expiry, or back/forward restoration.
        function refresh() {
            const next = read();
            if (next === previous) return;
            previous = next;
            announce();
            if (next === null) open(false);
        }
        document.addEventListener('visibilitychange', refresh);
        window.addEventListener('pageshow', refresh);
        window.setInterval(refresh, 2000);
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
    else init();
})();
