// End to end: the exam office opens a WAEC practice window, a student of that class sees it only then, it carries the
// WAEC label, stays out of the CA counts, and the school's own paper never contains WAEC questions.
// Needs: principal DSS001.STF.007 and student pst_student1 (SS 1), password PsTest#2026x, 3+ approved WAEC English questions with options.
import { chromium } from '/tmp/educbt-browser/node_modules/playwright/index.mjs';
import { execSync } from 'node:child_process';
import { wipeQuestions, makeEnglishSet, addQuestion } from './fixtures.mjs';
const BASE='http://127.0.0.1:8080'; let pass=0, fail=0;
const ok=(n,c,d='')=>{ if(c){pass++;console.log('PASS  '+n);}else{fail++;console.log('FAIL  '+n+'  '+String(d).slice(0,220));} };
const sql=q=>execSync(`mysql wp_test -N -e "${q}"`,{cwd:'/app/conversations/6aa0f8fb35533b8915a1d696/plugin/wp'}).toString().trim();
// Needs 4 approved WAEC English questions: build them, from any starting state.
wipeQuestions(); { const set=makeEnglishSet({waec:1, status:'approved'}); for (let i=1;i<=4;i++) addQuestion(set,'WAEC practice item '+i,'paper1:synonyms',{approved:true}); }
const b=await chromium.launch();
async function login(user){ const ctx=await b.newContext({viewport:{width:1300,height:1400}}); const page=await ctx.newPage(); page.on('dialog',d=>d.accept()); const errs=[]; page.on('pageerror',e=>errs.push(String(e)));
  await page.goto(BASE+'/portal/login/'); await page.fill('input[name="username"]',user); await page.fill('input[name="password"]','PsTest#2026x');
  await Promise.all([page.waitForNavigation({waitUntil:'load'}).catch(()=>{}), page.click('button[type="submit"]')]); return {page,errs}; }
sql("delete from wp_educbt_attempt_answers where attempt_id in (select id from wp_educbt_attempts where paper_id in (select id from wp_educbt_exam_papers where school_id=819 and waec_mode=1)); delete from wp_educbt_attempts where paper_id in (select id from wp_educbt_exam_papers where school_id=819 and waec_mode=1); delete from wp_educbt_paper_questions where paper_id in (select id from wp_educbt_exam_papers where school_id=819 and waec_mode=1); delete from wp_educbt_exam_papers where school_id=819 and waec_mode=1");
try{
  const S=await login('pst_student1'); await S.page.goto(BASE+'/portal/student/'); await S.page.waitForTimeout(1200);
  ok('student: no WAEC practice before the office opens one', !/WAEC Practice/.test(await S.page.locator('body').innerText()));

  const P=await login('DSS001.STF.007'); const page=P.page; await page.goto(BASE+'/portal/exams/papers/'); await page.waitForTimeout(1500);
  ok('office: the "WAEC practice for students" card is on the Papers page', await page.locator('#waec-practice-card').count()===1);
  ok('office: it lists English with its approved WAEC question count', /English[^\n]*\(\d+ approved WAEC question/.test(await page.locator('#waec-practice-card').innerText()));
  await page.fill('#waec_count','3'); await page.fill('#waec_minutes','30');
  const past=new Date(Date.now()-3600e3).toISOString().slice(0,16); await page.fill('#waec_closes',past);
  await page.click('#waec-practice-card button[type="submit"]'); await page.waitForTimeout(2500);
  ok('office: a closing time in the past is refused', sql("select count(*) from wp_educbt_exam_papers where school_id=819 and waec_mode=1")==='0', await page.locator('body').innerText());

  await page.goto(BASE+'/portal/exams/papers/'); await page.waitForTimeout(1200);
  const future=new Date(Date.now()+2*86400e3).toISOString().slice(0,16);
  await page.fill('#waec_count','3'); await page.fill('#waec_minutes','30'); await page.fill('#waec_closes',future);
  await page.click('#waec-practice-card button[type="submit"]'); await page.waitForTimeout(3000);
  const row=sql("select concat(status,'|',is_practice,'|',requires_access_code,'|',question_count) from wp_educbt_exam_papers where school_id=819 and waec_mode=1 order by id desc limit 1");
  ok('office: a WAEC practice paper now exists, published, practice, no access code, 3 questions', row==='published|1|0|3', row);
  const onlyWaec=sql("select count(*) from wp_educbt_paper_questions pq join wp_educbt_questions q on q.id=pq.question_id join wp_educbt_question_sets s on s.id=q.question_set_id where pq.paper_id=(select max(id) from wp_educbt_exam_papers where school_id=819 and waec_mode=1) and s.waec_mode=0");
  ok('the paper contains no question from the school\'s own bank', onlyWaec==='0', onlyWaec);
  await page.goto(BASE+'/portal/exams/papers/'); await page.waitForTimeout(1200);
  ok('office: the open window is listed with a Close now button', /Open now/.test(await page.locator('#waec-practice-card').innerText()) && await page.locator('#waec-practice-card button:has-text("Close now")').count()>=1);

  await S.page.goto(BASE+'/portal/student/'); await S.page.waitForTimeout(1500); const txt=await S.page.locator('body').innerText();
  ok('student: now sees the WAEC Practice paper', /WAEC Practice/.test(txt));
  ok('student: it shows when it closes', /Closes \d/.test(txt));
  const ca=await S.page.locator('.edu-stat', {hasText:'CA tests done'}).innerText();
  ok('student: it is not counted among "CA tests done"', /0 of 0/.test(ca), ca.replace(/\n/g,' '));
  ok('no JavaScript errors', P.errs.length===0 && S.errs.length===0, P.errs.concat(S.errs).join('|'));

  // The student opens the practice paper and starts it. This is the path the 3.32.0 timetable-class collision broke.
  const take=S.page.locator('.edu-agenda__row', {hasText:'WAEC Practice'}).locator('a.edu-ticket__btn');
  ok('student: the practice paper has a Take test button', await take.count()===1);
  await take.first().click(); await S.page.waitForLoadState('load'); await S.page.waitForTimeout(2000);
  let et=await S.page.locator('body').innerText();
  ok('student: the exam page opens (no crash)', !/critical error/i.test(et) && !/no portal for this account/i.test(et), et.slice(0,160).replace(/\n/g,' '));
  const startBtn=S.page.locator('button:has-text("Start"), a:has-text("Start exam"), button:has-text("Begin")');
  if (await startBtn.count()) { await startBtn.first().click().catch(()=>{}); await S.page.waitForTimeout(3500); et=await S.page.locator('body').innerText(); }
  const latest="(select max(id) from wp_educbt_exam_papers where school_id=819 and waec_mode=1)";
  const attempt=sql(`select concat(status,'|',json_length(question_order)) from wp_educbt_attempts where student_id=3207 and paper_id=${latest} order by id desc limit 1`);
  ok('student: an attempt was started with the 3 WAEC questions', /^in_progress\|3$/.test(attempt), attempt+' :: '+et.slice(0,120).replace(/\n/g,' '));
  const foreign=sql(`select count(*) from wp_educbt_questions q join wp_educbt_question_sets s on s.id=q.question_set_id where s.waec_mode=0 and q.id in (select cast(j.v as unsigned) from wp_educbt_attempts a, json_table(a.question_order,'$[*]' columns (v varchar(20) path '$')) j where a.student_id=3207 and a.paper_id=${latest})`);
  ok('student: none of the attempt questions come from the school own bank', foreign==='0', foreign);
  ok('no JavaScript errors on the exam page', S.errs.length===0, S.errs.join('|'));

  await page.click('#waec-practice-card button:has-text("Close now")'); await page.waitForTimeout(2500);
  await S.page.goto(BASE+'/portal/student/'); await S.page.waitForTimeout(1200);
  ok('student: after the office closes it, it disappears', !/WAEC Practice/.test(await S.page.locator('body').innerText()));
} finally { await b.close(); try { sql("delete from wp_educbt_attempt_answers where attempt_id in (select id from wp_educbt_attempts where paper_id in (select id from wp_educbt_exam_papers where school_id=819 and waec_mode=1)); delete from wp_educbt_attempts where paper_id in (select id from wp_educbt_exam_papers where school_id=819 and waec_mode=1); delete from wp_educbt_paper_questions where paper_id in (select id from wp_educbt_exam_papers where school_id=819 and waec_mode=1); delete from wp_educbt_exam_papers where school_id=819 and waec_mode=1"); } catch(e) {} wipeQuestions(); }
console.log('\n'+(fail?'FAILED: ':'OK: ')+pass+' passed, '+fail+' failed');
