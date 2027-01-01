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
function makeDoc(initialCookie = '') {
    const listeners = {};
    const events = [];
    const doc = {
        cookie: initialCookie,
        addEventListener: (type, cb) => { listeners[type] = cb; },
        dispatchEvent: event => events.push(event),
    };
    return { doc, listeners, events };
}
test('external provider emits per-category live changes on wp_listen_for_consent_change', () => {
    const { doc, listeners, events } = makeDoc();
    let choices = { statistics: true, marketing: false };
    const w = resolve('external', doc, {
        wp_consent_type: 'optin',
        wp_has_consent: cat => Boolean(choices[cat]),
    });
    listeners.wp_listen_for_consent_change();
    assert.equal(events.at(-1).type, 'tagbridge_consent_change');
    assert.equal(events.at(-1).detail.statistics, 'allow');
    assert.equal(events.at(-1).detail.marketing, 'deny');
    choices = { statistics: false, marketing: true };
    listeners.wp_listen_for_consent_change();
    assert.equal(events.at(-1).type, 'tagbridge_consent_change');
    assert.equal(events.at(-1).detail.statistics, 'deny');
    assert.equal(events.at(-1).detail.marketing, 'allow');
    assert.equal(w.tagbridgeHasConsent('statistics'), false);
    assert.equal(w.tagbridgeHasConsent('marketing'), true);
});
test('external provider denies when wp_has_consent returns false, non-true truthy values, or throws', () => {
    const categories = ['functional', 'preferences', 'statistics', 'statistics-anonymous', 'marketing'];
    for (const impl of [() => false, () => 1, () => 'allow', () => { throw new Error('boom'); }]) {
        const w = resolve('external', makeDoc().doc, { wp_consent_type: 'optin', wp_has_consent: impl });
        for (const cat of categories) {
            assert.equal(w.tagbridgeHasConsent(cat), false);
        }
    }
});
test('external provider denies all categories when CMP is removed after opt-in', () => {
    const { doc, listeners, events } = makeDoc();
    const w = resolve('external', doc, {
        wp_consent_type: 'optin',
        wp_fallback_consent_type: 'optin',
        wp_has_consent: () => true,
    });
    assert.equal(w.tagbridgeHasConsent('statistics'), true);
    assert.equal(w.tagbridgeHasConsent('marketing'), true);
    delete w.wp_has_consent;
    delete w.wp_consent_type;
    delete w.wp_fallback_consent_type;
    listeners.wp_listen_for_consent_change();
    const detail = events.at(-1).detail;
    for (const cat of ['functional', 'preferences', 'statistics', 'statistics-anonymous', 'marketing']) {
        assert.equal(w.tagbridgeHasConsent(cat), false);
        assert.equal(detail[cat], 'deny');
    }
});
test('external provider reacts to live consent type transitions optin -> optout -> empty', () => {
    const { doc, listeners, events } = makeDoc();
    const w = resolve('external', doc, { wp_has_consent: () => true });
    w.wp_consent_type = 'optin';
    listeners.wp_consent_type_defined();
    assert.equal(w.tagbridgeHasConsent('marketing'), true);
    assert.equal(events.at(-1).detail.marketing, 'allow');
    w.wp_consent_type = 'optout';
    listeners.wp_consent_type_defined();
    assert.equal(w.tagbridgeHasConsent('marketing'), true);
    assert.equal(events.at(-1).detail.marketing, 'allow');
    w.wp_consent_type = '';
    listeners.wp_consent_type_defined();
    assert.equal(w.tagbridgeHasConsent('marketing'), false);
    assert.equal(events.at(-1).detail.marketing, 'deny');
});
