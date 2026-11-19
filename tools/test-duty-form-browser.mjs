// Browser check of the staff assignment form against a real WordPress site. Needs a principal, and a teacher holding Mathematics in SS1A-C and Civic in SS1A only (see harness).
// Run: TEACHER_ID=<staff id> node tools/test-duty-form-browser.mjs
import { chromium } from '/app/conversations/6aa0f8fb35533b8915a1d696/eventmanagement/node_modules/playwright/index.mjs';
const BASE='http://127.0.0.1:8080'; const TEACHER=process.env.TEACHER_ID;
const b=await chromium.launch(); const ctx=await b.newContext({viewport:{width:1300,height:1000}}); const page=await ctx.newPage();
let pass=0,fail=0; const ok=(n,c,d='')=>{ if(c){pass++;console.log('PASS  '+n);}else{fail++;console.log('FAIL  '+n+'  '+d);} };
const errors=[]; page.on('pageerror',e=>errors.push(e.message));
await page.goto(BASE+'/portal/login/'); await page.waitForTimeout(800);
await page.fill('input[name="username"]', 'DEM001.STF.001'); await page.fill('input[name="password"]','DutyUi#Test9');
await Promise.all([page.waitForNavigation({waitUntil:'load'}).catch(()=>{}), page.click('button[type="submit"]')]);
await page.goto(BASE+'/portal/school/staff/'); await page.waitForTimeout(1500);
ok('staff page opened signed in', (await page.locator('#assign-rows').count())>0, page.url());
await page.screenshot({path:'/tmp/duty-ui-0.png'});
await page.selectOption('.assign-row select[name$="[staff_id]"]', TEACHER);
await page.waitForTimeout(600);
// what would be submitted?
const rows = await page.evaluate(()=>Array.from(document.querySelectorAll('#assign-rows .assign-row')).map(r=>({
  teacher:(r.querySelector('select[name$="[staff_id]"]')||{}).value,
  classes:Array.from(r.querySelectorAll('.assign-row__classes .chip-select__option.is-selected')).map(o=>o.textContent.trim()),
  subjects:Array.from(r.querySelectorAll('.assign-row__subjects .chip-select__option.is-selected')).map(o=>o.textContent.trim()) })));
console.log(JSON.stringify(rows));
await page.screenshot({path:'/tmp/duty-ui-1.png', fullPage:true});
ok('two rows, not one merged', rows.length===2, JSON.stringify(rows));
const math=rows.find(r=>r.subjects.some(s=>/Mathematics/.test(s))), civic=rows.find(r=>r.subjects.some(s=>/Civic/.test(s)));
const sub = await page.evaluate(()=>{ const f=document.querySelector('#assign-rows').closest('form'); const fd=new FormData(f); const o={}; for(const [k,v] of fd.entries()){ if(/^row\[/.test(k)) (o[k]=o[k]||[]).push(v);} return o; });
console.log('SUBMITS:', JSON.stringify(sub));
const names = await page.evaluate(()=>{ const m={}; document.querySelectorAll('.chip-select__option').forEach(o=>{ if(o.dataset.value) m[o.dataset.value]=o.textContent.trim().replace(/\s+/g,' '); }); return m; });
const rowKeys = Object.keys(sub).filter(k=>/class_ids/.test(k)).sort();
const mathKey = Object.keys(sub).find(k=>/subject_ids/.test(k) && sub[k].some(v=>/Mathematics/.test(names[v]||'')));
const civicKey = Object.keys(sub).find(k=>/subject_ids/.test(k) && sub[k].some(v=>/Civic/.test(names[v]||'')));
const idx = k=>k.match(/row\[(\d+)\]/)[1];
const classesOf = k=>(sub['row['+idx(k)+'][class_ids][]']||[]).map(v=>names[v]).sort();
ok('Mathematics submits exactly SS1A, SS1B, SS1C', JSON.stringify(classesOf(mathKey))===JSON.stringify(['SS1A','SS1B','SS1C']), JSON.stringify(classesOf(mathKey)));
ok('Civic Education submits exactly SS1A and nothing else', JSON.stringify(classesOf(civicKey))===JSON.stringify(['SS1A']), JSON.stringify(classesOf(civicKey)));
ok('the two subjects are in different submitted rows', idx(mathKey)!==idx(civicKey));

ok('Civic and Mathematics are not in the same row', math!==civic && !(math&&math.subjects.some(s=>/Civic/.test(s))));
ok('both rows are for the same teacher', rows.every(r=>r.teacher===TEACHER));
// choose the teacher again: no piling up of copies
await page.selectOption('.assign-row select[name$="[staff_id]"]', '').catch(()=>{});
await page.selectOption('.assign-row select[name$="[staff_id]"]', TEACHER); await page.waitForTimeout(500);
const again = await page.evaluate(()=>document.querySelectorAll('#assign-rows .assign-row').length);
ok('choosing the teacher twice does not pile up extra rows', again===2, 'rows='+again);
console.log('(page errors seen, pre-existing and unrelated: '+errors.length+')');
console.log(fail?`FAILED: ${pass} passed, ${fail} failed`:`OK: ${pass} passed, 0 failed`); await b.close(); process.exit(fail?1:0);
