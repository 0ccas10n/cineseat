/** Kiểm polling trang thật bằng jsdom, đồng hồ và fetch được điều khiển; không chờ 3 giây thật. */
import fs from 'node:fs';
import {createRequire} from 'node:module';
import {fileURLToPath} from 'node:url';
const here = p => fileURLToPath(new URL(p, import.meta.url));
let checks=0, failures=0;
function check(name, actual, expected) { checks++; if(JSON.stringify(actual)!==JSON.stringify(expected)){failures++;console.log('FAIL '+name+' expected='+JSON.stringify(expected)+' actual='+JSON.stringify(actual));}else console.log('ok '+name); }
const flush=async()=>{for(let i=0;i<20;i++)await Promise.resolve();};
async function main(){
    const {JSDOM}=createRequire(import.meta.url)('jsdom');
    let html=fs.readFileSync(here('../../resources/views/payments/return.blade.php'),'utf8').match(/@section\('content'\)([\s\S]*?)@endsection/)[1];
    const values={"$status['booking']['code']":'b'.repeat(48),'$provider':'fake','$message':'Đang tải…'};
    html=html.replace(/\{\{ (.+?) \}\}/g,(_,key)=>{if(!(key in values))throw Error('Unknown view variable '+key);return values[key];});
    if(/\{\{|\{!!|@\w/.test(html))throw Error('Blade control flow remains in return view');
    const path=process.env.PAYMENT_STATUS_JS||here('../../public/assets/js/payment-status.js');
    const source=fs.existsSync(path)?fs.readFileSync(path,'utf8'):'';
    async function boot(){
        const dom=new JSDOM(html,{url:'http://localhost/payments/return',runScripts:'outside-only'}),w=dom.window;
        let now=Date.parse('2030-01-01T00:00:00Z'), seq=0; const timers=new Map(),requests=[];
        w.Date.now=()=>now;
        w.setTimeout=(fn,delay)=>{const id=++seq;timers.set(id,{fn,delay});return id;};
        w.clearTimeout=id=>timers.delete(id);
        w.fetch=(url,init)=>new Promise((resolve,reject)=>requests.push({url,init,resolve,reject}));
        w.eval(source); await flush();
        const $=id=>w.document.getElementById(id);
        async function respond(status=200, overrides={}, index=requests.length-1){
            const payload={ok:true,server_now:'2030-01-01T00:00:00.000000Z',booking:{code:'b'.repeat(48),status:'pending_payment',expires_at:'2030-01-01T00:10:00.000000Z'},payment:{status:'pending'},requires_review:false,...overrides};
            requests[index]?.resolve({status,ok:status>=200&&status<300,json:async()=>payload}); await flush();
        }
        async function tick(delay){const timer=[...timers].find(([,v])=>v.delay===delay);if(timer){timers.delete(timer[0]);now+=delay;timer[1].fn();await flush();}return !!timer;}
        return {w,$,requests,timers,respond,tick,close:()=>w.close()};
    }
    {
        const t=await boot();check('initial read',t.requests.length,1);
        check('GET only no provider call',t.requests[0]?.url,'/api/bookings/payment-status?code='+'b'.repeat(48));
        check('no timer while fetch pending',t.timers.size,0);t.$('payment-retry').click();await flush();check('pending retry never overlaps',t.requests.length,1);
        await t.respond();check('pollsEvery3000msWithoutOverlappingFetches timer', [...t.timers.values()].some(t=>t.delay===3000),true);
        check('countdown uses server offset',t.$('payment-countdown').textContent.includes('10:00'),true);
        await t.tick(3000);check('poll exactly after settled',t.requests.length,2);check('no overlap during second fetch',t.timers.size,0);
        await t.respond(200,{booking:{status:'confirmed'}});check('confirmedStopsPolling',t.timers.size,0);check('confirmed text',t.$('payment-state').textContent,'Đặt vé thành công');
        t.$('payment-retry').click();await flush();await t.tick(3000);check('slowOrOutOfOrderResponseCannotOverwriteTerminalState',t.requests.length,2);t.close();
    }
    for(const status of ['expired','cancelled']){
        const t=await boot();await t.respond(200,{booking:{status},requires_review:true});
        check('expiredOrCancelledStopsPollingAndShowsReviewWhenPresent '+status,t.timers.size===0&&!t.$('payment-review').hidden,true);t.close();
    }
    {
        const t=await boot();await t.respond(200,{requires_review:true,payment:{status:'unknown'}});
        check('unknownOutcomeShowsReviewNotPaid',!t.$('payment-review').hidden&&t.$('payment-state').textContent!=='Đặt vé thành công'&&t.timers.size===0,true);t.close();
    }
    {
        const t=await boot();await t.respond();const last=t.$('payment-state').textContent;await t.tick(3000);await t.respond(503,{ok:false});
        check('pollFailureShowsRetryWithoutSuccess',t.$('payment-state').textContent===last&&!t.$('payment-retry').hidden&&t.timers.size===0,true);
        t.$('payment-retry').click();await flush();check('manual retry reads again',t.requests.length,3);
        t.requests.at(-1)?.reject(new TypeError('offline'));await flush();check('network keeps retry',t.$('payment-retry').hidden,false);t.close();
    }
    {
        const t=await boot();await t.respond(401,{ok:false});check('session401StopsPollingAndRequestsReauthentication',t.timers.size===0&&t.$('payment-state').textContent.includes('hết phiên'),true);
        t.$('payment-retry').click();await flush();check('401 no new session or read',t.requests.length,1);t.close();
    }
    {
        const t=await boot();t.w.dispatchEvent(new t.w.Event('pagehide'));
        check('destroyOrPageHideCancelsTimerAndFetch',t.requests[0]?.init?.signal?.aborted===true&&t.timers.size===0,true);
        await t.respond(200,{booking:{status:'confirmed'}});check('late response after pagehide ignored',t.$('payment-state').textContent,'Đang tải…');t.close();
        const idle=await boot();await idle.respond();idle.w.dispatchEvent(new idle.w.Event('pagehide'));check('pagehide clears scheduled timer',idle.timers.size,0);idle.close();
    }
    {
        const t=await boot();await t.respond(200,{booking:{status:'pending_payment',expires_at:'2029-12-31T23:59:59Z'}});
        await t.tick(3000);check('deadline reads DB again without POST',t.requests.length===2&&t.requests.every(r=>(r.init.method||'GET')==='GET'),true);t.close();
    }
    {
        const t=await boot();await t.respond(200,{payment:{status:'unknown'},requires_review:false});
        check('unknownWithoutReviewFlagShowsReconcilingAndKeepsPolling', !t.$('payment-review').hidden && t.$('payment-state').textContent==='Chưa xác định được kết quả thanh toán, hệ thống đang đối soát' && [...t.timers.values()].some(v=>v.delay===3000),true);
        await t.tick(3000);await t.respond(200,{booking:{status:'confirmed'},payment:{status:'unknown'}});
        check('confirmed takes priority over unknown',t.$('payment-state').textContent,'Đặt vé thành công');t.close();
    }
    for(const status of ['failed','expired']){
        const t = await boot();
        await t.respond();
        check('pending shows countdown before ' + status, t.$('payment-countdown').textContent, 'Còn 10:00');
        await t.tick(3000);
        check('poll reads the next status ' + status, t.requests.length, 2);
        await t.respond(200, {payment: {status}});
        const polledAgain = await t.tick(3000);
        check('failedAttemptStopsPollingAndAsksToRetry ' + status,
            t.$('payment-state').textContent === 'Thanh toán không thành công. Quay lại trang đặt vé để thử lại nếu đơn còn hạn.'
            && t.$('payment-countdown').textContent === '' && t.timers.size === 0 && !polledAgain && t.requests.length === 2, true);
        t.close();
        const review=await boot();await review.respond(200,{payment:{status},requires_review:true});
        check('review takes priority over failed '+status,review.$('payment-state').textContent,'Thanh toán cần đối soát');review.close();
    }
    {
        const t=await boot();await t.respond(200,{payment:null});
        check('null payment remains pending',t.$('payment-state').textContent,'Đang chờ kết quả thanh toán');t.close();
    }
    console.log(`${checks-failures}/${checks} checks passed`);process.exit(failures?1:0);
}
main().catch(e=>{console.error('SETUP ERROR',e);process.exit(2);});
