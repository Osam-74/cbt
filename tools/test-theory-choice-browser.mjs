// Theory: how many each student answers, and compulsory questions, in a real browser.
// Needs the fixtures from tools/setup-theory-choice-fixtures.php (ztc_teacher, ztc_typed, ztc_paper, password ZtcTest#2026x).
// Run: node tools/test-theory-choice-browser.mjs <subjectId> <paperTyped> <paperPaper> <compulsoryIdA> <compulsoryIdB>
import { chromium } from '/tmp/educbt-browser/node_modules/playwright/index.mjs';
const BASE = 'http://127.0.0.1:8080';
const [SUBJECT, PAPER_TYPED, PAPER_PAPER, COMP_A, COMP_B, PLAIN_Q] = process.argv.slice(2);   // PLAIN_Q: id of a theory question that is NOT compulsory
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
  await page.fill('input[name="password"]', 'ZtcTest#2026x');
  await Promise.all([page.waitForNavigation({ waitUntil: 'load' }).catch(() => {}), page.click('button[type="submit"]')]);
  return { ctx, page };
}

async function press(page, loc) {
  // The sticky submit bar and the scope card sit over buttons mid-page, so a coordinate click lands on them. Click the
  // element itself, which fires exactly the handler a real click on it would.
  await loc.evaluate(el => { el.scrollIntoView({ block: 'center' }); el.click(); });
}

// ───────────────────────── 1. the teacher's screen ─────────────────────────
{
  const { ctx, page } = await login('ztc_teacher');
  await page.goto(BASE + '/portal/exams/questions/'); await page.waitForTimeout(1500);
  await page.selectOption('#qs-subject', SUBJECT); await page.waitForTimeout(800);
  const val = await page.locator('#qs-class option').evaluateAll(os => os.map(o => o.value).filter(v => v));
  await page.selectOption('#qs-class', val[0]); await page.waitForTimeout(2500);

  ok('objective: the "how many" box is not offered', !(await page.locator('#qs-answers-wrap').isVisible()));
  await page.click('.qs-type-btn[data-type="theory"]'); await page.waitForTimeout(2500);
  ok('theory: the "how many does each student answer" box appears', await page.locator('#qs-answers-wrap').isVisible());
  ok('the saved number (3) is loaded into the box', (await page.locator('#qs-theory-answers').inputValue()) === '3', await page.locator('#qs-theory-answers').inputValue());
  ok('the wording says what leaving it at 0 does', /0 = all/i.test(await page.locator('#qs-theory-answers').getAttribute('placeholder') || '') || /every student gets all/i.test(await page.locator('#qs-answers-wrap').innerText()));
  ok('the list shows a Compulsory badge on exactly the two ticked questions', (await page.locator('.educbt-pill', { hasText: /^Compulsory$/ }).count()) === 2, 'badges: ' + (await page.locator('.educbt-pill', { hasText: /^Compulsory$/ }).count()));
  ok('no warning while the ticks (2) are within the number (3)', !(await page.locator('#qs-answers-note').isVisible()));

  // change the number: saved and still there after a reload
  await page.fill('#qs-theory-answers', '4'); await page.locator('#qs-theory-answers').dispatchEvent('change'); await page.waitForTimeout(1500);
  await page.reload(); await page.waitForTimeout(1500);
  await page.selectOption('#qs-subject', SUBJECT); await page.waitForTimeout(800);
  await page.selectOption('#qs-class', val[0]); await page.waitForTimeout(2000);
  await page.click('.qs-type-btn[data-type="theory"]'); await page.waitForTimeout(2500);
  ok('the new number (4) survived a reload', (await page.locator('#qs-theory-answers').inputValue()) === '4', await page.locator('#qs-theory-answers').inputValue());

  // more ticked than answered: the teacher is told
  await page.fill('#qs-theory-answers', '1'); await page.locator('#qs-theory-answers').dispatchEvent('change'); await page.waitForTimeout(1200);
  const note = (await page.locator('#qs-answers-note').isVisible()) ? await page.locator('#qs-answers-note').innerText() : '';
  ok('2 ticked but 1 answered: the teacher is told every student gets both', /2 questions are ticked compulsory/i.test(note) && /all 2 compulsory/i.test(note), note);

  // the tick on an existing question can be changed in the editor
  await page.fill('#qs-theory-answers', '3'); await page.locator('#qs-theory-answers').dispatchEvent('change'); await page.waitForTimeout(1200);
  const editBtns = page.locator('.qs-edit-btn');
  ok('the questions are editable (set is a draft)', (await editBtns.count()) >= 5, 'edit buttons: ' + (await editBtns.count()));
  await press(page, page.locator('.qs-edit-btn[data-qid="' + PLAIN_Q + '"]')); await page.waitForTimeout(900);   // a question that is NOT compulsory
  const box = page.locator('.qs-card[data-qid="' + PLAIN_Q + '"] .qs-edit-compulsory');
  ok('the edit form has a Compulsory tick, unticked for question two', (await box.count()) === 1 && !(await box.isChecked()));
  await box.evaluate(el => { el.scrollIntoView({ block: 'center' }); el.checked = true; el.dispatchEvent(new Event('change', { bubbles: true })); });
  await press(page, page.locator('.qs-save-edit[data-qid="' + PLAIN_Q + '"]')); await page.waitForTimeout(1800);
  ok('after saving, three questions carry the badge', (await page.locator('.educbt-pill', { hasText: /^Compulsory$/ }).count()) === 3, 'badges: ' + (await page.locator('.educbt-pill', { hasText: /^Compulsory$/ }).count()));
  await page.screenshot({ path: '/tmp/ztc_teacher.png', fullPage: false });
  await ctx.close();
}

// ───────────────────────── 2. the student's screen, typed and read-only ─────────────────────────
for (const [mode, user, paper] of [['typed', 'ztc_typed', PAPER_TYPED], ['on paper', 'ztc_paper', PAPER_PAPER]]) {
  for (const [label, w, h] of [['desktop', 1300, 1000], ['phone', 390, 800]]) {
    const { ctx, page } = await login(user, w, h);
    const tag = `[${mode}/${label}]`;
    await page.goto(BASE + '/portal/student/exam/' + paper + '/'); await page.waitForTimeout(1500);
    const start = page.locator('#exam-start').first();
    if (await start.count()) { await start.click().catch(() => {}); }
    await page.waitForTimeout(2500);
    ok(`${tag} the paper opened`, (await page.locator('.exam-grid__cell').count()) > 0);

    await page.locator('#exam-toggle-theory').click(); await page.waitForTimeout(800);
    const total = await page.locator('.exam-grid__cell').count();
    ok(`${tag} the student has exactly 3 theory questions (not all 5)`, total === 3, 'cells: ' + total);

    // walk every theory question and read what the screen says
    let sawCompulsory = 0, sawInstruction = 0, sawAll = [];
    for (let i = 0; i < total; i++) {
      if (i > 0) { await page.locator('#exam-next').click(); await page.waitForTimeout(500); }
      const text = await page.locator('#exam-options').innerText();
      const qtext = await page.locator('#exam-text').innerText();
      sawAll.push(qtext.slice(0, 40));
      if (/compulsory/i.test(text)) { sawCompulsory++; }
      if (/Answer all 3 of the theory questions/.test(text)) { sawInstruction++; }
    }
    ok(`${tag} the instruction "Answer all 3 of the theory questions" is on every theory screen`, sawInstruction === total, `${sawInstruction}/${total}`);
    ok(`${tag} exactly the two compulsory questions say "Compulsory"`, sawCompulsory === 2, `${sawCompulsory} of ${total}: ` + sawAll.join(' | '));
    ok(`${tag} questions arrive in the order they were written`, (() => { const nums = sawAll.map(t => ['one', 'two', 'three', 'four', 'five'].findIndex(w => t.toLowerCase().includes(w))); return nums.every((n, i) => n >= 0 && (i === 0 || n > nums[i - 1])); })(), sawAll.join(' | '));

    // the first theory question is compulsory (fixture: one and four are ticked, and every hand includes both)
    await page.locator('#exam-grid .exam-grid__cell, .exam-grid__cell').first().click(); await page.waitForTimeout(500);
    const first = await page.locator('#exam-options').innerText();
    ok(`${tag} the first screen shows the badge and the instruction together`, /compulsory/i.test(first) && /Answer all 3/.test(first), first.slice(0, 160));

    if (mode === 'typed') {
      ok(`${tag} typed mode: an answer box is there to write in`, (await page.locator('textarea').count()) > 0);
      ok(`${tag} typed mode: no "on paper" note`, !/answer this section on paper/i.test(first));
      const area = page.locator('textarea.exam-written').first();
      await area.evaluate(el => el.scrollIntoView({ block: 'center' }));
      await area.fill('ZZTC typed answer');
      await area.evaluate(el => el.blur()); await page.waitForTimeout(1500);
      ok(`${tag} typed mode: what the student typed is kept after leaving the box`, (await area.inputValue()) === 'ZZTC typed answer');
    } else {
      ok(`${tag} read-only mode: still NO answer box`, (await page.locator('textarea').count()) === 0);
      ok(`${tag} read-only mode: the "answer on paper" note is still shown`, /answer this section on paper/i.test(first), first.slice(0, 160));
      ok(`${tag} read-only mode: progress says to answer on paper`, /on paper/i.test(await page.locator('#exam-progress').innerText()));
    }
    if (label === 'phone') {
      ok(`${tag} no sideways scrolling`, !(await page.evaluate(() => document.documentElement.scrollWidth > window.innerWidth + 1)));
    }
    await page.screenshot({ path: `/tmp/ztc_${mode.replace(' ', '_')}_${label}.png`, fullPage: false });
    await ctx.close();
  }
}

ok('no JavaScript errors anywhere', errs.length === 0, errs.join(' | ').slice(0, 300));
await browser.close();
console.log('\n' + (fail ? 'FAILED: ' : 'OK: ') + pass + ' passed, ' + fail + ' failed');
process.exit(fail ? 1 : 0);
