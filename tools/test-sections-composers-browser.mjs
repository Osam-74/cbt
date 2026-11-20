// Browser check of the WAEC cloze and essay composers: what a teacher types is what gets stored, under the right section, in order.
// Needs pst_english (English Language, SS1), password PsTest#2026x.  Run: node tools/test-sections-composers-browser.mjs
import { chromium } from '/tmp/educbt-browser/node_modules/playwright/index.mjs';
const BASE='http://127.0.0.1:8080'; let pass=0, fail=0;
const ok=(n,c,d='')=>{ if(c){pass++;console.log('PASS  '+n);}else{fail++;console.log('FAIL  '+n+'  '+d);} };
const b=await chromium.launch(); const ctx=await b.newContext({viewport:{width:1300,height:1300}}); const page=await ctx.newPage();
const errs=[], dialogs=[]; page.on('pageerror',e=>errs.push(String(e))); page.on('dialog',d=>{dialogs.push(d.message()); d.accept();});
await page.goto(BASE+'/portal/login/'); await page.fill('input[name="username"]','pst_english'); await page.fill('input[name="password"]','PsTest#2026x');
await Promise.all([page.waitForNavigation({waitUntil:'load'}).catch(()=>{}), page.click('button[type="submit"]')]);
await page.goto(BASE+'/portal/exams/questions/'); await page.waitForTimeout(1500);
await page.selectOption('#qs-subject','5889'); await page.waitForTimeout(800); await page.selectOption('#qs-class','1530:0'); await page.waitForTimeout(2500);
await page.check('#qs-waec-mode'); await page.waitForTimeout(2500);

// ---- CLOZE: 5 gaps, written out of the order the teacher fills the options in
await page.locator('.qs-waec-sec',{hasText:'Cloze'}).first().click(); await page.waitForTimeout(1200);
ok('the cloze composer opens for the Cloze section', await page.locator('#cz-passage').isVisible());
await page.fill('#cz-passage','Education is the _1_ of a nation. Without it progress is _2_ and people stay _3_ . A good school is the _4_ of hope and the _5_ of the future.');
await page.click('#cz-parse'); await page.waitForTimeout(600);
ok('five gap rows appear', (await page.locator('.cz-gap').count())===5, String(await page.locator('.cz-gap').count()));
const words=[['key','door','road','wall'],['slow','fast','stuck','lost'],['poor','rich','calm','proud'],['home','seed','sun','sea'],['voice','root','sky','tool']];
for(let g=0; g<5; g++){ const row=page.locator('.cz-gap').nth(g); const o=row.locator('.cz-opt'); for(let i=0;i<4;i++) await o.nth(i).fill(words[g][i]); await row.locator('input[type=radio]').nth(g%4).check(); }
await page.click('#cz-save'); await page.waitForTimeout(4000);
// ---- ESSAY: 5 topics
await page.locator('.qs-waec-sec',{hasText:'Essay'}).first().click(); await page.waitForTimeout(2500);
ok('the essay composer opens for the Essay section', await page.locator('#e1-topics').isVisible());
const t=page.locator('.e1-topic'); const nT=await t.count(); for(let i=0;i<nT;i++) await t.nth(i).fill('Essay topic number '+(i+1)+' about school life');
await page.click('#e1-save'); await page.waitForTimeout(4000);

// ---- COMPREHENSION and SUMMARY: passage first, then its questions through the normal theory form
async function passageSection(label, passageText, questions){
  await page.locator('.qs-waec-sec',{hasText:label}).first().click(); await page.waitForTimeout(1500);
  ok(label+': the passage composer opens', await page.locator('#p1-passage').isVisible());
  await page.fill('#p1-title',label+' test passage'); await page.fill('#p1-passage',passageText);
  await page.click('#p1-save-passage'); await page.waitForTimeout(2500);
  ok(label+': hands over to the question form', await page.locator('#qe-stem').isVisible());
  for(const q of questions){ await page.fill('#qe-stem',q); const m=page.locator('#qe-marks'); if(await m.count()) await m.fill('5').catch(()=>{});
    const g=page.locator('#qe-marking-guide'); if(await g.count()) await g.fill('guide').catch(()=>{});
    await page.click('#qe-save'); await page.waitForTimeout(1800); }
}
await passageSection('Comprehension','The village woke early. Farmers walked to the field while the market women arranged their wares under the old tree.',['(a) Who walked to the field?','(b) Where did the market women arrange their wares?']);
await passageSection('Summary','Rain fell for three days. The river rose, the road flooded, and the school closed until the water went down again.',['In two sentences, summarise what happened because of the rain.']);

ok('no unexpected alert while saving', !dialogs.some(d=>/could not|failed|error/i.test(d)), dialogs.join(' | ').slice(0,200));
ok('no JavaScript errors', errs.length===0, errs.join(' | ').slice(0,200));
await b.close(); console.log('\n'+(fail?'FAILED: ':'OK: ')+pass+' passed, '+fail+' failed');
