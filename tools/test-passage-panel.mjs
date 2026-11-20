// Browser check of the slimmed "link questions to a passage" panel. Needs pst_english (English Language, SS1). Run: node tools/test-passage-panel.mjs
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
const b=await chromium.launch(); const page=await (await b.newContext({viewport:{width:1300,height:1300}})).newPage();
const errs=[]; page.on('pageerror',e=>errs.push(e.message)); page.on('dialog',d=>d.accept());
await page.goto(BASE+'/portal/login/'); await page.fill('input[name="username"]','pst_english'); await page.fill('input[name="password"]','PsTest#2026x');
await Promise.all([page.waitForNavigation({waitUntil:'load'}).catch(()=>{}), page.click('button[type="submit"]')]);
await page.goto(BASE+'/portal/exams/questions/'); await page.waitForTimeout(1500);
await page.selectOption('#qs-subject','5889'); await page.waitForTimeout(800); await page.selectOption('#qs-class','1530:0'); await page.waitForTimeout(2500);
async function addPlain(t){ await page.fill('#qe-stem',t); const o=page.locator('#qe-options input[type="text"]'); for(let i=0;i<Math.min(await o.count(),4);i++) await o.nth(i).fill('Opt '+(i+1)); await page.locator('#qe-options input[type="radio"]').first().check().catch(()=>{}); await page.click('#qe-save'); await page.waitForTimeout(1300); }
const panel=()=>page.locator('#qs-passage-panel').count();
// 1. a set with only passage-linked questions shows no panel
await page.check('#qe-is-passage'); await page.fill('#qe-pass-instructions','Read and answer.'); await page.fill('#qe-pass-body','A short passage about a river.'); 
await addPlain('Linked Q1'); await addPlain('Linked Q2');
ok('every question is on a passage: no linking panel at all', (await panel())===0);
ok('and no per-question tick boxes', (await page.locator('.qs-passage-check').count())===0);
// 2. add a loose question: the panel appears, collapsed
await page.uncheck('#qe-is-passage'); await page.waitForTimeout(300); await addPlain('Loose Q3'); await addPlain('Loose Q4');
ok('a question with no passage brings up the panel', (await panel())===1);
ok('collapsed by default: one button, no dropdown', (await page.locator('#qs-passage-pick').count())===0 && /Link questions to a passage/.test(await page.locator('#qs-passage-panel').innerText()));
ok('no tick boxes while collapsed', (await page.locator('.qs-passage-check').count())===0);
ok('no explanatory paragraph', !/Some questions need a passage to read first/.test(await page.locator('#qs-passage-panel').innerText()));
// 3. open it: dropdown + tick boxes appear
await page.click('#qs-passage-panel button'); await page.waitForTimeout(400);
ok('opening shows the passage picker', (await page.locator('#qs-passage-pick').count())===1);
ok('opening shows a tick box on each question (4)', (await page.locator('.qs-passage-check').count())===4, String(await page.locator('.qs-passage-check').count()));
// 4. link the two loose questions to the existing passage and confirm
const opt=await page.locator('#qs-passage-pick option').allTextContents(); const pickIdx=opt.findIndex(t=>/Comprehension passage|passage/i.test(t) && !/Choose|No passages/.test(t));
await page.selectOption('#qs-passage-pick',{index:pickIdx>0?pickIdx:1});
const boxes=page.locator('.qs-passage-check'); await boxes.nth(2).check(); await boxes.nth(3).check();
await page.click('text=Link ticked questions'); await page.waitForTimeout(1800);
const badges=await page.locator('#qs-question-list').innerText();
ok('after linking, all questions are on the passage so the panel goes away again', (await panel())===0, 'panel count '+(await panel()));
ok('no JavaScript errors', errs.length===0, JSON.stringify(errs));
await b.close(); console.log(`\n${pass} passed, ${fail} failed`);
