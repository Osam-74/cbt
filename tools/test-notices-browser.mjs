// The bell: a student's count rises when the office adds an event for their class, opening it lands on the calendar, and it clears once read.
import { chromium } from '/tmp/educbt-browser/node_modules/playwright/index.mjs';
import { execSync } from 'node:child_process';
const BASE='http://127.0.0.1:8080'; let pass=0, fail=0;
const ok=(n,c,d='')=>{ if(c){pass++;console.log('PASS  '+n);}else{fail++;console.log('FAIL  '+n+'  '+String(d).slice(0,220));} };
const sql=q=>execSync(`mysql wp_test -N -e "${q}"`,{cwd:'/app/conversations/6aa0f8fb35533b8915a1d696/plugin/wp'}).toString().trim();
sql(`delete from wp_educbt_notifications where school_id=819 and type in ('calendar_event','timetable_published'); delete from wp_educbt_calendar_event_classes where event_id in (select id from wp_educbt_calendar_events where title like 'BELL TEST%'); delete from wp_educbt_calendar_events where title like 'BELL TEST%'`);
const b=await chromium.launch();
async function login(u){ const page=await (await b.newContext({viewport:{width:1300,height:950}})).newPage(); const errs=[]; page.on('pageerror',e=>errs.push(e.message)); page.on('dialog',d=>d.accept());
  await page.goto(BASE+'/portal/login/'); await page.fill('input[name="username"]',u); await page.fill('input[name="password"]','PsTest#2026x');
  await Promise.all([page.waitForNavigation({waitUntil:'load'}).catch(()=>{}), page.click('button[type="submit"]')]); return {page,errs}; }
const count=async page=>{ await page.goto(BASE+'/portal/'); await page.waitForTimeout(600); const t=await page.locator('.educbt-bell__count').first().textContent().catch(()=>null); return t?+t.trim():0; };
try {
  const S=await login('pst_student1');
  const P=await login('DSS001.STF.007'); const pg=P.page;
  // make sure the calendar is published, the way the office does it: with the Publish button
  await pg.goto(BASE+'/portal/calendar/'); await pg.waitForTimeout(700);
  if (await pg.locator('button[name=state][value=published]').count()) { await pg.locator('button[name=state][value=published]').click(); await pg.waitForLoadState('load'); await pg.waitForTimeout(700); }
  ok('the calendar is published', sql(`select state from wp_educbt_academic_calendars where school_id=819 order by id desc limit 1`)==='published');
  sql(`delete from wp_educbt_notifications where school_id=819 and type in ('calendar_event','timetable_published')`);
  const before=await count(S.page);
  await pg.goto(BASE+'/portal/calendar/?d=2027-05-20&add=1'); await pg.waitForTimeout(900);
  await pg.fill('input[name="title"]','BELL TEST inter-house'); await pg.fill('input[name="venue"]','Sports field');
  await pg.selectOption('#cal-aud','classes'); await pg.locator('#cal-classes .chip-select__input').click();
  const names=await pg.locator('#cal-classes .chip-select__option').allInnerTexts();
  const studentClass=sql(`select c.display_name from wp_educbt_classes c join wp_educbt_enrollments e on e.class_id=c.id join wp_educbt_students s on s.id=e.student_id join wp_users u on u.ID=s.wp_user_id where u.user_login='pst_student1' limit 1`);
  await pg.locator('#cal-classes .chip-select__option').filter({hasText:new RegExp('^\\s*'+studentClass+'\\s*$')}).first().click();
  await pg.click('.cal-form button[type="submit"]'); await pg.waitForLoadState('load'); await pg.waitForTimeout(900);
  const after=await count(S.page);
  ok('the student\'s bell goes up by one', after===before+1, `before ${before}, after ${after}`);
  ok('the principal who made it is not told', (await count(pg))===(await (async()=>{return await count(pg)})()) && sql(`select count(*) from wp_educbt_notifications n join wp_users u on u.ID=n.user_id where u.user_login='DSS001.STF.007' and n.type='calendar_event' and n.title like '%BELL TEST%'`)==='0');
  await S.page.goto(BASE+'/portal/account/notifications/'); await S.page.waitForTimeout(700);
  const txt=await S.page.locator('body').innerText();
  ok('the notifications page lists it by name', /BELL TEST inter-house/.test(txt));
  await S.page.locator('li',{hasText:'BELL TEST inter-house'}).first().locator('a:has-text("Open")').click(); await S.page.waitForLoadState('load'); await S.page.waitForTimeout(700);
  const open=await S.page.locator('body').innerText();
  ok('opening it shows the date and place', /20 May 2027/.test(open) && /Sports field/.test(open), open.slice(0,200).replace(/\n/g,' '));
  const link=await S.page.locator('a:has-text("Review")').evaluateAll(a=>a.map(x=>x.getAttribute('href')).filter(h=>/\/portal\/calendar\//.test(h||'')));
  ok('it offers a Review link to the calendar', link.length===1, JSON.stringify(link));
  const now=await count(S.page);
  ok('reading it brings the bell back down', now===before, `now ${now}, before ${before}`);
  // the same notice appears under Communications -> Notifications (one implementation)
  await S.page.goto(BASE+'/portal/comms/'); await S.page.waitForTimeout(600);
  ok('Communications > Notifications shows the same inbox', /BELL TEST inter-house/.test(await S.page.locator('body').innerText()));
  ok('no JavaScript errors', S.errs.length===0 && P.errs.length===0, S.errs.concat(P.errs).join('|'));
} finally { await b.close(); sql(`delete from wp_educbt_notifications where school_id=819 and type in ('calendar_event','timetable_published'); delete from wp_educbt_calendar_event_classes where event_id in (select id from wp_educbt_calendar_events where title like 'BELL TEST%'); delete from wp_educbt_calendar_events where title like 'BELL TEST%'`); }
console.log('\n'+(fail?'FAILED: ':'OK: ')+pass+' passed, '+fail+' failed'); process.exit(fail?1:0);
