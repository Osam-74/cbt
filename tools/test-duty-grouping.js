// Proves the staff-assignment form never turns a teacher's duties into a cross-product they do not hold.
// Run: node tools/test-duty-grouping.js
const fs = require('fs'); const path = require('path');
const src = fs.readFileSync(path.join(__dirname, '../assets/js/educbt-duty-groups.js'), 'utf8');
const sandbox = {}; new Function('window', src)(sandbox);
const { groupDuties, expand } = sandbox.EduCBTDuties;
let pass = 0, fail = 0; const ok = (n, c, d) => { if (c) { pass++; console.log('PASS  ' + n); } else { fail++; console.log('FAIL  ' + n + (d ? '  ' + d : '')); } };
const set = (rows) => rows.map(r => r.subjects.slice().sort().join(',') + '@' + r.classes.slice().sort((a,b)=>a-b).join(',')).sort();
const pairs = (rows) => expand(rows).sort();

// THE REPORTED CASE: A in SS1,SS2,SS3 (classes 1,2,3). B in SS1 only (class 1).
const held = { A: [1, 2, 3], B: [1] };
const rows = groupDuties(held);
ok('two rows, not one merged row', rows.length === 2, JSON.stringify(rows));
ok('A keeps all three classes in its own row', set(rows).includes('A@1,2,3'), JSON.stringify(set(rows)));
ok('B is only in class 1', set(rows).includes('B@1'), JSON.stringify(set(rows)));
ok('saving the rows writes exactly the six duties held, never B in 2 or 3', JSON.stringify(pairs(rows)) === JSON.stringify(['A:1','A:2','A:3','B:1'].sort()), JSON.stringify(pairs(rows)));
ok('B is not given to class 2', !pairs(rows).includes('B:2'));
ok('B is not given to class 3', !pairs(rows).includes('B:3'));

// subjects with the SAME classes share a row (fewer rows to look at), still exact
const same = groupDuties({ A: [1, 2], B: [1, 2], C: [3] });
ok('A and B (same classes) share a row', set(same).includes('A,B@1,2'), JSON.stringify(set(same)));
ok('C stays alone', set(same).includes('C@3'));
ok('same-class grouping loses and adds nothing', JSON.stringify(pairs(same)) === JSON.stringify(['A:1','A:2','B:1','B:2','C:3'].sort()));

// edge cases
ok('nothing held gives no rows', groupDuties({}).length === 0);
ok('a subject with no classes is ignored, not a crash', groupDuties({ A: [] }).length === 0);
ok('duplicate class ids collapse', JSON.stringify(pairs(groupDuties({ A: [2, 2, 1] }))) === JSON.stringify(['A:1','A:2']));
ok('class order does not matter for grouping', groupDuties({ A: [3, 1], B: [1, 3] }).length === 1);
ok('overlapping but different sets stay separate', groupDuties({ A: [1, 2], B: [2, 3] }).length === 2);
ok('ids may be strings (as JSON object keys are)', JSON.stringify(pairs(groupDuties({ '12': ['4', '5'] }))) === JSON.stringify(['12:4','12:5']));
// Round trip over many random duty sets: what you load is exactly what saving would write.
let bad = 0; for (let t = 0; t < 500; t++) { const h = {}; const ns = 1 + Math.floor(Math.random()*5); for (let s = 0; s < ns; s++) { const k = 's' + s; h[k] = []; const nc = Math.floor(Math.random()*6); for (let c = 0; c < nc; c++) h[k].push(1 + Math.floor(Math.random()*8)); }
  const want = []; Object.keys(h).forEach(k => Array.from(new Set(h[k])).forEach(c => want.push(k + ':' + c))); if (JSON.stringify(pairs(groupDuties(h))) !== JSON.stringify(want.sort())) bad++; }
ok('500 random duty sets: loading then saving writes exactly what was held', bad === 0, bad + ' differed');
console.log(fail ? `FAILED: ${pass} passed, ${fail} failed` : `OK: ${pass} passed, 0 failed`); process.exit(fail ? 1 : 0);
