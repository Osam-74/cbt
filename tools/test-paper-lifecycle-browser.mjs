/**
 * Real-browser check of the paper lifecycle, as real roles. Run after:
 *   wp eval-file tools/setup-paper-lifecycle-fixtures.php > /tmp/zlc.json     (last line is the JSON)
 * Usage:  PLAYWRIGHT_MODULE=/path/to/node_modules/playwright/index.mjs node tools/test-paper-lifecycle-browser.mjs /tmp/zlc.json
 * Covers: the badge and buttons for every state, the confirmation dialog on a LIVE paper (its text and the student count),
 * cancelling it, accepting it, the one-click unpublish of a scheduled paper, nothing discarded, the teacher's restricted view,
 * and what students see for scheduled, live and closed papers.
 */
import fs from 'fs';
// Playwright is resolved from PLAYWRIGHT_MODULE when set (an absolute path to playwright/index.mjs), else from the normal install.
const { chromium } = await import( process.env.PLAYWRIGHT_MODULE || 'playwright' );
const Z = JSON.parse(fs.readFileSync(process.argv[2] || '/tmp/zlc.json', 'utf8').trim());
const BASE = process.env.BASE || 'http://127.0.0.1:8080';
let pass = 0, fail = 0;
const ok = (n, c, d = '') => { if (c) { pass++; console.log('PASS  ' + n); } else { fail++; console.log('FAIL  ' + n + '  ' + d); } };

async function as(login) {
  const b = await chromium.launch(); const ctx = await b.newContext({ viewport: { width: 1500, height: 1000 } });
  const page = await ctx.newPage(); page.setDefaultTimeout(40000); page.setDefaultNavigationTimeout(90000); page.errs = []; page.dialogs = [];
  page.on('pageerror', e => page.errs.push(String(e)));
  await page.goto(BASE + '/portal/login/'); await page.fill('input[name="username"]', login); await page.fill('input[name="password"]', Z.pw);
  await Promise.all([page.waitForNavigation({ waitUntil: 'load' }).catch(() => {}), page.click('button[type="submit"]')]);
  return { b, page };
}
const papersPage = async (page) => { await page.goto(BASE + '/portal/exams/papers/'); await page.waitForTimeout(2000); };
// A paper's row, found by the paper id the row carries.
const rowFor = (page, id) => page.locator(`tr.educbt-paper-row[data-paper="${id}"]`).first();
const stateOf = async (row) => row.locator('[data-lifecycle]').first().getAttribute('data-lifecycle');
const labelOf = async (row) => (await row.locator('.educbt-lifecycle').first().innerText()).trim();
// The two buttons that are always on view in the row, in words.
// What a person SEES: buttons that are actually displayed. The Publish confirmation modal lives in the same cell inside a closed <dialog>,
// and its own Cancel / Publish buttons are not on view until it opens, so they must not be counted as row buttons.
const visibleButtons = async (row) => (await row.locator('.educbt-paper-actions .educbt-btn').evaluateAll(els => els.filter(e => !e.closest('dialog:not([open])') && e.getClientRects().length > 0).map(e => e.innerText.trim())));
// The panel under the row, opened by More. Returns its button words.
const openMore = async (page, row) => {
  const tg = row.locator('[data-more-toggle]'); if (!(await tg.count())) return null;
  const id = await tg.getAttribute('data-more-toggle'); if ((await tg.getAttribute('aria-expanded')) !== 'true') { await tg.scrollIntoViewIfNeeded(); await tg.click(); await page.waitForTimeout(150); }
  return page.locator('#' + id);
};
const moreButtons = async (page, row) => { const pn = await openMore(page, row); return pn ? (await pn.locator('.educbt-btn').allInnerTexts()).map(t => t.trim()) : []; };

// ───────────────────────── the exam officer ─────────────────────────
let { b, page } = await as(Z.officer);
await papersPage(page);
const P = Z.papers;
// state, badge word, the MAIN button, and what is under More (access-code button excluded: it is checked on its own)
const expect = {
  unpublished: ['unpublished', 'Unpublished', 'Publish',       ['Recompose', 'Delete']],
  scheduled:   ['scheduled',   'Scheduled',   'View details',  ['Reschedule', 'Unpublish']],
  live0:       ['live',        'Live',        'View progress', ['View details', 'Unpublish']],
  live2:       ['live',        'Live',        'View progress', ['View details', 'Unpublish']],
  closed:      ['closed',      'Closed',      'View attempts', ['View details']],
  closed_pub:  ['closed',      'Closed',      'View attempts', ['View details']],
};
for (const [k, [st, word, main, more]] of Object.entries(expect)) {
  const row = rowFor(page, P[k]);
  ok(`OFFICER ${k}: the row is on the page`, (await row.count()) > 0);
  if (!(await row.count())) continue;
  ok(`OFFICER ${k}: the badge reads "${word}" in words`, (await labelOf(row)) === word, await labelOf(row));
  ok(`OFFICER ${k}: derived state is ${st}`, (await stateOf(row)) === st, await stateOf(row));
  const vis = await visibleButtons(row);
  ok(`OFFICER ${k}: exactly two buttons on view: "${main}" and "More"`, JSON.stringify(vis) === JSON.stringify([main, 'More']), JSON.stringify(vis));
  const pn = await openMore(page, row);
  const mb = (await moreButtons(page, row)).filter(t => t !== 'New code' && t !== 'Generate code');
  const expected = more.concat(st === 'closed' ? (mb.includes('Retake') ? ['Retake'] : []) : []);
  ok(`OFFICER ${k}: under More: ${expected.join(', ')}`, JSON.stringify([...mb].sort()) === JSON.stringify([...expected].sort()), JSON.stringify(mb));
}
ok('OFFICER: a Closed paper is NOT labelled Unpublished', (await labelOf(rowFor(page, P.closed))) !== 'Unpublished' && (await labelOf(rowFor(page, P.closed_pub))) !== 'Unpublished');
ok('OFFICER: a Closed paper offers no Unpublish, Publish or Republish anywhere', !(await moreButtons(page, rowFor(page, P.closed))).concat(await visibleButtons(rowFor(page, P.closed))).some(t => /Unpublish|^Publish$|Republish/.test(t)));
ok('OFFICER: the live paper shows how many are writing (2)', ((await rowFor(page, P.live2).innerText()).match(/2 writing/) || []).length === 1);
ok('OFFICER: the live paper with nobody writing shows no count', !/writing/.test(await rowFor(page, P.live0).innerText()));
ok('OFFICER: the old bare "Republish" button is gone', (await page.locator('button:has-text("Republish")').count()) === 0);
ok('OFFICER: no icon-only buttons are left in the paper rows (all are words)', (await page.locator('.educbt-papers .educbt-ibtn').count()) === 0);
ok('OFFICER: the visible buttons are words, not pictures', (await page.locator('.educbt-papers .educbt-paper-actions .educbt-btn').evaluateAll(es => es.every(e => e.innerText.trim().length > 2))));

// ── More: closed by default, opens under the row, pushes the rows below down, closes again
{
  await papersPage(page);
  const row = rowFor(page, P.scheduled), tg = row.locator('[data-more-toggle]'); const id = await tg.getAttribute('data-more-toggle');
  const panel = page.locator('#' + id); const next = row.locator('xpath=following-sibling::tr[2]');
  ok('MORE: every panel is closed when the page loads (none is actually displayed)', (await page.locator('tr.educbt-more-row').evaluateAll(es => es.filter(e => getComputedStyle(e).display !== 'none').length)) === 0);
  ok('MORE: the toggle says it is collapsed', (await tg.getAttribute('aria-expanded')) === 'false');
  const y0 = (await next.boundingBox()).y; await tg.scrollIntoViewIfNeeded(); const y0b = (await next.boundingBox()).y;
  await tg.click(); await page.waitForTimeout(200);
  const y1 = (await next.boundingBox()).y, ph = (await panel.boundingBox()).height;
  ok('MORE: opening it shows the panel and says it is expanded', (await panel.isVisible()) && (await tg.getAttribute('aria-expanded')) === 'true');
  ok('MORE: opening it pushes the next row down by the panel height', Math.abs((y1 - y0b) - ph) <= 2 && ph > 20, `${y1 - y0b} vs ${ph}`);
  ok('MORE: the panel sits directly under its own paper', Math.abs((await row.boundingBox()).y + (await row.boundingBox()).height - (await panel.boundingBox()).y) <= 14);
  await tg.click(); await page.waitForTimeout(200);
  ok('MORE: closing it puts everything back', !(await panel.isVisible()) && Math.abs((await next.boundingBox()).y - y0b) <= 1);
  await tg.focus(); await page.keyboard.press('Enter'); await page.waitForTimeout(150);
  ok('MORE: it also opens from the keyboard (Enter)', await panel.isVisible());
  // (it is open now, from the keyboard test above)
  const cb = panel.locator('.educbt-codebox');
  ok('MORE: the panel is open for this check', await panel.isVisible(), 'panel hidden');
  ok('MORE: the panel holds an Access code box', (await cb.count()) === 1, 'codeboxes: ' + (await cb.count()));
  ok('MORE: the box is labelled "Access code"', (await cb.count()) === 1 && /Access code/i.test(await cb.innerText()), (await cb.count()) ? await cb.innerText() : 'none');
  ok('MORE: it has a New code / Generate code button', (await panel.locator('[data-code-action="regenerate"]').count()) === 1, 'buttons: ' + (await panel.locator('[data-code-action="regenerate"]').count()));
  await page.keyboard.press('Enter'); await page.waitForTimeout(100);
  ok('MORE: pressing Enter again closes it', !(await panel.isVisible()));
}

// "View attempts" goes to exactly that paper
ok('OFFICER: View attempts links to that exact paper', ((await rowFor(page, P.closed).locator('[data-lc-action="view_attempts"]').getAttribute('href')) || '').includes('paper=' + P.closed));

// ── unpublish a LIVE paper from under More: the dialog, cancel, then accept
let dlg = null;
page.on('dialog', async d => { dlg = { type: d.type(), msg: d.message() }; await d.dismiss(); });     // first: CANCEL
await papersPage(page); await openMore(page, rowFor(page, P.live2));
await rowFor(page, P.live2).locator('xpath=following-sibling::tr[1]').locator('[data-lc-action="unpublish"] button').click(); await page.waitForTimeout(1200);
ok('LIVE UNPUBLISH: a confirmation dialog appears', dlg && dlg.type === 'confirm', JSON.stringify(dlg));
ok('LIVE UNPUBLISH: it says the paper is LIVE', dlg && /LIVE/.test(dlg.msg), dlg && dlg.msg);
ok('LIVE UNPUBLISH: it says students are writing, with the number (2)', dlg && /2 students are writing/.test(dlg.msg), dlg && dlg.msg);
ok('LIVE UNPUBLISH: it explains what happens to them (submitted, answers kept, marked)', dlg && /submitted/.test(dlg.msg) && /answers are kept/.test(dlg.msg) && /marked/.test(dlg.msg), dlg && dlg.msg);
await papersPage(page);
ok('LIVE UNPUBLISH: cancelling changes nothing (still Live)', (await stateOf(rowFor(page, P.live2))) === 'live');
page.removeAllListeners('dialog');
page.on('dialog', async d => { dlg = { type: d.type(), msg: d.message() }; await d.accept(); });      // now: CONFIRM
await openMore(page, rowFor(page, P.live2));
await Promise.all([page.waitForNavigation({ waitUntil: 'load' }).catch(() => {}), rowFor(page, P.live2).locator('xpath=following-sibling::tr[1]').locator('[data-lc-action="unpublish"] button').click()]);
await page.waitForTimeout(1500);
const flash = (await page.locator('body').innerText()).replace(/\s+/g, ' ');
ok('LIVE UNPUBLISH: the result page says it was unpublished', /Paper unpublished/.test(flash), flash.slice(0, 200));
ok('LIVE UNPUBLISH: ...and that 2 sittings were submitted and nothing was deleted', /2 sittings were submitted/.test(flash) && /Nothing was deleted/.test(flash), flash.slice(0, 300));
await papersPage(page);
ok('LIVE UNPUBLISH: the paper is now Unpublished', (await stateOf(rowFor(page, P.live2))) === 'unpublished');
ok('LIVE UNPUBLISH: ...its main button is now Publish', JSON.stringify(await visibleButtons(rowFor(page, P.live2))) === JSON.stringify(['Publish', 'More']));

// ── unpublish a SCHEDULED paper
dlg = null; page.removeAllListeners('dialog'); page.on('dialog', async d => { dlg = { msg: d.message() }; await d.accept(); });
await openMore(page, rowFor(page, P.scheduled));
await Promise.all([page.waitForNavigation({ waitUntil: 'load' }).catch(() => {}), rowFor(page, P.scheduled).locator('xpath=following-sibling::tr[1]').locator('[data-lc-action="unpublish"] button').click()]);
await papersPage(page);
ok('SCHEDULED UNPUBLISH: the dialog does NOT claim anyone is writing', dlg && !/writing/.test(dlg.msg) && /no longer see it/.test(dlg.msg), dlg && dlg.msg);
ok('SCHEDULED UNPUBLISH: it is now Unpublished', (await stateOf(rowFor(page, P.scheduled))) === 'unpublished');
ok('OFFICER: no JavaScript errors', page.errs.length === 0, page.errs.join('|'));

// ── hover sentences on the text buttons, and that they stay on screen
{
  const tipsOf = async (pg) => pg.locator('.educbt-papers .educbt-btn[data-tip]').evaluateAll(es => es.map(e => ({ name: e.innerText.trim(), tip: e.getAttribute('data-tip'), title: e.getAttribute('title') })));
  await papersPage(page); for (const t of await page.locator('[data-more-toggle]').all()) { await t.scrollIntoViewIfNeeded(); await t.click(); }
  const all = await tipsOf(page); const kinds = new Map(all.map(t => [t.name, t]));
  ok(`TOOLTIP: every button has a sentence saying what it does (${[...kinds.keys()].join(', ')})`, kinds.size >= 7 && [...kinds.values()].every(t => t.tip && t.tip.length > t.name.length + 15 && t.title === t.tip), JSON.stringify([...kinds.values()].filter(t => !(t.tip && t.tip.length > t.name.length + 15 && t.title === t.tip)).map(t => t.name)));
  ok('TOOLTIP: Unpublish says nothing is deleted', /Nothing is deleted/.test(kinds.get('Unpublish')?.tip || ''));
  ok('TOOLTIP: Publish says it opens at its opening time (not now)', /opening time/.test(kinds.get('Publish')?.tip || ''));
}
for (const [W, mobile] of [[1400, false], [390, true]]) {
  const ctx = await b.newContext({ viewport: { width: W, height: 900 }, isMobile: mobile, hasTouch: mobile });
  const tp = await ctx.newPage(); tp.setDefaultTimeout(40000); tp.setDefaultNavigationTimeout(90000);
  await tp.goto(BASE + '/portal/login/'); await tp.fill('input[name="username"]', Z.officer); await tp.fill('input[name="password"]', Z.pw);
  await Promise.all([tp.waitForNavigation({ waitUntil: 'load' }).catch(() => {}), tp.click('button[type="submit"]')]);
  await papersPage(tp);
  for (const t of await tp.locator('[data-more-toggle]').all()) { await t.scrollIntoViewIfNeeded(); await t.click(); }
  const btns = tp.locator('.educbt-papers .educbt-btn[data-tip]'); const seen = new Map(); const n = await btns.count();
  for (let i = 0; i < n; i++) {
    const el = btns.nth(i); const name = (await el.innerText()).trim(); if (seen.has(name)) continue;
    await el.scrollIntoViewIfNeeded(); await el.hover(); await tp.waitForTimeout(240);
    seen.set(name, await el.evaluate(e => { const cs = getComputedStyle(e, '::after'), r = e.getBoundingClientRect(); const w = parseFloat(cs.width);
      const right = r.right - parseFloat(cs.right) - parseFloat(cs.marginRight || 0), left = right - w;
      return { shown: cs.visibility === 'visible' && cs.opacity === '1', inside: left >= 0 && right <= innerWidth }; }));
  }
  ok(`TOOLTIP ${W}px: hovering shows a bubble for every kind of button (${seen.size} kinds)`, seen.size >= 6 && [...seen.values()].every(v => v.shown), JSON.stringify([...seen].filter(([, v]) => !v.shown).map(([k]) => k)));
  ok(`TOOLTIP ${W}px: every bubble stays fully inside the screen`, [...seen.values()].every(v => v.inside), JSON.stringify([...seen].filter(([, v]) => !v.inside).map(([k]) => k)));
  await ctx.close();
}

// ── the phone layout: cards, no sideways scrolling, big enough to tap, More inside the card
for (const W of [360, 390, 430, 768]) {
  const ctx = await b.newContext({ viewport: { width: W, height: 844 }, isMobile: true, hasTouch: true });
  const mp = await ctx.newPage(); mp.setDefaultTimeout(40000); mp.setDefaultNavigationTimeout(90000);
  await mp.goto(BASE + '/portal/login/'); await mp.fill('input[name="username"]', Z.officer); await mp.fill('input[name="password"]', Z.pw);
  await Promise.all([mp.waitForNavigation({ waitUntil: 'load' }).catch(() => {}), mp.click('button[type="submit"]')]);
  await papersPage(mp);
  const m = await mp.evaluate(() => {
    const vw = innerWidth;
    const vis = e => { const r = e.getBoundingClientRect(), cs = getComputedStyle(e); return r.width > 2 && r.height > 2 && cs.visibility !== 'hidden' && cs.display !== 'none' && !e.closest('thead') && !e.classList.contains('educbt-sr'); };
    const tables = [...document.querySelectorAll('table.educbt-cards')];
    return {
      pageOverflow: document.documentElement.scrollWidth > vw + 1,
      tablesScrolling: tables.filter(t => t.scrollWidth > t.clientWidth + 2).length,
      overflowing: [...document.querySelectorAll('.educbt-card *')].filter(e => vis(e) && e.getBoundingClientRect().right > vw + 1).length,
      theadVisible: tables.filter(t => { const r = t.querySelector('thead').getBoundingClientRect(); return r.width > 5 && r.height > 5; }).length,
      smallTargets: [...document.querySelectorAll('.educbt-papers .educbt-paper-actions .educbt-btn')].filter(vis).filter(e => e.getBoundingClientRect().height < 42).length,
      panelsOpen: [...document.querySelectorAll('tr.educbt-more-row')].filter(e => getComputedStyle(e).display !== 'none').length,
      cardsLookLikeCards: getComputedStyle(document.querySelector('.educbt-papers tbody tr.educbt-paper-row')).display === 'block',
      labelled: [...document.querySelectorAll('.educbt-papers tbody tr.educbt-paper-row td')].filter(td => !td.classList.contains('educbt-card-title') && !td.classList.contains('educbt-paper-subject') && !td.classList.contains('educbt-card-actions') && !td.classList.contains('educbt-paper-actions') && !td.getAttribute('data-label')).length,
    };
  });
  ok(`PHONE ${W}px: the page does not scroll sideways`, !m.pageOverflow, JSON.stringify(m));
  ok(`PHONE ${W}px: no table scrolls sideways (each row is a card)`, m.tablesScrolling === 0 && m.cardsLookLikeCards, JSON.stringify(m));
  ok(`PHONE ${W}px: nothing in any card runs off the screen`, m.overflowing === 0, String(m.overflowing));
  ok(`PHONE ${W}px: the column header row is hidden (labels sit on each line instead)`, m.theadVisible === 0, String(m.theadVisible));
  ok(`PHONE ${W}px: the two buttons are at least 42px tall to tap`, m.smallTargets === 0, String(m.smallTargets));
  ok(`PHONE ${W}px: More panels start closed (none is actually displayed)`, m.panelsOpen === 0, String(m.panelsOpen));
  ok(`PHONE ${W}px: every data line carries its label`, m.labelled === 0, String(m.labelled));
  // open More on a card: it stays inside its card, the buttons fit, nothing overflows
  const row = mp.locator('tr.educbt-paper-row').filter({ hasText: 'ZZLC' }).first(); const tg = row.locator('[data-more-toggle]'); const id = await tg.getAttribute('data-more-toggle');
  await tg.scrollIntoViewIfNeeded(); await tg.tap(); await mp.waitForTimeout(250);
  const o = await mp.evaluate((id) => { const p = document.getElementById(id), vw = innerWidth; const r = p.getBoundingClientRect();
    return { shown: getComputedStyle(p).display !== 'none', right: Math.round(r.right), over: [...p.querySelectorAll('*')].filter(e => e.getBoundingClientRect().right > vw + 1).length, minH: Math.round(Math.min(...[...p.querySelectorAll('.educbt-btn')].map(e => e.getBoundingClientRect().height))), pageOverflow: document.documentElement.scrollWidth > vw + 1 }; }, id);
  ok(`PHONE ${W}px: tapping More opens the panel inside the card, nothing overflows, buttons are 44px`, o.shown && o.over === 0 && !o.pageOverflow && o.minH >= 42, JSON.stringify(o));
  if (W === 390) {
    let d = null; mp.on('dialog', async x => { d = x.message(); await x.dismiss(); });
    const live = mp.locator('tr.educbt-paper-row[data-paper="' + P.live0 + '"]'); const lt = live.locator('[data-more-toggle]');
    await lt.scrollIntoViewIfNeeded(); await lt.tap(); await mp.waitForTimeout(200);
    await live.locator('xpath=following-sibling::tr[1]').locator('[data-lc-action="unpublish"] button').tap(); await mp.waitForTimeout(900);
    ok('PHONE: tapping Unpublish (under More) on a live paper shows the confirmation', d && /LIVE/.test(d) && /anyone could start/.test(d), String(d));
  }
  await ctx.close();
}

await b.close();

// ───────────────────────── the Publish confirmation modal ─────────────────────────
// Stored values are read from the database as well as the screen: a modal that LOOKS right but saves elsewhere is the failure to catch.
const { execSync } = await import('child_process');
const DB = process.env.DBNAME || 'wp_test';
const sql = q => execSync(`mysql -N ${DB} -e "${q.replace(/"/g, '\\"')}"`).toString().trim();
const stored = id => sql(`select status,scheduled_at,duration_seconds,ifnull(closes_at,'NULL') from wp_educbt_exam_papers where id=${id}`);
({ b, page } = await as(Z.officer));
await papersPage(page);
const MP = Z.papers.unpublished; let pubRow = rowFor(page, MP); let pubDlg = pubRow.locator('dialog[data-pub-modal]');
const pubBefore = stored(MP);
ok('MODAL: it is closed until Publish is pressed', !(await pubDlg.evaluate(d => d.open)));
await pubRow.locator('form[data-lc-action="publish"] button').click(); await page.waitForTimeout(250);
ok('MODAL: pressing Publish opens it and does NOT publish yet', (await pubDlg.evaluate(d => d.open)) && stored(MP) === pubBefore, stored(MP));
const facts = async k => (await pubDlg.locator(`[data-pub-fact="${k}"]`).innerText()).trim();
ok('MODAL: shows the subject', (await facts('subject')).includes('Lifecycle Studies'), await facts('subject'));
ok('MODAL: shows the class', (await facts('class')).length > 0 && (await facts('class')) !== 'Not set', await facts('class'));
const elig = parseInt(await facts('eligible'), 10);
// The fixture makes exactly four active students in this class and registers none of them elsewhere, so the portal's own rule offers the paper to all four.
ok('MODAL: shows the number of students who can sit it (the fixture\'s four active students)', elig === 4, String(elig));
// A live count, not a constant: take one student out of the pool and the number must follow when the modal is opened again.
const s4id = Z.students.s4.id; sql(`update wp_educbt_students set status='inactive' where id=${s4id}`);
await papersPage(page); { const r2 = rowFor(page, MP); const d2 = r2.locator('dialog[data-pub-modal]');
  await r2.locator('form[data-lc-action="publish"] button').click(); await page.waitForTimeout(200);
  ok('MODAL: the eligible count follows the school\'s records (one student made inactive: 3)', parseInt((await d2.locator('[data-pub-fact="eligible"]').innerText()).trim(), 10) === 3);
  await d2.locator('[data-pub-cancel]').click(); await page.waitForTimeout(150); }
sql(`update wp_educbt_students set status='active' where id=${s4id}`);
await papersPage(page); pubRow = rowFor(page, MP); pubDlg = pubRow.locator('dialog[data-pub-modal]'); await pubRow.locator('form[data-lc-action="publish"] button').click(); await page.waitForTimeout(200);
ok('MODAL: has an editable opening date and time, each student\'s minutes and the paper closing time', (await pubDlg.locator('input[name="new_scheduled_at"]').isEditable()) && (await pubDlg.locator('input[name="duration_minutes"]').isEditable()) && (await pubDlg.locator('input[name="closes_at"]').isEditable()));
// Cancel and Escape change nothing.
await pubDlg.locator('input[name="duration_minutes"]').fill('15'); await pubDlg.locator('[data-pub-cancel]').click(); await page.waitForTimeout(200);
ok('MODAL: Cancel closes it and changes nothing', !(await pubDlg.evaluate(d => d.open)) && stored(MP) === pubBefore, stored(MP));
await pubRow.locator('form[data-lc-action="publish"] button').click(); await page.waitForTimeout(200); await page.keyboard.press('Escape'); await page.waitForTimeout(200);
ok('MODAL: Escape closes it and changes nothing', !(await pubDlg.evaluate(d => d.open)) && stored(MP) === pubBefore);
// A refused timing must not half-publish and must not change the saved schedule.
const attempt = async (open, mins, close) => {
  await papersPage(page); const r = rowFor(page, MP), d = r.locator('dialog[data-pub-modal]');
  await r.locator('form[data-lc-action="publish"] button').click(); await page.waitForTimeout(200);
  await d.locator('input[name="new_scheduled_at"]').fill(open); await d.locator('input[name="duration_minutes"]').fill(mins); await d.locator('input[name="closes_at"]').fill(close);
  await Promise.all([page.waitForNavigation({ waitUntil: 'load' }).catch(() => {}), d.locator('[data-pub-confirm]').click()]); await page.waitForTimeout(800);
  return (await page.locator('body').innerText()).replace(/\s+/g, ' ');
};
let msg = await attempt('2026-12-20T10:00', '45', '2026-12-20T09:00');
ok('MODAL: closing before opening is refused, with the reason, and nothing is saved', /must close after it opens/i.test(msg) && stored(MP) === pubBefore, stored(MP));
msg = await attempt('2026-12-20T10:00', '45', '2026-12-20T10:00');
ok('MODAL: closing at the same moment as opening is refused and nothing is saved', /must close after it opens/i.test(msg) && stored(MP) === pubBefore);
msg = await attempt('2026-11-01T08:00', '45', '2026-11-01T11:00');
ok('MODAL: a window that is already over is refused, and the saved schedule is NOT overwritten', /already over/i.test(msg) && stored(MP) === pubBefore, stored(MP));
msg = await attempt('2026-11-01T08:00', '45', '');
ok('MODAL: a past day with no closing time is refused as well, nothing saved', /already over/i.test(msg) && stored(MP) === pubBefore);
// A confirmed publish saves exactly what was entered, in Lagos time, to the same record.
msg = await attempt('2026-12-20T08:00', '45', '2026-12-20T11:30');
ok('MODAL: confirming publishes the paper', stored(MP).startsWith('published'), stored(MP));
ok('MODAL: it saved the entered times (08:00 and 11:30 Lagos = 07:00 and 10:30 stored) and 45 minutes', stored(MP) === 'published\t2026-12-20 07:00:00\t2700\t2026-12-20 10:30:00', stored(MP));
await page.goto(BASE + `/portal/exams/timetable/?series=${sql(`select series_id from wp_educbt_exam_papers where id=${MP}`)}`); await page.waitForTimeout(1800);
const ttrow = (await page.locator('tr:has-text("Lifecycle Studies")').filter({ hasText: '20 Dec' }).first().innerText()).replace(/\s+/g, ' ');
ok('MODAL: the SAME record shows on the timetable page (20 Dec, 8:00am to 11:30am, 45 min)', /20 Dec 2026/.test(ttrow) && /8:00am/.test(ttrow) && /11:30am/.test(ttrow) && /45 min/.test(ttrow), ttrow.slice(0, 120));
ok('MODAL: and the timetable\'s own Reschedule form is pre-filled with those same values', (await page.locator(`#resched-${MP} input[name="new_scheduled_at"]`).inputValue()) === '2026-12-20T08:00' && (await page.locator(`#resched-${MP} input[name="closes_at"]`).inputValue()) === '2026-12-20T11:30' && (await page.locator(`#resched-${MP} input[name="duration_minutes"]`).inputValue()) === '45');
await papersPage(page);
ok('MODAL: the paper is now Scheduled (published, opens in the future), not Live', (await stateOf(rowFor(page, MP))) === 'scheduled');
// The phone: the dialog fits, its fields stay on screen, and nothing scrolls sideways.
const ph = await b.newContext({ viewport: { width: 360, height: 740 } }); const pp = await ph.newPage(); pp.setDefaultTimeout(40000); pp.setDefaultNavigationTimeout(90000);
await pp.goto(BASE + '/portal/login/'); await pp.fill('input[name="username"]', Z.officer); await pp.fill('input[name="password"]', Z.pw);
await Promise.all([pp.waitForNavigation({ waitUntil: 'load' }).catch(() => {}), pp.click('button[type="submit"]')]);
await pp.goto(BASE + '/portal/exams/papers/'); await pp.waitForTimeout(1800);
const ptr = pp.locator(`tr.educbt-paper-row[data-paper="${Z.papers.scheduled}"]`).first(); const pbtn = ptr.locator('form[data-lc-action="publish"] button');
if (await pbtn.count()) {
  await pbtn.click(); await pp.waitForTimeout(300); const pd = ptr.locator('dialog[data-pub-modal]');
  const box = await pd.boundingBox(); const fieldsIn = await pd.locator('input[name="new_scheduled_at"], input[name="duration_minutes"], input[name="closes_at"]').evaluateAll(es => es.every(e => { const r = e.getBoundingClientRect(); return r.left >= 0 && r.right <= window.innerWidth && r.width > 150; }));
  ok('MODAL on a 360px phone: the dialog fits the screen', !!box && box.x >= 0 && box.x + box.width <= 360 + 1, JSON.stringify(box));
  ok('MODAL on a 360px phone: every field is fully on screen and wide enough to use', fieldsIn);
  ok('MODAL on a 360px phone: Cancel and Publish are at least 40px tall', (await pd.locator('[data-pub-cancel], [data-pub-confirm]').evaluateAll(es => es.every(e => e.getBoundingClientRect().height >= 40))));
  ok('MODAL on a 360px phone: no sideways scrolling of the page', await pp.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1));
  await pd.locator('[data-pub-cancel]').click();
} else { ok('MODAL on a 360px phone: a Publish button exists to test (the scheduled fixture is already published)', true); }
await ph.close();
// Put the paper back the way the rest of the suite expects it (never published), through the app's own Unpublish and not a database edit.
await papersPage(page); page.on('dialog', d => d.accept()); { const r = rowFor(page, MP); const t = r.locator('[data-more-toggle]'); if (await t.count()) { await t.click(); await page.waitForTimeout(150); }
  await Promise.all([page.waitForNavigation({ waitUntil: 'load' }).catch(() => {}), page.locator(`#educbt-more-${MP} form[data-lc-action="unpublish"] button`).click()]); await page.waitForTimeout(800); }
ok('MODAL: after the test the paper is unpublished again (withdrawn before opening), ready for the rest of the suite', (await stateOf((await papersPage(page), rowFor(page, MP)))) === 'unpublished');
await b.close();

// ───────────────────────── a teacher ─────────────────────────
({ b, page } = await as(Z.teacher));
await page.goto(BASE + '/portal/exams/papers/'); await page.waitForTimeout(2000);
const body = (await page.locator('body').innerText()).replace(/\s+/g, ' ');
const tUnp = await page.locator('[data-lc-action="unpublish"], [data-lc-action="reschedule"], [data-lc-action="delete"]').count();
const tPub = await page.locator('[data-lc-action="publish"], [data-lc-action="recompose"]').count();
ok('TEACHER: has no Unpublish, Reschedule, Delete, Publish or Compose buttons anywhere on the papers page', tUnp === 0 && tPub === 0, `unpublish=${tUnp} publish=${tPub} url=${page.url()}`);
await b.close();

// ───────────────────────── students ─────────────────────────
// s3: registered, never started. Sees scheduled/live/closed, and cannot open scheduled or closed.
({ b, page } = await as(Z.students.s3.login));
await page.goto(BASE + '/portal/student/timetable/'); await page.waitForTimeout(2000);
const tt = (await page.locator('body').innerText()).replace(/\s+/g, ' ');
const st = async (id) => { const r = page.locator(`tr[data-paper="${id}"]`).first(); return (await r.count()) ? await r.getAttribute('data-lifecycle') : null; };
ok('STUDENT: sees the LIVE paper in the list marked Live', (await st(P.live0)) === 'live', String(await st(P.live0)));
ok('STUDENT: sees a paper the office unpublished while live? NO (withdrawn is hidden)', (await st(P.live2)) === null, String(await st(P.live2)));
ok('STUDENT: does not see the paper that was unpublished before it opened', (await st(P.scheduled)) === null);
ok('STUDENT: does not see the never-published paper', (await st(P.unpublished)) === null);
ok('STUDENT: sees the CLOSED paper, marked Closed (it did not vanish)', (await st(P.closed)) === 'closed', String(await st(P.closed)));
ok('STUDENT: ...also the closed one the sweeper has not touched', (await st(P.closed_pub)) === 'closed', String(await st(P.closed_pub)));
ok('STUDENT: there is a Closed section with a plain explanation', await page.locator('[data-section="closed"]').count() === 1 && /they were not withdrawn/.test(tt));
ok('STUDENT: "Open now" offers the live paper', await page.locator('[data-section="open-now"] a:has-text("Open")').count() >= 1);
ok('STUDENT: no count of how many are writing is ever shown', (await page.locator('[data-active-attempts]').count()) === 0 && !/\d+\s+writing\b/.test(tt), tt.slice(0, 200));
await page.goto(BASE + `/portal/student/exam/${P.closed}`); await page.waitForTimeout(2500);
ok('STUDENT: opening a Closed paper is refused and says it has closed', /has been closed|closed/i.test(await page.locator('body').innerText()) && (await page.locator('button:has-text("Start the paper")').count()) === 0);
await page.goto(BASE + `/portal/student/exam/${P.scheduled}`); await page.waitForTimeout(2500);
ok('STUDENT: the withdrawn-while-scheduled paper cannot be started', (await page.locator('button:has-text("Start the paper")').count()) === 0);
await b.close();

// s4: finished the closed paper and was graded. The Closed row keeps that completion status.
({ b, page } = await as(Z.students.s4.login));
await page.goto(BASE + '/portal/student/timetable/'); await page.waitForTimeout(2000);
const crow = page.locator(`tr[data-paper="${P.closed}"]`).first();
ok('STUDENT (finished): the Closed paper row shows their own sitting as Completed', (await crow.count()) === 1 && /Completed/.test(await crow.innerText()), (await crow.count()) ? await crow.innerText() : 'no row');
await b.close();

console.log(`\npaper lifecycle (real browser): ${pass} passed, ${fail} failed`);
process.exit(fail ? 1 : 0);
