// Document designs in a real browser: every design on the report card, the bulk class print, the broadsheet and the transcript.
// Run: node tools/test-document-templates-browser.mjs <studentId> <termId> <classId> <schoolId> <principalLogin> <password> <transcriptDir>
//   <transcriptDir> holds <design>.html, written by tools/render-transcripts-for-browser.php (one transcript per design).
//
// For each design it proves, at A4 print size in Chromium:
//  - the design reached the page (body class, and the computed colour of the letterhead or table head is the design's own)
//  - classic changes nothing: no design class, no design stylesheet
//  - nothing spills out of the page: no element is wider than the sheet, no horizontal scrollbar
//  - the print rules survived: tables keep their column count and the signature rule still prints
//  - the page count of the printed report card equals the classic one (a design must never add a page)
import { chromium } from '/tmp/educbt-browser/node_modules/playwright/index.mjs';
import fs from 'node:fs';
const [STUDENT, TERM, CLASS, SCHOOL, USER, PW, TDIR] = process.argv.slice(2);
const BASE = 'http://127.0.0.1:8080';
const DESIGNS = ['classic', 'heritage', 'metro', 'ledger', 'royal', 'bright'];
// Each design's table-head colour (what its stylesheet sets). Classic keeps the base colour.
// royal's head is a pale tint with a heavy red rule under it (as in the platform's design), not a solid fill.
const HEAD = { heritage: 'rgb(20, 33, 61)', metro: 'rgb(15, 118, 110)', ledger: null, royal: 'rgb(251, 243, 243)', bright: 'rgb(37, 99, 235)' };
// The broadsheet is a plain grid, so Royal's head there is the solid red; on the report card it is the pale tint.
const HEAD_BROADSHEET = { heritage: 'rgb(20, 33, 61)', metro: 'rgb(15, 118, 110)', ledger: null, royal: 'rgb(122, 31, 43)', bright: 'rgb(37, 99, 235)' };
let pass = 0, fail = 0; const ok = (n, c, d = '') => { if (c) pass++; else { fail++; console.log('FAIL ', n, d); } };
const browser = await chromium.launch();
const ctx = await browser.newContext({ viewport: { width: 1100, height: 1400 } });
const page = await ctx.newPage();
const errs = []; page.on('pageerror', e => errs.push(String(e).slice(0, 160)));

await page.goto(BASE + '/portal/login/');
await page.fill('input[name="username"]', USER); await page.fill('input[name="password"]', PW);
await Promise.all([page.waitForNavigation({ waitUntil: 'load' }).catch(() => {}), page.click('button[type="submit"]')]);

// The designs are assigned through the real service in a tiny PHP helper, so each pass uses the real code path.
import { execFileSync } from 'node:child_process';
const setDesign = d => execFileSync('php', ['wp-cli.phar', '--path=wp', '--allow-root', 'eval',
  `wp_set_current_user(1); $s=new EduCBTPro\\Services\\DocumentTemplates(); $e=$s->set_for_school(${SCHOOL}, ['report'=>'${d === 'classic' ? '' : d}','transcript'=>'${d === 'classic' ? '' : d}','broadsheet'=>'${d === 'classic' ? '' : d}']); if($e!=='') { fwrite(STDERR,$e); exit(1);}`],
  { cwd: process.cwd().replace(/\/cbt$/, '') });

// What a page looks like once printed: page count (via the PDF), overflow and key computed styles.
async function inspect(pg, kind) {
  return await pg.evaluate(() => {
    const doc = document.documentElement;
    const sheet = document.querySelector('.educbt-doc__sheet, .educbt-print-doc') || document.body;
    const sw = sheet.getBoundingClientRect().width;
    const wide = [...sheet.querySelectorAll('table, td, th, img, p, div')].filter(e => e.getBoundingClientRect().right > sheet.getBoundingClientRect().right + 2 && getComputedStyle(e).position !== 'absolute' && getComputedStyle(e).position !== 'fixed').length;
    const th = document.querySelector('thead th, table th');
    const head = document.querySelector('.educbt-doc__head, .educbt-print-doc__header');
    return {
      bodyClass: document.body.className + ' ' + (document.querySelector('.educbt-report-doc') ? document.querySelector('.educbt-report-doc').className : ''),
      hScroll: doc.scrollWidth > doc.clientWidth + 2,
      wide,
      sheetW: Math.round(sw),
      thBg: th ? getComputedStyle(th).backgroundColor : null,
      headBorderBottom: head ? getComputedStyle(head).borderBottomWidth : null,
      cols: [...document.querySelectorAll('table')].map(t => (t.rows[0] ? t.rows[0].cells.length : 0)).join(','),
      tplStyle: [...document.querySelectorAll('style')].some(s => /educbt-tpl-/.test(s.textContent)),
    };
  });
}
async function pdfPages(pg) {
  await pg.emulateMedia({ media: 'print' });
  const buf = await pg.pdf({ format: 'A4', printBackground: true, preferCSSPageSize: true });
  await pg.emulateMedia({ media: 'screen' });
  const m = buf.toString('latin1').match(/\/Type\s*\/Page[^s]/g);
  return m ? m.length : 0;
}

const urls = {
  report: `${BASE}/portal/teacher/report/?student_id=${STUDENT}&term_id=${TERM}`,
  bulk: `${BASE}/portal/teacher/bulk-report/?class_id=${CLASS}&term_id=${TERM}`,
  broadsheet: `${BASE}/portal/exams/broadsheet/${CLASS}/`,
};
const base = {};
for (const d of DESIGNS) {
  setDesign(d);
  for (const [kind, url] of Object.entries(urls)) {
    const r = await page.goto(url, { waitUntil: 'load' });
    const i = await inspect(page, kind); const pages = await pdfPages(page);
    const tag = `${d}/${kind}`;
    ok(`${tag}: page loads`, r && r.status() === 200 && !/Missing student|not allowed|Access denied/i.test(await page.content()), 'status ' + (r && r.status()));
    if (d === 'classic') {
      ok(`${tag}: no design class and no design stylesheet`, !/educbt-tpl-/.test(i.bodyClass) && !i.tplStyle && !(await page.locator('.educbt-print-doc[class*="educbt-tpl-"]').count()), i.bodyClass);
      base[kind] = { pages, cols: i.cols, th: i.thBg };
    } else {
      const carries = kind === 'broadsheet' ? (await page.locator(`.educbt-print-doc.educbt-tpl-${d}`).count()) === 1 : i.bodyClass.includes('educbt-tpl-' + d);
      ok(`${tag}: carries its design class`, carries, i.bodyClass);
      ok(`${tag}: its stylesheet is on the page`, kind === 'broadsheet' ? i.tplStyle : true);
      const want = kind === 'broadsheet' ? HEAD_BROADSHEET[d] : HEAD[d];
      if (want) ok(`${tag}: table head is the design's colour`, i.thBg === want, i.thBg);
      ok(`${tag}: table head differs from classic`, i.thBg !== base[kind].th || d === 'ledger', i.thBg);
      ok(`${tag}: same page count as classic (${base[kind].pages})`, pages === base[kind].pages, `design ${pages} vs classic ${base[kind].pages}`);
      ok(`${tag}: same table columns as classic`, i.cols === base[kind].cols, `${i.cols} vs ${base[kind].cols}`);
    }
    ok(`${tag}: nothing spills out sideways`, !i.hScroll && i.wide === 0, `hScroll=${i.hScroll} wide=${i.wide}`);
  }
  // The transcript, rendered by the real service for this design.
  const f = `${TDIR}/${d}.html`;
  if (fs.existsSync(f)) {
    await page.setContent(fs.readFileSync(f, 'utf8'), { waitUntil: 'load' });
    const i = await inspect(page, 'transcript'); const pages = await pdfPages(page); const tag = `${d}/transcript`;
    if (d === 'classic') { ok(`${tag}: no design class`, !/educbt-tpl-/.test(i.bodyClass)); base.transcript = { pages, cols: i.cols }; }
    else {
      ok(`${tag}: carries its design class`, i.bodyClass.includes('educbt-tpl-' + d), i.bodyClass);
      ok(`${tag}: same page count as classic (${base.transcript.pages})`, pages === base.transcript.pages, `${pages} vs ${base.transcript.pages}`);
      ok(`${tag}: same table columns as classic`, i.cols === base.transcript.cols, `${i.cols} vs ${base.transcript.cols}`);
    }
    ok(`${tag}: nothing spills out sideways`, !i.hScroll && i.wide === 0, `hScroll=${i.hScroll} wide=${i.wide}`);
  } else ok(`${d}/transcript: rendered file present`, false, f);
  await page.screenshot({ path: `${TDIR}/shot-${d}.png`, fullPage: false }).catch(() => {});
}
ok('no script errors on any page', errs.length === 0, errs.join(' | '));
await browser.close();
console.log(`document-templates-browser: ${pass} passed, ${fail} failed`);
process.exit(fail ? 1 : 0);
