/** Kiểm `locale.js`: `cbT` dịch theo `lang/en.js` và thế tham số, thiếu từ điển thì giữ tiếng Việt; nút ngôn ngữ ghi cookie. */
import fs from 'node:fs';
import {createRequire} from 'node:module';
import {fileURLToPath} from 'node:url';
const here=p=>fileURLToPath(new URL(p,import.meta.url));
let checks=0,failures=0;
function check(name,actual,expected){checks++;if(JSON.stringify(actual)!==JSON.stringify(expected)){failures++;console.log('FAIL '+name+' expected='+JSON.stringify(expected)+' actual='+JSON.stringify(actual));}else console.log('ok '+name);}
function main(){
    const {JSDOM,VirtualConsole}=createRequire(import.meta.url)('jsdom');
    const locale=fs.readFileSync(here('../../public/assets/js/locale.js'),'utf8');
    const english=fs.readFileSync(here('../../public/assets/js/lang/en.js'),'utf8');
    function boot(withEnglish){
        // jsdom không có location.reload: bỏ thông báo "not implemented" của nó.
        const dom=new JSDOM('<button data-locale-switch="en">EN</button>',{url:'http://localhost/',runScripts:'outside-only',virtualConsole:new VirtualConsole()});
        if(withEnglish)dom.window.eval(english);
        dom.window.eval(locale);
        return dom.window;
    }
    {
        const w=boot(true);
        check('translates with params',w.cbT('Còn :time',{time:'04:59'}),'04:59 left');
        check('translates plain text',w.cbT('Bạn chưa giữ ghế nào.'),'You are not holding any seats.');
        check('translates server status label',w.cbT('Đã xác nhận'),'Confirmed');
        check('unknown text passes through',w.cbT('Phim Kiểm Chứng'),'Phim Kiểm Chứng');
        check('null becomes empty',w.cbT(null),'');
        check('missing param keeps placeholder',w.cbT('Ghế :seat'),'Seat :seat');
        w.document.querySelector('[data-locale-switch]').click();
        check('switch writes cookie',w.document.cookie,'cb_locale=en');
        w.close();
    }
    {
        const w=boot(false);
        check('vietnamese keeps text and fills params',w.cbT('Còn :time',{time:'04:59'}),'Còn 04:59');
        check('object keys are not translations',w.cbT('toString'),'toString');
        w.close();
    }
    console.log(`${checks-failures}/${checks} checks passed`);process.exit(failures?1:0);
}
try{main();}catch(e){console.error('SETUP ERROR',e);process.exit(2);}
