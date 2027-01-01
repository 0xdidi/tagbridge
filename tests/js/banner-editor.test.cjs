const assert = require('node:assert/strict');
const fs = require('node:fs');
const { test } = require('node:test');
// Use the DOM environment already locked by @wordpress/scripts.
const wpScripts = require.resolve('@wordpress/scripts/package.json');
const environment = require.resolve('jest-environment-jsdom', { paths: [wpScripts] });
const { JSDOM } = require(require.resolve('jsdom', { paths: [environment] }));
const script = fs.readFileSync('assets/js/consent.js', 'utf8');
const strings = {
    title: 'Privacy choices', description: 'Choose optional services', essential: 'Essential storage',
    functional: 'Functional', preferences: 'Preferences', statistics: 'Analytics', marketing: 'Marketing',
    accept: 'Accept all', reject: 'Reject optional', customize: 'Customize', save: 'Save preferences',
    manage: 'Privacy preferences', policy: 'Privacy policy', error: 'Could not save'
};
const cookie = 'tagbridge_consent_v1_1';
function setup() {
    const dom = new JSDOM('<main id="stage"></main>', { url: 'https://example.test/', runScripts: 'outside-only' });
    dom.window.eval(script);
    return dom;
}
function click(root, label) {
    const button = [...root.querySelectorAll('button')].find(node => node.textContent === label);
    assert.ok(button);
    button.click();
}
test('preview uses shared rendering without writing cookies or events', () => {
    const dom = setup();
    const { window } = dom;
    const stage = window.document.querySelector('#stage');
    const config = {
        strings, privacyUrl: 'https://example.test/privacy',
        appearance: { layout: 'modal', position: 'top-right', theme: 'custom', background: '#17212b',
            text: '#ffffff', width: '1000', custom_css: 'padding: 28px; display: none; background: url(https://evil.test/);' }
    };
    let events = 0;
    window.document.addEventListener('tagbridge_consent_change', () => events++);
    const view = window.tagbridgeConsentUI.mount(stage, config, { preview: true });
    const root = stage.querySelector('.tagbridge-consent');
    assert.equal(root.dataset.layout, 'modal');
    assert.equal(root.style.getPropertyValue('--tb-consent-background'), '#17212b');
    assert.equal(root.style.getPropertyValue('--tb-consent-width'), '800px');
    const panel = root.querySelector('.tagbridge-consent-panel');
    assert.equal(panel.style.padding, '28px');
    assert.equal(panel.style.display, '');
    assert.equal(panel.style.background, '');
    click(root, 'Customize');
    assert.equal(root.querySelector('fieldset').hidden, false);
    root.querySelectorAll('input')[2].checked = true;
    click(root, 'Save preferences');
    assert.equal(panel.hidden, true);
    click(root, 'Privacy preferences');
    assert.equal(root.querySelectorAll('input')[2].checked, true);
    click(root, 'Reject optional');
    assert.equal(window.document.cookie, '');
    assert.equal(events, 0);
    view.destroy();
    assert.equal(stage.querySelector('.tagbridge-consent'), null);
    dom.window.close();
});
test('real banner saves and revokes consent with the configured manage button', () => {
    const dom = setup();
    const { window } = dom;
    const doc = window.document;
    window.tagbridgeHasConsent = category => {
        const index = ['functional', 'preferences', 'statistics', 'marketing'].indexOf(category);
        return index >= 0 && doc.cookie.split('=')[1]?.charAt(2 + index) === '1';
    };
    const events = [];
    doc.addEventListener('tagbridge_consent_change', e => events.push(e.detail));
    const view = window.tagbridgeConsentUI.mount(doc.body, { strings, cookie, path: '/',
        appearance: { layout: 'bar', position: 'top-center', manage_position: 'top-left', theme: 'dark' } });
    const root = doc.querySelector('#tagbridge-consent');
    assert.equal(root.dataset.managePosition, 'top-left');
    assert.equal(root.style.getPropertyValue('--tb-consent-background'), '#20262f');
    click(root, 'Accept all');
    assert.equal(doc.cookie, cookie + '=1.1111');
    assert.equal(events.at(-1).marketing, 'allow');
    click(root, 'Privacy preferences');
    click(root, 'Reject optional');
    assert.equal(doc.cookie, cookie + '=1.0000');
    assert.equal(events.at(-1).marketing, 'deny');
    view.destroy();
    dom.window.close();
});
test('editor changes update the shared preview and restoring defaults resets the draft', () => {
    const dom = setup();
    const { window } = dom;
    const doc = window.document;
    const form = doc.createElement('form');
    form.id = 'tagbridge-banner-editor';
    form.dataset.strings = JSON.stringify(strings);
    form.dataset.policy = 'https://example.test/privacy';
    form.innerHTML = `
        <select data-banner-field="layout"><option value="card">Card</option><option value="bar">Bar</option></select>
        <select data-banner-field="theme"><option value="light">Light</option><option value="custom">Custom</option></select>
        <div data-banner-palette><p data-banner-contrast></p></div>
        <input type="color" data-banner-field="background" value="#ffffff">
        <input type="color" data-banner-field="text" value="#17212b">
        <input type="color" data-banner-field="primary" value="#1c4a72">
        <input type="color" data-banner-field="primary_text" value="#ffffff">
        <input data-banner-field="privacy_url">
        <input data-banner-string="title">
        <button type="button" data-banner-reset>Reset preview</button>
        <button type="button" data-banner-defaults>Restore defaults</button>
        <button type="button" data-banner-device="desktop">Desktop</button>
        <button type="button" data-banner-device="mobile">Mobile</button>
        <div id="tagbridge-banner-stage" class="tagbridge-banner-stage" data-device="desktop"></div>`;
    form.dataset.defaults = JSON.stringify({ layout: 'card', theme: 'light', privacy_url: '',
        background: '#ffffff', text: '#17212b', primary: '#1c4a72', primary_text: '#ffffff' });
    const style = doc.createElement('style');
    style.textContent = ['consent', 'banner-editor'].map(name => fs.readFileSync(`assets/css/${name}.css`, 'utf8')).join('\n');
    doc.head.append(style);
    doc.body.append(form);
    window.eval(fs.readFileSync('assets/js/banner-editor.js', 'utf8'));
    const stage = doc.getElementById('tagbridge-banner-stage');
    const layout = form.querySelector('[data-banner-field="layout"]');
    const title = form.querySelector('[data-banner-string="title"]');
    layout.value = 'bar';
    title.value = 'New heading';
    title.dispatchEvent(new window.Event('input'));
    assert.equal(stage.querySelector('.tagbridge-consent').dataset.layout, 'bar');
    assert.equal(stage.querySelector('h2').textContent, 'New heading');
    click(form, 'Mobile');
    assert.equal(stage.dataset.device, 'mobile');
    assert.equal(form.querySelector('[data-banner-device="mobile"]').getAttribute('aria-pressed'), 'true');
    const mobileBar = stage.querySelector('.tagbridge-consent-panel');
    // Bar layout must retain its own horizontal padding, rather than the
    // mobile card/modal override. The real browser layout is checked separately.
    assert.notEqual(window.getComputedStyle(mobileBar).paddingLeft, '16px');
    click(stage, 'Accept all');
    click(form, 'Reset preview');
    assert.equal(stage.querySelector('.tagbridge-consent-panel').hidden, false);
    click(form, 'Restore defaults');
    assert.equal(layout.value, 'card');
    assert.equal(title.value, '');
    assert.equal(stage.querySelector('h2').textContent, strings.title);
    const panel = stage.querySelector('.tagbridge-consent-panel');
    assert.equal(window.getComputedStyle(stage.querySelector('.tagbridge-consent')).getPropertyValue('--tb-consent-inset'), '8px');
    const action = stage.querySelector('.tagbridge-consent-actions button');
    assert.equal(window.getComputedStyle(panel).paddingLeft, '16px');
    assert.equal(window.getComputedStyle(action).flexGrow, '1');
    click(form, 'Desktop');
    assert.equal(window.getComputedStyle(stage.querySelector('.tagbridge-consent')).getPropertyValue('--tb-consent-inset'), '16px');
    assert.equal(window.getComputedStyle(panel).paddingLeft, '20px');
    assert.notEqual(window.getComputedStyle(action).flexGrow, '1');
    assert.equal(doc.cookie, '');
    dom.window.close();
});
