const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const { test } = require('node:test');
const vm = require('node:vm');

function harness({ api = true, granted = false, required = false } = {}) {
    // Execute the real PHP wrapper, substituting only the WordPress encoder and SDK boundary.
    const script = execFileSync('php', ['-r', `
        function wp_json_encode($value) { return json_encode($value); }
        require 'src/Core/Privacy/ConsentCategory.php';
        require 'src/Modules/Clarity/Frontend/Enqueue.php';
        $r = new ReflectionMethod(Tagbridge\\Modules\\Clarity\\Frontend\\Enqueue::class, '${required ? 'require_consent_js' : 'cookieless_consent_js'}');
        echo $r->invoke(new Tagbridge\\Modules\\Clarity\\Frontend\\Enqueue(), '', 'window.clarity("identify","php-granted-hash");window.clarity("set","user_role","customer");', '');
    `], { encoding: 'utf8' });
    const events = [], handlers = {}, state = { statistics: granted, marketing: false };
    const window = { clarity: (...args) => events.push(args) };
    if (api) window.tagbridgeHasConsent = cat => state[cat];
    const document = { readyState: 'loading', addEventListener: (name, handler) => { handlers[name] = handler; } };
    vm.runInNewContext(script, { window, document });
    return { events, handlers, change(cat, granted) { state[cat] = granted; handlers.wp_listen_for_consent_change({ detail: { [cat]: granted ? 'allow' : 'deny' } }); } };
}

test('cookieless Clarity starts with no stable identifier or personalized tags if browser consent is missing or denied', () => {
    for (const api of [false, true]) {
        const h = harness({ api });
        h.handlers.DOMContentLoaded();
        assert.equal(h.events.some(args => ['identify','set'].includes(args[0])), false);
    }
});

test('Clarity only identifies on grant, independently manages marketing, resets on revoke', () => {
    const h = harness();
    h.handlers.DOMContentLoaded();
    h.change('statistics', true);
    assert.equal(h.events.filter(args => args[0] === 'identify').length, 1);
    const granted = h.events.find(args => args[0] === 'consentv2' && args[1].analytics_Storage === 'granted');
    assert.equal(granted[1].ad_Storage,'denied');
    h.change('statistics', false);
    assert.equal(h.events.at(-1)[0], 'consentv2');
    assert.equal(h.events.at(-1)[1].analytics_Storage, 'denied');
    h.change('marketing', true);
    assert.equal(h.events.filter(args => args[0] === 'identify').length, 1);
    h.change('statistics', true);
    assert.equal(h.events.filter(args => args[0] === 'identify').length, 2);
});


test('Clarity Require withdraws both storage permissions and deduplicates unchanged consent commands', () => {
    const h = harness({required:true, granted:true});
    h.change('marketing',true);
    h.change('statistics',false);
    assert.equal(h.events.at(-1)[1].analytics_Storage,'denied');
    assert.equal(h.events.at(-1)[1].ad_Storage,'denied');
    const count = h.events.length;
    h.handlers.DOMContentLoaded();
    h.change('marketing',true);
    assert.equal(h.events.length,count);
});
