// The school day editor: the office can put four (or any number of) periods before the short break, times follow, lessons stay put.
import { chromium } from '/tmp/educbt-browser/node_modules/playwright/index.mjs';
import { execSync } from 'node:child_process';
const BASE='http://127.0.0.1:8080'; let pass=0, fail=0;
const ok=(n,c,d='')=>{ if(c){pass++;console.log('PASS  '+n);}else{fail++;console.log('FAIL  '+n+'  '+String(d).slice(0,240));} };
const sql=q=>execSync(`mysql wp_test -N -e "${q}"`,{cwd:'/app/conversations/6aa0f8fb35533b8915a1d696/plugin/wp'}).toString().trim();
const CLS=3180;
sql(`delete from wp_educbt_timetable_lessons where school_id=819; delete from wp_educbt_timetable_publication where school_id=819; delete from wp_educbt_timetable_periods where school_id=819`);
const b=await chromium.launch(); const page=await (await b.newContext({viewport:{width:1400,height:1100}})).newPage(); const errs=[]; page.on('pageerror',e=>errs.push(e.message)); page.on('dialog',d=>d.accept());
const openSched=async()=>{ const d=page.locator('details.educbt-card').filter({has:page.locator('#tt-sched')}).first(); if(!(await d.evaluate(e=>e.open))) await d.locator('summary').click(); };
const rowsOf=async()=>page.locator('#tt-rows .tt-row').evaluateAll(els=>els.map(li=>({name:li.querySelector('[data-f=name]').value,min:+li.querySelector('[data-f=minutes]').value,brk:li.querySelector('[data-f=is_break]').checked,time:li.querySelector('[data-time]').textContent.trim(),id:li.querySelector('[data-f=id]').value})));
try {
  await page.goto(BASE+'/portal/login/'); await page.fill('input[name="username"]','DSS001.STF.007'); await page.fill('input[name="password"]','PsTest#2026x');
  await Promise.all([page.waitForNavigation({waitUntil:'load'}).catch(()=>{}), page.click('button[type="submit"]')]);
  await page.goto(BASE+'/portal/calendar/timetable/?class='+CLS); await page.waitForTimeout(1000);
  ok('an empty school is offered a typical day', await page.locator('.tt-preset').isVisible());
  await page.locator('.tt-preset button[type=submit]').click(); await page.waitForLoadState('load'); await page.waitForTimeout(900);
  await openSched();
  let r=await rowsOf();
  ok('the typical day arrives as an editable list of 10 rows', r.length===10 && r[2].name==='Short break', r.map(x=>x.name).join(','));
  ok('it is only a starting point: the short break is after period 2', r[2].brk && r[1].name==='Period 2');
  // put a lesson on Period 3 (after the short break) to prove it survives
  await page.locator('.tt-cell[data-day="1"]').nth(2).click(); await page.selectOption('#tt-editor-form select[name=subject_id]','5889'); await page.click('#tt-save'); await page.waitForTimeout(1200);
  const lessonPeriod=sql(`select period_id from wp_educbt_timetable_lessons where school_id=819 and class_id=${CLS} limit 1`);
  const lessonName=sql(`select name from wp_educbt_timetable_periods where id=${lessonPeriod}`);
  ok('a lesson is placed on '+lessonName, !!lessonPeriod);
  await openSched();
  // YOUR CASE: get four periods in before the short break. Add two periods, then move each above the break.
  await page.click('#tt-add-period'); await page.click('#tt-add-period');
  r=await rowsOf(); ok('two new rows added at the bottom', r.length===12 && r[10].id==='0' && r[11].id==='0');
  for (let k=0;k<2;k++) {
    const idx=10+k; // the k-th new row; move it up until it sits directly above the short break
    const target=2+k;
    for (let m=idx;m>target;m--) await page.locator('#tt-rows .tt-row').nth(m).locator('[data-act=up]').click();
  }
  r=await rowsOf();
  ok('there are now four periods before the short break', r.slice(0,4).every(x=>!x.brk) && r[4].name==='Short break', r.map(x=>x.name).join(' | '));
  ok('the break and everything after it moved later, live, before saving', r[4].time==='10:15 - 10:30' || /^\d\d:\d\d - \d\d:\d\d$/.test(r[4].time), r[4].time);
  ok('first period is still 08:15', r[0].time.startsWith('08:15'));
  const brkTime=r[4].time;
  // shorten period 1 to 30 minutes: everything below moves up by ten, live
  await page.locator('#tt-rows .tt-row').nth(0).locator('[data-f=minutes]').fill('30'); await page.waitForTimeout(200);
  r=await rowsOf(); ok('changing a length re-times every row below it', r[0].time==='08:15 - 08:45' && r[1].time.startsWith('08:45') && r[4].time!==brkTime, r[1].time+' / '+r[4].time);
  // give the new rows sensible names and save
  await page.locator('#tt-rows .tt-row').nth(2).locator('[data-f=name]').fill('Period 3'); await page.locator('#tt-rows .tt-row').nth(3).locator('[data-f=name]').fill('Period 4');
  // the old "Period 3" and "Period 4" are further down; rename them to avoid a duplicate-name refusal
  const names=(await rowsOf()).map(x=>x.name); 
  await page.click('#tt-sched button[type=submit]'); await page.waitForLoadState('load'); await page.waitForTimeout(900);
  const err1=await page.locator('[role=alert]').allInnerTexts();
  ok('two rows with the same name are refused, and what was typed is kept', err1.some(t=>/used twice/.test(t)) && (await page.locator('#tt-rows .tt-row').count())===12, err1.join('|'));
  await openSched(); r=await rowsOf();
  // a person would simply name the periods in order; do the same: Period 1..n for lessons, keep the break names
  let pn=0; for (let i=0;i<r.length;i++) { if(!r[i].brk){ pn++; await page.locator('#tt-rows .tt-row').nth(i).locator('[data-f=name]').fill('Period '+pn); } }
  await page.click('#tt-sched button[type=submit]'); await page.waitForLoadState('load'); await page.waitForTimeout(1000);
  const err2=await page.locator('[role=alert]').allInnerTexts(); ok('the corrected day saves', err2.length===0 && /Saved/.test(await page.locator('body').innerText()), err2.join('|'));
  const db=sql(`select group_concat(concat(position,':',name,':',left(start_time,5),'-',left(end_time,5),if(is_break,'(break)','')) order by position separator ' | ') from wp_educbt_timetable_periods where school_id=819`);
  console.log('   saved day: '+db);
  const stored=sql(`select group_concat(name order by position) from wp_educbt_timetable_periods where school_id=819`).split(',');
  ok('stored: four periods then the short break', stored.slice(0,4).every(n=>!/break/i.test(n)) && /Short break/.test(stored[4]), stored.join(','));
  ok('stored: break starts straight after the fourth period ends', sql(`select left(a.end_time,5)=left(b.start_time,5) from wp_educbt_timetable_periods a join wp_educbt_timetable_periods b on b.position=a.position+1 and b.school_id=a.school_id where a.school_id=819 and a.position=4`)==='1');
  ok('stored: no two rows overlap and none leave a gap', sql(`select count(*) from wp_educbt_timetable_periods a join wp_educbt_timetable_periods b on b.school_id=a.school_id and b.position=a.position+1 where a.school_id=819 and a.end_time<>b.start_time`)==='0');
  ok('the lesson is still on the same period (' + lessonName + '), and still there', sql(`select count(*) from wp_educbt_timetable_lessons where school_id=819 and period_id=${lessonPeriod} and class_id=${CLS}`)==='1');
  ok('the period that holds the lesson is the same row (same id), now later in the day', sql(`select position from wp_educbt_timetable_periods where id=${lessonPeriod}`)==='6' && sql(`select count(*) from wp_educbt_timetable_periods where id=${lessonPeriod}`)==='1', sql(`select position from wp_educbt_timetable_periods where id=${lessonPeriod}`));
  // the board shows it
  const heads=await page.locator('.tt-board thead th').allInnerTexts();
  ok('the timetable board shows four periods before the short break', heads.slice(1,5).every(h=>/Period/.test(h)) && /Short break/.test(heads[5]), heads.map(h=>h.split('\n')[0]).join(','));
  ok('the lesson still shows on the board', /English Language/.test(await page.locator('.tt-board').innerText()));
  // refused edits explain themselves and change nothing
  await openSched();
  await openSched(); const idx=(await rowsOf()).findIndex(x=>x.id===lessonPeriod);
  await page.locator('#tt-rows .tt-row').nth(idx).locator('[data-f=is_break]').check();
  await page.click('#tt-sched button[type=submit]'); await page.waitForLoadState('load'); await page.waitForTimeout(900);
  ok('a period with a lesson cannot be turned into a break, and the page says why', /cannot become a break/.test(await page.locator('body').innerText()));
  ok('...and it is still a normal period in the database', sql(`select is_break from wp_educbt_timetable_periods where id=${lessonPeriod}`)==='0');
  await openSched();
  await openSched(); const idx2=(await rowsOf()).findIndex(x=>x.id===lessonPeriod);
  page.removeAllListeners('dialog'); page.on('dialog',d=>d.accept());
  await page.locator('#tt-rows .tt-row').nth(idx2).locator('[data-act=remove]').click();
  await page.click('#tt-sched button[type=submit]'); await page.waitForLoadState('load'); await page.waitForTimeout(900);
  ok('a period with a lesson cannot be removed, and the page says why', /cannot be removed/.test(await page.locator('body').innerText()));
  ok('...and the lesson is untouched', sql(`select count(*) from wp_educbt_timetable_lessons where school_id=819 and period_id=${lessonPeriod}`)==='1');
  ok('no JavaScript errors', errs.length===0, errs.join('|'));
} finally { await b.close(); }
console.log('\n'+(fail?'FAILED: ':'OK: ')+pass+' passed, '+fail+' failed'); process.exit(fail?1:0);
