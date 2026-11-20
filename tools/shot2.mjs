// node tools/shot2.mjs <user> <path> <out.png> <selector-to-clip>
import { chromium } from '/tmp/educbt-browser/node_modules/playwright/index.mjs';
const [,, user, path, out, sel] = process.argv;
const BASE='http://127.0.0.1:8080'; const b=await chromium.launch(); const page=await (await b.newContext({viewport:{width:1300,height:1000}})).newPage();
const errs=[]; page.on('pageerror',e=>errs.push(e.message));
await page.goto(BASE+'/portal/login/'); await page.fill('input[name="username"]',user); await page.fill('input[name="password"]','PsTest#2026x');
await Promise.all([page.waitForNavigation({waitUntil:'load'}).catch(()=>{}), page.click('button[type="submit"]')]);
await page.goto(BASE+path); await page.waitForTimeout(1500);
const el=page.locator(sel).first(); console.log('found:',await el.count(), 'js errors:',errs.join('|')||'none');
await el.scrollIntoViewIfNeeded(); await el.screenshot({path:out}); await b.close();
