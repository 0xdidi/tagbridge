const assert = require('node:assert/strict');
const fs = require('node:fs');
const { test } = require('node:test');
const vm = require('node:vm');

function harness(module, config, { granted = false, dnt = '0', response = null, request } = {}) {
    const bootstrap = fs.readFileSync('src/Modules/' + module + '/Frontend.php', 'utf8').match(/<<<'JS'\n([\s\S]*?)\nJS;/)[1];
    const handlers = {}, scripts = [], storage = new Map();
    let requests = 0;
    const window = {
        tagbridgeHasConsent: () => granted,
        location: { origin: 'https://site.test', pathname: '/product/example', search: '?secret=123' },
        localStorage: { getItem: k => storage.get(k) ?? null, setItem: (k, v) => storage.set(k, v), removeItem: k => storage.delete(k) },
        addEventListener(name, fn) { handlers[name] = fn; },
        setInterval() {},
    };
    const document = {
        readyState: 'complete', visibilityState: 'visible',
        addEventListener(name, fn) { handlers[name] = fn; },
        createElement: () => ({}),
        head: { appendChild(node) { scripts.push(node); } },
    };
    const fetch = async () => { requests++; if (request) return request(); return { ok: true, json: async () => ({ success: true, data: response }) }; };
    vm.runInNewContext(bootstrap.replace('%s', JSON.stringify(config)), { window, document, navigator: { doNotTrack: dnt }, fetch });
    return { handlers, document, window, scripts, storage, requests: () => requests, change(category, value) {
        granted = value;
        handlers.wp_listen_for_consent_change({ detail: { [category]: value ? 'allow' : 'deny' } });
    } };
}

const plausibleConfig = { script: 'https://plausible.io/js/pa-test.js', endpoint: '', pageview: true, product: true, requireConsent: true, respectDnt: true };
test('Plausible waits for consent, sends one pageview and goal, and strips query and referrer', () => {
    const h = harness('Plausible', plausibleConfig);
    assert.equal(h.scripts.length, 0);
    h.change('statistics', true);
    assert.equal(h.scripts.length, 1);
    assert.deepEqual(Array.from(h.window.plausible.q, a => a[0]), ['pageview', 'Product Viewed']);
    const transform = h.window.plausible.o.transformRequest;
    const result = transform({ u: 'https://site.test/product/example?secret=1', r: 'https://other.test/' });
    assert.equal(result.u, 'https://site.test/product/example');
    assert.equal(result.r, undefined);
    h.change('statistics', false);
    assert.equal(transform({}), null);
    h.change('statistics', true);
    assert.equal(h.window.plausible.q.length, 2);
    assert.equal(h.scripts.length, 1);
    assert.equal(harness('Plausible', plausibleConfig, { granted: true, dnt: '1' }).scripts.length, 0);
});

const intercomConfig = { appId: 'abcd1234', endpoint: '/wp-admin/admin-ajax.php', consent: true, dnt: true };
const settle = () => new Promise(resolve => setImmediate(resolve));
test('Intercom waits for functional consent and a signed identity; withdrawal shuts down', async () => {
    const h = harness('Intercom', intercomConfig, { response: { app_id: 'abcd1234', user_id: 'wp_synthetic', intercom_user_jwt: 'signed-test-token' } });
    assert.equal(h.requests(), 0);
    assert.equal(h.scripts.length, 0);
    h.change('functional', true);
    await settle();
    assert.equal(h.requests(), 1);
    assert.equal(h.scripts.length, 1);
    h.scripts[0].onload();
    const commands = Array.from(h.window.Intercom.q, a => a[0]);
    assert.deepEqual(commands, ['shutdown', 'boot']);
    h.change('functional', false);
    assert.equal(h.window.Intercom.q.at(-1)[0], 'shutdown');
    assert.equal(h.storage.size, 0);
});
test('Intercom denied session does not keep fetching or load the SDK', async () => {
    const h = harness('Intercom', intercomConfig, { granted: true });
    await settle();
    await settle();
    assert.equal(h.requests(), 1);
    assert.equal(h.scripts.length, 0);
});

const signed = user_id => ({ app_id: intercomConfig.appId, user_id, intercom_user_jwt: 'signed-' + user_id });
function messenger() {
    const replies = [];
    const request = () => new Promise(resolve => replies.push(data =>
        resolve({ ok: true, json: async () => ({ success: !!data, data }) })));
    const h = harness('Intercom', intercomConfig, { granted: true, request });
    return { ...h, replies, visible(value) {
        h.document.visibilityState = value ? 'visible' : 'hidden';
        h.handlers.visibilitychange();
    } };
}

test('Intercom ignores pre-logout responses even when restored before they arrive', async () => {
    const h = messenger();
    h.visible(false);
    h.visible(true);
    h.replies[0](signed('A'));
    await settle();
    assert.equal(h.scripts.length, 0);
    h.replies[1](null);
    await settle();
    assert.equal(h.scripts.length, 0);
});

test('Intercom shuts down on pagehide and boots only the freshly validated account', async () => {
    const h = messenger();
    h.replies[0](signed('A'));
    await settle();
    h.scripts[0].onload();
    assert.equal(h.window.Intercom.q.at(-1)[1].user_id, 'A');
    h.handlers.pagehide({ persisted: true });
    assert.equal(h.window.Intercom.q.at(-1)[0], 'shutdown');
    h.handlers.pageshow({ persisted: true });
    assert.equal(h.storage.size, 0);
    h.replies[1](signed('B'));
    await settle();
    assert.equal(h.window.Intercom.q.at(-1)[1].user_id, 'B');
});

test('Intercom discards a pending SDK boot and ignores stale request cleanup', async () => {
    const h = messenger();
    h.replies[0](signed('A'));
    await settle();
    h.visible(false);
    h.visible(true);
    h.scripts[0].onload();
    assert.equal(h.window.Intercom.q.length, 0);
    h.visible(false);
    h.visible(true);
    h.replies[1](signed('A'));
    await settle();
    assert.equal(h.window.Intercom.q.length, 0);
    h.replies[2](signed('B'));
    await settle();
    assert.equal(h.window.Intercom.q.at(-1)[1].user_id, 'B');
});

test('Intercom SDK completion during restoration leaves the fresh request valid', async () => {
    const h = messenger();
    h.replies[0](signed('A'));
    await settle();
    h.visible(false);
    h.visible(true);
    h.scripts[0].onload();
    h.replies[1](signed('B'));
    await settle();
    assert.deepEqual(Array.from(h.window.Intercom.q, args => args[0]), ['shutdown', 'boot']);
    assert.equal(h.window.Intercom.q.at(-1)[1].user_id, 'B');
});
