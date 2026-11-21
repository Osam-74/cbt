// Browser check: in a WAEC set, every passage in the list has a pencil (edit) and a bin (delete), and both work.
// Run after tools/setup-passage-chart-fixtures.php:  node tools/test-passage-icons-waec-browser.mjs <levelId> <subjectId>
import { chromium } from '/tmp/educbt-browser/node_modules/playwright/index.mjs';
import { execFileSync } from 'node:child_process';
const [LEVEL, SUBJECT, WPR = '/tmp/wpr.sh'] = process.argv.slice(2); const BASE = 'http://127.0.0.1:8080', PW = 'ZpcTest#2026x';
let pass = 0, fail = 0; const ok = (n, c, d = '') => { if (c) { pass++; console.log('PASS  ' + n); } else { fail++; console.log('FAIL  ' + n + '  ' + d); } };
const sql = (q) => JSON.parse(execFileSync(WPR, ['eval', `global $wpdb; $P=$wpdb->prefix."educbt_"; echo json_encode($wpdb->get_results("${q.replace(/"/g, '\\"')}", ARRAY_A));`], { encoding: 'utf8' }).trim().split('\n').pop());
const wipe = () => execFileSync(WPR, ['eval', 'global $wpdb; $P=$wpdb->prefix."educbt_"; $ids=$wpdb->get_col("select id from {$P}passages where title like \'WAEC icons passage%\'"); foreach($ids as $i){ $wpdb->query("delete o from {$P}question_options o join {$P}questions q on q.id=o.question_id where q.passage_id=".(int)$i); $wpdb->delete($P."questions",["passage_id"=>(int)$i]); $wpdb->delete($P."passages",["id"=>(int)$i]); } echo "wiped";'], { encoding: 'utf8' });
wipe();
const b = await chromium.launch(); const page = await (await b.newContext({ viewport: { width: 1300, height: 1500 } })).newPage();
const errs = [], dialogs = []; page.on('pageerror', e => errs.push(String(e).slice(0, 160))); page.on('dialog', d => { dialogs.push(d.message()); d.accept(); });
await page.goto(BASE + '/portal/login/'); await page.fill('input[name="username"]', 'zpc_subject'); await page.fill('input[name="password"]', PW);
await Promise.all([page.waitForNavigation({ waitUntil: 'load' }).catch(() => {}), page.click('button[type="submit"]')]);
await page.goto(BASE + '/portal/exams/questions/'); await page.waitForTimeout(1500);
await page.selectOption('#qs-subject', SUBJECT); await page.waitForTimeout(800); await page.selectOption('#qs-class', LEVEL + ':0'); await page.waitForTimeout(2500);
await page.check('#qs-waec-mode'); await page.waitForTimeout(2500);

// Two passages, each with questions, written through the real comprehension and summary composers.
async function passageSection(label, title, text, q) {
  await page.locator('.qs-waec-sec', { hasText: label }).first().click(); await page.waitForTimeout(1500);
  await page.fill('#p1-title', title); await page.fill('#p1-passage', text); await page.click('#p1-save-passage'); await page.waitForTimeout(2500);
  await page.fill('#qe-stem', q); const m = page.locator('#qe-marks'); if (await m.count()) await m.fill('5').catch(() => {});
  const g = page.locator('#qe-marking-guide'); if (await g.count()) await g.fill('guide').catch(() => {});
  await page.click('#qe-save'); await page.waitForTimeout(2500);
}
await passageSection('Comprehension', 'WAEC icons passage ONE', 'The village woke early. Farmers walked to the field while the market women arranged their wares.', '(a) Who walked to the field?');
await passageSection('Summary', 'WAEC icons passage TWO', 'Rain fell for three days and the river rose until the bridge was covered and the road was closed.', '(a) Summarise the passage.');

// Show the passage list: it is drawn with the question list of the open set.
await page.locator('.qs-waec-sec', { hasText: 'Comprehension' }).first().click(); await page.waitForTimeout(1500);
const listText = async () => (await page.locator('#qs-passage-list').count()) ? await page.locator('#qs-passage-list').innerText() : '';
ok('the passage list is shown in a WAEC set', (await page.locator('#qs-passage-list').count()) === 1, await listText());
ok('it names the first passage', /passage ONE/.test(await listText()));
const row = (t) => page.locator('#qs-passage-list li', { hasText: t });
ok('passage ONE has a pencil (edit) button', (await row('passage ONE').locator('.qs-pass-edit').count()) === 1);
ok('passage ONE has a bin (delete) button', (await row('passage ONE').locator('.qs-pass-del').count()) === 1);
ok('the buttons are labelled for screen readers', /Edit passage/.test(await row('passage ONE').locator('.qs-pass-edit').getAttribute('aria-label')) && /Delete passage/.test(await row('passage ONE').locator('.qs-pass-del').getAttribute('aria-label')));
ok('passage TWO has both as well', (await row('passage TWO').locator('.qs-pass-edit').count()) === 1 && (await row('passage TWO').locator('.qs-pass-del').count()) === 1);

// Pencil: change the title and text; every question on it shows the change.
await row('passage ONE').locator('.qs-pass-edit').click(); await page.waitForTimeout(1200);
ok('the pencil opens an edit window with the current text', (await page.locator('#qpe-body').inputValue()).includes('village woke early'));
await page.fill('#qpe-title', 'WAEC icons passage ONE (corrected)'); await page.fill('#qpe-body', 'The village woke very early. Farmers walked to the field.');
await page.click('#qpe-save'); await page.waitForTimeout(2500);
const saved = sql(`select title, body from {$P}passages where title like 'WAEC icons passage ONE%' limit 1`)[0] || {};
ok('the edit is saved to the passage', saved.title === 'WAEC icons passage ONE (corrected)' && /very early/.test(saved.body || ''), JSON.stringify(saved).slice(0, 160));
ok('the list shows the new title without leaving the page', /ONE \(corrected\)/.test(await listText()), await listText());

// Bin: warns how many questions go, then deletes passage and questions; the other passage is untouched.
await page.waitForFunction(() => !document.getElementById('qs-pass-modal'), null, { timeout: 8000 }).catch(() => {});
ok('the edit window closed after saving', (await page.locator('#qs-pass-modal').count()) === 0);
await row('passage ONE').locator('.qs-pass-del').click(); await page.waitForSelector('#qpd-go', { timeout: 8000 }).catch(() => {});
const warned = (await page.locator('#qs-pass-modal').count()) ? await page.locator('#qs-pass-modal').innerText() : '';
ok('the bin warns that its questions will be deleted with it', /All \d+ question/.test(warned) && /cannot be undone/i.test(warned), warned.slice(0, 260));
await page.click('#qpd-go'); await page.waitForTimeout(3000);
const one = sql(`select id,status from {$P}passages where title like 'WAEC icons passage ONE%'`)[0] || {};
ok('passage ONE is taken out of use (archived, not erased)', one.status === 'archived', JSON.stringify(one));
ok('and the question that was on it went with it', Number(sql(`select count(*) c from {$P}questions where passage_id=${one.id || 0}`)[0].c) === 0);
ok('the list no longer shows passage ONE', !/passage ONE/.test(await listText()), await listText());
ok('passage TWO and its question are untouched', (() => { const t = sql(`select id,status from {$P}passages where title='WAEC icons passage TWO'`)[0] || {}; return t.status === 'active' && Number(sql(`select count(*) c from {$P}questions where passage_id=${t.id || 0}`)[0].c) === 1; })());
ok('no script errors on the page', errs.length === 0, errs.join(' | '));
wipe(); await b.close(); console.log('\n' + (fail ? 'FAILED: ' : 'OK: ') + pass + ' passed, ' + fail + ' failed'); process.exit(fail ? 1 : 0);
