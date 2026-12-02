/** Kiểm `movie-detail.js`: chip ngày lọc còn một ngày, hash ban đầu chọn đúng ngày, thiếu nhóm thì không đụng gì. */
import fs from 'node:fs';
import {createRequire} from 'node:module';
import {fileURLToPath} from 'node:url';
const here=p=>fileURLToPath(new URL(p,import.meta.url));
let checks=0,failures=0;
function check(name,actual,expected){checks++;if(JSON.stringify(actual)!==JSON.stringify(expected)){failures++;console.log('FAIL '+name+' expected='+JSON.stringify(expected)+' actual='+JSON.stringify(actual));}else console.log('ok '+name);}
function main(){
    const {JSDOM}=createRequire(import.meta.url)('jsdom');
    const source=fs.readFileSync(here('../../public/assets/js/movie-detail.js'),'utf8');
    const days=['2026-12-03','2026-12-04','2026-12-05'];
    const page=(groupDays)=>'<nav class="cb-day-nav"><ul>'+days.map(d=>`<li><a href="#ngay-${d}">${d}</a></li>`).join('')+'</ul></nav>'
        +groupDays.map(d=>`<section class="cb-day-group" id="ngay-${d}">${d}</section>`).join('');
    function boot(html,hash=''){
        const dom=new JSDOM(html,{url:'http://localhost/movies?slug=phim'+hash,runScripts:'outside-only'}),w=dom.window;
        w.eval(source);
        const d=w.document;
        return {w,links:[...d.querySelectorAll('.cb-day-nav a')],groups:[...d.querySelectorAll('.cb-day-group')]};
    }
    const state=t=>({current:t.links.map(a=>a.getAttribute('aria-current')),hidden:t.groups.map(g=>g.hidden)});
    {
        const t=boot(page(days));
        check('first day selected on load',state(t),{current:['true',null,null],hidden:[false,true,true]});
        const click=new t.w.MouseEvent('click',{bubbles:true,cancelable:true});
        t.links[2].dispatchEvent(click);
        check('click shows only that day',state(t),{current:[null,null,'true'],hidden:[true,true,false]});
        check('click does not jump by default',click.defaultPrevented,true);
        check('click keeps hash for sharing',t.w.location.hash,'#ngay-2026-12-05');
        t.w.close();
    }
    {
        const t=boot(page(days),'#ngay-2026-12-04');
        check('hash selects matching day',state(t),{current:[null,'true',null],hidden:[true,false,true]});
        t.w.close();
    }
    {
        const t=boot(page(days.slice(0,2)));
        check('missing group leaves page untouched',state(t),{current:[null,null,null],hidden:[false,false]});
        t.w.close();
    }
    {
        const dom=new JSDOM('<section class="cb-day-group" id="ngay-x"></section>',{runScripts:'outside-only'});
        dom.window.eval(source);
        check('single day without nav stays visible',dom.window.document.querySelector('section').hidden,false);
        dom.window.close();
    }
    console.log(`${checks-failures}/${checks} checks passed`);process.exit(failures?1:0);
}
try{main();}catch(e){console.error('SETUP ERROR',e);process.exit(2);}
