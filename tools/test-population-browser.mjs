// Principal dashboard: the student population chart (render, hover, keyboard, phone width, no console errors).
import { chromium } from '/tmp/educbt-browser/node_modules/playwright/index.mjs';
import { execSync } from 'node:child_process';
const BASE='http://127.0.0.1:8080'; let pass=0, fail=0;
const ok=(n,c,d='')=>{ if(c){pass++;console.log('PASS  '+n);}else{fail++;console.log('FAIL  '+n+'  '+String(d).slice(0,240));} };
const sql=q=>execSync(`mysql wp_test -N -e "${q.replace(/"/g,'\\"')}"`,{cwd:'/app/conversations/6aa0f8fb35533b8915a1d696/plugin/wp'}).toString().trim();
const S=819;
const b=await chromium.launch();
async function login(u,vw,pw='PsTest#2026x'){ const ctx=await b.newContext({viewport:vw}); const page=await ctx.newPage(); const errs=[]; page.on('pageerror',e=>errs.push(e.message)); page.on('console',m=>{ if(m.type()==='error') errs.push(m.text()); });
  await page.goto(BASE+'/portal/login/'); await page.fill('input[name="username"]',u); await page.fill('input[name="password"]',pw);
  await Promise.all([page.waitForNavigation({waitUntil:'load'}).catch(()=>{}), page.click('button[type="submit"]')]); return {page,errs}; }
try {
  const P=await login('DSS001.STF.007',{width:1300,height:1000}); const pg=P.page;
  await pg.goto(BASE+'/portal/school/'); await pg.waitForTimeout(1200);
  const bars=pg.locator('.pop-bar'); const n=await bars.count();
  const expectedClasses=+sql(`select count(*) from (select en.class_id from wp_educbt_enrollments en join wp_educbt_students s on s.id=en.student_id and s.status='active' where en.school_id=${S} and en.status='active' and en.session_id=(select id from wp_educbt_academic_sessions where school_id=${S} and is_current=1 limit 1) group by en.class_id) x`);
  ok('the chart is on the principal dashboard', await pg.locator('[data-pop-chart]').count()===1);
  ok('one bar per class that has students', n===expectedClasses && n>0, n+' vs '+expectedClasses);
  const total=+(await pg.locator('.pop-legend__total b').innerText());
  const sumBars=await bars.evaluateAll(els=>els.reduce((a,e)=>a+(+e.dataset.total),0));
  ok('the legend total equals the sum of the bars', total===sumBars, total+' vs '+sumBars);
  const expectedTotal=+sql(`select count(distinct en.student_id) from wp_educbt_enrollments en join wp_educbt_students s on s.id=en.student_id and s.status='active' where en.school_id=${S} and en.status='active' and en.session_id=(select id from wp_educbt_academic_sessions where school_id=${S} and is_current=1 limit 1)`);
  ok('and equals the number of enrolled students in the database', total===expectedTotal, total+' vs '+expectedTotal);
  ok('the tooltip is hidden until you hover', await pg.locator('.pop-tip').isHidden());
  await pg.locator('.pop-chart').scrollIntoViewIfNeeded(); await pg.waitForTimeout(200);
  const first=bars.first(); const box=await first.boundingBox();
  await pg.mouse.move(box.x+box.width/2, box.y+box.height/2); await pg.waitForTimeout(250);
  ok('hovering a bar shows its class, male, female and total', await pg.locator('.pop-tip').isVisible() && /Male: \d+/.test(await pg.locator('.pop-tip').innerText()) && /Female: \d+/.test(await pg.locator('.pop-tip').innerText()) && /Total: \d+/.test(await pg.locator('.pop-tip').innerText()), await pg.locator('.pop-tip').innerText());
  const tipName=(await pg.locator('.pop-tip strong').innerText()).trim(); ok('the tooltip names the hovered class', tipName===(await first.getAttribute('data-name')), tipName);
  ok('the other bars dim while one is highlighted', await pg.locator('.pop-chart.is-hover').count()===1);
  await pg.mouse.move(5,5); await pg.waitForTimeout(250);
  ok('moving away hides the tooltip', await pg.locator('.pop-tip').isHidden());
  await bars.nth(Math.min(1,n-1)).focus(); await pg.waitForTimeout(250);
  ok('keyboard focus shows the same details', await pg.locator('.pop-tip').isVisible());
  await pg.keyboard.press('Escape'); await pg.waitForTimeout(200);
  ok('Escape closes it', await pg.locator('.pop-tip').isHidden());
  ok('each bar has a spoken label', (await bars.first().getAttribute('aria-label')||'').includes('students'));
  ok('a text table carries the same numbers for screen readers', await pg.locator('.pop-chart table.screen-reader-text tbody tr').count()===n);
  const svgBox=await pg.locator('.pop-chart svg').boundingBox(); ok('the chart has a real size', svgBox.width>300 && svgBox.height>150, JSON.stringify(svgBox));
  await pg.locator('.pop-chart').scrollIntoViewIfNeeded(); await pg.locator('.pop-chart').screenshot({path:'../shots/population-desktop.png'});
  ok('no JavaScript errors on desktop', P.errs.length===0, P.errs.join('|'));

  // phone width: the chart scrolls sideways inside its card instead of breaking the page
  const M=await login('DSS001.STF.007',{width:390,height:800}); const mp=M.page;
  await mp.goto(BASE+'/portal/school/'); await mp.waitForTimeout(1200);
  const overflow=await mp.evaluate(()=>document.documentElement.scrollWidth - document.documentElement.clientWidth);
  ok('on a phone the page itself does not scroll sideways', overflow<=2, 'overflow '+overflow);
  await mp.locator('.pop-chart').scrollIntoViewIfNeeded(); await mp.locator('.pop-chart').screenshot({path:'../shots/population-phone.png'});
  await mp.locator('.pop-chart').scrollIntoViewIfNeeded(); await mp.waitForTimeout(200);
  const mb=await mp.locator('.pop-bar').first().boundingBox();
  await mp.mouse.click(mb.x+mb.width/2, mb.y+mb.height/2); await mp.waitForTimeout(250);
  ok('tapping a bar shows its details on a phone', await mp.locator('.pop-tip').isVisible());
  ok('no JavaScript errors on the phone', M.errs.length===0, M.errs.join('|'));
} finally { await b.close(); }
console.log('\n'+(fail?'FAILED: ':'OK: ')+pass+' passed, '+fail+' failed'); process.exit(fail?1:0);
