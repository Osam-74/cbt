// Theory answered on paper, in a real browser. Needs the fixtures from tools/setup-theory-paper-fixtures.php
// (ztp_teacher, ztp_student, ztp_student2, all with password ZtpTest#2026x). Run: node tools/test-theory-on-paper-browser.mjs <paperId> <subjectId> <levelId>
import { chromium } from '/tmp/educbt-browser/node_modules/playwright/index.mjs';
const BASE = 'http://127.0.0.1:8080';
const [PAPER, SUBJECT, LEVEL] = process.argv.slice(2);
let pass = 0, fail = 0;
const ok = (n, c, d = '') => { if (c) { pass++; console.log('PASS  ' + n); } else { fail++; console.log('FAIL  ' + n + '  ' + d); } };
const browser = await chromium.launch();
const errs = [];

async function login(user, width = 1300, height = 1000) {
  const ctx = await browser.newContext({ viewport: { width, height } });
  const page = await ctx.newPage();
  page.on('pageerror', e => errs.push(user + ': ' + String(e)));
  page.on('dialog', d => d.accept());
  await page.goto(BASE + '/portal/login/');
  await page.fill('input[name="username"]', user);
  await page.fill('input[name="password"]', 'ZtpTest#2026x');
  await Promise.all([page.waitForNavigation({ waitUntil: 'load' }).catch(() => {}), page.click('button[type="submit"]')]);
  return { ctx, page };
}

// ───────────────────────── 1. the teacher's toggle ─────────────────────────
{
  const { ctx, page } = await login('ztp_teacher');
  await page.goto(BASE + '/portal/exams/questions/'); await page.waitForTimeout(1500);
  await page.selectOption('#qs-subject', SUBJECT); await page.waitForTimeout(800);
  const opts = await page.locator('#qs-class option').allTextContents();
  const val = await page.locator('#qs-class option').evaluateAll(os => os.map(o => o.value).filter(v => v));
  await page.selectOption('#qs-class', val[0]); await page.waitForTimeout(2500);

  ok('objective: the on-paper box is not offered', !(await page.locator('#qs-paper-wrap').isVisible()));
  await page.click('.qs-type-btn[data-type="theory"]'); await page.waitForTimeout(2500);
  ok('theory: the box appears', await page.locator('#qs-paper-wrap').isVisible());
  ok('theory: the stored set already has it ticked (loaded from the saved set)', await page.locator('#qs-theory-paper').isChecked());
  ok('the wording says what it does', (await page.locator('#qs-paper-wrap').innerText()).includes('answer this theory on paper'));
  await page.screenshot({ path: '/tmp/top_teacher_set.png', fullPage: false });

  // the set is approved, so the box is locked
  ok('an approved set has the box locked', await page.locator('#qs-theory-paper').isDisabled());

  // back to objective hides it again
  await page.click('.qs-type-btn[data-type="objective"]'); await page.waitForTimeout(2000);
  ok('back on objective the box disappears', !(await page.locator('#qs-paper-wrap').isVisible()));
  await ctx.close();
}

// ───────────────────────── 2. the student's screen ─────────────────────────
for (const [label, w, h] of [['desktop', 1300, 1000], ['phone', 390, 800]]) {
  const { ctx, page } = await login('ztp_student', w, h);
  await page.goto(BASE + '/portal/student/exam/' + PAPER + '/'); await page.waitForTimeout(1500);
  const start = page.locator('#exam-start').first();
  if (await start.count()) { await start.click().catch(() => {}); }
  await page.waitForTimeout(2500);
  ok(`[${label}] the paper opened`, await page.locator('#exam-sitting').isVisible().catch(() => false) || (await page.locator('.exam-grid__cell').count()) > 0);

  // an objective question works as always
  ok(`[${label}] objective options are there`, (await page.locator('.exam-option, [name="opt"], .exam-options input').count()) > 0 || (await page.locator('#exam-options button, #exam-options label').count()) > 0);

  // switch to theory
  const thy = page.locator('#exam-toggle-theory');
  ok(`[${label}] the Theory button is offered`, await thy.isVisible());
  await thy.click(); await page.waitForTimeout(800);
  const body = await page.locator('#exam-options').innerText();
  ok(`[${label}] the "answer on paper" note is shown`, /answer this section on paper/i.test(body), body.slice(0, 160));
  ok(`[${label}] there is NO answer box on the page`, (await page.locator('textarea').count()) === 0, 'textareas: ' + (await page.locator('textarea').count()));
  ok(`[${label}] the question text can be read`, /photosynthesis/i.test(await page.locator('#exam-text').innerText()));
  ok(`[${label}] the parts are listed read only (1a, 1b)`, /1a/i.test(body) && /1b/i.test(body) && /raw materials/i.test(body), body.slice(0, 200));
  ok(`[${label}] marks for each part are shown`, /6 marks/.test(body) && /4 marks/.test(body), body.slice(0, 200));
  ok(`[${label}] the progress line does not claim "0 answered"`, /on paper/i.test(await page.locator('#exam-progress').innerText()), await page.locator('#exam-progress').innerText());
  ok(`[${label}] no grid cell reads as unanswered-and-required`, (await page.locator('.exam-grid__cell.is-done').count()) === 0);
  if (label === 'phone') {
    const over = await page.evaluate(() => document.documentElement.scrollWidth > window.innerWidth + 1);
    ok('[phone] no sideways scrolling', !over);
  }
  await page.screenshot({ path: `/tmp/top_student_${label}.png`, fullPage: false });

  // the server refuses a typed theory answer, even if someone bypasses the screen
  if (label === 'desktop') {
    const result = await page.evaluate(async () => {
      const cfg = window.EduCBTExam || {};
      // find the open attempt through the page's own state: ask the API the same way the page does
      const nonce = cfg.nonce, root = cfg.root;
      const r = await fetch(root + 'exam/' + cfg.paperId + '/start', { method: 'POST', headers: { 'X-WP-Nonce': nonce, 'Content-Type': 'application/json' }, body: '{}' });
      const j = await r.json();
      const att = j.attempt_id, tok = j.session_token, qid = (j.questions.find(q => q.type === 'theory') || {}).id;
      const a = await fetch(root + 'attempt/' + att + '/answer', { method: 'POST', headers: { 'X-WP-Nonce': nonce, 'Content-Type': 'application/json' }, body: JSON.stringify({ question_id: qid, answer_text: 'sneaky typed answer', session_token: tok }) });
      return { start_flag: j.theory_on_paper, answer: await a.json(), att, qid };
    });
    ok('the start response carries theory_on_paper', result.start_flag === true, JSON.stringify(result).slice(0, 200));
    ok('the server refuses a typed theory answer', result.answer && result.answer.saved === false && result.answer.reason === 'theory_on_paper', JSON.stringify(result.answer));
  }
  await ctx.close();
}

// ───────────────────────── 3. the marks sheet ─────────────────────────
{
  const { ctx, page } = await login('ztp_teacher');
  await page.goto(BASE + '/portal/exams/marking/'); await page.waitForTimeout(1500);
  ok('the paper is on the teacher\'s to-do list', (await page.locator('body').innerText()).includes('ZZTP'), 'list missing the paper');
  await page.goto(BASE + '/portal/exams/marking/' + PAPER + '/'); await page.waitForTimeout(1500);
  const text = await page.locator('main, body').first().innerText();
  ok('the page explains why there is nothing typed to read', /answered on paper/i.test(text));
  ok('the button says "Enter marks", not "View submission"', /Enter marks/.test(text) && !/View submission/.test(text));
  ok('the instruction line talks about entering marks, not revealing answers', /type the mark you gave/i.test(text) && !/reveal a student/i.test(text));
  ok('Ife is listed, not marked yet', /Ife/.test(text) && /Not marked/i.test(text));

  await page.locator('.educbt-toggle-marking').first().click(); await page.waitForTimeout(600);
  await page.locator('.educbt-marking-panel details summary').first().click().catch(() => {}); await page.waitForTimeout(300);
  const panel = await page.locator('.educbt-marking-panel').first().innerText();
  ok('no "No answer written" text anywhere in the sheet', !/No answer written/i.test(panel));
  ok('the question and its marking guide are there for the teacher', /leaves are green|raw materials|products/i.test(panel) && (await page.locator('.educbt-marking-panel details').first().textContent()).includes('Award 1 mark'));
  const inputs = page.locator('.educbt-marking-input');
  ok('one mark box per theory part: 1a, 1b and the standalone question', (await inputs.count()) === 3, 'boxes: ' + (await inputs.count()));
  const maxes = await inputs.evaluateAll(els => els.map(e => e.getAttribute('max')));
  ok('each box is limited to its part\'s own maximum (4, 6 and 10 between them)', JSON.stringify([...maxes].sort((a, b) => a - b)) === JSON.stringify(['4', '6', '10']), JSON.stringify(maxes));
  await page.screenshot({ path: '/tmp/top_marks_sheet.png', fullPage: true });

  // fill each box with a mark that suits ITS OWN maximum: 10 -> 8, 6 -> 5, 4 -> 3  (total 16)
  const give = { '10': '8', '6': '5', '4': '3' };
  for (let i = 0; i < maxes.length; i++) { await inputs.nth(i).fill(give[maxes[i]]); }
  const expected = maxes.map(m => give[m]);
  await Promise.all([page.waitForNavigation({ waitUntil: 'load' }).catch(() => {}), page.locator('.educbt-marking-panel button[type="submit"]').first().click()]);
  await page.waitForTimeout(1500);
  const after = await page.locator('body').innerText();
  ok('after saving Ife shows Complete', /Complete/.test(after), after.replace(/\n+/g, ' | ').slice(0, 300));
  ok('the running total reads 16 / 20', /16\s*\/\s*20/.test(after), after.match(/\d+\s*\/\s*\d+/g)?.join(' ') || '');

  // reload: values persisted
  await page.reload(); await page.waitForTimeout(1200);
  await page.locator('.educbt-toggle-marking').first().click(); await page.waitForTimeout(500);
  const vals = await page.locator('.educbt-marking-input').evaluateAll(els => els.map(e => e.value));
  ok('after a reload the marks are still there', JSON.stringify(vals) === JSON.stringify(expected), JSON.stringify(vals) + ' vs ' + JSON.stringify(expected));
  await ctx.close();
}

// ───────────────────────── 4. the exam score ─────────────────────────
{
  const { ctx, page } = await login('ztp_teacher');
  await ctx.close();
}

ok('no JavaScript errors anywhere', errs.length === 0, errs.join(' | ').slice(0, 300));
await browser.close();
console.log('\n' + (fail ? 'FAILED: ' : 'OK: ') + pass + ' passed, ' + fail + ' failed');
process.exit(fail ? 1 : 0);
