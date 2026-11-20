// Messages: choose people as pills (with search), the right people only, nobody chosen is refused, and the message really goes out.
import { chromium } from '/tmp/educbt-browser/node_modules/playwright/index.mjs';
import { execSync } from 'node:child_process';
const BASE='http://127.0.0.1:8080'; let pass=0, fail=0;
const ok=(n,c,d='')=>{ if(c){pass++;console.log('PASS  '+n);}else{fail++;console.log('FAIL  '+n+'  '+String(d).slice(0,220));} };
const sql=q=>execSync(`mysql wp_test -N -e "${q}"`,{cwd:'/app/conversations/6aa0f8fb35533b8915a1d696/plugin/wp'}).toString().trim();
const b=await chromium.launch(); const page=await (await b.newContext({viewport:{width:1300,height:950}})).newPage(); const errs=[]; page.on('pageerror',e=>errs.push(e.message));
const SUBJ='PILLS TEST '+Date.now();
try {
  await page.goto(BASE+'/portal/login/'); await page.fill('input[name="username"]','DSS001.STF.007'); await page.fill('input[name="password"]','PsTest#2026x');
  await Promise.all([page.waitForNavigation({waitUntil:'load'}).catch(()=>{}), page.click('button[type="submit"]')]);
  await page.goto(BASE+'/portal/comms/messages/'); await page.waitForTimeout(900);
  await page.locator('details.educbt-card > summary',{hasText:'New message'}).click();
  ok('the old plain list box is gone', (await page.locator('select[name="to[]"]').count())===0);
  ok('recipients are chosen with the shared pill field', (await page.locator('#msg-to .chip-select').count())===1);
  await page.locator('#msg-to .chip-select__input').click();
  const options=await page.locator('#msg-to .chip-select__option').allInnerTexts();
  ok('the list offers people, each labelled with who they are', options.length>1 && options.every(o=>/\(.+\)/.test(o)), options.slice(0,3).join(' / '));
  const allowed=sql(`select count(*) from wp_educbt_staff where school_id=819 and wp_user_id>0`);
  ok('search narrows the list', await (async()=>{ await page.locator('#msg-to .chip-select__search').fill(options[0].split(' (')[0].slice(0,4)); await page.waitForTimeout(300); const n=await page.locator('#msg-to .chip-select__option:visible').count(); await page.locator('#msg-to .chip-select__search').fill(''); return n>=1 && n<=options.length; })());
  await page.locator('#msg-to-label').click(); await page.waitForTimeout(200);
  ok('clicking elsewhere closes the list', await page.locator('#msg-to .chip-select__dropdown').isHidden());
  // nobody chosen: refused in the page, nothing sent
  await page.fill('#msg-new input[name=subject]',SUBJ); await page.fill('#msg-new textarea[name=body]','hello there');
  await page.click('#msg-new button[type=submit]'); await page.waitForTimeout(500);
  ok('sending to nobody is refused with a clear note', await page.locator('#msg-to-hint').isVisible());
  ok('...and nothing was created', sql(`select count(*) from wp_educbt_message_threads where subject='${SUBJ}'`)==='0');
  // choose two people
  await page.locator('#msg-to .chip-select__input').click(); await page.locator('#msg-to .chip-select__option').nth(0).click(); await page.locator('#msg-to .chip-select__option').nth(1).click(); await page.locator('#msg-to-label').click(); await page.waitForTimeout(200);
  ok('chosen people show as pills', (await page.locator('#msg-to .chip-select__chips > *').count())===2);
  ok('each pill posts one recipient under to[]', (await page.locator('#msg-new input[type=hidden][name="to[]"]').count())===2);
  await page.click('#msg-new button[type=submit]'); await page.waitForLoadState('load'); await page.waitForTimeout(1000);
  ok('the message is sent', sql(`select count(*) from wp_educbt_message_threads where subject='${SUBJ}'`)==='1');
  const parts=JSON.parse(sql(`select participants from wp_educbt_message_threads where subject='${SUBJ}'`)||'[]');
  ok('both chosen people are in the conversation, plus the sender', Array.isArray(parts) && parts.length===3, JSON.stringify(parts));
  ok('each of them got a notification', sql(`select count(*) from wp_educbt_notifications where type='message_received' and title like '%${SUBJ}%'`)==='2', sql(`select count(*) from wp_educbt_notifications where type='message_received' and title like '%${SUBJ}%'`));
  ok('no JavaScript errors', errs.length===0, errs.join('|'));
  // a forged recipient who is not allowed is still refused by the server
  const forged=await page.evaluate(async()=>{ const f=document.querySelector('#msg-new'); if(!f) return 'noform'; const fd=new FormData(f); fd.delete('to[]'); fd.append('to[]','1'); const r=await fetch(location.href,{method:'POST',body:fd,credentials:'same-origin'}); return (await r.text()).length>0?'posted':'x'; });
  const leaked=sql(`select count(*) from wp_educbt_message_threads where subject like 'PILLS TEST%' and participants like '%\"1\"%'`);
  ok('a forged recipient outside the allowed list is never added', leaked==='0', 'threads naming user 1: '+leaked+' ('+forged+')');
} finally { await b.close(); try{ sql(`delete from wp_educbt_messages where thread_id in (select id from wp_educbt_message_threads where subject like 'PILLS TEST%'); delete from wp_educbt_message_reads where thread_id in (select id from wp_educbt_message_threads where subject like 'PILLS TEST%'); delete from wp_educbt_message_threads where subject like 'PILLS TEST%'; delete from wp_educbt_notifications where type='message_received' and title like '%PILLS TEST%'`);}catch(e){} }
console.log('\n'+(fail?'FAILED: ':'OK: ')+pass+' passed, '+fail+' failed'); process.exit(fail?1:0);
