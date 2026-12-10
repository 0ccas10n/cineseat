/** Kiểm polling trang thật bằng jsdom, đồng hồ và fetch được điều khiển; không chờ 3 giây thật. */
import fs from 'node:fs';
import {createRequire} from 'node:module';
import {fileURLToPath} from 'node:url';
import {inlineTranslations} from './support/blade-translations.mjs';
const here = p => fileURLToPath(new URL(p, import.meta.url));
let checks=0, failures=0;
function check(name, actual, expected) { checks++; if(JSON.stringify(actual)!==JSON.stringify(expected)){failures++;console.log('FAIL '+name+' expected='+JSON.stringify(expected)+' actual='+JSON.stringify(actual));}else console.log('ok '+name); }
const flush=async()=>{for(let i=0;i<20;i++)await Promise.resolve();};
async function main(){
    const {JSDOM,VirtualConsole}=createRequire(import.meta.url)('jsdom');
    const view=inlineTranslations(fs.readFileSync(here('../../resources/views/payments/return.blade.php'),'utf8').match(/@section\('content'\)([\s\S]*?)@endsection/)[1]);
    const escape=v=>v.replace(/&/g,'&amp;').replace(/"/g,'&quot;').replace(/</g,'&lt;').replace(/>/g,'&gt;');
    const render=(transfer,signedIn='',csrf='tok123')=>{
        const values={"$status['booking']['code']":'b'.repeat(48),'$provider':'fake','$message':'Đang tải…','$transfer':escape(transfer),'$signed_in':signedIn,'$showtime_id':'7','$csrf_token':csrf};
        const out=view.replace(/\{\{ (.+?) \}\}/g,(_,key)=>{if(!(key in values))throw Error('Unknown view variable '+key);return values[key];});
        if(/\{\{|\{!!|@\w/.test(out))throw Error('Blade control flow remains in return view');
        return out;
    };
    let html=render('');
    const path=process.env.PAYMENT_STATUS_JS||here('../../public/assets/js/payment-status.js');
    const source=fs.existsSync(path)?fs.readFileSync(path,'utf8'):'';
    async function boot(transfer='',signedIn='',csrf='tok123'){
        // jsdom không điều hướng thật: đếm lỗi "Not implemented: navigation" để biết trang có chuyển đi hay không.
        const navs=[],virtualConsole=new VirtualConsole();virtualConsole.on('jsdomError',e=>{if(/navigation/.test(e.message))navs.push(e.message);});
        const dom=new JSDOM(render(transfer,signedIn,csrf),{url:'http://localhost/payments/return',runScripts:'outside-only',virtualConsole}),w=dom.window;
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
        return {w,$,requests,timers,navs,respond,tick,close:()=>w.close()};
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
    {
        const t=await boot();await t.respond();
        check('no transfer data keeps QR panel hidden',t.$('payment-transfer').hidden,true);t.close();
    }
    {
        const qr='data:image/svg+xml;base64,PHN2Zy8+';
        const data={checkout_url:'https://pay.payos.vn/web/abc123',qr,bank:'MB Bank',account_name:'<img src=x onerror=alert(1)>',
            account_number:'VQRQ0001',amount:'180.000 đồng',description:'VE0644645'};
        const t=await boot(JSON.stringify(data));
        check('QR panel waits for first status read',t.$('payment-transfer').hidden,true);
        await t.respond();
        check('pendingPayosShowsOwnQr',!t.$('payment-transfer').hidden&&t.$('payment-transfer-qr').getAttribute('src')===qr,true);
        check('transfer fields filled as text',[t.$('payment-transfer-bank').textContent,t.$('payment-transfer-account').textContent,
            t.$('payment-transfer-amount').textContent,t.$('payment-transfer-description').textContent],['MB Bank','VQRQ0001','180.000 đồng','VE0644645']);
        check('account name never parsed as HTML',[t.$('payment-transfer-name').textContent,t.$('payment-transfer-name').children.length],[data.account_name,0]);
        check('fallback link to payOS page',t.$('payment-transfer-link').getAttribute('href'),data.checkout_url);
        await t.tick(3000);await t.respond(200,{booking:{status:'confirmed'},payment:{status:'captured'}});
        check('confirmedHidesQr',t.$('payment-transfer').hidden,true);t.close();
        const failed=await boot(JSON.stringify(data));await failed.respond(200,{payment:{status:'failed'}});
        check('failedAttemptHidesQr',failed.$('payment-transfer').hidden,true);failed.close();
        const review=await boot(JSON.stringify(data));await review.respond(200,{requires_review:true});
        check('reviewHidesQr',review.$('payment-transfer').hidden,true);review.close();
    }
    {
        const t=await boot(JSON.stringify({checkout_url:'https://pay.payos.vn/web/abc123'}));await t.respond();
        check('oldAttemptWithoutQrShowsOnlyLink',!t.$('payment-transfer').hidden&&t.$('payment-transfer-body').classList.contains('d-none')&&t.$('payment-transfer-hint').hidden,true);t.close();
        const bad=await boot(JSON.stringify({checkout_url:'javascript:alert(1)',qr:'data:image/svg+xml;base64,PHN2Zy8+'}));await bad.respond();
        check('nonHttpsLinkRejected',[bad.$('payment-transfer').hidden,bad.$('payment-transfer-link').getAttribute('href')],[true,null]);bad.close();
    }
    {
        const t=await boot();
        check('cancel button hidden before first read',t.$('payment-cancel').hidden,true);
        await t.respond();
        check('cancel button shown while pending',[t.$('payment-cancel').hidden,t.$('payment-cancel-confirm').hidden],[false,true]);
        t.$('payment-cancel').click();
        check('cancel asks for confirmation first',[t.$('payment-cancel-confirm').hidden,t.$('payment-cancel').getAttribute('aria-expanded'),t.requests.length],[false,'true',1]);
        t.$('payment-cancel-no').click();
        check('keep order closes confirmation without POST',[t.$('payment-cancel-confirm').hidden,t.requests.length],[true,1]);
        t.$('payment-cancel').click();t.$('payment-cancel-yes').click();await flush();
        const post=t.requests.at(-1);
        check('cancel posts code with CSRF header to the cancel API',[post.url,post.init.method,post.init.headers['X-CSRF-Token'],post.init.body],['/api/bookings/cancel','POST','tok123','code='+'b'.repeat(48)]);
        await t.respond(200,{ok:true,outcome:'cancelled'});
        check('cancelled stops polling hides QR and leaves for seat page',[t.timers.size,t.$('payment-cancel').hidden,t.$('payment-transfer').hidden,t.navs.length,t.$('payment-state').textContent],[0,true,true,1,'Đã hủy đặt vé. Đang quay lại trang chọn ghế…']);t.close();
    }
    for(const [name,body] of [['unknown payment',{payment:{status:'unknown'}}],['review',{requires_review:true}],['confirmed',{booking:{status:'confirmed'}}],['expired',{booking:{status:'expired'}}]]){
        const t=await boot();await t.respond(200,body);
        check('cancel hidden for '+name,t.$('payment-cancel').hidden,true);t.close();
    }
    {
        const t=await boot('','','');await t.respond();
        check('cancel hidden without CSRF token',t.$('payment-cancel').hidden,true);t.close();
    }
    {
        const t=await boot();await t.respond(200,{payment:{status:'failed'}});
        check('cancel still offered after failed attempt',t.$('payment-cancel').hidden,false);t.close();
    }
    {
        const t=await boot();await t.respond();t.$('payment-cancel').click();t.$('payment-cancel-yes').click();await flush();
        await t.respond(409,{ok:false,error:'booking_not_cancellable'});
        check('not cancellable re-reads status instead of leaving',[t.requests.length,t.navs.length],[3,0]);
        await t.respond(200,{booking:{status:'confirmed'}});
        check('re-read shows paid order',[t.$('payment-state').textContent,t.$('payment-cancel').hidden],['Đặt vé thành công',true]);t.close();
    }
    {
        const t=await boot();await t.respond();t.$('payment-cancel').click();t.$('payment-cancel-yes').click();await flush();
        await t.respond(403,{ok:false,error:'csrf_invalid'});
        check('403 asks to reload and does not leave',[t.$('payment-error').textContent,t.navs.length],['Phiên làm việc đã hết hạn nên chưa hủy được đơn. Hãy tải lại trang.',0]);t.close();
        const busy=await boot();await busy.respond();busy.$('payment-cancel').click();busy.$('payment-cancel-yes').click();await flush();
        await busy.respond(503,{ok:false,error:'unavailable'});
        check('busy server shows retry text and keeps button',[busy.$('payment-error').textContent,busy.$('payment-cancel').hidden,busy.navs.length],['Chưa hủy được đơn. Vui lòng thử lại.',false,0]);busy.close();
    }
    {
        const t=await boot();
        check('countdown box hidden before first read',t.$('payment-countdown').hidden,true);
        await t.respond();check('countdown box shown while pending',t.$('payment-countdown').hidden,false);
        await t.tick(3000);await t.respond(200,{booking:{status:'confirmed'}});
        check('confirmedHidesEmptyCountdownBox',t.$('payment-countdown').hidden,true);
        check('confirmed moves to ticket step',[t.$('payment-step-pay').hasAttribute('data-step-done'),t.$('payment-step-pay').hasAttribute('aria-current'),t.$('payment-step-ticket').getAttribute('aria-current')],[true,false,'step']);
        check('guest told ticket is emailed',[t.$('payment-ticket-note').hidden,t.$('payment-ticket-link').hidden,t.$('payment-login').hidden],[false,true,false]);t.close();
        const member=await boot('','1');
        check('signed in hides login link',member.$('payment-login').hidden,true);
        await member.respond(200,{booking:{status:'confirmed'}});
        check('signedInConfirmedLinksToTicket',[member.$('payment-ticket-link').hidden,member.$('payment-ticket-link').getAttribute('href'),member.$('payment-ticket-note').hidden],
            [false,'/account/bookings/show?code='+'b'.repeat(48),true]);member.close();
        const failed=await boot('','1');await failed.respond(200,{payment:{status:'failed'}});
        check('failed shows no ticket link',[failed.$('payment-ticket-link').hidden,failed.$('payment-ticket-note').hidden,failed.$('payment-step-ticket').hasAttribute('aria-current')],[true,true,false]);failed.close();
    }
    console.log(`${checks-failures}/${checks} checks passed`);process.exit(failures?1:0);
}
main().catch(e=>{console.error('SETUP ERROR',e);process.exit(2);});
