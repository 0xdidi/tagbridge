const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const { test } = require('node:test');
const vm = require('node:vm');

test('PostHog consent withdrawal clears identified state and device before anonymous tracking continues', () => {
    const script = execFileSync('php',['-r',`
        function wp_json_encode($value) { return json_encode($value); }
        require 'src/Core/Privacy/ConsentCategory.php';
        require 'src/Modules/PostHog/Frontend/Enqueue.php';
        $r = new ReflectionMethod(Tagbridge\\Modules\\PostHog\\Frontend\\Enqueue::class, 'cookieless_consent_init_call');
        echo $r->invoke(new Tagbridge\\Modules\\PostHog\\Frontend\\Enqueue(), 'php-test', array('persistence'=>'memory'), true, false, 'posthog.identify("previous-user");');
    `],{encoding:'utf8'});
    const calls=[], handlers={}; let consent=true;
    const posthog={};
    for(const method of ['init','identify','set_config','startSessionRecording','stopSessionRecording','reset','opt_in_capturing']) posthog[method]=(...args)=>calls.push([method,...args]);
    const window={posthog,tagbridgeHasConsent:()=>consent};
    const document={readyState:'loading',addEventListener:(name,fn)=>{handlers[name]=fn;}};
    vm.runInNewContext(script,{window,document,posthog});
    assert.deepEqual(calls.find(c=>c[0]==='identify'),['identify','previous-user']);
    consent=false; handlers.wp_listen_for_consent_change({detail:{statistics:'deny'}});
    const reset=calls.findIndex(c=>c[0]==='reset'&&c[1]===true);
    const memory=calls.findIndex(c=>c[0]==='set_config'&&c[1].persistence==='memory');
    assert.ok(memory>=0&&reset>memory);
    assert.equal(calls.slice(reset).some(c=>c[0]==='identify'),false);
    consent=true; handlers.wp_listen_for_consent_change({detail:{statistics:'allow'}});
    assert.equal(calls.filter(c=>c[0]==='identify').length,2);
});
