// Browser check: questions PASTED into a WAEC section are filed under that section and counted by the panel.
// Needs pst_english (English Language, SS1), password PsTest#2026x.  Run: node tools/test-sections-paste-browser.mjs
import { chromium } from '/tmp/educbt-browser/node_modules/playwright/index.mjs';
import { wipeQuestions } from './fixtures.mjs';
const BASE='http://127.0.0.1:8080'; let pass=0, fail=0;
const ok=(n,c,d='')=>{ if(c){pass++;console.log('PASS  '+n);}else{fail++;console.log('FAIL  '+n+'  '+d);} };
wipeQuestions(); // this test starts from an empty bank: the page creates the set on the first paste
const b=await chromium.launch(); const ctx=await b.newContext({viewport:{width:1300,height:1300}}); const page=await ctx.newPage();
const errs=[], dialogs=[]; page.on('pageerror',e=>errs.push(String(e))); page.on('dialog',d=>{dialogs.push(d.message()); d.accept();});
await page.goto(BASE+'/portal/login/'); await page.fill('input[name="username"]','pst_english'); await page.fill('input[name="password"]','PsTest#2026x');
await Promise.all([page.waitForNavigation({waitUntil:'load'}).catch(()=>{}), page.click('button[type="submit"]')]);
await page.goto(BASE+'/portal/exams/questions/'); await page.waitForTimeout(1500);
await page.selectOption('#qs-subject','5889'); await page.waitForTimeout(800); await page.selectOption('#qs-class','1530:0'); await page.waitForTimeout(2500);
await page.check('#qs-waec-mode'); await page.waitForTimeout(2500);
const count=async(label)=>{ const t=await page.locator('.qs-waec-sec',{hasText:label}).first().innerText(); const m=t.match(/(\d+)\s*\/\s*(\d+)/); return m?+m[1]:null; };
async function paste(label, text){
  await page.locator('.qs-waec-sec',{hasText:label}).first().click(); await page.waitForTimeout(1200);
  await page.selectOption('#qs-method','paste'); await page.waitForTimeout(800);
  await page.fill('#qs-paste-area',text); await page.click('#qs-parse-paste'); await page.waitForTimeout(800);
  await page.click('#qs-commit-staging'); await page.waitForTimeout(4000);
}
const mk=(w,n)=>Array.from({length:n},(_,i)=>`${i+1}. ${w} item ${i+1}\nA. one\nB. two\nC. three\nD. four\nAnswer: B\n`).join('\n');
import fs from 'fs';
async function csv(label, rows){
  await page.locator('.qs-waec-sec',{hasText:label}).first().click(); await page.waitForTimeout(1200);
  await page.selectOption('#qs-method','csv'); await page.waitForTimeout(800);
  const f='/tmp/sec_'+label+'.csv'; fs.writeFileSync(f,'question,option_a,option_b,option_c,option_d,correct_option,marks,passage_ref,passage_title,passage_instructions,passage_text\n'+rows.map((q,i)=>`"${q}","a","b","c","d","B","1","","","",""`).join('\n')+'\n');
  await page.setInputFiles('#qs-csv-file',f); await page.waitForTimeout(1500);
  await page.click('#qs-commit-staging'); await page.waitForTimeout(4000);
}
await paste('Synonyms', mk('Synonym',3));
await paste('Vowels', mk('Vowel',2));
ok('Synonyms shows the 3 pasted questions', (await count('Synonyms'))===3, String(await count('Synonyms')));
ok('Vowels shows the 2 pasted questions', (await count('Vowels'))===2, String(await count('Vowels')));
await csv('Antonyms',['CSV antonym 1','CSV antonym 2','CSV antonym 3','CSV antonym 4']);
ok('Antonyms shows the 4 imported questions', (await count('Antonyms'))===4, String(await count('Antonyms')));
ok('Synonyms and Vowels unchanged by the import', (await count('Synonyms'))===3 && (await count('Vowels'))===2);
ok('Idioms (untouched) still 0', (await count('Idioms'))===0, String(await count('Idioms')));
ok('no error alert while saving', !dialogs.some(d=>/could not|failed|error/i.test(d)), dialogs.join(' | ').slice(0,200));
ok('no JavaScript errors', errs.length===0, errs.join(' | ').slice(0,200));
await b.close(); wipeQuestions(); console.log('\n'+(fail?'FAILED: ':'OK: ')+pass+' passed, '+fail+' failed');
