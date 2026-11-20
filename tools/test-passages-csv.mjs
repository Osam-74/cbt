// Browser check of CSV import with comprehension passages, against a real WordPress site.
// Needs the pst_english teacher (English Language, SS1) with an empty question set. Run: node tools/test-passages-csv.mjs
import { chromium } from '/tmp/educbt-browser/node_modules/playwright/index.mjs';
import fs from 'fs';
const BASE='http://127.0.0.1:8080'; let pass=0, fail=0;
const ok=(n,c,d='')=>{ if(c){pass++;console.log('PASS  '+n);}else{fail++;console.log('FAIL  '+n+'  '+d);} };
const b=await chromium.launch(); const ctx=await b.newContext({viewport:{width:1300,height:1500}}); const page=await ctx.newPage();
const errs=[]; page.on('pageerror',e=>errs.push(e.message)); const dialogs=[]; page.on('dialog',d=>{dialogs.push(d.message()); d.accept();});
await page.goto(BASE+'/portal/login/'); await page.fill('input[name="username"]','pst_english'); await page.fill('input[name="password"]','PsTest#2026x');
await Promise.all([page.waitForNavigation({waitUntil:'load'}).catch(()=>{}), page.click('button[type="submit"]')]);
await page.goto(BASE+'/portal/exams/questions/'); await page.waitForTimeout(1500);
await page.selectOption('#qs-subject','5889'); await page.waitForTimeout(800); await page.selectOption('#qs-class','1530:0'); await page.waitForTimeout(2500);
await page.selectOption('#qs-method','csv'); await page.waitForTimeout(600);

const P1='Ade woke early to walk to the farm.\n\n"The rain is coming," his mother said.\nHe carried a basket and a small knife.';
const P2='The market opens at six. Traders arrive from far towns, carrying yams, cloth and clay pots.';
const row=(a)=>a.map(x=>'"'+String(x).replace(/"/g,'""')+'"').join(',');
const head='question,option_a,option_b,option_c,option_d,correct_option,marks,passage_ref,passage_title,passage_instructions,passage_text';
const csv='\uFEFF'+[head,
 row(['','','','','','','','P1','The Farm Walk','Read the passage and answer questions 1 to 3.',P1]),
 row(['What did Ade carry?','A hoe','A basket and knife','A drum','A book','B','1','P1','','','']),
 row(['Who warned of rain?','His mother','His father','A trader','A priest','A','1','P1','','','']),
 row(['What time did Ade wake?','Late','Early','At noon','At night','B','1','P1','','','']),
 row(['','','','','','','','P2','Market Day','Answer questions 4 and 5.',P2]),
 row(['When does the market open?','Four','Five','Six','Seven','C','1','P2','','','']),
 row(['What do traders carry?','Yams, cloth and pots','Only fish','Nothing','Cars','A','1','P2','','','']),
 row(['Pick the correct plural: child','childs','children','childes','child','B','1','','','','']),
 row(['This one points at a passage that does not exist','a','b','c','d','A','1','P9','','','']),
].join('\r\n');
fs.writeFileSync('/tmp/passage-import.csv',csv);
await page.setInputFiles('#qs-csv-file','/tmp/passage-import.csv'); await page.waitForTimeout(1000);
const stage=await page.locator('#qs-staging').innerText();
ok('staging shows 7 question rows (the 2 passage rows are not questions)', /7 rows read/.test(stage), stage.slice(0,120));
ok('staging reports 2 passages', /2 passages/.test(stage), stage.slice(0,140));
ok('the orphan passage_ref is blocked with a clear reason', /P9" has no passage/.test(stage));
ok('exactly one row is an error', /1 errors/.test(stage), stage.slice(0,140));
ok('rows show which passage they belong to', (stage.match(/Passage: The Farm Walk/g)||[]).length===3 && (stage.match(/Passage: Market Day/g)||[]).length===2);
await page.screenshot({path:'/app/conversations/6aa0f8fb35533b8915a1d696/shots/csv-staging.png',fullPage:true});
await page.click('#qs-commit-staging'); await page.waitForTimeout(4000);
ok('no alert about failures', !dialogs.some(m=>/could not be saved/.test(m)), JSON.stringify(dialogs));
ok('no JavaScript errors', errs.length===0, JSON.stringify(errs));
await b.close(); console.log(`\n${pass} passed, ${fail} failed`);
