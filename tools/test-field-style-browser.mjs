// Every control in a form must look like the rest of the site: same height, border, radius, font size, and the green glow on focus.
// usage: node tools/test-field-style-browser.mjs <user> <path> <formSelector> [clickSelectorBeforeMeasuring]
import { chromium } from '/tmp/educbt-browser/node_modules/playwright/index.mjs';
const [,, user, path, form, pre] = process.argv; const MIN=+(process.env.MIN_FIELDS||8); const BASE='http://127.0.0.1:8080';
const b=await chromium.launch(); const page=await (await b.newContext({viewport:{width:+(process.env.VW||1300),height:1000}})).newPage();
await page.goto(BASE+'/portal/login/'); await page.fill('input[name="username"]',user); await page.fill('input[name="password"]','PsTest#2026x');
await Promise.all([page.waitForNavigation({waitUntil:'load'}).catch(()=>{}), page.click('button[type="submit"]')]);
await page.goto(BASE+path); await page.waitForTimeout(1200);
if (pre) { await page.locator(pre).first().click(); await page.waitForTimeout(500); }
// make hidden conditional rows measurable (time fields hide while "All-day" is ticked)
await page.evaluate(()=>{ const a=document.getElementById('cal-allday'); if(a&&a.checked){a.click();} });
await page.waitForTimeout(300);
const rows=await page.locator(form+' input:not([type=checkbox]):not([type=hidden]):not([type=radio]):not([type=submit]):not(.chip-select__search), '+form+' select, '+form+' textarea').evaluateAll(els=>els.filter(e=>e.offsetParent).map(e=>{const c=getComputedStyle(e),r=e.getBoundingClientRect();return {n:(e.name||e.id||e.type),t:e.tagName.toLowerCase()+(e.type?':'+e.type:''),h:Math.round(r.height),w:Math.round(r.width),b:c.borderTopWidth+' '+c.borderTopColor,rad:c.borderTopLeftRadius,fs:c.fontSize,pad:c.paddingTop+'/'+c.paddingLeft}}));
console.table(rows);
let fail=0; const ok=(n,c,d='')=>{console.log((c?'PASS ':'FAIL ')+n+(c?'':'  '+d)); if(!c) fail++;};
const single=rows.filter(r=>!r.t.startsWith('textarea'));
ok('there are fields to measure', single.length>=MIN, single.length+' found, need '+MIN);
ok('single-line fields share one height', new Set(single.map(r=>r.h)).size===1, [...new Set(single.map(r=>r.h))].join(','));
ok('they share one border', new Set(rows.map(r=>r.b)).size===1, [...new Set(rows.map(r=>r.b))].join(' | '));
ok('they share one corner radius', new Set(rows.map(r=>r.rad)).size===1, [...new Set(rows.map(r=>r.rad))].join(','));
ok('they share one font size', new Set(rows.map(r=>r.fs)).size===1, [...new Set(rows.map(r=>r.fs))].join(','));
// paired columns line up: fields in the same grid row have equal width
const half=rows.filter(r=>r.t!=='textarea' && r.w<700); ok('two-column fields are equal width', new Set(half.map(r=>r.w)).size<=1, [...new Set(half.map(r=>r.w))].join(','));
// glow on focus
const fields=page.locator(form+' input[type=text], '+form+' input[type=time], '+form+' input[type=url], '+form+' select');
let noGlow=[]; const n=await fields.count(); for(let i=0;i<n;i++){ const f=fields.nth(i); if(!(await f.isVisible())) continue; await f.focus(); const s=await f.evaluate(e=>getComputedStyle(e).boxShadow); if(!/rgba?\(20, 83, 45/.test(s)) noGlow.push(await f.evaluate(e=>e.name||e.id)); }
ok('every field gets the green glow when focused', noGlow.length===0, noGlow.join(','));
await b.close(); process.exit(fail?1:0);
