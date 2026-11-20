// A date can be selected, its entries show under the grid, a manager adds and edits on that date, and the people it is for see it at once.
import { chromium } from '/tmp/educbt-browser/node_modules/playwright/index.mjs';
import { execSync } from 'node:child_process';
const BASE='http://127.0.0.1:8080'; let pass=0, fail=0;
const ok=(n,c,d='')=>{ if(c){pass++;console.log('PASS  '+n);}else{fail++;console.log('FAIL  '+n+'  '+String(d).slice(0,200));} };
const sql=q=>execSync(`mysql wp_test -N -e "${q}"`,{cwd:'/app/conversations/6aa0f8fb35533b8915a1d696/plugin/wp'}).toString().trim();
const b=await chromium.launch();
async function login(u){ const page=await (await b.newContext({viewport:{width:1300,height:1100}})).newPage(); const errs=[]; page.on('pageerror',e=>errs.push(e.message)); page.on('dialog',d=>d.accept());
  await page.goto(BASE+'/portal/login/'); await page.fill('input[name="username"]',u); await page.fill('input[name="password"]','PsTest#2026x');
  await Promise.all([page.waitForNavigation({waitUntil:'load'}).catch(()=>{}), page.click('button[type="submit"]')]); return {page,errs}; }
const DATE='2026-12-09', TITLE='Day-panel test event';
sql(`delete from wp_educbt_calendar_event_classes where event_id in (select id from wp_educbt_calendar_events where title like 'Day-panel test%'); delete from wp_educbt_calendar_events where title like 'Day-panel test%'`);
try {
  const P=await login('DSS001.STF.007'), page=P.page;
  await page.goto(BASE+'/portal/calendar/?m=2026-12'); await page.waitForTimeout(1000);
  ok('no panel until a date is chosen', await page.locator('#cal-day-panel').count()===0);
  ok('every date in the grid is selectable', (await page.locator('.cal-grid a.cal-day').count())>=28);
  await page.locator(`.cal-day[data-date="${DATE}"]`).click(); await page.waitForLoadState('load'); await page.waitForTimeout(800);
  ok('choosing a date opens its panel under the grid', await page.locator('#cal-day-panel h3').innerText().then(t=>/9 December 2026/.test(t)));
  ok('the chosen date is highlighted', await page.locator(`.cal-day[data-date="${DATE}"].is-selected`).count()===1);
  ok('a date inside a term shows the term, read-only', /Kept up to date from the term dates/.test(await page.locator('#cal-day-panel').innerText()));
  await page.goto(BASE+'/portal/calendar/?m=2027-04&d=2027-04-10'); await page.waitForTimeout(800);
  ok('an empty date says so', /Nothing is scheduled/.test(await page.locator('#cal-day-panel').innerText()), (await page.locator('#cal-day-panel').innerText()).slice(0,120));
  await page.goto(BASE+'/portal/calendar/?m=2026-12'); await page.locator(`.cal-day[data-date="${DATE}"]`).click(); await page.waitForLoadState('load'); await page.waitForTimeout(600);
  await page.getByText('Add an event on this date').click(); await page.waitForLoadState('load'); await page.waitForTimeout(600);
  ok('the add form is pre-filled with the chosen date', (await page.locator('input[name="starts_on"]').inputValue())===DATE && (await page.locator('input[name="ends_on"]').inputValue())===DATE);
  await page.fill('input[name="title"]',TITLE); await page.fill('input[name="venue"]','Main Hall');
  await page.selectOption('#cal-aud','classes'); await page.locator('#cal-classes .chip-select__input').click(); await page.locator('#cal-classes .chip-select__option').nth(3).click();
  await page.click('.cal-form button[type="submit"]'); await page.waitForLoadState('load'); await page.waitForTimeout(900);
  ok('saved, and still on the same date', /Day-panel test event/.test(await page.locator('#cal-day-panel').innerText()), (await page.locator('body').innerText()).slice(0,160));
  const row=sql(`select concat(title,'|',venue,'|',audience,'|',published) from wp_educbt_calendar_events where title='${TITLE}'`);
  ok('stored with venue and audience', row===TITLE+'|Main Hall|classes|1', row);
  ok('stored for exactly the one class chosen', sql(`select count(*) from wp_educbt_calendar_event_classes where event_id=(select id from wp_educbt_calendar_events where title='${TITLE}')`)==='1');
  // edit it from the panel
  await page.getByRole('link',{name:'Edit',exact:true}).first().click(); await page.waitForLoadState('load'); await page.waitForTimeout(700);
  ok('edit opens the form filled with the event', (await page.locator('input[name="title"]').inputValue())===TITLE && /SS1A|JSS1A|SS1B|SS1C|JSS1B|JSS1C/.test(await page.locator('#cal-classes .chip-select__chips').innerText()));
  await page.fill('input[name="venue"]','Library'); await page.click('.cal-form button[type="submit"]'); await page.waitForLoadState('load'); await page.waitForTimeout(800);
  ok('the edit is saved', sql(`select venue from wp_educbt_calendar_events where title='${TITLE}'`)==='Library');
  // publish so others can see; then a student of that class and one of another class
  const classOf=sql(`select class_id from wp_educbt_calendar_event_classes where event_id=(select id from wp_educbt_calendar_events where title='${TITLE}')`);
  ok('no JavaScript errors for the manager', P.errs.length===0, P.errs.join('|'));
  const inCls=sql(`select u.user_login from wp_educbt_students s join wp_users u on u.ID=s.wp_user_id join wp_educbt_enrollments e on e.student_id=s.id where s.school_id=819 and e.class_id=${classOf} and u.user_login like 'pst_%' limit 1`);
  const outCls=sql(`select u.user_login from wp_educbt_students s join wp_users u on u.ID=s.wp_user_id join wp_educbt_enrollments e on e.student_id=s.id where s.school_id=819 and e.class_id<>${classOf} and u.user_login like 'pst_%' limit 1`);
  console.log('student in class:',inCls||'(none)','| student elsewhere:',outCls||'(none)');
  // the calendar is published for the school? make sure, so visibility depends only on the audience
  const sess=sql(`select session_id from wp_educbt_calendar_events where title='${TITLE}'`);
  sql(`update wp_educbt_academic_calendars set state='published' where school_id=819 and session_id=${sess}`);
  if (inCls) { const S=await login(inCls); await S.page.goto(BASE+'/portal/calendar/?m=2026-12&d='+DATE); await S.page.waitForTimeout(900);
    ok('a student in that class sees the event straight away', /Day-panel test event/.test(await S.page.locator('body').innerText()));
    ok('a student cannot edit from the panel', (await S.page.getByText('Add an event on this date').count())===0 && (await S.page.getByRole('link',{name:'Edit',exact:true}).count())===0);
    ok('no JavaScript errors for the student', S.errs.length===0, S.errs.join('|')); }
  if (outCls) { const O=await login(outCls); await O.page.goto(BASE+'/portal/calendar/?m=2026-12&d='+DATE); await O.page.waitForTimeout(900);
    ok('a student in another class does not see it', !/Day-panel test event/.test(await O.page.locator('body').innerText())); }
} finally { await b.close(); sql(`delete from wp_educbt_calendar_event_classes where event_id in (select id from wp_educbt_calendar_events where title like 'Day-panel test%'); delete from wp_educbt_calendar_events where title like 'Day-panel test%'`); }
console.log('\n'+(fail?'FAILED: ':'OK: ')+pass+' passed, '+fail+' failed'); process.exit(fail?1:0);
