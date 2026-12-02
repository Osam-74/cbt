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
// the row for one fixture paper, found by its distinguishing text in the Venue-free columns: we locate by form paper_id
// The words a sighted person can read in an element: the screen-reader-only text (which is clipped to nothing) is left out.
const seenText_ = (e) => { const c = e.cloneNode(true); c.querySelectorAll('.educbt-sr').forEach(n => n.remove()); return (c.textContent || '').trim(); };
const seenText = (e) => { const c = e.cloneNode(true); c.querySelectorAll('.educbt-sr').forEach(n => n.remove()); return (c.textContent || '').trim(); };
const rowFor = (page, paperId) => page.locator(`tr:has(input[name="paper_id"][value="${paperId}"]), tr:has(a[href*="paper=${paperId}"])`).first();
const stateOf = async (row) => row.locator('[data-lifecycle]').first().getAttribute('data-lifecycle');
const actionsOf = async (row) => row.locator('[data-lc-action]').evaluateAll(els => els.map(e => e.getAttribute('data-lc-action')));
const labelOf = async (row) => (await row.locator('.educbt-lifecycle').first().innerText()).trim();

// ───────────────────────── the exam officer ─────────────────────────
let { b, page } = await as(Z.officer);
await papersPage(page);
const P = Z.papers;
const expect = {
  unpublished: ['unpublished', 'Unpublished', ['recompose', 'publish', 'delete']],
  scheduled:   ['scheduled', 'Scheduled', ['view_details', 'reschedule', 'unpublish']],
  live0:       ['live', 'Live', ['view_details', 'view_progress', 'unpublish']],
  live2:       ['live', 'Live', ['view_details', 'view_progress', 'unpublish']],
  closed:      ['closed', 'Closed', null],            // View details, View attempts (+ Retake when the retake rule allows)
  closed_pub:  ['closed', 'Closed', null],
};
for (const [k, [st, word, btns]] of Object.entries(expect)) {
  const row = rowFor(page, P[k]);
  const found = await row.count();
  ok(`OFFICER ${k}: the row is on the page`, found > 0);
  if (!found) continue;
  ok(`OFFICER ${k}: the badge reads "${word}" in words`, (await labelOf(row)) === word, await labelOf(row));
  ok(`OFFICER ${k}: derived state is ${st}`, (await stateOf(row)) === st, await stateOf(row));
  const a = await actionsOf(row);
  if (btns) ok(`OFFICER ${k}: only these buttons: ${btns.join(', ')}`, JSON.stringify(a) === JSON.stringify(btns), JSON.stringify(a));
  else ok(`OFFICER ${k}: View details and View attempts, and NO Unpublish/Publish`, a.includes('view_details') && a.includes('view_attempts') && !a.includes('unpublish') && !a.includes('publish'), JSON.stringify(a));
}
ok('OFFICER: a Closed paper is NOT labelled Unpublished', (await labelOf(rowFor(page, P.closed))) !== 'Unpublished' && (await labelOf(rowFor(page, P.closed_pub))) !== 'Unpublished');
ok('OFFICER: the live paper shows how many are writing (2)', ((await rowFor(page, P.live2).innerText()).match(/2 writing/) || []).length === 1);
ok('OFFICER: the live paper with nobody writing shows no count', !/writing/.test(await rowFor(page, P.live0).innerText()));
{ // Reschedule exists only on a Scheduled paper, so it is checked here, before that paper is unpublished further down.
  const rs = rowFor(page, P.scheduled).locator('[data-lc-action="reschedule"]');
  ok('ICONS: Reschedule is an icon button (no visible words, has a name and a tooltip)', (await rs.count()) === 1 && (await rs.evaluate(seenText_)) === '' && !!(await rs.getAttribute('aria-label')) && !!(await rs.getAttribute('data-tip')), await rs.count() ? await rs.getAttribute('title') : 'none');
}
ok('OFFICER: the old bare "Republish" button is gone', (await page.locator('button:has-text("Republish")').count()) === 0);

// "View attempts" goes to exactly that paper
const va = rowFor(page, P.closed).locator('[data-lc-action="view_attempts"]');
ok('OFFICER: View attempts links to that exact paper', ((await va.getAttribute('href')) || '').includes('paper=' + P.closed), await va.getAttribute('href'));

// ── unpublish a LIVE paper: the dialog, cancel, then accept
let dlg = null;
page.on('dialog', async d => { dlg = { type: d.type(), msg: d.message() }; await d.dismiss(); });     // first: CANCEL
await rowFor(page, P.live2).locator('[data-lc-action="unpublish"] button').click(); await page.waitForTimeout(1200);
ok('LIVE UNPUBLISH: a confirmation dialog appears', dlg && dlg.type === 'confirm', JSON.stringify(dlg));
ok('LIVE UNPUBLISH: it says the paper is LIVE', dlg && /LIVE/.test(dlg.msg), dlg && dlg.msg);
ok('LIVE UNPUBLISH: it says students are writing, with the number (2)', dlg && /2 students are writing/.test(dlg.msg), dlg && dlg.msg);
ok('LIVE UNPUBLISH: it explains what happens to them (submitted, answers kept, marked)', dlg && /submitted/.test(dlg.msg) && /answers are kept/.test(dlg.msg) && /marked/.test(dlg.msg), dlg && dlg.msg);
await papersPage(page);
ok('LIVE UNPUBLISH: cancelling changes nothing (still Live)', (await stateOf(rowFor(page, P.live2))) === 'live');
page.removeAllListeners('dialog');
page.on('dialog', async d => { dlg = { type: d.type(), msg: d.message() }; await d.accept(); });      // now: CONFIRM
await Promise.all([page.waitForNavigation({ waitUntil: 'load' }).catch(() => {}), rowFor(page, P.live2).locator('[data-lc-action="unpublish"] button').click()]);
await page.waitForTimeout(1500);
const flash = (await page.locator('body').innerText()).replace(/\s+/g, ' ');
ok('LIVE UNPUBLISH: the result page says it was unpublished', /Paper unpublished/.test(flash), flash.slice(0, 200));
ok('LIVE UNPUBLISH: ...and that 2 sittings were submitted and nothing was deleted', /2 sittings were submitted/.test(flash) && /Nothing was deleted/.test(flash), flash.slice(0, 300));
await papersPage(page);
ok('LIVE UNPUBLISH: the paper is now Unpublished', (await stateOf(rowFor(page, P.live2))) === 'unpublished');
ok('LIVE UNPUBLISH: ...and now offers Publish, not Unpublish', (await actionsOf(rowFor(page, P.live2))).includes('publish') && !(await actionsOf(rowFor(page, P.live2))).includes('unpublish'));

// ── unpublish a SCHEDULED paper
dlg = null; page.removeAllListeners('dialog'); page.on('dialog', async d => { dlg = { msg: d.message() }; await d.accept(); });
await Promise.all([page.waitForNavigation({ waitUntil: 'load' }).catch(() => {}), rowFor(page, P.scheduled).locator('[data-lc-action="unpublish"] button').click()]);
await papersPage(page);
ok('SCHEDULED UNPUBLISH: the dialog does NOT claim anyone is writing', dlg && !/writing/.test(dlg.msg) && /no longer see it/.test(dlg.msg), dlg && dlg.msg);
ok('SCHEDULED UNPUBLISH: it is now Unpublished', (await stateOf(rowFor(page, P.scheduled))) === 'unpublished');
ok('OFFICER: no JavaScript errors', page.errs.length === 0, page.errs.join('|'));

// ───────────────────────── icon buttons and the phone layout ─────────────────────────
// Publish is the only action that keeps its words; every other action is an icon with a tooltip and an accessible name.
await papersPage(page);
{
  const acts = page.locator('.educbt-papers .educbt-paper-actions');
  const texts = await acts.locator('button:visible, a:visible').evaluateAll((els, fn) => { const seen = new Function('e', 'return (' + fn + ')(e)'); return els.map(e => ({ vis: seen(e), label: e.getAttribute('aria-label'), title: e.getAttribute('title'), cls: e.className, hasSvg: !!e.querySelector('svg') })); }, seenText.toString());
  const textual = texts.filter(t => t.vis !== '');
  ok('ICONS: the only button with visible words in the paper actions is Publish', textual.length > 0 && textual.every(t => t.vis === 'Publish'), JSON.stringify(textual.slice(0, 4)));
  const icons = texts.filter(t => t.vis === '');
  ok('ICONS: there are icon buttons on the page', icons.length >= 8, String(icons.length));
  ok('ICONS: every icon button has an SVG, an accessible name and a tooltip', icons.every(t => t.hasSvg && t.label && t.title), JSON.stringify(icons.filter(t => !(t.hasSvg && t.label && t.title)).slice(0, 3)));
  const kinds = new Set(icons.map(t => t.label));
  for (const want of ['View details', 'View progress', 'Unpublish', 'Delete']) ok(`ICONS: "${want}" is an icon button`, [...kinds].some(k => k.startsWith(want)), [...kinds].join('|'));
  const retakes = await page.locator('[data-lc-action="retake"]').evaluateAll((els, fn) => { const seen = new Function('e', 'return (' + fn + ')(e)'); return els.map(e => seen(e)); }, seenText.toString());
  ok('ICONS: any Retake button has no visible words', retakes.every(t => t === ''), JSON.stringify(retakes));
  const sr = await page.locator('.educbt-papers .educbt-ibtn .educbt-sr').first().evaluate(e => { const r = e.getBoundingClientRect(); return r.width <= 2 && r.height <= 2; });
  ok('ICONS: the hidden text is really hidden (screen readers only)', sr);
  const desk = await page.locator('.educbt-papers').first().evaluate(t => ({ cols: t.querySelectorAll('thead th').length, h: t.querySelector('tbody tr').getBoundingClientRect().height, w: t.getBoundingClientRect().width }));
  ok('COMPACT: the papers table has 6 columns (it had 9) and slim rows', desk.cols === 6 && desk.h < 70, JSON.stringify(desk));
  const ib = await page.locator('.educbt-papers .educbt-ibtn').first().evaluate(e => { const r = e.getBoundingClientRect(); return [Math.round(r.width), Math.round(r.height)]; });
  ok('COMPACT: desktop icon buttons are small (32px)', ib[0] === 32 && ib[1] === 32, JSON.stringify(ib));
}
// ── hover tooltips: every icon says in a sentence what it does, and the bubble stays on screen ──
{
  const KNOWN = { 'View details': /schedule and settings/, 'View progress': /who is writing/, 'View attempts': /every student/, 'Unpublish': /away from students.*Nothing is deleted/, 'Delete': /before anyone has started/, 'Retake': /whole class sits this paper again/, 'Recompose': /question pool/, 'New access code': /old one stops working/, 'Generate access code': /invigilator reads out/ };
  for (const [W, mobile] of [[1400, false], [390, true]]) {
    const ctx = await b.newContext({ viewport: { width: W, height: 900 }, isMobile: mobile, hasTouch: mobile });
    const tp = await ctx.newPage(); tp.setDefaultTimeout(40000); tp.setDefaultNavigationTimeout(90000);
    await tp.goto(BASE + '/portal/login/'); await tp.fill('input[name="username"]', Z.officer); await tp.fill('input[name="password"]', Z.pw);
    await Promise.all([tp.waitForNavigation({ waitUntil: 'load' }).catch(() => {}), tp.click('button[type="submit"]')]);
    await tp.goto(BASE + '/portal/exams/papers/'); await tp.waitForTimeout(2000);
    const btns = tp.locator('.educbt-papers .educbt-ibtn[data-tip]'); const seen = new Map(); const n = await btns.count();
    for (let i = 0; i < n; i++) {
      const el = btns.nth(i); const name = await el.getAttribute('aria-label'); if (seen.has(name)) continue;
      await el.scrollIntoViewIfNeeded(); await el.hover(); await tp.waitForTimeout(240);
      seen.set(name, await el.evaluate(e => { const cs = getComputedStyle(e, '::after'), r = e.getBoundingClientRect(); const w = parseFloat(cs.width);
        const right = r.right - parseFloat(cs.right) - parseFloat(cs.marginRight || 0), left = right - w;
        return { shown: cs.visibility === 'visible' && cs.opacity === '1', text: e.getAttribute('data-tip'), title: e.getAttribute('title'), inside: left >= 0 && right <= innerWidth }; }));
    }
    ok(`TOOLTIP ${W}px: the icon kinds on the page were all hover-tested (${[...seen.keys()].join(', ')})`, seen.size >= 7, String(seen.size));
    ok(`TOOLTIP ${W}px: hovering shows a visible bubble for every icon`, [...seen.values()].every(v => v.shown), JSON.stringify([...seen].filter(([, v]) => !v.shown).map(([k]) => k)));
    ok(`TOOLTIP ${W}px: each bubble describes what the button does, not just its name`, [...seen].every(([k, v]) => v.text.length > k.length + 15 && (!KNOWN[k] || KNOWN[k].test(v.text))), JSON.stringify([...seen].filter(([k, v]) => !(v.text.length > k.length + 15 && (!KNOWN[k] || KNOWN[k].test(v.text)))).map(([k, v]) => [k, v.text])));
    ok(`TOOLTIP ${W}px: the native tooltip text matches, for assistive tools`, [...seen.values()].every(v => v.title === v.text));
    ok(`TOOLTIP ${W}px: every bubble stays fully inside the screen`, [...seen.values()].every(v => v.inside), JSON.stringify([...seen].filter(([, v]) => !v.inside).map(([k]) => k)));
    if (mobile) {
      // a touch has no hover: pressing and holding shows the bubble too
      const un = tp.locator('.educbt-papers [data-lc-action="unpublish"] .educbt-ibtn').first();
      ok('TOOLTIP phone: the stylesheet shows the bubble while an icon is pressed (touch has no hover)', await tp.evaluate(() => [...document.styleSheets].some(ss => { try { return [...ss.cssRules].some(r => r.cssText.includes('hover: none') && r.cssText.includes(':active::after')); } catch (e) { return false; } })));
    }
    await ctx.close();
  }
}

for (const W of [360, 390, 430, 768]) {
  const ctx = await b.newContext({ viewport: { width: W, height: 844 }, isMobile: true, hasTouch: true });
  const mp = await ctx.newPage(); mp.setDefaultTimeout(40000); mp.setDefaultNavigationTimeout(90000);
  await mp.goto(BASE + '/portal/login/'); await mp.fill('input[name="username"]', Z.officer); await mp.fill('input[name="password"]', Z.pw);
  await Promise.all([mp.waitForNavigation({ waitUntil: 'load' }).catch(() => {}), mp.click('button[type="submit"]')]);
  await mp.goto(BASE + '/portal/exams/papers/'); await mp.waitForTimeout(2000);
  const m = await mp.evaluate(() => {
    const vw = innerWidth;
    const vis = e => { const r = e.getBoundingClientRect(), cs = getComputedStyle(e); return r.width > 2 && r.height > 2 && cs.visibility !== 'hidden' && cs.display !== 'none' && !e.closest('thead') && !e.classList.contains('educbt-sr'); };
    const tables = [...document.querySelectorAll('table.educbt-cards')];
    return {
      pageOverflow: document.documentElement.scrollWidth > vw + 1,
      tablesScrolling: tables.filter(t => t.scrollWidth > t.clientWidth + 2).length,
      tables: tables.length,
      overflowing: [...document.querySelectorAll('.educbt-card *')].filter(e => vis(e) && e.getBoundingClientRect().right > vw + 1).length,
      theadVisible: tables.filter(t => { const r = t.querySelector('thead').getBoundingClientRect(); return r.width > 5 && r.height > 5; }).length,
      smallTargets: [...document.querySelectorAll('.educbt-papers .educbt-ibtn, .educbt-papers .educbt-btn--sm')].filter(vis).filter(e => { const r = e.getBoundingClientRect(); return r.width < 38 || r.height < 38; }).length,
      labelled: [...document.querySelectorAll('.educbt-papers tbody td')].filter(td => !td.classList.contains('educbt-card-title') && !td.classList.contains('educbt-card-actions') && !td.getAttribute('data-label')).length,
      cardsLookLikeCards: getComputedStyle(document.querySelector('.educbt-papers tbody tr')).display === 'block',
    };
  });
  ok(`PHONE ${W}px: the page does not scroll sideways`, !m.pageOverflow, JSON.stringify(m));
  ok(`PHONE ${W}px: no table scrolls sideways (each row is a card)`, m.tablesScrolling === 0 && m.cardsLookLikeCards, JSON.stringify(m));
  ok(`PHONE ${W}px: nothing in any card runs off the screen`, m.overflowing === 0, String(m.overflowing));
  ok(`PHONE ${W}px: the column header row is hidden (labels sit on each line instead)`, m.theadVisible === 0, String(m.theadVisible));
  ok(`PHONE ${W}px: icon buttons are at least 38px to tap`, m.smallTargets === 0, String(m.smallTargets));
  ok(`PHONE ${W}px: every data line carries its label`, m.labelled === 0, String(m.labelled));
  if (W === 390) {
    const row = mp.locator(`tr:has(input[name="paper_id"][value="${P.live0}"])`).first();
    ok('PHONE: the live paper card still shows Live and its icon buttons', (await row.locator('.educbt-lifecycle').innerText()).trim() === 'Live' && (await row.locator('[data-lc-action]').count()) === 3);
    let d = null; mp.on('dialog', async x => { d = x.message(); await x.dismiss(); });
    await row.locator('[data-lc-action="unpublish"] button').tap(); await mp.waitForTimeout(900);
    ok('PHONE: tapping Unpublish on a live paper still shows the confirmation', d && /LIVE/.test(d) && /anyone could start/.test(d), String(d));
  }
  await ctx.close();
}

await b.close();

// ───────────────────────── a teacher ─────────────────────────
({ b, page } = await as(Z.teacher));
await page.goto(BASE + '/portal/exams/papers/'); await page.waitForTimeout(2000);
const body = (await page.locator('body').innerText()).replace(/\s+/g, ' ');
const tUnp = await page.locator('[data-lc-action="unpublish"]').count();
const tPub = await page.locator('[data-lc-action="publish"]').count();
ok('TEACHER: has no Unpublish or Publish buttons anywhere on the papers page', tUnp === 0 && tPub === 0, `unpublish=${tUnp} publish=${tPub} url=${page.url()}`);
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
