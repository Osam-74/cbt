// usage: node tools/shot.mjs <user> <path> <out.png> [clickSelector] [fullPage] [width]
import { chromium } from '/tmp/educbt-browser/node_modules/playwright/index.mjs';
const [,, user, path, out, click, full, width] = process.argv;
const BASE='http://127.0.0.1:8080'; const b=await chromium.launch(); const page=await (await b.newContext({viewport:{width:+(width||1300),height:900}})).newPage();
await page.goto(BASE+'/portal/login/'); await page.fill('input[name="username"]',user); await page.fill('input[name="password"]','PsTest#2026x');
await Promise.all([page.waitForNavigation({waitUntil:'load'}).catch(()=>{}), page.click('button[type="submit"]')]);
await page.goto(BASE+path); await page.waitForTimeout(1200);
if (click && click!=='-') { await page.locator(click).first().click(); await page.waitForTimeout(600); }
await page.screenshot({path:out, fullPage: full!=='0'}); await b.close();
