const assert = require('node:assert/strict');
const fs = require('node:fs');
const { test } = require('node:test');
const vm = require('node:vm');
const source = fs.readFileSync('src/Platform/Privacy/NativeConsent.php', 'utf8');
const resolver = source.match(/<<<'JS'\n([\s\S]*?)\nJS;/)[1];
const cookie = 'tagbridge_consent_v1_1';
function resolve(provider, document = { cookie: '' }, window = {}) {
    vm.runInNewContext(resolver.replace('%s', JSON.stringify({ source: provider, cookie })), { document, window, CustomEvent: class { constructor(type, options) { this.type = type; this.detail = options.detail; } } });
    return window;
}
test('native consent is strict, independent, and reacts to cookie changes', () => {
    const doc = { cookie: '' };
    const w = resolve('native', doc, { wp_has_consent: () => true });
    assert.equal(w.tagbridgeConsentEvent, 'tagbridge_consent_change');
    assert.equal(w.tagbridgeHasConsent('marketing'), false);
    doc.cookie = cookie + '=1.0010';
    assert.equal(w.tagbridgeHasConsent('statistics'), true);
    assert.equal(w.tagbridgeHasConsent('statistics-anonymous'), true);
    assert.equal(w.tagbridgeHasConsent('marketing'), false);
    assert.equal(w.tagbridgeHasConsent('unknown'), false);
    for (const invalid of ['1.1111x', '2.1111', '1.0000; ' + cookie + '=1.1111']) {
        doc.cookie = cookie + '=' + invalid;
        assert.equal(w.tagbridgeHasConsent('marketing'), false);
    }
    doc.cookie = cookie + '=1.1111';
    assert.equal(w.tagbridgeHasConsent('marketing'), true);
    doc.cookie = cookie + '=1.0000';
    assert.equal(w.tagbridgeHasConsent('marketing'), false);
});
test('external provider never falls back to a native grant', () => {
    const listeners = {};
    const events = [];
    const doc = { cookie: cookie + '=1.1111', addEventListener: (type, cb) => { listeners[type] = cb; }, dispatchEvent: event => events.push(event) };
    const w = resolve('external', doc, { wp_has_consent: () => false, wp_fallback_consent_type: 'optin' });
    assert.equal(w.tagbridgeConsentEvent, 'tagbridge_consent_change');
    assert.equal(w.tagbridgeHasConsent('marketing'), false);
    w.wp_has_consent = () => true;
    assert.equal(w.tagbridgeHasConsent('marketing'), true);
    w.wp_consent_type = '';
    assert.equal(w.tagbridgeHasConsent('marketing'), false);
    listeners.wp_consent_type_defined();
    assert.equal(events.at(-1).detail.marketing, 'deny');
    w.wp_consent_type = 'optout';
    listeners.wp_consent_type_defined();
    assert.equal(events.at(-1).detail.marketing, 'allow');
    delete w.wp_has_consent;
    assert.equal(w.tagbridgeHasConsent('marketing'), false);
    assert.equal(resolve('unavailable', doc).tagbridgeHasConsent('marketing'), false);
});
