const assert = require('node:assert/strict');
const fs = require('node:fs');
const { test } = require('node:test');
const vm = require('node:vm');

const source = fs.readFileSync('src/Modules/Meta/Pixel.php', 'utf8');
const bootstrap = source.match(/<<<'JS'\n([\s\S]*?)\nJS;/)[1];

function harness({ granted = false, dnt = '0', existing = false, config = {}, response = null } = {}) {
    const handlers = {};
    const scripts = [];
    const requests = [];
    const window = {
        tagbridgeHasConsent: () => granted,
        addEventListener(name, fn) { handlers[name] = fn; },
    };
    if (existing) window.fbq = () => { throw new Error('Existing pixel must not be touched'); };
    const document = {
        readyState: 'complete',
        addEventListener(name, fn) { handlers[name] = fn; },
        createElement: () => ({}),
        head: { appendChild(node) { scripts.push(node); } },
    };
    vm.runInNewContext(bootstrap.replace('%s', JSON.stringify({ pixel: '123456789', respectDnt: true, ...config })), { window, document, navigator: { doNotTrack: dnt }, fetch: async (url,args) => { requests.push({url,args}); return { ok: true, json: async () => response }; } });
    return {
        scripts, window, requests,
        change(value) {
            granted = value;
            handlers.wp_listen_for_consent_change({ detail: { marketing: value ? 'allow' : 'deny' } });
        },
        commands() { return Array.from(window.fbq?.queue ?? [], args => Array.from(args)); },
    };
}

test('denied marketing consent makes no external request; grant and revoke are live', () => {
    const h = harness();
    assert.equal(h.scripts.length, 0);
    assert.equal(h.window.fbq, undefined);
    h.change(true);
    assert.equal(h.scripts.length, 1);
    assert.equal(h.scripts[0].src, 'https://connect.facebook.net/en_US/fbevents.js');
    assert.deepEqual(h.commands().filter(c => c[0] === 'trackSingle'), [['trackSingle', '123456789', 'PageView']]);
    h.change(false);
    assert.deepEqual(h.commands().at(-1), ['consent', 'revoke']);
    h.change(true);
    assert.deepEqual(h.commands().at(-1), ['consent', 'grant']);
    assert.equal(h.scripts.length, 1);
    assert.equal(h.commands().filter(c => c[0] === 'trackSingle').length, 1);
});
test('browser DNT blocks the script', () => {
    const h = harness({ granted: true, dnt: '1' });
    assert.equal(h.scripts.length, 0);
});
test('existing Pixel is not modified', () => {
    const h = harness({ granted: true, existing: true });
    assert.equal(h.scripts.length, 0);
    h.change(false);
    h.change(true);
    assert.equal(h.scripts.length, 0);
});

test('paired product views use only the server-issued event ID, once per page', async () => {
    const h = harness({ config: { product: 42, proof: 'synthetic-proof', endpoint: '/wp-admin/admin-ajax.php' }, response: { success: true, data: { pixel: '123456789', id: 'server-event-1', data: { content_ids: ['42'] } } } });
    assert.equal(h.requests.length, 0);
    h.change(true);
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(h.requests.length, 1);
    assert.match(h.requests[0].args.body, /product=42/);
    const view = h.commands().find(c => c[0] === 'trackSingle' && c[2] === 'ViewContent');
    assert.equal(view[4].eventID, 'server-event-1');
    h.change(false);
    h.change(true);
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(h.requests.length, 1);
});

test('paired response is ignored after marketing consent withdrawal', async () => {
    const h = harness({ granted: true, config: { product: 42, proof: 'synthetic-proof', endpoint: '/wp-admin/admin-ajax.php' }, response: { success: true, data: { pixel: '123456789', id: 'server-event-1', data: {} } } });
    h.change(false);
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(h.commands().filter(c => c[2] === 'ViewContent').length, 0);
});
