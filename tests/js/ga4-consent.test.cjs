const assert = require('node:assert/strict');
const fs = require('node:fs');
const { test } = require('node:test');
const vm = require('node:vm');

function harness(mode, { granted = false, api = true, cookie = '', gpc = false, userId } = {}) {
    const bootstrap = fs.readFileSync('src/Modules/GA4/Frontend/Enqueue.php', 'utf8').match(/<<<'JS'\n([\s\S]*?)\nJS;/)[1];
    const handlers = {}, scripts = [], window = {};
    window.wp_has_consent = () => true;
    const permissions = { statistics: granted, marketing: false };
    if (api) window.tagbridgeHasConsent = category => permissions[category];
    const document = {
        cookie, readyState: 'loading',
        addEventListener(name, fn) { handlers[name] = fn; },
        createElement: () => ({}),
        head: { appendChild(node) { scripts.push(node); } },
    };
    vm.runInNewContext(bootstrap.replace('%s', JSON.stringify({
        src: 'https://www.googletagmanager.com/gtag/js?id=G-TEST', id: 'G-TEST',
        config: { send_page_view: true, ...(userId ? {user_id: userId} : {}) }, mode, respectDnt: true, statsCat: 'statistics', mktCat: 'marketing',
    })), { window, document, navigator: { globalPrivacyControl: gpc } });
    return { handlers, scripts, window, change(category, val) { permissions[category] = val === "allow"; handlers.wp_listen_for_consent_change({detail:{[category]:val}}); } };
}

test('GA4 Require does not request Google until statistics consent', () => {
    const missing = harness('require', { api:false, cookie:'wp_consent_statistics=allow' });
    missing.handlers.DOMContentLoaded();
    missing.change('statistics','allow');
    assert.equal(missing.scripts.length, 0);
    const h = harness('require');
    h.handlers.DOMContentLoaded();
    assert.equal(h.scripts.length, 0);
    h.change('marketing','allow');
    assert.equal(h.scripts.length, 0);
    h.change('statistics','allow');
    assert.equal(h.scripts.length, 1);
    h.change('statistics','deny');
    assert.equal(h.window.dataLayer.at(-1)[2].analytics_storage,'denied');
    h.change('statistics','allow');
    assert.equal(h.scripts.length, 1);
});
test('GA4 recognizes consent provider after DOM readiness; cookieless explicitly starts denied', () => {
    const h = harness('require', {granted:true});
    assert.equal(h.scripts.length, 0);
    h.handlers.DOMContentLoaded();
    assert.equal(h.scripts.length,1);
    const advanced = harness('cookieless_until_consent', {api:false});
    advanced.handlers.DOMContentLoaded();
    assert.equal(advanced.scripts.length,1);
    assert.equal(advanced.window.dataLayer[0][2].analytics_storage,'denied');
    assert.equal(harness('off').scripts.length,1);
    assert.equal(harness('off',{gpc:true}).scripts.length,0);
});


test('GA4 cookieless tracking never starts with an identifier before browser grant', () => {
    for (const api of [false, true]) {
        const h = harness('cookieless_until_consent', {api, userId:'php-granted-hash'});
        h.handlers.DOMContentLoaded();
        const config = h.window.dataLayer.find(args => args[0] === 'config');
        assert.ok(config);
        assert.equal(config[2].user_id, undefined);
        h.handlers.DOMContentLoaded();
        assert.equal(h.window.dataLayer.some(args => args[0] === 'set' && args[1] === 'user_id' && args[2] === 'php-granted-hash'), false);
    }
});

test('GA4 only attaches stable identity after grant and clears it on revoke', () => {
    const h = harness('cookieless_until_consent', {userId:'php-granted-hash'});
    h.handlers.DOMContentLoaded();
    h.change('statistics','allow');
    assert.ok(h.window.dataLayer.some(args => args[0] === 'set' && args[1] === 'user_id' && args[2] === 'php-granted-hash'));
    h.change('statistics','deny');
    assert.ok(h.window.dataLayer.some(args => args[0] === 'set' && args[1] === 'user_id' && args[2] === null));
});

test('GA4 returning consented visitor queues consent and identity before initial page view', () => {
    const h = harness('cookieless_until_consent', {granted:true, userId:'returning-user'});
    h.handlers.DOMContentLoaded();
    const q = h.window.dataLayer;
    const config = q.findIndex(a => a[0] === 'config');
    const granted = q.findIndex(a => a[0] === 'consent' && a[1] === 'update' && a[2].analytics_storage === 'granted');
    const identity = q.findIndex(a => a[0] === 'set' && a[1] === 'user_id' && a[2] === 'returning-user');
    assert.ok(granted >= 0 && granted < identity && identity < config);
    assert.equal(h.scripts.length, 1);
});

test('a consent API loaded after wp_head resolves before configuration and identical signals are ignored', () => {
    const h = harness('cookieless_until_consent', {api:false, userId:'returning'});
    assert.equal(h.scripts.length,0);
    h.window.tagbridgeHasConsent = category => category === 'statistics';
    h.handlers.DOMContentLoaded();
    h.handlers.wp_listen_for_consent_change();
    const q=h.window.dataLayer;
    assert.equal(q.filter(a=>a[0]==='consent' && a[1]==='update').length,1);
    assert.equal(q.filter(a=>a[0]==='config').length,1);
    assert.ok(q.findIndex(a=>a[0]==='set' && a[2]==='returning')>=0);
    assert.equal(q.at(-1)[0],'config');
});

test('GA4 deduplicates unchanged consent updates before start in require mode', () => {
    const h = harness('require');
    const updates = () => h.window.dataLayer.filter(a => a[0] === 'consent' && a[1] === 'update');
    h.handlers.DOMContentLoaded();
    h.handlers.wp_listen_for_consent_change();
    assert.equal(updates().length, 0);
    assert.equal(h.scripts.length, 0);
    h.change('marketing', 'allow');
    assert.equal(updates().length, 1);
    assert.equal(h.scripts.length, 0);
    h.change('marketing', 'allow');
    assert.equal(updates().length, 1);
    assert.equal(h.scripts.length, 0);
    h.change('statistics', 'allow');
    assert.equal(updates().length, 2);
    assert.equal(h.scripts.length, 1);
});
