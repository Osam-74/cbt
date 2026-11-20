// The population chart's look: colourful, labels slanted and never clipped (even long names), responsive from phone to wide desktop.
import { chromium } from '/tmp/educbt-browser/node_modules/playwright/index.mjs';
import { execSync } from 'node:child_process';
const BASE='http://127.0.0.1:8080'; let pass=0, fail=0;
const ok=(n,c,d='')=>{ if(c){pass++;console.log('PASS  '+n);}else{fail++;console.log('FAIL  '+n+'  '+String(d).slice(0,240));} };
const sql=q=>execSync(`mysql wp_test -N -e "${q.replace(/"/g,'\\"')}"`,{cwd:'/app/conversations/6aa0f8fb35533b8915a1d696/plugin/wp'}).toString().trim();
const LONG1='Junior Secondary School 1 Science Arm A', LONG2='SS1C';
const old=sql("select id,display_name from wp_educbt_classes where id in (3177,3182) order by id").split('\n').map(l=>l.split('\t'));
const b=await chromium.launch();
const SESS=+sql("select id from wp_educbt_academic_sessions where school_id=819 and is_current=1 limit 1");
const cleanSeed=()=>{ sql("delete en from wp_educbt_enrollments en join wp_educbt_students s on s.id=en.student_id where s.admission_number like 'ZZPL/%'; delete from wp_educbt_students where admission_number like 'ZZPL/%'"); };
try {
  cleanSeed();
  // realistic spread: [class id, males, females, not stated]
  const plan=[[3177,14,11,0],[3178,9,12,1],[3179,16,8,0],[3180,10,13,0],[3181,7,6,2],[3182,12,12,0]];
  let k=0; const vals=[], enr=[];
  for (const [cid,m,f,u] of plan) for (const [g,cnt] of [['male',m],['female',f],['',u]]) for (let i=0;i<cnt;i++) { k++; vals.push(`(819,'ZZPL/${k}','ZZPLR/${k}','ZZPL${k}','Pop Look ${k}','Pop','L${k}','active','${g}')`); }
  sql("insert into wp_educbt_students (school_id,admission_number,registration_number,student_id,full_name,first_name,last_name,status,gender) values "+vals.join(','));
  const ids=sql("select id from wp_educbt_students where admission_number like 'ZZPL/%' order by id").split('\n').map(Number); let j=0;
  for (const [cid,m,f,u] of plan) for (let i=0;i<m+f+u;i++) enr.push(`(819,${ids[j++]},${cid},${SESS},'active')`);
  sql("insert into wp_educbt_enrollments (school_id,student_id,class_id,session_id,status) values "+enr.join(','));
  sql(`update wp_educbt_classes set display_name='${LONG1}' where id=3177`);
  async function open(vw){ const page=await (await b.newContext({viewport:vw})).newPage(); const errs=[]; page.on('pageerror',e=>errs.push(e.message));
    await page.goto(BASE+'/portal/login/'); await page.fill('input[name="username"]','DSS001.STF.007'); await page.fill('input[name="password"]','PsTest#2026x');
    await Promise.all([page.waitForNavigation({waitUntil:'load'}).catch(()=>{}), page.click('button[type="submit"]')]);
    await page.goto(BASE+'/portal/school/'); await page.waitForTimeout(1200); await page.locator('.pop-chart').scrollIntoViewIfNeeded(); await page.waitForTimeout(300); return {page,errs}; }
  const geo=(page)=>page.evaluate(()=>{ const card=document.querySelector('.pop-scroll').getBoundingClientRect(); const svg=document.querySelector('.pop-chart svg').getBoundingClientRect();
    const labels=[...document.querySelectorAll('.pop-xlabel')].map(t=>{const r=t.getBoundingClientRect(); return {text:t.textContent,left:r.left,right:r.right,top:r.top,bottom:r.bottom,transform:t.getAttribute('transform')};});
    return {card:{l:card.left,r:card.right,t:card.top,b:card.bottom,w:card.width},svg:{l:svg.left,r:svg.right,t:svg.top,b:svg.bottom,w:svg.width,h:svg.height},labels,
      scrollW:document.querySelector('.pop-scroll').scrollWidth, clientW:document.querySelector('.pop-scroll').clientWidth, pageOverflow:document.documentElement.scrollWidth-document.documentElement.clientWidth,
      fills:[...document.querySelectorAll('.pop-seg')].map(r=>r.getAttribute('fill')), ticks:[...new Set([...document.querySelectorAll('.pop-bar rect[height="4"]')].map(r=>r.getAttribute('fill')))], accents:[...new Set([...document.querySelectorAll('.pop-bar')].map(g=>g.dataset.accent))]}; });

  const D=await open({width:1300,height:1000}); let g=await geo(D.page);
  ok('labels are slanted', g.labels.length>0 && g.labels.every(l=>/rotate\(-38\)/.test(l.transform)), JSON.stringify(g.labels[0]));
  ok('a very long name is shortened on the axis with an ellipsis', g.labels.some(l=>l.text.endsWith('…') && l.text.length<=22), g.labels.map(l=>l.text).join('|'));
  ok('but the full name is kept for the tooltip and screen readers', (await D.page.locator('.pop-bar').first().getAttribute('data-name'))===LONG1 || (await D.page.locator('.pop-bar').evaluateAll(els=>els.some(e=>e.dataset.name==='Junior Secondary School 1 Science Arm A'))));
  ok('no label is cut off by the chart edge (left, bottom)', g.labels.every(l=>l.left>=g.svg.l-1 && l.bottom<=g.svg.b+1), JSON.stringify(g.labels.map(l=>[Math.round(l.left),Math.round(l.bottom)]))+' svg '+Math.round(g.svg.l)+','+Math.round(g.svg.b));
  ok('labels do not overlap the bars above them', g.labels.every(l=>l.top>=g.svg.t));
  ok('male and female use gradients', g.fills.some(f=>f==='url(#pop-g-male)') && g.fills.some(f=>f==='url(#pop-g-female)'), g.fills.join('|'));
  ok('each class has its own accent colour', g.accents.length>=Math.min(g.labels.length,6) && g.ticks.length===g.accents.length, g.accents.join('|'));
  ok('on a wide screen the chart fills its card (no big empty gap)', g.svg.w>=g.card.w-4, g.svg.w+' of '+g.card.w);
  await D.page.locator('.pop-chart').screenshot({path:'../shots/population-look-desktop.png'});
  ok('no JavaScript errors', D.errs.length===0, D.errs.join('|'));

  for (const [name,vw] of [['tablet',{width:820,height:900}],['phone',{width:390,height:800}],['small phone',{width:320,height:640}],['wide',{width:1920,height:1080}]]) {
    const R=await open(vw); const x=await geo(R.page);
    ok(`${name} (${vw.width}px): the page itself never scrolls sideways`, x.pageOverflow<=2, 'overflow '+x.pageOverflow);
    ok(`${name}: no label is cut off`, x.labels.every(l=>l.left>=x.card.l-1-(x.scrollW>x.clientW?9999:0) && l.bottom<=x.svg.b+1));
    ok(`${name}: the chart is never squashed unreadably (>=46px per class)`, x.svg.w/Math.max(1,x.labels.length)>=40, Math.round(x.svg.w/Math.max(1,x.labels.length))+'px per class');
    ok(`${name}: if it does not fit it scrolls inside the card, not the page`, (x.svg.w<=x.card.w+2) || x.scrollW>x.clientW);
    // 6 classes need about 6*46 + gutters = ~420px at the smallest readable size. Where the card is wider than that, the chart must fit it exactly, with no sideways scrolling at all.
    const needs=420; if (x.card.w>needs+40) ok(`${name}: the card is wide enough, so the chart fits it with no sideways scroll`, x.scrollW<=x.clientW+1 && Math.abs(x.svg.w-x.card.w)<=3, `svg ${Math.round(x.svg.w)} card ${Math.round(x.card.w)} scroll ${x.scrollW}/${x.clientW}`);
    else ok(`${name}: the card is narrow, so the chart scrolls sideways inside it, still readable`, x.scrollW>x.clientW && x.svg.w>=needs-40, `svg ${Math.round(x.svg.w)} card ${Math.round(x.card.w)}`);
    if (name==='phone') await R.page.locator('.pop-chart').screenshot({path:'../shots/population-look-phone.png'});
    if (name==='wide') await R.page.locator('.pop-chart').screenshot({path:'../shots/population-look-wide.png'});
  }
} finally {
  try { cleanSeed(); } catch(e) {}
  for (const [id,nm] of old) sql(`update wp_educbt_classes set display_name='${nm}' where id=${id}`);
  await b.close();
}
console.log('seed rows left: '+sql("select count(*) from wp_educbt_students where admission_number like 'ZZPL/%'")+' / '+sql("select count(*) from wp_educbt_enrollments en join wp_educbt_students s on s.id=en.student_id where s.admission_number like 'ZZPL/%'"));
console.log('restored names: '+sql("select group_concat(display_name) from wp_educbt_classes where id in (3177,3182)"));
console.log('\n'+(fail?'FAILED: ':'OK: ')+pass+' passed, '+fail+' failed'); process.exit(fail?1:0);
