// Calendar defaults, term dates, overrides and the notification bell, as a real browser sees them.
// Run: node tools/test-calendar-defaults-browser.mjs <sessionId> <term1> <term2> <term3>   (after tools/setup-calendar-default-fixtures.php)
import { chromium } from '/tmp/educbt-browser/node_modules/playwright/index.mjs';
const [SESS, T1, T2, T3] = process.argv.slice(2);
const BASE = 'http://127.0.0.1:8080', PW = 'ZcdTest#2026x';
let pass = 0, fail = 0;
const ok = (n, c, d = '') => { if (c) pass++; else { fail++; console.log('FAIL ', n, d); } };
const browser = await chromium.launch();
async function login(user, vp = { width: 1300, height: 1100 }) {
  const ctx = await browser.newContext({ viewport: vp }); const page = await ctx.newPage();
  const errs = []; page.on('pageerror', e => errs.push(String(e).slice(0, 160))); page.errs = errs;
  await page.goto(BASE + '/portal/login/'); await page.fill('input[name="username"]', user); await page.fill('input[name="password"]', PW);
  await Promise.all([page.waitForNavigation({ waitUntil: 'load' }).catch(() => {}), page.click('button[type="submit"]')]);
  return page;
}
// Weekdays below are checked: 2090-09-04 is a Monday, 2090-12-15 a Friday, 2091-01-08 a Monday.
const T1_START = '2090-09-04', T1_END = '2090-12-15', NEW_START = '2090-09-11';   // a Monday a week later
const FRI = '2090-09-08', SAT = '2090-09-09', SUN = '2090-09-10', TUE = '2090-09-05', BEFORE = '2090-09-01';
const OCT_MON = '2090-10-02', OCT_TUE = '2090-10-03', OCT_WED = '2090-10-04', OCT_SAT = '2090-10-07', OCT_SUN = '2090-10-08', OCT_FRI = '2090-10-13', OCT_SAT2 = '2090-10-14';
const V_TUE = '2090-09-12', V_SAT = '2090-09-16';   // inside the term AFTER the principal moved its resumption to 11 Sep
const T2_START = '2091-01-08', T2_SAT = '2091-01-13';
const cal = (m, extra = '') => `${BASE}/portal/calendar/?session=${SESS}&term=${T1}&m=${m}${extra}`;
const cell = (page, d) => page.locator(`.cal-day[data-date="${d}"]`);
const cls = async (page, d) => (await cell(page, d).first().getAttribute('class')) || '';

// ───────── principal ─────────
const p = await login('zcd_principal');
// 1. a term from 3 Sep to 14 Dec 2090: weekdays are school days, weekends are weekends, with NO setup done by anyone
await p.goto(cal('2090-09')); 
ok('the term/session bar is above the calendar', (await p.locator('#cal-termbar').count()) === 1 && await p.evaluate(() => document.querySelector('#cal-termbar').compareDocumentPosition(document.querySelector('.cal-grid')) & 4) > 0);
ok('resumption date is filled from the term', (await p.inputValue('input[name="starts_on"]')) === T1_START);
ok('closing date is filled from the term', (await p.inputValue('input[name="ends_on"]')) === T1_END);
ok('Mon 4 Sep (resumption) is a school day', (await cls(p, T1_START)).includes('dflt-school_day'));
ok('Fri 8 Sep is a school day', (await cls(p, FRI)).includes('dflt-school_day'));
ok('Sat 9 Sep is a weekend', (await cls(p, SAT)).includes('dflt-weekend'));
ok('Sun 10 Sep is a weekend', (await cls(p, SUN)).includes('dflt-weekend'));
ok('1 Sep is before the term and has no default', !/dflt-/.test(await cls(p, BEFORE)));
ok('a school day says "School day" in words', /school day/i.test(await cell(p, TUE).innerText()));
ok('a weekend says "Weekend" in words', /weekend/i.test(await cell(p, SAT).innerText()));
// every weekday of the term, every weekend of the term, checked in two months
let bad = [];
for (const m of ['2090-09', '2090-10', '2090-11', '2090-12']) {
  await p.goto(cal(m));
  const days = await p.$$eval('.cal-day', els => els.map(e => [e.dataset.date, e.className]));
  for (const [d, c] of days) {
    if (d < T1_START || d > T1_END) { if (/dflt-/.test(c)) bad.push(d + ' shaded outside term'); continue; }
    const dow = new Date(d + 'T00:00:00Z').getUTCDay(); const want = (dow === 0 || dow === 6) ? 'dflt-weekend' : 'dflt-school_day';
    if (!c.includes(want)) bad.push(d + ' want ' + want);
  }
}
ok('every date from resumption to closing has the right default, none outside', bad.length === 0, bad.slice(0, 4).join('; '));
await p.goto(cal('2090-12'));
ok('the closing day (Fri 15 Dec) is a school day', (await cls(p, T1_END)).includes('dflt-school_day'));
ok('the day after closing (Sat 16 Dec) has no default', !/dflt-/.test(await cls(p, '2090-12-16')));
ok('a Monday in the break (18 Dec) has no default', !/dflt-/.test(await cls(p, '2090-12-18')));
ok('the key lists the states', /Weekend/.test(await p.locator('.cal-legend').innerText()) && /Public holiday/.test(await p.locator('.cal-legend').innerText()));

// 2. override a weekday to Public Holiday, in one step
await p.goto(cal('2090-10', '&d=' + OCT_MON));
ok('the panel names the date as a regular academic day', /regular academic day/i.test(await p.locator('.cal-daystate').innerText()));
await p.selectOption('.cal-markday select[name="category"]', 'public_holiday'); await p.fill('.cal-markday input[name="title"]', 'Independence Day');
await Promise.all([p.waitForNavigation({ waitUntil: 'load' }).catch(() => {}), p.click('.cal-markday button[type="submit"]')]);
await p.goto(cal('2090-10', '&d=' + OCT_MON));
ok('the date is now shaded as a public holiday', (await cls(p, OCT_MON)).includes('off-public_holiday'));
ok('...and says so in words', /public holiday/i.test(await cell(p, OCT_MON).innerText()));
ok('the panel says it was changed from a regular day', /changed from a regular academic day/i.test(await p.locator('.cal-daystate').innerText()));
ok('its name is on the date', /Independence Day/.test(await p.locator('#cal-day-panel').innerText()));
ok('the neighbouring day is untouched', (await cls(p, OCT_TUE)).includes('dflt-school_day') && !/off-/.test(await cls(p, OCT_TUE)));
// 3. a weekend can be turned into a school day's opposite too: a Saturday special event does not change it to a holiday
await p.goto(cal('2090-10', '&d=' + OCT_SAT));
await p.selectOption('.cal-markday select[name="category"]', 'school_event'); await p.fill('.cal-markday input[name="title"]', 'Inter-house sports');
await Promise.all([p.waitForNavigation({ waitUntil: 'load' }).catch(() => {}), p.click('.cal-markday button[type="submit"]')]);
await p.goto(cal('2090-10', '&d=' + OCT_SAT));
ok('a Special Event on a Saturday shows as a chip', /Inter-house sports/.test(await cell(p, OCT_SAT).innerText()));
ok('a Special Event does not turn the day into a holiday', !/off-/.test(await cls(p, OCT_SAT)));
// 4. mid-term break and other non-instructional
for (const [d, k, label] of [['2090-10-23', 'mid_term_break', 'Mid-term break'], ['2090-10-24', 'non_instructional', 'Other non-instructional day'], ['2090-10-25', 'school_holiday', 'School holiday']]) {
  await p.goto(cal('2090-10', '&d=' + d)); await p.selectOption('.cal-markday select[name="category"]', k);
  await Promise.all([p.waitForNavigation({ waitUntil: 'load' }).catch(() => {}), p.click('.cal-markday button[type="submit"]')]);
  await p.goto(cal('2090-10', '&d=' + d));
  ok(`${label} shades the date`, (await cls(p, d)).includes('off-' + k));
}
// 5. restore the default
await p.goto(cal('2090-10', '&d=' + OCT_MON));
const restore = p.locator('#cal-day-panel button', { hasText: 'Restore default' });
ok('the public holiday offers "Restore default"', (await restore.count()) === 1);
p.once('dialog', d => d.accept());
await Promise.all([p.waitForNavigation({ waitUntil: 'load' }).catch(() => {}), restore.first().click()]);
await p.goto(cal('2090-10', '&d=' + OCT_MON));
ok('after restoring, 2 Oct is a regular school day again', (await cls(p, OCT_MON)).includes('dflt-school_day') && !/off-/.test(await cls(p, OCT_MON)));
ok('the panel says it is set automatically again', /Set automatically from the term dates/.test(await p.locator('.cal-daystate').innerText()));
// 6. override a weekend date and restore it
await p.goto(cal('2090-10', '&d=' + OCT_SAT2));
await p.selectOption('.cal-markday select[name="category"]', 'non_instructional');
await Promise.all([p.waitForNavigation({ waitUntil: 'load' }).catch(() => {}), p.click('.cal-markday button[type="submit"]')]);
await p.goto(cal('2090-10', '&d=' + OCT_SAT2));
ok('a weekend can be overridden and says it was changed from weekend', /Changed from weekend/.test(await p.locator('.cal-daystate').innerText()));
p.once('dialog', d => d.accept());
await Promise.all([p.waitForNavigation({ waitUntil: 'load' }).catch(() => {}), p.locator('#cal-day-panel button', { hasText: 'Restore default' }).first().click()]);
await p.goto(cal('2090-10', '&d=' + OCT_SAT2));
ok('...and returns to weekend when restored', (await cls(p, OCT_SAT2)).includes('dflt-weekend'));

// 7. change the term dates: the defaults follow, with no per-date setup
await p.goto(cal('2090-09'));
await p.fill('input[name="starts_on"]', NEW_START); 
await Promise.all([p.waitForNavigation({ waitUntil: 'load' }).catch(() => {}), p.click('.cal-termdates button[type="submit"]')]);
ok('saving shows a confirmation', /Term dates saved/.test(await p.locator('body').innerText()));
await p.goto(cal('2090-09'));
ok('the form shows the new resumption date', (await p.inputValue('input[name="starts_on"]')) === NEW_START);
ok('4 Sep is no longer in the term', !/dflt-/.test(await cls(p, T1_START)));
ok('11 Sep is the first school day', (await cls(p, NEW_START)).includes('dflt-school_day'));
const db = await p.evaluate(async () => 0);
// 8. refusals
await p.fill('input[name="ends_on"]', BEFORE);
await Promise.all([p.waitForNavigation({ waitUntil: 'load' }).catch(() => {}), p.click('.cal-termdates button[type="submit"]')]);
ok('a closing date before resumption is refused', /cannot be before the resumption/.test(await p.locator('body').innerText()));
await p.goto(cal('2090-09'));
ok('...and nothing changed', (await p.inputValue('input[name="ends_on"]')) === T1_END);
await p.fill('input[name="ends_on"]', '2091-01-20');
await Promise.all([p.waitForNavigation({ waitUntil: 'load' }).catch(() => {}), p.click('.cal-termdates button[type="submit"]')]);
ok('dates overlapping another term are refused', /overlap/i.test(await p.locator('body').innerText()), (await p.locator('.educbt-card[role=alert]').allInnerTexts()).join('|'));
// 9. choosing another term shows its own dates
await p.goto(`${BASE}/portal/calendar/?session=${SESS}&term=${T2}&m=2091-01`);
ok('picking Second Term shows its resumption date', (await p.inputValue('input[name="starts_on"]')) === T2_START);
ok('...and its dates are shaded', (await cls(p, T2_START)).includes('dflt-school_day') && (await cls(p, T2_SAT)).includes('dflt-weekend'));
ok('the session picker lists the sessions', (await p.locator('select[name="session"] option').count()) >= 2);
// 10. the bell
ok('the bell links to the same address as the menu', await p.evaluate(() => { const b = document.querySelector('.educbt-bell'); return b && new URL(b.href).pathname === '/portal/comms/'; }));
ok('the bell says how many are unread', /Notifications, \d+ unread/.test(await p.getAttribute('.educbt-bell', 'aria-label')));
const menu = await p.$$eval('a', as => as.filter(a => /^Communications$/.test(a.textContent.trim())).map(a => new URL(a.href).pathname));
ok('the Communications menu opens the same address the bell does', menu.includes('/portal/comms/'), JSON.stringify(menu));
await p.goto(BASE + '/portal/account/notifications/?open=999');
ok('the old address sends you to the new one and keeps ?open', new URL(p.url()).pathname === '/portal/comms/' && new URL(p.url()).searchParams.get('open') === '999', p.url());
ok('the inbox opens at the new address', /Notifications/.test(await p.locator('body').innerText()));
ok('the principal page had no script errors', p.errs.length === 0, p.errs.join('|'));

// ───────── teacher and student: they see the shading but cannot change anything ─────────
// the calendar must be published for them
await p.goto(cal('2090-09')); 
if (await p.locator('button[value="published"]').count()) { p.once('dialog', d => d.accept()); await Promise.all([p.waitForNavigation({ waitUntil: 'load' }).catch(() => {}), p.click('button[value="published"]')]); }
for (const who of ['zcd_teacher', 'zcd_student']) {
  const v = await login(who);
  await v.goto(cal('2090-09', '&d=' + V_TUE));
  const body = await v.locator('body').innerText();
  ok(`${who}: sees the weekdays shaded`, (await cls(v, V_TUE)).includes('dflt-school_day'));
  ok(`${who}: sees the weekend shaded`, (await cls(v, V_SAT)).includes('dflt-weekend'));
  ok(`${who}: has no term-date form`, (await v.locator('.cal-termdates').count()) === 0);
  ok(`${who}: has no "change this date" form`, (await v.locator('.cal-markday').count()) === 0);
  ok(`${who}: can read the term dates`, /resumes .*closes/.test(body));
  const r = await v.request.post(`${BASE}/portal/calendar/?session=${SESS}`, { form: { cal_action: 'term_dates', term_id: T1, starts_on: '2090-01-01', ends_on: '2090-12-30', _wpnonce: 'forged' } });
  await p.goto(cal('2090-09'));
  ok(`${who}: a forged term-date post changes nothing`, (await p.inputValue('input[name="starts_on"]')) === NEW_START);
  ok(`${who}: no script errors`, v.errs.length === 0, v.errs.join('|'));
}
// 11. phone widths: the term bar and cells stay inside the screen
for (const w of [390, 320]) {
  const m = await login('zcd_principal', { width: w, height: 900 });
  await m.goto(cal('2090-10', '&d=' + OCT_WED));
  ok(`[${w}px] no sideways scrolling`, await m.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1), await m.evaluate(() => document.documentElement.scrollWidth + ' vs ' + window.innerWidth));
  ok(`[${w}px] date inputs are inside the screen`, await m.evaluate(() => [...document.querySelectorAll('.cal-termdates input, .cal-markday select')].every(e => e.getBoundingClientRect().right <= window.innerWidth + 1)));
  await m.screenshot({ path: `/tmp/cal_defaults_${w}.png`, fullPage: true });
}
await p.goto(cal('2090-10', '&d=' + OCT_WED)); await p.screenshot({ path: '/tmp/cal_defaults_desktop.png', fullPage: true });
console.log(`\n${fail ? 'FAILED' : 'OK'}: ${pass} passed, ${fail} failed`);
await browser.close(); process.exit(fail ? 1 : 0);
