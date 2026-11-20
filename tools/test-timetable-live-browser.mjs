// The class timetable: laid out like a school timetable (days down the left, period times across the top), a clicked box opens an
// editor with a live preview, saving does not reload the page, a second open browser picks the change up on its own, and students
// see nothing until it is published.
import { chromium } from '/tmp/educbt-browser/node_modules/playwright/index.mjs';
import { execSync } from 'node:child_process';
const BASE='http://127.0.0.1:8080'; let pass=0, fail=0;
const ok=(n,c,d='')=>{ if(c){pass++;console.log('PASS  '+n);}else{fail++;console.log('FAIL  '+n+'  '+String(d).slice(0,220));} };
const sql=q=>execSync(`mysql wp_test -N -e "${q}"`,{cwd:'/app/conversations/6aa0f8fb35533b8915a1d696/plugin/wp'}).toString().trim();
const b=await chromium.launch();
async function login(u){ const page=await (await b.newContext({viewport:{width:1400,height:1000}})).newPage(); const errs=[]; page.on('pageerror',e=>errs.push(e.message)); page.on('dialog',d=>d.accept());
  await page.goto(BASE+'/portal/login/'); await page.fill('input[name="username"]',u); await page.fill('input[name="password"]','PsTest#2026x');
  await Promise.all([page.waitForNavigation({waitUntil:'load'}).catch(()=>{}), page.click('button[type="submit"]')]); return {page,errs}; }
const CLS=3180; // SS1A in the test school
// start from the known typical school day, whatever an earlier test left behind
sql(`delete from wp_educbt_timetable_lessons where school_id=819; delete from wp_educbt_timetable_publication where school_id=819; delete from wp_educbt_timetable_periods where school_id=819`);
{ const pg=await (await b.newContext()).newPage(); await pg.goto(BASE+'/portal/login/'); await pg.fill('input[name="username"]','DSS001.STF.007'); await pg.fill('input[name="password"]','PsTest#2026x');
  await Promise.all([pg.waitForNavigation({waitUntil:'load'}).catch(()=>{}), pg.click('button[type="submit"]')]);
  await pg.goto(BASE+'/portal/calendar/timetable/'); await pg.locator('.tt-preset button[type=submit]').click(); await pg.waitForLoadState('load'); await pg.close(); }
try {
  const P=await login('DSS001.STF.007'), page=P.page;
  await page.goto(BASE+`/portal/calendar/timetable/?class=${CLS}`); await page.waitForTimeout(1500);
  // layout
  const heads=await page.locator('.tt-board thead th').allInnerTexts();
  ok('periods run across the top, each with its time', heads.length>=11 && /Period 1\s*\n?\s*08:15 - 08:55/.test(heads[1]), heads.slice(0,3).join(' || '));
  const days=await page.locator('.tt-board tbody th.tt-day').allInnerTexts();
  ok('days run down the left, Monday to Friday', days.join(',')==='Monday,Tuesday,Wednesday,Thursday,Friday', days.join(','));
  ok('the first lesson starts at 08:15', /08:15/.test(heads[1]));
  ok('a short break and a long break sit between the periods', heads.some(h=>/Short break/.test(h)) && heads.some(h=>/Long break/.test(h)));
  ok('breaks are shaded columns with no lesson box', (await page.locator('.tt-board tbody tr:first-child td.tt-brk').count())===2 && (await page.locator('.tt-board tbody tr:first-child td.tt-cell').count())===8);
  // preview then save without reload
  await page.evaluate(()=>{ window.__marker='same-page'; });
  const cell=page.locator('.tt-cell[data-day="1"][data-period]').first(); const pid=await cell.getAttribute('data-period');
  await cell.click(); await page.waitForTimeout(400);
  ok('selecting a box opens the editor under the grid', await page.locator('#tt-editor').isVisible());
  ok('the editor names the day and period', /Monday, Period 1/.test(await page.locator('#tt-editor-title').innerText()), await page.locator('#tt-editor-title').innerText());
  await page.selectOption('#tt-editor-form select[name=subject_id]','5889'); await page.selectOption('#tt-editor-form select[name=staff_id]','3618'); await page.fill('#tt-editor-form input[name=room]','Room 4');
  const live=await cell.innerText();
  ok('what is chosen shows in the box before saving (live preview)', /English Language/.test(live) && /Ada/.test(live) && /Room 4/.test(live), live.replace(/\n/g,' / '));
  ok('nothing is saved yet by previewing', sql(`select count(*) from wp_educbt_timetable_lessons where class_id=${CLS}`)==='0');
  await page.click('#tt-save'); await page.waitForTimeout(1500);
  ok('saved without reloading the page', (await page.evaluate(()=>window.__marker))==='same-page');
  ok('the lesson is in the database', sql(`select concat(subject_id,'|',staff_id,'|',room) from wp_educbt_timetable_lessons where class_id=${CLS} and weekday=1 and period_id=${pid}`)==='5889|3618|Room 4');
  ok('the editor closes and the box keeps the lesson', !(await page.locator('#tt-editor').isVisible()) && /English Language/.test(await cell.innerText()));
  // the rules still hold through the live path: same teacher, same slot, another class
  const clash=await page.evaluate(async ({pid})=>{ const r=document.getElementById('tt-live'); const body=new URLSearchParams({action:'educbt_tt_save',_nonce:r.dataset.nonce,class_id:'3179',weekday:'1',period_id:pid,subject_id:'5890',staff_id:'3618',room:''}); return (await fetch(r.dataset.ajax,{method:'POST',credentials:'same-origin',body})).json(); },{pid});
  ok('a teacher cannot be put in two classes at once', clash.ok===false && /already teaching/.test(clash.error||''), JSON.stringify(clash).slice(0,160));
  const brk=await page.evaluate(async ()=>{ const r=document.getElementById('tt-live'); const bid=[...document.querySelectorAll('thead th.tt-brk')].length; return bid; });
  // not published yet: a student must see nothing
  const S=await login('pst_student1'); await S.page.goto(BASE+`/portal/calendar/timetable/?class=${CLS}`); await S.page.waitForTimeout(1200);
  const stTxt=await S.page.locator('body').innerText();
  ok('a student sees no lesson while it is a draft', !/English Language/.test(stTxt) && /not been published/.test(stTxt), stTxt.slice(0,160).replace(/\n/g,' '));
  const stLeak=await S.page.evaluate(async ({cls})=>{ const r=document.getElementById('tt-live'); if(!r) return 'no-grid'; const body=new URLSearchParams({action:'educbt_tt_state',_nonce:r.dataset.nonce,class_id:String(cls)}); const j=await (await fetch(r.dataset.ajax,{method:'POST',credentials:'same-origin',body})).json(); return j.lessons?j.lessons.length:'n/a'; },{cls:CLS});
  ok('the live feed does not leak a draft to a student', stLeak===0 || stLeak==='no-grid', String(stLeak));
  ok('a student cannot save through the live path', await S.page.evaluate(async ({pid,cls})=>{ const el=document.querySelector('[data-nonce]'); const nonce=(document.getElementById('tt-live')||{dataset:{}}).dataset.nonce||''; const body=new URLSearchParams({action:'educbt_tt_save',_nonce:nonce,class_id:String(cls),weekday:'2',period_id:pid,subject_id:'5890',staff_id:'0',room:''}); const r=await (await fetch('/wp-admin/admin-ajax.php',{method:'POST',credentials:'same-origin',body})).json().catch(()=>({ok:false})); return r.ok===false || r.success===false; },{pid,cls:CLS}) && sql(`select count(*) from wp_educbt_timetable_lessons where class_id=${CLS} and weekday=2`)==='0');
  // publish; a second browser that is already open picks it up by itself
  await page.locator('button[name=publish][value="1"]').click(); await page.waitForLoadState('load'); await page.waitForTimeout(800);
  await S.page.goto(BASE+`/portal/calendar/timetable/?class=${CLS}`); await S.page.waitForTimeout(1200);
  ok('once published the student sees the lesson', /English Language/.test(await S.page.locator('.tt-board').innerText()));
  ok('the student has no editing controls', (await S.page.locator('#tt-editor').count())===0 && (await S.page.locator('.tt-cell[role=button]').count())===0);
  await S.page.evaluate(()=>{ window.__stay='open'; });
  // the principal changes a lesson; the student's open page updates on its own, with no reload
  const c2=page.locator('.tt-cell[data-day="2"][data-period]').first(); await c2.click(); await page.selectOption('#tt-editor-form select[name=subject_id]','5890'); await page.click('#tt-save'); await page.waitForTimeout(1200);
  let seen=false; for(let i=0;i<14&&!seen;i++){ await S.page.waitForTimeout(1000); seen=/Mathematics/.test(await S.page.locator('.tt-board').innerText()); }
  ok('an already open student page shows the new lesson by itself', seen && (await S.page.evaluate(()=>window.__stay))==='open');
  ok('no JavaScript errors (principal)', P.errs.length===0, P.errs.join('|')); ok('no JavaScript errors (student)', S.errs.length===0, S.errs.join('|'));
} finally { await b.close(); }
console.log('\n'+(fail?'FAILED: ':'OK: ')+pass+' passed, '+fail+' failed'); process.exit(fail?1:0);
