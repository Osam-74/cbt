// Students page: the Arm column, "Assign arms", ticking students, and moving them into an arm.
// Builds a throwaway armless class "ZZ SS9" with arms A and B in the test school, and removes it at the end.
import { chromium } from '/tmp/educbt-browser/node_modules/playwright/index.mjs';
import { execSync } from 'node:child_process';
const BASE='http://127.0.0.1:8080'; let pass=0, fail=0;
const ok=(n,c,d='')=>{ if(c){pass++;console.log('PASS  '+n);}else{fail++;console.log('FAIL  '+n+'  '+String(d).slice(0,240));} };
const sql=q=>{ try { return execSync(`mysql wp_test -N -e "${q.replace(/"/g,'\\"')}"`,{cwd:'/app/conversations/6aa0f8fb35533b8915a1d696/plugin/wp',stdio:['ignore','pipe','pipe']}).toString().trim(); } catch(e) { throw new Error('SQL failed: '+String(e.stderr).slice(0,200)); } };
const S=819; let LV=0;
const cleanup=()=>{ try{ sql(`delete from wp_educbt_assessment_scores where student_id in (select id from wp_educbt_students where last_name='ArmBrowser'); delete from wp_educbt_enrollments where student_id in (select id from wp_educbt_students where last_name='ArmBrowser'); delete from wp_educbt_students where last_name='ArmBrowser'; delete from wp_educbt_audit_logs where action='student_arm_assigned' and school_id=${S} and created_at > now() - interval 1 day and object_id not in (select id from wp_educbt_enrollments); delete from wp_educbt_classes where class_name='ZZ SS9' and school_id=${S}; delete from wp_educbt_class_levels where school_id=${S} and code='ZZSS9'`);}catch(e){} };
cleanup();
sql(`insert into wp_educbt_class_levels (school_id,name,code,stage,level_order) values (${S},'ZZ SS9','ZZSS9','senior',99)`); LV=+sql(`select id from wp_educbt_class_levels where school_id=${S} and code='ZZSS9'`);
sql(`insert into wp_educbt_classes (school_id,class_name,arm,display_name,level_id,status) values (${S},'ZZ SS9','','ZZ SS9',${LV},'active'),(${S},'ZZ SS9','A','ZZ SS9A',${LV},'active'),(${S},'ZZ SS9','B','ZZ SS9B',${LV},'active')`);
const cid=a=>+sql(`select id from wp_educbt_classes where school_id=${S} and class_name='ZZ SS9' and arm='${a}'`);
const BASEC=cid(''), A=cid('A'), B=cid('B');
const SESSION=+sql(`select id from wp_educbt_academic_sessions where school_id=${S} and is_current=1 limit 1`);
const TERM=+sql(`select id from wp_educbt_terms where school_id=${S} and is_current=1 limit 1`) || 0;
const names=['Ada','Bola','Chi','Dayo','Efe'];
names.forEach((n,i)=>sql(`insert into wp_educbt_students (school_id,student_id,full_name,admission_number,registration_number,first_name,last_name,status) values (${S},'ZZSID${i}${Date.now()%100000}','${n} ArmBrowser','ZZAB${i}${Date.now()%100000}','ZZRB${i}${Date.now()%100000}','${n}','ArmBrowser','active')`));
const ids=sql(`select id from wp_educbt_students where last_name='ArmBrowser' order by id`).split('\n').map(Number);
ids.forEach(id=>sql(`insert into wp_educbt_enrollments (school_id,student_id,class_id,session_id,status) values (${S},${id},${BASEC},${SESSION},'active')`));
const subj=+sql(`select id from wp_educbt_subjects_v2 where school_id=${S} limit 1`);
// the last student already has a score this term, so must be refused
sql(`insert into wp_educbt_assessment_scores (school_id,student_id,subject_id,class_id,session_id,term_id,component_id,score,max_score) values (${S},${ids[4]},${subj},${BASEC},${SESSION},${TERM},0,10,20)`);
const clsOf=id=>+sql(`select class_id from wp_educbt_enrollments where student_id=${id} and status='active'`);

const b=await chromium.launch();
async function login(u,pw='PsTest#2026x'){ const page=await (await b.newContext({viewport:{width:1300,height:1000}})).newPage(); const errs=[]; page.on('pageerror',e=>errs.push(e.message)); page.on('dialog',d=>d.accept());
  await page.goto(BASE+'/portal/login/'); await page.fill('input[name="username"]',u); await page.fill('input[name="password"]',pw);
  await Promise.all([page.waitForNavigation({waitUntil:'load'}).catch(()=>{}), page.click('button[type="submit"]')]); return {page,errs}; }
try {
  const P=await login('DSS001.STF.007'); const pg=P.page;
  await pg.goto(BASE+`/portal/school/students/?class=${BASEC}`); await pg.waitForTimeout(900);
  const heads=await pg.locator('table.educbt-table thead th').allInnerTexts();
  ok('the table has an Arm column after Class', heads.indexOf('Arm')===heads.indexOf('Class')+1 && heads.indexOf('Class')>=0, heads.join('|'));
  ok('the armless class shows "None" in it', (await pg.locator('td.arm-cell').first().innerText()).trim()==='None');
  ok('the panel and tick boxes are hidden until asked for', await pg.locator('#arm-panel').isHidden() && (await pg.locator('.arm-tick:visible').count())===0);
  ok('"Assign arms" sits with the filters', await pg.locator('form:has(select[name=status]) #arm-open').count()===1);
  await pg.click('#arm-open'); await pg.waitForTimeout(300);
  ok('the panel opens, with a tick box on every row', await pg.locator('#arm-panel').isVisible() && (await pg.locator('.arm-tick:visible').count())===5);
  ok('"From class" starts on the filtered class', (await pg.locator('#arm-from option:checked').innerText()).trim()==='ZZ SS9');
  const arms=await pg.locator('#arm-to option').allInnerTexts();
  ok('the arm list offers only that level\'s arms', arms.includes('ZZ SS9A') && arms.includes('ZZ SS9B') && arms.length===3, arms.join('|'));
  ok('Apply is off until students and an arm are chosen', await pg.locator('#arm-apply').isDisabled());
  await pg.locator('.arm-tick').nth(0).check(); await pg.locator('.arm-tick').nth(1).check();
  ok('the count follows the ticks', (await pg.locator('#arm-count').innerText())==='2 selected');
  ok('still off: no arm chosen yet', await pg.locator('#arm-apply').isDisabled());
  await pg.selectOption('#arm-to',String(A));
  ok('Apply turns on and says exactly what it will do', await pg.locator('#arm-apply').isEnabled() && /Move 2 to ZZ SS9A/.test(await pg.locator('#arm-apply').innerText()), await pg.locator('#arm-apply').innerText());
  await pg.click('#arm-none'); ok('Clear ticks empties the selection', (await pg.locator('#arm-count').innerText())==='0 selected' && await pg.locator('#arm-apply').isDisabled());
  await pg.click('#arm-all');
  ok('"Tick all shown" ticks every student in that class', (await pg.locator('#arm-count').innerText())==='5 selected');
  await pg.click('#arm-apply'); await pg.waitForLoadState('load'); await pg.waitForTimeout(900);
  const banner=await pg.locator('body').innerText();
  ok('a summary says 4 moved to the arm', /4 students moved to ZZ SS9A/.test(banner), banner.slice(0,300).replace(/\n/g,' '));
  ok('...and names the one that was not, with the reason', /Efe ArmBrowser: .*score/.test(banner));
  ok('the four really are in the arm', ids.slice(0,4).every(i=>clsOf(i)===A));
  ok('the refused one stayed, and keeps the score', clsOf(ids[4])===BASEC && sql(`select class_id from wp_educbt_assessment_scores where student_id=${ids[4]}`)==String(BASEC));
  await pg.goto(BASE+`/portal/school/students/?class=${A}`); await pg.waitForTimeout(700);
  ok('the Arm column now shows the arm', (await pg.locator('td.arm-cell').first().innerText()).trim()==='A');
  // moving the rest into another arm after clearing the score would be allowed; here: wrong-class tick warning
  await pg.goto(BASE+`/portal/school/students/?q=ArmBrowser&status=active`); await pg.waitForTimeout(700);
  await pg.click('#arm-open'); await pg.waitForTimeout(300);
  await pg.selectOption('#arm-from',String(BASEC)); await pg.waitForTimeout(200);
  await pg.locator('.arm-tick').first().check(); await pg.waitForTimeout(200);
  ok('ticking a student who is not in the chosen class warns and blocks Apply', await pg.locator('#arm-warn').isVisible() && await pg.locator('#arm-apply').isDisabled() && /not in the "From class"/.test(await pg.locator('#arm-warn').innerText()), await pg.locator('#arm-warn').innerText());
  ok('no JavaScript errors', P.errs.length===0, P.errs.join('|'));

  // a teacher does not get the tool at all
  const T=await login('pst_english'); await T.page.goto(BASE+'/portal/school/students/'); await T.page.waitForTimeout(800);
  const tOk = await T.page.locator('#arm-open').count()===0 && await T.page.locator('#arm-panel').count()===0 && await T.page.locator('.arm-tick').count()===0;
  ok('a teacher sees no "Assign arms", no panel, no tick boxes', tOk, 'url '+T.page.url());
  // ...and cannot get past it by posting the form
  const forged=await T.page.evaluate(async(ids)=>{ const fd=new FormData(); fd.append('action','educbt_assign_arms'); fd.append('to_class_id',String(ids.a)); fd.append('student_ids[]',String(ids.s)); const r=await fetch('/wp-admin/admin-post.php',{method:'POST',body:fd,credentials:'same-origin'}); return r.status; },{a:A,s:ids[4]});
  ok('a forged post by a teacher changes nothing', clsOf(ids[4])===BASEC, 'status '+forged);
  ok('no JavaScript errors for the teacher', T.errs.length===0, T.errs.join('|'));
} finally { await b.close(); cleanup(); }
console.log('\n'+(fail?'FAILED: ':'OK: ')+pass+' passed, '+fail+' failed'); process.exit(fail?1:0);
