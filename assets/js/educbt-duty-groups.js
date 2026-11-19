/**
 * Turns what a teacher already holds (subject -> the classes they teach it in) into the rows of the assignment form.
 *
 * A row on that form means "every subject here, in every class here". So a row must only ever hold subjects that share EXACTLY the same
 * classes. Putting Subject A (SS1, SS2, SS3) and Subject B (SS1) in one row would, on saving, give the teacher Subject B in SS2 and SS3 too.
 * Subjects with identical classes share a row; anything else gets its own.
 */
(function (window) {
  'use strict';

  /** @param {Object<string,Array>} held subject id -> class ids. @return {Array<{subjects:string[],classes:number[]}>} */
  function groupDuties(held) {
    var byClasses = {}; var order = [];
    Object.keys(held || {}).forEach(function (subject) {
      var classes = [];
      (held[subject] || []).forEach(function (c) { var n = parseInt(c, 10); if (n > 0 && classes.indexOf(n) === -1) { classes.push(n); } });
      if (!classes.length) { return; }
      classes.sort(function (a, b) { return a - b; });
      var key = classes.join(',');
      if (!byClasses[key]) { byClasses[key] = { subjects: [], classes: classes }; order.push(key); }
      byClasses[key].subjects.push(String(subject));
    });
    return order.map(function (k) { return byClasses[k]; });
  }

  /** What saving these rows would write: one "subject:class" per pair. */
  function expand(rows) {
    var out = [];
    rows.forEach(function (r) { r.subjects.forEach(function (s) { r.classes.forEach(function (c) { out.push(s + ':' + c); }); }); });
    return out;
  }

  window.EduCBTDuties = { groupDuties: groupDuties, expand: expand };
})(typeof window !== 'undefined' ? window : this);
