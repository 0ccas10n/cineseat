/** Kiểm `admin-ui.js`: menu "…" giữ listener, sắp xếp theo `data-sort-value`, drawer đóng bằng Escape và trả focus. */
import fs from 'node:fs';
import {createRequire} from 'node:module';
import {fileURLToPath} from 'node:url';
const here=p=>fileURLToPath(new URL(p,import.meta.url));
let checks=0,failures=0;
function check(name,actual,expected){checks++;if(JSON.stringify(actual)!==JSON.stringify(expected)){failures++;console.log('FAIL '+name+' expected='+JSON.stringify(expected)+' actual='+JSON.stringify(actual));}else console.log('ok '+name);}
const flush=async()=>{for(let i=0;i<10;i++)await Promise.resolve();};
async function main(){
    const {JSDOM}=createRequire(import.meta.url)('jsdom');
    const source=fs.readFileSync(process.env.ADMIN_UI_JS||here('../../public/assets/js/admin-ui.js'),'utf8');
    const html=`<table class="cb-table-actions"><thead><tr>
        <th data-sort="text">Tên</th><th data-sort="number">Tổng</th><th data-sort="date">Lúc</th><th></th></tr></thead>
        <tbody id="rows"></tbody></table>
        <button id="opener">Mở</button>
        <section id="drawer" data-drawer hidden><h2>Sửa</h2><input id="field">
          <button type="button" id="close" data-drawer-close>Đóng</button>
          <div id="confirm" role="alertdialog" hidden><button id="no" data-confirm-no>Không</button></div>
        </section>
        <form id="edit-form" data-drawer hidden><input id="edit-field"><button type="button" id="edit-close" data-drawer-close>Đóng</button></form>
        <button id="outside">Nền</button>
        <div id="lone" role="alertdialog" hidden><button id="lone-no" data-confirm-no>Bỏ qua</button></div>
        <section id="detail" data-drawer hidden><button id="detail-edit">Sửa</button><button type="button" id="detail-close" data-drawer-close>Đóng</button></section>`;
    const dom=new JSDOM(html,{runScripts:'outside-only',pretendToBeVisual:true}),w=dom.window,d=w.document;
    w.eval(source);
    const rows=d.getElementById('rows');
    let clicks=0;
    const row=(name,total,shown,iso,buttons)=>{
        const tr=d.createElement('tr');
        tr.innerHTML=`<td>${name}</td><td data-sort-value="${total}">${shown}</td><td data-sort-value="${iso}">x</td><td></td>`;
        for(let i=0;i<buttons;i++){const b=d.createElement('button');b.className='btn btn-sm';b.textContent='Nút '+i;b.addEventListener('click',()=>clicks++);tr.lastElementChild.append(b);}
        rows.append(tr);
    };
    row('B',1200000,'1.200.000 đ','2026-12-02T10:00:00Z',2);
    row('C',90000,'90.000 đ','2026-12-01T10:00:00Z',1);
    row('A',350000,'350.000 đ','2026-12-03T10:00:00Z',2);
    await flush();

    const first=rows.rows[0].lastElementChild;
    check('row menu wraps two buttons',first.querySelectorAll('details.cb-row-menu button').length,2);
    check('row menu summary is labelled',first.querySelector('summary')?.getAttribute('aria-label'),'Thao tác cho hàng này');
    first.querySelector('details').open=true;
    first.querySelector('details button').click();
    check('row menu keeps listeners',clicks,1);
    check('row menu closes after action',first.querySelector('details').open,false);
    check('single button is left inline',rows.rows[1].lastElementChild.querySelector('details'),null);

    const heads=[...d.querySelectorAll('th[data-sort]')];
    const col=i=>[...rows.rows].map(r=>r.cells[i].getAttribute('data-sort-value')||r.cells[i].textContent);
    heads[1].querySelector('button').click();
    check('sort number uses data-sort-value',col(1),['90000','350000','1200000']);
    check('sort marks ascending',heads[1].getAttribute('aria-sort'),'ascending');
    heads[1].querySelector('button').click();
    check('second click sorts descending',[col(1),heads[1].getAttribute('aria-sort')],[['1200000','350000','90000'],'descending']);
    heads[2].querySelector('button').click();
    check('sort date uses ISO value',col(2),['2026-12-01T10:00:00Z','2026-12-02T10:00:00Z','2026-12-03T10:00:00Z']);
    check('other column loses aria-sort',heads[1].hasAttribute('aria-sort'),false);
    heads[0].querySelector('button').click();
    check('sort text',col(0),['A','B','C']);
    let batches=0;new w.MutationObserver(()=>{batches++;}).observe(rows,{childList:true});
    heads[1].querySelector('button').click();
    for(let i=0;i<50;i++)await Promise.resolve();
    check('sorting settles after one batch',batches,1);

    const drawer=d.getElementById('drawer'),opener=d.getElementById('opener');
    let closed=0;
    d.getElementById('close').addEventListener('click',()=>{closed++;drawer.hidden=true;});
    opener.focus();
    // Như trang thật: mở drawer rồi chuyển focus vào trong cùng một tick, trước khi observer chạy.
    drawer.hidden=false;d.getElementById('field').focus();await flush();
    const esc=()=>d.dispatchEvent(new w.KeyboardEvent('keydown',{key:'Escape',bubbles:true}));
    const confirmBox=d.getElementById('confirm');
    let declined=0;
    d.getElementById('no').addEventListener('click',()=>{declined++;confirmBox.hidden=true;});
    confirmBox.hidden=false;await flush();
    esc();await flush();
    check('escape inside confirm only closes confirm',[declined,closed,drawer.hidden],[1,0,false]);
    esc();await flush();
    check('escape closes drawer',[closed,drawer.hidden],[1,true]);
    check('focus returns to opener',d.activeElement?.id,'opener');
    check('drawer open state toggles body class',d.body.classList.contains('cb-drawer-open'),false);

    // Drawer chồng: form sửa (đứng trước trong DOM) mở từ nút trong drawer chi tiết.
    const detailBox=d.getElementById('detail'),editForm=d.getElementById('edit-form');
    d.getElementById('detail-close').addEventListener('click',()=>{detailBox.hidden=true;});
    d.getElementById('edit-close').addEventListener('click',()=>{editForm.hidden=true;});
    opener.focus();
    detailBox.hidden=false;d.getElementById('detail-edit').focus();await flush();
    editForm.hidden=false;d.getElementById('edit-field').focus();await flush();
    check('lower drawer stops taking pointer',detailBox.classList.contains('cb-drawer-under'),true);
    d.getElementById('detail-edit').focus();
    check('focus cannot reach lower drawer',d.activeElement?.id,'edit-field');
    d.getElementById('outside').focus();
    check('focus cannot reach page behind',d.activeElement?.id,'edit-field');
    esc();await flush();
    check('escape closes top drawer first',[editForm.hidden,detailBox.hidden],[true,false]);
    check('focus returns to button inside lower drawer',d.activeElement?.id,'detail-edit');
    check('lower drawer re-enabled once on top',detailBox.classList.contains('cb-drawer-under'),false);
    check('body stays locked while lower drawer open',d.body.classList.contains('cb-drawer-open'),true);
    esc();await flush();
    check('second escape closes lower drawer',[detailBox.hidden,d.activeElement?.id],[true,'opener']);

    const lone=d.getElementById('lone');
    d.getElementById('lone-no').addEventListener('click',()=>{lone.hidden=true;});
    lone.hidden=false;esc();await flush();
    check('escape closes a confirm box outside drawers',lone.hidden,true);

    console.log(`${checks-failures}/${checks} checks passed`);process.exit(failures?1:0);
}
main().catch(e=>{console.error('SETUP ERROR',e);process.exit(2);});
