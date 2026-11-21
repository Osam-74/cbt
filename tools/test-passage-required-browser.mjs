// Browser check: a WAEC cloze / comprehension question needs a passage, through the real teacher screen.
// Needs tools/setup-passage-chart-fixtures.php run first (zpc_subject teaches English at its own level).
// Run: node tools/test-passage-required-browser.mjs <levelId> <subjectId> <wp-cli-wrapper>
import { chromium } from '/tmp/educbt-browser/node_modules/playwright/index.mjs';
import { execFileSync } from 'node:child_process';
const [LEVEL, SUBJECT, WPR = '/tmp/wpr.sh'] = process.argv.slice(2); const BASE = 'http://127.0.0.1:8080', PW = 'ZpcTest#2026x';
let pass = 0, fail = 0; const ok = (n, c, d = '') => { if (c) { pass++; console.log('PASS  ' + n); } else { fail++; console.log('FAIL  ' + n + '  ' + d); } };
// Straight from the database, so the check does not depend on how the page happens to read things back.
const sql = (q) => JSON.parse(execFileSync(WPR, ['eval', `global $wpdb; $P=$wpdb->prefix."educbt_"; echo json_encode($wpdb->get_results("${q.replace(/"/g, '\\"')}", ARRAY_A));`], { encoding: 'utf8' }).trim().split('\n').pop());
const SETQ = `select id from {$P}question_sets where subject_id=${SUBJECT} and level_id=${LEVEL} and waec_mode=1 and exam_type='objective' order by id desc limit 1`;
const setId = () => Number((sql(SETQ)[0] || {}).id || 0);
const n = (where = '1=1') => Number(sql(`select count(*) c from {$P}questions where question_set_id=${setId()} and ${where}`)[0].c);

const b = await chromium.launch(); const page = await (await b.newContext({ viewport: { width: 1300, height: 1400 } })).newPage();
const errs = []; page.on('pageerror', e => errs.push(String(e).slice(0, 160))); page.on('dialog', d => d.accept());
await page.goto(BASE + '/portal/login/'); await page.fill('input[name="username"]', 'zpc_subject'); await page.fill('input[name="password"]', PW);
await Promise.all([page.waitForNavigation({ waitUntil: 'load' }).catch(() => {}), page.click('button[type="submit"]')]);
await page.goto(BASE + '/portal/exams/questions/'); await page.waitForTimeout(1500);
await page.selectOption('#qs-subject', SUBJECT); await page.waitForTimeout(800); await page.selectOption('#qs-class', LEVEL + ':0'); await page.waitForTimeout(2500);
await page.check('#qs-waec-mode'); await page.waitForTimeout(2500);

// 1. Through the real screen: the cloze composer writes its passage and the gaps, and is accepted.
await page.locator('.qs-waec-sec', { hasText: 'Cloze' }).first().click(); await page.waitForTimeout(1200);
ok('the cloze composer opens', await page.locator('#cz-passage').isVisible());
await page.fill('#cz-passage', 'Education is the _1_ of a nation. Without it progress is _2_ and people stay _3_ .');
await page.click('#cz-parse'); await page.waitForTimeout(600);
const words = [['key', 'door', 'road', 'wall'], ['slow', 'fast', 'stuck', 'lost'], ['poor', 'rich', 'calm', 'proud']];
for (let g = 0; g < 3; g++) { const row = page.locator('.cz-gap').nth(g); const o = row.locator('.cz-opt'); for (let i = 0; i < 4; i++) await o.nth(i).fill(words[g][i]); await row.locator('input[type=radio]').first().check(); }
await page.click('#cz-save'); await page.waitForTimeout(4500);
ok('the real cloze composer saves its 3 gaps', n("section='paper1:cloze'") === 3, String(n("section='paper1:cloze'")));
ok('...every one carries a passage', n("section='paper1:cloze' and passage_id is not null and passage_id>0") === 3);

// 2. A forged save of a cloze question with no passage is refused with the clear message, and saves nothing.
const SID = setId(); const before = n();
const call = (method, path, body) => page.evaluate(async ({ method, path, body }) => { const r = await fetch(EduCBTQS.root + path, { method, credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': EduCBTQS.nonce }, body: JSON.stringify(body) }); return { status: r.status, json: await r.json().catch(() => ({})) }; }, { method, path, body });
const opts = [{ text: 'A', is_correct: true }, { text: 'B' }, { text: 'C' }, { text: 'D' }];
const bad = await call('POST', `question-sets/${SID}/questions`, { stem: 'Forged cloze gap with no passage', marks: 1, options: opts, section: 'paper1:cloze', source_method: 'manual' });
ok('a cloze question posted with no passage is refused (400)', bad.status === 400 && bad.json.data?.reason === 'passage_required', JSON.stringify(bad).slice(0, 220));
ok('the answer tells the teacher what to do', /Choose or add the passage first/.test(bad.json.message || ''), JSON.stringify(bad.json).slice(0, 200));
ok('and nothing was saved', n() === before);
const fine = await call('POST', `question-sets/${SID}/questions`, { stem: 'Antonym needs no passage', marks: 1, options: opts, section: 'paper1:antonyms', source_method: 'manual' });
ok('a section that needs no passage is still accepted', fine.status === 200, JSON.stringify(fine).slice(0, 200));

// 3. A forged edit that strips the passage off a saved cloze question is refused; an ordinary edit is not.
const cloze = Number(sql(`select id from {$P}questions where question_set_id=${SID} and section='paper1:cloze' limit 1`)[0].id);
const strip = await call('PUT', `question-sets/${SID}/questions/${cloze}`, { passage_id: 0 });
ok('taking the passage off a cloze question is refused (400)', strip.status === 400 && strip.json.data?.reason === 'passage_required', JSON.stringify(strip).slice(0, 220));
ok('...with the same clear message', /Choose or add the passage first/.test(strip.json.message || ''));
ok('...and the passage is still attached', Number(sql(`select passage_id p from {$P}questions where id=${cloze}`)[0].p) > 0);
const reword = await call('PUT', `question-sets/${SID}/questions/${cloze}`, { stem: 'Reworded gap', marks: 1 });
ok('an ordinary edit of that question still works', reword.status === 200, JSON.stringify(reword).slice(0, 200));

// 4. Comprehension through the real screen: passage first, then its question.
await page.locator('.qs-waec-sec', { hasText: 'Comprehension' }).first().click(); await page.waitForTimeout(1500);
await page.fill('#p1-title', 'Rule browser test passage'); await page.fill('#p1-passage', 'The village woke early. Farmers walked to the field while the market women arranged their wares.');
await page.click('#p1-save-passage'); await page.waitForTimeout(2500);
await page.fill('#qe-stem', '(a) Who walked to the field?'); const m = page.locator('#qe-marks'); if (await m.count()) await m.fill('5').catch(() => {});
const g = page.locator('#qe-marking-guide'); if (await g.count()) await g.fill('guide').catch(() => {});
await page.click('#qe-save'); await page.waitForTimeout(3000);
const theo = Number(sql(`select count(*) c from {$P}questions q join {$P}question_sets s on s.id=q.question_set_id where s.subject_id=${SUBJECT} and s.level_id=${LEVEL} and s.waec_mode=1 and q.section='paper2:comprehension' and q.passage_id>0`)[0].c);
ok('a comprehension question written after its passage still saves with it', theo === 1, String(theo));
ok('no script errors on the page', errs.length === 0, errs.join(' | '));
await b.close(); console.log('\n' + (fail ? 'FAILED: ' : 'OK: ') + pass + ' passed, ' + fail + ' failed'); process.exit(fail ? 1 : 0);
