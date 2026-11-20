// Regression for the 3.32.0 bug: the new class-timetable service replaced the exam-timetable one,
// so every page that used the exam timetable (student dashboard, exam start, timetables) crashed.
import { chromium } from '/tmp/educbt-browser/node_modules/playwright/index.mjs';
const BASE='http://127.0.0.1:8080', PW=process.env.PW||'PsTest#2026x';
const USERS=[['pst_student1',['/portal/student/','/portal/student/timetable/']],['DSS001.STF.007',['/portal/exams/timetable/','/portal/calendar/timetable/','/portal/calendar/']]];
const b=await chromium.launch(); let fail=0;
for (const [u,paths] of USERS){ const page=await (await b.newContext({viewport:{width:1200,height:900}})).newPage();
 await page.goto(BASE+'/portal/login/'); await page.fill('input[name="username"]',u); await page.fill('input[name="password"]',PW);
 await Promise.all([page.waitForNavigation({waitUntil:'load'}).catch(()=>{}), page.click('button[type="submit"]')]);
 for (const p of paths){ const r=await page.goto(BASE+p); const t=await page.locator('body').innerText();
  const ok=r.status()<400 && !/critical error/i.test(t) && !/no portal for this account/i.test(t);
  console.log((ok?'PASS ':'FAIL ')+u+' '+p+' ('+r.status()+')'); if(!ok) fail++; } }
await b.close(); process.exit(fail?1:0);
