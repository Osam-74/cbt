// Every control on the class timetable page (school periods and breaks rows, and the lesson editor) looks like the rest of the site:
// same height, border, corner radius, font size and green glow on focus, at desktop and phone widths, with no sideways page scroll.
// Builds its own school day with the preset button and removes it afterwards. Run: node tools/test-timetable-fields-browser.mjs
import { chromium } from '/tmp/educbt-browser/node_modules/playwright/index.mjs';
import { sql } from './fixtures.mjs';
const BASE='http://127.0.0.1:8080'; let pass=0, fail=0;
const ok=(n,c,d='')=>{ if(c){pass++;console.log('PASS  '+n);}else{fail++;console.log('FAIL  '+n+'  '+String(d).slice(0,240));} };
const CLS=3180;
const clean=()=>sql("delete from wp_educbt_timetable_lessons where school_id=819; delete from wp_educbt_timetable_publication where school_id=819; delete from wp_educbt_timetable_periods where school_id=819");
const b=await chromium.launch();
clean();
try {
  { const pg=await (await b.newContext()).newPage(); await pg.goto(BASE+'/portal/login/'); await pg.fill('input[name="username"]','DSS001.STF.007'); await pg.fill('input[name="password"]','PsTest#2026x');
    await Promise.all([pg.waitForNavigation({waitUntil:'load'}).catch(()=>{}), pg.click('button[type="submit"]')]);
    await pg.goto(BASE+'/portal/calendar/timetable/'); await pg.locator('.tt-preset button[type=submit]').click(); await pg.waitForLoadState('load'); await pg.close(); }
  for (const vw of [1300,820,390,320]) {
    const page=await (await b.newContext({viewport:{width:vw,height:1100}})).newPage(); const errs=[]; page.on('pageerror',e=>errs.push(e.message));
    await page.goto(BASE+'/portal/login/'); await page.fill('input[name="username"]','DSS001.STF.007'); await page.fill('input[name="password"]','PsTest#2026x');
    await Promise.all([page.waitForNavigation({waitUntil:'load'}).catch(()=>{}), page.click('button[type="submit"]')]);
    await page.goto(BASE+`/portal/calendar/timetable/?class=${CLS}`); await page.waitForTimeout(1500);
    await page.locator('summary',{hasText:'School periods and breaks'}).click(); await page.waitForTimeout(400);
    await page.locator('.tt-cell').first().click(); await page.waitForTimeout(900);
    const FIELD=':not([type=hidden]):not([type=checkbox]):not([type=radio]):not([type=submit]):not([type=button]):not(.chip-select__search)';
    const SEL=`#tt-sched input${FIELD}, #tt-sched select, #tt-editor-form input${FIELD}, #tt-editor-form select, #tt-editor-form textarea`;
    const focusedAtStart=await page.evaluate(()=>{const a=document.activeElement; return a&&a!==document.body?(a.name||a.id||a.className.slice(0,20)):''; });
    await page.evaluate(()=>document.activeElement&&document.activeElement.blur()); await page.waitForTimeout(150);
    if (vw===1300) console.log('   (field focused when the editor opened: '+(focusedAtStart||'none')+')');
    const rows=await page.evaluate(s=>[...document.querySelectorAll(s)].filter(e=>e.offsetParent).map(e=>{const c=getComputedStyle(e);return {t:e.tagName.toLowerCase(),h:Math.round(e.getBoundingClientRect().height),b:c.borderTopWidth+' '+c.borderTopColor,r:c.borderTopLeftRadius,fs:c.fontSize};}), SEL);
    const single=rows.filter(r=>r.t!=='textarea');
    ok(`${vw}px: period rows and lesson editor have fields to measure`, rows.length>=6, String(rows.length));
    ok(`${vw}px: single-line fields share one height`, new Set(single.map(r=>r.h)).size===1, [...new Set(single.map(r=>r.h))].join(','));
    ok(`${vw}px: they share the site border`, new Set(rows.map(r=>r.b)).size===1 && /rgb\(215, 222, 219\)/.test(rows[0]?.b||''), [...new Set(rows.map(r=>r.b))].join(' | '));
    ok(`${vw}px: they share the site corner radius`, new Set(rows.map(r=>r.r)).size===1 && rows[0]?.r==='9px', [...new Set(rows.map(r=>r.r))].join(','));
    ok(`${vw}px: they share one font size`, new Set(rows.map(r=>r.fs)).size===1, [...new Set(rows.map(r=>r.fs))].join(','));
    const loc=page.locator(SEL.split(', #tt-editor-form textarea')[0]); const n=await loc.count(); const noGlow=[];
    for (let i=0;i<n;i++){ const f=loc.nth(i); if(!(await f.isVisible())) continue; await f.focus(); const s=await f.evaluate(e=>getComputedStyle(e).boxShadow); if(!/rgba?\(20, 83, 45/.test(s)) noGlow.push(await f.evaluate(e=>e.name||e.className.slice(0,14))); }
    ok(`${vw}px: every field gets the green glow when focused`, noGlow.length===0, noGlow.join(','));
    ok(`${vw}px: the page itself does not scroll sideways`, (await page.evaluate(()=>document.documentElement.scrollWidth-document.documentElement.clientWidth))<=2);
    ok(`${vw}px: no JavaScript errors`, errs.length===0, errs.join(' | '));
    await page.close();
  }
} finally { await b.close(); clean(); }
console.log('\n'+(fail?'FAILED: ':'OK: ')+pass+' passed, '+fail+' failed'); process.exit(fail?1:0);
