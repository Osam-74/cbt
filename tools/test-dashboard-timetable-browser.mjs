// "My timetable" on the student and teacher dashboards. Uses pst_student1 (SS1A, class 3180), pst_english (staff 4927), pst_maths (4928).
import { chromium } from '/tmp/educbt-browser/node_modules/playwright/index.mjs';
import { execSync } from 'node:child_process';
const BASE='http://127.0.0.1:8080'; let pass=0, fail=0;
const ok=(n,c,d='')=>{ if(c){pass++;console.log('PASS  '+n);}else{fail++;console.log('FAIL  '+n+'  '+String(d).slice(0,240));} };
const sql=q=>{ try { return execSync(`mysql wp_test -N -e "${q.replace(/"/g,'\\"')}"`,{cwd:'/app/conversations/6aa0f8fb35533b8915a1d696/plugin/wp',stdio:['ignore','pipe','pipe']}).toString().trim(); } catch(e) { throw new Error('SQL failed: '+String(e.stderr).slice(0,200)); } };
const S=819, CLS=3180, OTHER=3181, ENG=4927, MTH=4928;
const SESSION=+sql(`select id from wp_educbt_academic_sessions where school_id=${S} and is_current=1 limit 1`);
const subj=sql(`select id from wp_educbt_subjects_v2 where school_id=${S} order by id limit 2`).split('\n').map(Number);
const cleanup=()=>{ try{ sql(`delete from wp_educbt_timetable_lessons where school_id=${S}; delete from wp_educbt_timetable_publication where school_id=${S}; delete from wp_educbt_timetable_periods where school_id=${S}`);}catch(e){} };
cleanup();
// periods: P1, P2, Short break, P3
sql(`insert into wp_educbt_timetable_periods (school_id,name,position,start_time,end_time,is_break) values (${S},'Period 1',1,'08:15:00','09:00:00',0),(${S},'Period 2',2,'09:00:00','09:45:00',0),(${S},'Short break',3,'09:45:00','10:05:00',1),(${S},'Period 3',4,'10:05:00','10:50:00',0)`);
const pid=n=>+sql(`select id from wp_educbt_timetable_periods where school_id=${S} and name='${n}'`);
const P1=pid('Period 1'), P2=pid('Period 2'), P3=pid('Period 3');
const today=((new Date().getUTCDay()+6)%7)+1; // 1=Mon..7=Sun (Lagos is UTC+1; close enough, the test reads the highlighted row back)
const lesson=(cls,day,p,sub,staff)=>sql(`insert into wp_educbt_timetable_lessons (school_id,session_id,class_id,period_id,weekday,subject_id,staff_id,room,created_by) values (${S},${SESSION},${cls},${p},${day},${sub},${staff},'Rm 4',1)`);
lesson(CLS,1,P1,subj[0],ENG); lesson(CLS,1,P2,subj[1],MTH); lesson(CLS,2,P1,subj[1],MTH);
lesson(OTHER,3,P1,subj[0],ENG);   // the English teacher also teaches SS1B, whose timetable is NOT published
const b=await chromium.launch();
async function login(u,pw='PsTest#2026x'){ const page=await (await b.newContext({viewport:{width:1300,height:1000}})).newPage(); const errs=[]; page.on('pageerror',e=>errs.push(e.message));
  await page.goto(BASE+'/portal/login/'); await page.fill('input[name="username"]',u); await page.fill('input[name="password"]',pw);
  await Promise.all([page.waitForNavigation({waitUntil:'load'}).catch(()=>{}), page.click('button[type="submit"]')]); return {page,errs}; }
const cells=async page=>page.locator('.tt-board--readonly td.tt-cell.has-lesson').allInnerTexts();
try {
  // 1. nothing is published: neither dashboard shows a timetable
  let st=await login('pst_student1'); await st.page.goto(BASE+'/portal/student/'); await st.page.waitForTimeout(800);
  ok('student: an unpublished timetable shows nothing', (await st.page.locator('.tt-board--readonly').count())===0);
  let te=await login('pst_english'); await te.page.goto(BASE+'/portal/teacher/'); await te.page.waitForTimeout(800);
  ok('teacher: lessons of unpublished timetables show nothing', (await te.page.locator('.tt-board--readonly').count())===0);

  // 2. publish SS1A only
  sql(`insert into wp_educbt_timetable_publication (school_id,session_id,class_id,published_at,published_by) values (${S},${SESSION},${CLS},now(),1)`);
  await st.page.goto(BASE+'/portal/student/'); await st.page.waitForTimeout(800);
  ok('student: the published timetable appears', (await st.page.locator('.tt-board--readonly').count())===1);
  const heads=await st.page.locator('.tt-board--readonly thead th').allInnerTexts();
  ok('times across the top (8:15 start, a break column)', heads.some(h=>/08:15 - 09:00/.test(h)) && heads.some(h=>/Short break/.test(h)), heads.join('|').replace(/\n/g,' '));
  const days=await st.page.locator('.tt-board--readonly tbody th.tt-day').allInnerTexts();
  ok('days down the left, Monday first', /Monday/.test(days[0]||'') && days.length===5, days.join('|'));
  const sc=await cells(st.page);
  ok('the student sees their class lessons (3)', sc.length===3, String(sc.length));
  ok('and the teacher name under each', sc.every(t=>/Eng|Mth/.test(t)), sc.join('|').replace(/\n/g,' '));
  ok('today is highlighted', (await st.page.locator('.tt-board--readonly tr.tt-today').count())===1);
  ok('student: no JavaScript errors', st.errs.length===0, st.errs.join('|'));

  // 3. teacher: only their own lessons, from the published class only
  await te.page.goto(BASE+'/portal/teacher/'); await te.page.waitForTimeout(800);
  ok('teacher: "My timetable" appears once something is published', (await te.page.locator('.tt-board--readonly').count())===1);
  const tc=await cells(te.page);
  ok('teacher: only the lessons they teach (1: Monday P1), not the maths ones', tc.length===1, tc.join('|').replace(/\n/g,' '));
  ok('teacher: the cell names the class', /SS1A/.test(tc[0]||''), tc[0]);
  ok('teacher: the unpublished SS1B lesson is not shown', !tc.some(t=>/SS1B/.test(t)));
  let tm=await login('pst_maths'); await tm.page.goto(BASE+'/portal/teacher/'); await tm.page.waitForTimeout(800);
  ok('another teacher sees their own two, not the English one', (await cells(tm.page)).length===2);
  ok('teacher: no JavaScript errors', te.errs.length===0 && tm.errs.length===0, te.errs.concat(tm.errs).join('|'));

  // 4. a student in another class does not get SS1A's timetable (a different class has none published)
  sql(`update wp_educbt_enrollments set class_id=${OTHER} where student_id=(select id from wp_educbt_students where wp_user_id=(select ID from wp_users where user_login='pst_student1') limit 1) and status='active'`);
  await st.page.goto(BASE+'/portal/student/'); await st.page.waitForTimeout(800);
  ok('a student whose class is unpublished sees nothing (not another class\'s)', (await st.page.locator('.tt-board--readonly').count())===0);
} finally {
  try{ sql(`update wp_educbt_enrollments set class_id=${CLS} where student_id=(select id from wp_educbt_students where wp_user_id=(select ID from wp_users where user_login='pst_student1') limit 1) and status='active'`);}catch(e){}
  cleanup(); await b.close();
}
console.log('\n'+(fail?'FAILED: ':'OK: ')+pass+' passed, '+fail+' failed'); process.exit(fail?1:0);
