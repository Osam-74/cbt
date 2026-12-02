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
const visibleButtons = async (row) => (await row.locator('.educbt-paper-actions .educbt-btn').allInnerTexts()).map(t => t.trim());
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
