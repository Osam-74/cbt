// Passage pencil + delete in the Question Bank, the removed timetable sentence, and the class teacher's population chart.
// Run: node tools/test-passage-chart-browser.mjs <setId> <passageId>   (after tools/setup-passage-chart-fixtures.php)
import { chromium } from '/tmp/educbt-browser/node_modules/playwright/index.mjs';
const [SET, PASS] = process.argv.slice(2);
const BASE = 'http://127.0.0.1:8080', PW = 'ZpcTest#2026x';
let pass = 0, fail = 0; const ok = (n, c, d = '') => { if (c) pass++; else { fail++; console.log('FAIL ', n, d); } };
const browser = await chromium.launch();
async function login(user, vp = { width: 1300, height: 1100 }) {
  const ctx = await browser.newContext({ viewport: vp }); const page = await ctx.newPage();
  const errs = []; page.on('pageerror', e => errs.push(String(e).slice(0, 160))); page.errs = errs; page.dialogs = [];
  page.on('dialog', d => { page.dialogs.push(d.message()); d.accept(); });
  await page.goto(BASE + '/portal/login/'); await page.fill('input[name="username"]', user); await page.fill('input[name="password"]', PW);
  await Promise.all([page.waitForNavigation({ waitUntil: 'load' }).catch(() => {}), page.click('button[type="submit"]')]);
  return page;
}
const bars = async p => (await p.$$eval('.edu-card svg title, .edu-card svg [aria-label]', n => n.length));
const popText = async p => { const c = p.locator('.edu-card', { hasText: /Student population/ }); return (await c.count()) ? (await c.first().innerText()) + ' ' + (await c.first().innerHTML()) : ''; };

// ───────── class teachers and the chart ─────────
const a = await login('zpc_ct_a'); await a.goto(BASE + '/portal/teacher/'); 
let t = await popText(a);
ok('a class teacher sees a "Student population" card', /Student population in my class/.test(t), t.slice(0, 80));
ok('...for one class the heading is singular', /in my class\b/.test(t) && !/my classes/.test(t));
ok('...it shows their class ZPC A', /ZPC A/.test(t));
ok('...and NOT another class (ZPC B)', !/ZPC B/.test(t));
ok('...nor any real class (SS1A, SS1B, JSS)', !/SS1A|SS1B|JSS1|SS 1/.test(t));
ok('...with 3 students in the numbers', /\b3\b/.test(t));
ok('...2 boys, 1 girl, 3 in all, in the screen-reader table', await a.evaluate(() => { const r = [...document.querySelectorAll('.edu-card table tbody tr')].find(x => /ZPC A/.test(x.textContent)); return !!r && [...r.querySelectorAll('td')].map(c => c.textContent.trim()).join(',') === '2,1,3'; }));
ok('...and that table has no other class in it', await a.evaluate(() => [...document.querySelectorAll('.edu-card table tbody tr')].filter(r => /Student population|Male/.test(r.closest('.edu-card').textContent)).every(r => /ZPC A/.test(r.textContent))));
ok('...no script errors', a.errs.length === 0, a.errs.join('|'));
const ab = await login('zpc_ct_ab'); await ab.goto(BASE + '/portal/teacher/'); t = await popText(ab);
ok('two classes: heading is plural', /Student population in my classes/.test(t));
ok('...shows both ZPC A and ZPC B', /ZPC A/.test(t) && /ZPC B/.test(t));
ok('...counts the student with no gender stated (5 in all)', /\b5\b/.test(t));
ok('...still no real classes', !/SS1A|SS1B|JSS1/.test(t));
const sj = await login('zpc_subject'); await sj.goto(BASE + '/portal/teacher/'); t = await popText(sj);
ok('a subject teacher who is nobody\'s class teacher has NO population card', t === '', t.slice(0, 60));
ok('...and the page does not mention other classes\' numbers', !/ZPC B/.test(await sj.content()));
const pr = await login('zpc_principal'); await pr.goto(BASE + '/portal/school/'); t = await popText(pr);
ok('the principal still sees every class', /ZPC A/.test(t) && /ZPC B/.test(t) && /SS1A/.test(t), t.slice(0, 120));
// a class teacher cannot read someone else\'s class by editing the address
const probe = await a.goto(BASE + '/portal/teacher/?class=' + 'x');
ok('a class teacher\'s page does not take a class from the address', !/ZPC B/.test(await popText(a)));

// ───────── timetable sentence is gone, the form is not ─────────
await pr.goto(BASE + '/portal/calendar/timetable/');
const tb = await pr.locator('body').innerText();
ok('the "Start from a typical school day" sentence is gone', !/Start from a typical school day/i.test(tb) && !/Lessons begin at 08:15, each period is 40 minutes/.test(tb));
ok('...and so is the rest of that sentence', !/You can change any of it afterwards/.test(tb));
const hasPeriods = await pr.locator('.tt-preset').count();
if (hasPeriods) { ok('the create-a-school-day form is still there', (await pr.locator('.tt-preset input[name="day_start"]').count()) === 1 && (await pr.locator('.tt-preset button[type="submit"]').innerText()) === 'Create this school day'); } else { console.log('NOTE  school day already created on this site; the empty-state form not shown'); }
ok('timetable: no script errors', pr.errs.length === 0, pr.errs.join('|'));

// ───────── passages: pencil and bin in the Question Bank ─────────
async function openSet(page) {
  await page.goto(BASE + '/portal/exams/questions/'); await page.waitForTimeout(1500);
  await page.selectOption('#qs-subject', { index: 1 }); await page.waitForTimeout(900);
  await page.selectOption('#qs-class', { index: 1 }); await page.waitForTimeout(900);
  await page.locator('button.qs-type-btn[data-type="objective"]').click().catch(() => {}); await page.waitForTimeout(3000);
}
const q = await login('zpc_subject');
// The Question Bank finds a set from subject, class level and exam type, not from an address.
await q.goto(BASE + '/portal/exams/questions/'); await q.waitForTimeout(1500);
await q.selectOption('#qs-subject', { index: 1 }); await q.waitForTimeout(900);
await q.selectOption('#qs-class', { index: 1 }); await q.waitForTimeout(900);
await q.locator('button.qs-type-btn[data-type="objective"]').click().catch(() => {}); await q.waitForTimeout(3000);
const list = q.locator('#qs-passage-list');
ok('the passage list is on the Question Bank screen', (await list.count()) === 1, 'url ' + q.url());
if (await list.count()) {
  const row = list.locator('li', { hasText: 'ZPC River passage' });
  ok('the passage is listed with how many questions use it', (await row.count()) === 1 && /2 questions here/.test(await row.innerText()), await list.innerText());
  ok('it has a pencil (edit) button', (await row.locator('.qs-pass-edit').count()) === 1);
  ok('it has a bin (delete) button', (await row.locator('.qs-pass-del').count()) === 1);
  ok('the buttons have accessible names', /Edit passage/.test(await row.locator('.qs-pass-edit').getAttribute('aria-label')) && /Delete passage/.test(await row.locator('.qs-pass-del').getAttribute('aria-label')));
  // edit
  await row.locator('.qs-pass-edit').click(); await q.waitForSelector('#qpe-title');
  ok('the pencil opens an edit box filled with the passage', (await q.inputValue('#qpe-title')) === 'ZPC River passage' && /river ran quietly/.test(await q.inputValue('#qpe-body')) && (await q.inputValue('#qpe-instr')) === 'Read it');
  await q.fill('#qpe-title', ''); await q.click('#qpe-save'); await q.waitForTimeout(700);
  ok('a blank title is refused with a message and the box stays open', (await q.locator('#qpe-err').isVisible()) && (await q.locator('#qpe-title').count()) === 1, await q.locator('#qpe-err').innerText().catch(() => ''));
  await q.fill('#qpe-title', 'ZPC River passage (edited)'); await q.fill('#qpe-body', 'The river ran loudly past the mill.');
  await q.click('#qpe-save'); await q.waitForTimeout(1800);
  ok('saving closes the box', (await q.locator('#qs-pass-modal').count()) === 0);
  ok('the list shows the new title', /edited/.test(await q.locator('#qs-passage-list').innerText()));
  await openSet(q);
  ok('the edit is still there after a reload', /ZPC River passage \(edited\)/.test(await q.locator('#qs-passage-list').innerText().catch(() => '')));
  // delete: warning first, cancelling changes nothing
  const row2 = q.locator('#qs-passage-list li', { hasText: 'edited' });
  await row2.locator('.qs-pass-del').click(); await q.waitForSelector('#qpd-cancel');
  const warn = await q.locator('#qs-pass-modal').innerText();
  ok('the bin warns that the questions on it will be deleted', /All 2 questions already written on this passage will be deleted with it/.test(warn), warn.slice(0, 200));
  ok('...says it cannot be undone', /cannot be undone/.test(warn));
  ok('...and the button names what will go', /Delete passage and 2 questions/.test(warn));
  await q.click('#qpd-cancel'); await q.waitForTimeout(500);
  ok('keeping it closes the box and deletes nothing', (await q.locator('#qs-pass-modal').count()) === 0 && /edited/.test(await q.locator('#qs-passage-list').innerText()));
  // confirm
  await q.locator('#qs-passage-list li', { hasText: 'edited' }).locator('.qs-pass-del').click(); await q.waitForSelector('#qpd-go');
  await q.click('#qpd-go'); await q.waitForTimeout(2500);
  ok('after confirming the passage is gone from the list', (await q.locator('#qs-passage-list').count()) === 0 || !/edited/.test(await q.locator('#qs-passage-list').innerText()));
  ok('its 2 questions are gone from the set', !/ZPC q1|ZPC q2/.test(await q.locator('body').innerText()));
  ok('the loose question stayed', /ZPC loose/.test(await q.locator('body').innerText()));
  await openSet(q);
  ok('still gone after a reload', !/ZPC q1|ZPC q2/.test(await q.locator('body').innerText()) && /ZPC loose/.test(await q.locator('body').innerText()));
}
ok('question bank: no script errors', q.errs.length === 0, q.errs.join('|'));
console.log(`\n${fail ? 'FAILED' : 'OK'}: ${pass} passed, ${fail} failed`);
await browser.close(); process.exit(fail ? 1 : 0);
