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
    for(const method of ['init','identify','set_config','startSessionRecording','stopSessionRecording','reset','opt_in_capturing','opt_out_capturing']) posthog[method]=(...args)=>calls.push([method,...args]);
    const window={posthog,tagbridgeHasConsent:()=>consent};
    const document={readyState:'loading',addEventListener:(name,fn)=>{handlers[name]=fn;}};
    vm.runInNewContext(script,{window,document,posthog});
    assert.deepEqual(calls.find(c=>c[0]==='identify'),['identify','previous-user']);
    consent=false; handlers.wp_listen_for_consent_change({detail:{statistics:'deny'}});
    const stop=calls.findIndex(c=>c[0]==='stopSessionRecording');
    const memory=calls.findIndex(c=>c[0]==='set_config'&&c[1].persistence==='memory');
    const reset=calls.findIndex(c=>c[0]==='reset'&&c[1]===true);
    assert.ok(stop>=0&&memory>stop&&reset>memory);
    assert.equal(calls.slice(reset).some(c=>c[0]==='identify'),false);
    assert.equal(calls.some(c=>c[0]==='opt_out_capturing'),false);
    consent=true; handlers.wp_listen_for_consent_change({detail:{statistics:'allow'}});
    assert.equal(calls.filter(c=>c[0]==='identify').length,2);
    assert.equal(calls.some(c=>c[0]==='opt_out_capturing'),false);
});

test('PostHog Require clears identity and recording on withdrawal, and restores only after verified consent', () => {
    const script = execFileSync('php',['-r',`
        function wp_json_encode($v){return json_encode($v);}
        require 'src/Core/Privacy/ConsentCategory.php';
        require 'src/Modules/PostHog/Frontend/Enqueue.php';
        $r=new ReflectionMethod(Tagbridge\\Modules\\PostHog\\Frontend\\Enqueue::class,'consent_wait_stub');
        echo $r->invoke(new Tagbridge\\Modules\\PostHog\\Frontend\\Enqueue(),'window.posthog.init("test",{});',false,'window.posthog.identify("user");','localStorage+cookie',true);
    `],{encoding:'utf8'});
    const calls=[], handlers={}; let consent=false;
    const posthog={};
    for(const method of ['init','identify','set_config','startSessionRecording','stopSessionRecording','reset','opt_in_capturing','opt_out_capturing']) posthog[method]=(...args)=>calls.push([method,...args]);
    const window={posthog,tagbridgeHasConsent:()=>consent};
    const document={readyState:'loading',addEventListener:(name,fn)=>{handlers[name]=fn;}};
    vm.runInNewContext(script,{window,document,posthog,navigator:{}});
    assert.equal(calls.length,0);
    consent=true; handlers.wp_listen_for_consent_change({detail:{statistics:'allow'}});
    assert.equal(calls.filter(c=>c[0]==='init').length,1);
    assert.equal(calls.filter(c=>c[0]==='identify').length,1);
    consent=false; handlers.wp_listen_for_consent_change({detail:{statistics:'deny'}});
    const stop=calls.findIndex(c=>c[0]==='stopSessionRecording');
    const memory=calls.findIndex(c=>c[0]==='set_config'&&c[1].persistence==='memory');
    const reset=calls.findIndex(c=>c[0]==='reset'&&c[1]===true);
    const out=calls.findIndex(c=>c[0]==='opt_out_capturing');
    assert.ok(stop>=0&&memory>stop&&reset>memory&&out>reset);
    consent=true; handlers.wp_listen_for_consent_change({detail:{statistics:'allow'}});
    assert.equal(calls.filter(c=>c[0]==='init').length,1);
    assert.equal(calls.filter(c=>c[0]==='identify').length,2);
    assert.ok(calls.findLastIndex(c=>c[0]==='opt_in_capturing')>out);
});

test('PostHog Require first grant runs init, logout reset, opt_in_capturing, pageview, then identify', () => {
    const script = execFileSync('php',['-r',`
        function wp_json_encode($v){return json_encode($v);}
        function is_ssl(){return false;}
        require 'src/Core/Privacy/ConsentCategory.php';
        require 'src/Modules/PostHog/Frontend/Enqueue.php';
        $enqueue=new Tagbridge\\Modules\\PostHog\\Frontend\\Enqueue();
        $reset=(new ReflectionMethod($enqueue,'reset_call'))->invoke($enqueue);
        $stub=new ReflectionMethod($enqueue,'consent_wait_stub');
        echo $stub->invoke($enqueue,'posthog.init("test",{"capture_pageview":false});',false,'posthog.identify("user");','localStorage+cookie',true,'posthog.capture("$pageview");',$reset);
    `],{encoding:'utf8'});
    function run(cookie){
        const calls=[], handlers={}; let consent=false;
        const posthog={};
        for(const method of ['init','identify','capture','set_config','startSessionRecording','stopSessionRecording','reset','opt_in_capturing','opt_out_capturing']) posthog[method]=(...args)=>calls.push([method,...args]);
        const window={posthog,tagbridgeHasConsent:()=>consent};
        const document={cookie,readyState:'loading',addEventListener:(name,fn)=>{handlers[name]=fn;}};
        vm.runInNewContext(script,{window,document,posthog,navigator:{}});
        assert.equal(calls.length,0);
        consent=true; handlers.wp_listen_for_consent_change({detail:{statistics:'allow'}});
        return {calls,document};
    }
    const withReset=run('tagbridge_reset=1');
    const init=withReset.calls.findIndex(c=>c[0]==='init');
    const reset=withReset.calls.findIndex(c=>c[0]==='reset');
    const optIn=withReset.calls.findIndex(c=>c[0]==='opt_in_capturing');
    const pageview=withReset.calls.findIndex(c=>c[0]==='capture'&&c[1]==='$pageview');
    const identify=withReset.calls.findIndex(c=>c[0]==='identify'&&c[1]==='user');
    assert.ok(init>=0&&reset>init&&optIn>reset&&pageview>optIn&&identify>pageview);
    assert.match(withReset.document.cookie,/^tagbridge_reset=;/);

    const withoutReset=run('');
    const init2=withoutReset.calls.findIndex(c=>c[0]==='init');
    const optIn2=withoutReset.calls.findIndex(c=>c[0]==='opt_in_capturing');
    const pageview2=withoutReset.calls.findIndex(c=>c[0]==='capture'&&c[1]==='$pageview');
    const identify2=withoutReset.calls.findIndex(c=>c[0]==='identify'&&c[1]==='user');
    assert.equal(withoutReset.calls.some(c=>c[0]==='reset'),false);
    assert.ok(init2>=0&&optIn2>init2&&pageview2>optIn2&&identify2>pageview2);
});
