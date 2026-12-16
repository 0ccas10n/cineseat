/** Kiểm form fake thật: payload đã ký, ACK accepted và khóa hai nút qua biên fetch/navigation. */
import fs from 'node:fs';
import {createRequire} from 'node:module';
import {fileURLToPath} from 'node:url';
import {inlineTranslations} from './support/blade-translations.mjs';
const here=p=>fileURLToPath(new URL(p,import.meta.url));
let checks=0,failures=0;
function check(name,actual,expected){checks++;if(JSON.stringify(actual)!==JSON.stringify(expected)){failures++;console.log('FAIL '+name+' expected='+JSON.stringify(expected)+' actual='+JSON.stringify(actual));}else console.log('ok '+name);}
const flush=async()=>{for(let i=0;i<20;i++)await Promise.resolve();};
async function main(){
    const {JSDOM}=createRequire(import.meta.url)('jsdom');
    let html=inlineTranslations(fs.readFileSync(here('../../resources/views/payments/fake.blade.php'),'utf8').match(/@section\('content'\)([\s\S]*?)@endsection/)[1]);
    const returnUrl='/payments/return?provider=fake&code='+'b'.repeat(48);
    html=html.replace(/\{\{ (.+?) \}\}/g,(_,key)=>{
        if(key==='$returnUrl')return returnUrl.replaceAll('&','&amp;');
        if(key==="$payment['amountVnd']")return '75000';
        const m=key.match(/^\$fields\['(success|fail)'\]\['(merchant_ref|amount_vnd|result|sig)'\]$/);
        if(!m)throw Error('Unknown variable '+key);
        return {merchant_ref:'ref-page',amount_vnd:'75000',result:m[1],sig:'signed-'+m[1]}[m[2]];
    });
    if(/\{\{|\{!!|@\w/.test(html))throw Error('Blade control flow remains in fake view');
    const path=process.env.FAKE_PAYMENT_JS||here('../../public/assets/js/fake-payment.js');
    const source=fs.existsSync(path)?fs.readFileSync(path,'utf8'):'';
    async function boot(){
        const dom=new JSDOM(html,{url:'http://localhost/payments/fake/pay',runScripts:'outside-only'}),w=dom.window;
        const calls=[],navigations=[];w.__navigate=url=>navigations.push(url);
        w.fetch=(url,init)=>new Promise((resolve,reject)=>calls.push({url,init,resolve,reject}));
        w.eval(source.replaceAll('window.location.assign(','window.__navigate('));
        const forms=[...w.document.querySelectorAll('form')],buttons=[...w.document.querySelectorAll('button')];
        const submit=(index=0)=>forms[index].dispatchEvent(new w.Event('submit',{bubbles:true,cancelable:true}));
        const respond=async(status,payload)=>{calls[0]?.resolve({status,ok:status>=200&&status<300,json:async()=>payload});await flush();};
        return {w,calls,navigations,forms,buttons,submit,respond,close:()=>w.close()};
    }
    for(const index of [0,1]){
        const t=await boot();t.submit(index);await flush();
        check('fakeSubmitUsesOnlyServerSignedFields '+index,t.calls[0]&&Object.fromEntries(new URLSearchParams(t.calls[0].init.body)),{merchant_ref:'ref-page',amount_vnd:'75000',result:index===0?'success':'fail',sig:index===0?'signed-success':'signed-fail'});
        check('fake POST content type',t.calls[0]?.init.headers['Content-Type'],'application/x-www-form-urlencoded;charset=UTF-8');
        check('fake correct action',t.calls[0]?.url,'/api/payments/fake/ipn');
        check('fakeDoubleSubmitIsDisabled buttons',t.buttons.every(b=>b.disabled),true);
        t.submit(1-index);await flush();check('fake double submit one fetch',t.calls.length,1);
        await t.respond(200,{ok:true});check('fakeAcceptedAckNavigatesToReadOnlyReturn',t.navigations,[returnUrl]);
        check('abandon is a plain link',t.w.document.querySelector('a').getAttribute('href'),returnUrl);t.close();
    }
    for(const [status,payload] of [[200,{ok:false}],[503,{ok:false}],[400,{ok:false}],[200,{ok:'true'}]]){
        const t=await boot();t.submit();await flush();await t.respond(status,payload);
        check('fakeAckFalseOr503DoesNotRedirectAsSuccess '+status,t.navigations,[]);
        check('failure shows message and reopens buttons '+status,t.w.document.getElementById('fake-payment-error').textContent.length>0&&t.buttons.every(b=>!b.disabled),true);t.close();
    }
    {
        const t=await boot();t.submit();await flush();t.calls[0]?.reject(new TypeError('offline'));await flush();
        check('network failure no redirect',t.navigations,[]);check('network failure visible',t.w.document.getElementById('fake-payment-error').textContent.length>0,true);t.close();
    }
    console.log(`${checks-failures}/${checks} checks passed`);process.exit(failures?1:0);
}
main().catch(e=>{console.error('SETUP ERROR',e);process.exit(2);});