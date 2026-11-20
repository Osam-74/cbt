// Browser check: the WAEC tick appears for English in a senior level, however the school spelt that level's name,
// and never for a junior level or another subject. Needs pst_english teaching English (5889) in level 1530.
import { chromium } from '/tmp/educbt-browser/node_modules/playwright/index.mjs';
import { execSync } from 'node:child_process';
const BASE='http://127.0.0.1:8080'; let pass=0, fail=0;
const ok=(n,c,d='')=>{ if(c){pass++;console.log('PASS  '+n);}else{fail++;console.log('FAIL  '+n+'  '+d);} };
const sql=q=>execSync(`mysql wp_test -e "${q}"`,{cwd:'/app/conversations/6aa0f8fb35533b8915a1d696/plugin/wp'});
const b=await chromium.launch();
async function visible(name,code,stage){
  sql(`update wp_educbt_class_levels set name='${name}', code='${code}', stage='${stage}' where id=1530`);
  const page=await (await b.newContext({viewport:{width:1300,height:1100}})).newPage(); const errs=[]; page.on('pageerror',e=>errs.push(String(e)));
  await page.goto(BASE+'/portal/login/'); await page.fill('input[name="username"]','pst_english'); await page.fill('input[name="password"]','PsTest#2026x');
  await Promise.all([page.waitForNavigation({waitUntil:'load'}).catch(()=>{}), page.click('button[type="submit"]')]);
  await page.goto(BASE+'/portal/exams/questions/'); await page.waitForTimeout(1200);
  const before=await page.locator('#qs-waec-wrap').isVisible();
  await page.selectOption('#qs-subject','5889'); await page.waitForTimeout(700);
  const noClass=await page.locator('#qs-waec-wrap').isVisible();
  await page.selectOption('#qs-class','1530:0'); await page.waitForTimeout(1500);
  const shown=await page.locator('#qs-waec-wrap').isVisible(); await page.context().close();
  return {before,noClass,shown,errs};
}
try{
  let r=await visible('SS 1','SS1','senior');
  ok('stock "SS 1": tick hidden before a subject and class are chosen', !r.before && !r.noClass);
  ok('stock "SS 1" + English: tick is shown', r.shown);
  r=await visible('SS1A','SS1A','senior');   ok('"SS1A" (used to be hidden): tick is shown', r.shown);
  r=await visible('Class 10 Gold','C10G','senior'); ok('renamed senior level "Class 10 Gold": tick is shown (decided by its stage)', r.shown);
  r=await visible('SS 1','SS1','junior');    ok('a level recorded as junior: tick is hidden', !r.shown);
  r=await visible('JSS 9','JSS9','junior');  ok('"JSS 9": tick is hidden', !r.shown);
  r=await visible('SS 1','SS1','');          ok('no stage recorded, name "SS 1": falls back to the name and shows', r.shown);
  r=await visible('JSS 9','JSS9','');        ok('no stage recorded, name "JSS 9": stays hidden', !r.shown);
  ok('no JavaScript errors', r.errs.length===0, r.errs.join('|'));
} finally { sql(`update wp_educbt_class_levels set name='SS 1', code='SS1', stage='senior' where id=1530`); await b.close(); }
console.log('\n'+(fail?'FAILED: ':'OK: ')+pass+' passed, '+fail+' failed');
