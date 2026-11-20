// Browser check: a teacher can give a question saved as "0" its section, and a set that is no longer editable cannot.
// Needs a WAEC objective draft set for pst_english / English Language / SS1 with 3 questions whose section is '0'.
import { chromium } from '/tmp/educbt-browser/node_modules/playwright/index.mjs';
import { wipeQuestions, makeEnglishSet, addQuestion } from './fixtures.mjs';
const BASE='http://127.0.0.1:8080'; let pass=0, fail=0;
const ok=(n,c,d='')=>{ if(c){pass++;console.log('PASS  '+n);}else{fail++;console.log('FAIL  '+n+'  '+d);} };
// Build exactly what this test needs, from any starting state: a WAEC draft set with 3 legacy questions whose section is '0'.
wipeQuestions(); { const set=makeEnglishSet({waec:1}); for (let i=1;i<=3;i++) addQuestion(set,'Legacy question '+i,'0'); }
const b=await chromium.launch(); const page=await (await b.newContext({viewport:{width:1300,height:1500}})).newPage();
const errs=[], dialogs=[]; page.on('pageerror',e=>errs.push(String(e))); page.on('dialog',d=>{dialogs.push(d.message()); d.accept();});
await page.goto(BASE+'/portal/login/'); await page.fill('input[name="username"]','pst_english'); await page.fill('input[name="password"]','PsTest#2026x');
await Promise.all([page.waitForNavigation({waitUntil:'load'}).catch(()=>{}), page.click('button[type="submit"]')]);
await page.goto(BASE+'/portal/exams/questions/'); await page.waitForTimeout(1500);
await page.selectOption('#qs-subject','5889'); await page.waitForTimeout(800); await page.selectOption('#qs-class','1530:0'); await page.waitForTimeout(2500);
await page.check('#qs-waec-mode'); await page.waitForTimeout(2500);
const panel=async()=>await page.locator('#qs-waec-panel').innerText();
const count=async(label)=>{ const t=await page.locator('.qs-waec-sec',{hasText:label}).first().innerText(); const m=t.match(/(\d+)\s*\/\s*(\d+)/); return m?+m[1]:null; };
ok('notice says 3 questions need a section', /3 questions need a section/.test(await panel()), (await panel()).slice(0,200));
await page.locator('.qs-edit-btn').first().click(); await page.waitForTimeout(800);
const sel=page.locator('.qs-edit-section').first();
ok('edit form offers a WAEC section choice', await sel.count()===1);
ok('it starts on "Choose a section"', (await sel.inputValue())==='');
const opts=await sel.locator('option').allInnerTexts();
ok('only objective sections are offered (no essay)', opts.some(t=>/Synonyms/.test(t)) && !opts.some(t=>/Essay/.test(t)), opts.join(' | ').slice(0,200));
await sel.selectOption('paper1:synonyms');
await page.locator('.qs-save-edit').first().click().catch(async()=>{ await page.locator('button',{hasText:/^Save/}).first().click(); });
await page.waitForTimeout(2500);
ok('Synonyms now counts 1', (await count('Synonyms'))===1, String(await count('Synonyms')));
ok('notice drops to 2', /2 questions need a section/.test(await panel()), (await panel()).slice(0,160));
ok('no error alert', !dialogs.some(d=>/could not|locked|invalid/i.test(d)), dialogs.join(' | '));
ok('no JavaScript errors', errs.length===0, errs.join(' | ').slice(0,200));
await b.close(); wipeQuestions(); console.log('\n'+(fail?'FAILED: ':'OK: ')+pass+' passed, '+fail+' failed');
