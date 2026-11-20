// Browser check of the English passage panel on the teacher's question page, against a real WordPress site.
// Needs two teachers assigned to a senior class: pst_english (English Language) and pst_maths (Mathematics), password PsTest#2026x.
// Run: node tools/test-passages-browser.mjs
import { chromium } from '/tmp/educbt-browser/node_modules/playwright/index.mjs';
import { execSync } from 'node:child_process';
// Start from nothing: the English teacher's draft question sets, their questions and the school's passages. Earlier runs (and the
// other passage suites) leave these behind, and these checks count questions, so a dirty set gives wrong numbers.
const resetTeacherSets=()=>{ const q=x=>execSync(`mysql wp_test -N -e "${x}"`,{cwd:'/app/conversations/6aa0f8fb35533b8915a1d696/plugin/wp'}).toString();
  const sets="select id from (select id from wp_educbt_question_sets where school_id=819 and status in ('draft','returned')) s";
  q(`delete o from wp_educbt_question_options o join wp_educbt_questions qq on qq.id=o.question_id where qq.question_set_id in (${sets}); delete from wp_educbt_questions where question_set_id in (${sets}); delete from wp_educbt_question_sets where id in (${sets}); delete from wp_educbt_passages where school_id=819`); };
resetTeacherSets();
const BASE='http://127.0.0.1:8080'; let pass=0, fail=0;
const ok=(n,c,d='')=>{ if(c){pass++;console.log('PASS  '+n);}else{fail++;console.log('FAIL  '+n+'  '+d);} };
const b=await chromium.launch(); 
async function signIn(user){ const ctx=await b.newContext({viewport:{width:1300,height:1100}}); const page=await ctx.newPage(); const errs=[]; page.on('pageerror',e=>errs.push(e.message));
  await page.goto(BASE+'/portal/login/'); await page.fill('input[name="username"]',user); await page.fill('input[name="password"]','PsTest#2026x');
  await Promise.all([page.waitForNavigation({waitUntil:'load'}).catch(()=>{}), page.click('button[type="submit"]')]); return {page,errs,ctx}; }
async function open(page){ await page.goto(BASE+'/portal/exams/questions/'); await page.waitForTimeout(1500); }
async function choose(page,subjectName){
  const sub=page.locator('select').filter({has:page.locator('option',{hasText:subjectName})}).first(); await sub.selectOption({label:subjectName}); await page.waitForTimeout(500);
  const cls=page.locator('select').filter({has:page.locator('option',{hasText:'SS1A'})}).first(); if(await cls.count()) await cls.selectOption({label:'SS1A'}).catch(()=>{});
  await page.waitForTimeout(1500); }

// ---- the English teacher: tick "Comprehension passage", write instruction + passage, add its questions
const E=await signIn('pst_english'); const page=E.page; page.on('dialog',d=>{ E.dialogs=(E.dialogs||[]).concat(d.message()); d.accept(); });
await open(page);
await page.selectOption('#qs-subject','5889'); await page.waitForTimeout(800); await page.selectOption('#qs-class','1530:0'); await page.waitForTimeout(2500);
async function fillQ(text){ await page.fill('#qe-stem',text); const o=page.locator('#qe-options input[type="text"]'); for(let i=0;i<Math.min(await o.count(),4);i++) await o.nth(i).fill('Option '+'ABCD'[i]);
  const r=page.locator('#qe-options input[type="radio"]'); if(await r.count()) await r.first().check().catch(()=>{}); }
async function save(){ await page.click('#qe-save'); await page.waitForTimeout(1300); }

// 1. the form for a school with no passages: tick is there, boxes hidden, no explanatory paragraph
ok('the "Comprehension passage" tick is visible with no passages in the school', (await page.locator('#qe-is-passage').count())===1 && await page.locator('#qe-is-passage').isVisible());
ok('instruction and passage boxes are hidden until it is ticked', !(await page.locator('#qe-pass-instructions').isVisible()) && !(await page.locator('#qe-pass-body').isVisible()));
ok('no explanatory paragraph in the form', !/Attach or create a passage|Some questions need a passage/.test(await page.locator('#qs-input').innerText()));

// 2. ticking reveals instruction THEN passage, in that order, and hides the ordinary instructions box
await page.check('#qe-is-passage'); await page.waitForTimeout(300);
ok('ticking shows the instruction box', await page.locator('#qe-pass-instructions').isVisible());
ok('ticking shows the passage box', await page.locator('#qe-pass-body').isVisible());
const yI=(await page.locator('#qe-pass-instructions').boundingBox()).y, yP=(await page.locator('#qe-pass-body').boundingBox()).y;
ok('instruction comes BEFORE the passage', yI<yP, yI+' vs '+yP);
ok('the ordinary per-question instructions box steps aside', !(await page.locator('#qe-instructions').isVisible()));
ok('the passage comes BEFORE the question text', (await page.locator('#qe-pass-body').boundingBox()).y < (await page.locator('#qe-stem').boundingBox()).y);

// 3. saving without a passage text is refused
await fillQ('Q1 placeholder'); await save();
ok('saving a passage question with no passage text is refused', (E.dialogs||[]).some(m=>/Write the passage first/.test(m)), JSON.stringify(E.dialogs));
ok('nothing was saved by that refusal', (await page.locator('.qs-card').count())===0);

// 4. write the passage and the first question; then four more WITHOUT re-choosing the passage
await page.fill('#qe-pass-instructions','Read the passage below and answer questions 1 to 4.');
await page.fill('#qe-pass-title','The River Village');
await page.fill('#qe-pass-body','Long ago a small village stood beside a wide river.\n\nThe river gave the people water, fish and a road to the market.');
await fillQ('What is the main idea of the passage?'); await save();
ok('first question saved', (await page.locator('.qs-card').count())===1);
ok('the passage is now selected for the next question', /River Village/.test(await page.locator('#qe-passage option:checked').textContent()));
ok('the form shows the saved passage, not empty boxes', await page.locator('#qe-passage-chosen').isVisible() && !(await page.locator('#qe-pass-body').isVisible()));
ok('the saved passage shows its instruction', /answer questions 1 to 4/.test(await page.locator('#qe-passage-chosen').innerText()));
for(const t of ['Which word is closest in meaning to "scarce"?','Why did the author mention the river?','What does the writer suggest about the village?']){ await fillQ(t); await save(); }
ok('four questions saved against the one passage', (await page.locator('.qs-card', {hasText:'River Village'}).count())===4, String(await page.locator('.qs-card', {hasText:'River Village'}).count()));
// 5. leave the passage: untick, and the next question is an ordinary one
await page.uncheck('#qe-is-passage'); await page.waitForTimeout(300);
ok('unticking hides the passage boxes and restores the ordinary instruction box', !(await page.locator('#qe-passage-box').isVisible()) && await page.locator('#qe-instructions').isVisible());
await fillQ('Choose the correct tense: She ___ home.'); await save();
ok('an ordinary question is saved with no passage', (await page.locator('.qs-card').count())===5 && (await page.locator('.qs-card', {hasText:'River Village'}).count())===4);
ok('no JavaScript errors on the page', E.errs.length===0, JSON.stringify(E.errs));
await page.screenshot({path:'/tmp/ps-6-form.png',fullPage:true});
await b.close();
console.log(`\n${pass} passed, ${fail} failed`);
