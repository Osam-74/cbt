// Browser check of the WAEC section panel on the teacher's question page, against a real WordPress site.
// Needs pst_english (English Language, SS1) with password PsTest#2026x. Run: node tools/test-sections-browser.mjs
import { chromium } from '/tmp/educbt-browser/node_modules/playwright/index.mjs';
const BASE='http://127.0.0.1:8080'; let pass=0, fail=0;
const ok=(n,c,d='')=>{ if(c){pass++;console.log('PASS  '+n);}else{fail++;console.log('FAIL  '+n+'  '+d);} };
const b=await chromium.launch(); const ctx=await b.newContext({viewport:{width:1300,height:1200}}); const page=await ctx.newPage();
const errs=[]; page.on('pageerror',e=>errs.push(String(e))); page.on('dialog',d=>d.accept());
await page.goto(BASE+'/portal/login/'); await page.fill('input[name="username"]','pst_english'); await page.fill('input[name="password"]','PsTest#2026x');
await Promise.all([page.waitForNavigation({waitUntil:'load'}).catch(()=>{}), page.click('button[type="submit"]')]);
await page.goto(BASE+'/portal/exams/questions/'); await page.waitForTimeout(1500);
await page.selectOption('#qs-subject','5889'); await page.waitForTimeout(800); await page.selectOption('#qs-class','1530:0'); await page.waitForTimeout(2500);
ok('WAEC mode switch is offered for English', await page.locator('#qs-waec-mode').count()===1 && await page.locator('#qs-waec-wrap').isVisible());
await page.check('#qs-waec-mode'); await page.waitForTimeout(2500);
ok('section panel appears', await page.locator('#qs-waec-panel').isVisible());
const secButtons=async()=>page.locator('.qs-waec-sec');
const count=async(label)=>{ const t=await page.locator('.qs-waec-sec',{hasText:label}).first().innerText(); const m=t.match(/(\d+)\s*\/\s*(\d+)/); return m?[+m[1],+m[2]]:null; };
ok('all 14 sections are listed', (await secButtons()).count && (await page.locator('.qs-waec-sec').count())===14, String(await page.locator('.qs-waec-sec').count()));
ok('panel starts at 0 written', (await page.locator('#qs-waec-panel').innerText()).includes('0 of'));
const shot=async(n)=>page.screenshot({path:'/tmp/sec_'+n+'.png',fullPage:true});

async function writeObjective(label,text){
  await page.locator('.qs-waec-sec',{hasText:label}).first().click(); await page.waitForTimeout(900);
  await page.fill('#qe-stem',text);
  const o=page.locator('#qe-options input[type="text"]'); const n=Math.min(await o.count(),4); for(let i=0;i<n;i++) await o.nth(i).fill('opt '+'ABCD'[i]);
  const r=page.locator('#qe-options input[type="radio"]'); if(await r.count()) await r.first().check().catch(()=>{});
  await page.click('#qe-save'); await page.waitForTimeout(1500);
}
const before=await count('Antonyms'); 
await writeObjective('Antonyms','Antonym of brave 1'); await writeObjective('Antonyms','Antonym of brave 2');
await writeObjective('Synonyms','Synonym of big 1');
await writeObjective('Grammar','Grammar item 1');
const a=await count('Antonyms'), s=await count('Synonyms'), g=await count('Grammar'), idi=await count('Idioms');
ok('Antonyms shows 2 written', a && a[0]===2, JSON.stringify(a));
ok('Synonyms shows 1 written', s && s[0]===1, JSON.stringify(s));
ok('Grammar shows 1 written', g && g[0]===1, JSON.stringify(g));
ok('an untouched section (Idioms) still shows 0', idi && idi[0]===0, JSON.stringify(idi));
ok('header total reads 4 questions written', /4 of \d+ questions written/.test(await page.locator('#qs-waec-panel').innerText()), (await page.locator('#qs-waec-panel').innerText()).slice(0,120));

// Reload the page: counts must come back from what was SAVED, not from page memory.
await page.goto(BASE+'/portal/exams/questions/'); await page.waitForTimeout(1500);
await page.selectOption('#qs-subject','5889'); await page.waitForTimeout(800); await page.selectOption('#qs-class','1530:0'); await page.waitForTimeout(2500);
if(!(await page.locator('#qs-waec-mode').isChecked())) await page.check('#qs-waec-mode'); await page.waitForTimeout(2500);
const a2=await count('Antonyms'), s2=await count('Synonyms'), g2=await count('Grammar');
ok('after a reload Antonyms still 2', a2 && a2[0]===2, JSON.stringify(a2));
ok('after a reload Synonyms still 1', s2 && s2[0]===1, JSON.stringify(s2));
ok('after a reload Grammar still 1', g2 && g2[0]===1, JSON.stringify(g2));
await shot('panel');
ok('no JavaScript errors on the page', errs.length===0, errs.join(' | ').slice(0,200));
await b.close(); console.log('\n'+(fail?'FAILED: ':'OK: ')+pass+' passed, '+fail+' failed');
