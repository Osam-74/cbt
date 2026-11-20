/* Live class timetable.
 *
 * The page is drawn by PHP; this wakes it up. Selecting a box opens the editor under the grid, what is chosen shows in the box at
 * once (a preview, not yet saved), saving does not reload the page, and every few seconds the grid asks the server whether anything
 * changed and redraws only if it did. Every rule (who may edit, breaks, a teacher being in two places) is decided on the server:
 * this file only shows what the server says.
 */
(function () {
    'use strict';

    var root = document.getElementById('tt-live');
    if (!root) { return; }

    var ajax = root.dataset.ajax, nonce = root.dataset.nonce, classId = root.dataset.class;
    var canEdit = root.dataset.edit === '1';
    var version = root.dataset.version || '';
    var lessons = [];            // latest known lessons from the server
    var picked = null;           // { day, period, cell } while the editor is open
    var busy = false;
    var POLL_MS = 8000;

    var editor = document.getElementById('tt-editor');
    var form = document.getElementById('tt-editor-form');
    var title = document.getElementById('tt-editor-title');
    var msg = document.getElementById('tt-msg');
    var clearBtn = document.getElementById('tt-clear');
    var saveBtn = document.getElementById('tt-save');
    var statusEl = document.getElementById('tt-status');
    var dot = document.getElementById('tt-dot');

    function post(action, data) {
        var body = new URLSearchParams();
        body.set('action', action); body.set('_nonce', nonce); body.set('class_id', classId);
        Object.keys(data || {}).forEach(function (k) { body.set(k, data[k]); });
        return fetch(ajax, { method: 'POST', credentials: 'same-origin', body: body }).then(function (r) { return r.json(); });
    }

    function cellFor(day, period) {
        return root.querySelector('.tt-cell[data-day="' + day + '"][data-period="' + period + '"]');
    }

    function lessonAt(day, period) {
        for (var i = 0; i < lessons.length; i++) {
            if (String(lessons[i].weekday) === String(day) && String(lessons[i].period_id) === String(period)) { return lessons[i]; }
        }
        return null;
    }

    function paint(cell, subject, sub, preview) {
        cell.classList.toggle('has-lesson', !!subject);
        cell.classList.toggle('is-preview', !!preview);
        cell.innerHTML = '';
        if (subject) {
            var a = document.createElement('span'); a.className = 'tt-lesson'; a.textContent = subject; cell.appendChild(a);
            if (sub) { var b = document.createElement('span'); b.className = 'tt-sub'; b.textContent = sub; cell.appendChild(b); }
        } else if (canEdit) {
            var p = document.createElement('span'); p.className = 'tt-add'; p.textContent = '+'; cell.appendChild(p);
        }
    }

    function subLine(l) { return [l.teacher, l.room].filter(Boolean).join(' · '); }

    function draw(state) {
        lessons = state.lessons || [];
        version = state.version || version;
        root.querySelectorAll('.tt-cell').forEach(function (cell) {
            if (picked && picked.cell === cell && editor && !editor.hidden) { return; } // do not repaint the box being edited
            var l = lessonAt(cell.dataset.day, cell.dataset.period);
            paint(cell, l ? l.subject : '', l ? subLine(l) : '', false);
        });
        if (state.hidden) { root.classList.add('is-hidden'); } else { root.classList.remove('is-hidden'); }
    }

    function setStatus(text, kind) {
        if (statusEl) { statusEl.textContent = text; }
        if (dot) { dot.className = 'tt-dot' + (kind ? ' is-' + kind : ''); }
    }

    function say(text, bad) {
        if (!msg) { return; }
        msg.textContent = text || '';
        msg.className = 'full tt-msg' + (text ? (bad ? ' is-bad' : ' is-good') : '');
    }

    // ---- the editor -------------------------------------------------------------------------------------------------------------
    function nameOf(select) { var o = select.options[select.selectedIndex]; return o && o.value !== '' && o.value !== '0' ? o.textContent : ''; }

    function previewFromForm() {
        if (!picked) { return; }
        var f = form.elements;
        var subject = nameOf(f.subject_id), teacher = nameOf(f.staff_id), room = f.room.value.trim();
        paint(picked.cell, subject, [teacher, room].filter(Boolean).join(' · '), true);
    }

    function openEditor(cell) {
        if (!canEdit || !editor) { return; }
        if (picked && picked.cell !== cell) { restore(picked.cell); }
        root.querySelectorAll('.tt-cell.is-picked').forEach(function (c) { c.classList.remove('is-picked'); });
        picked = { day: cell.dataset.day, period: cell.dataset.period, cell: cell };
        cell.classList.add('is-picked');
        var l = lessonAt(picked.day, picked.period);
        var row = cell.closest('tr'), day = row ? row.querySelector('.tt-day').textContent : '';
        var colIndex = cell.cellIndex, head = root.querySelectorAll('thead th')[colIndex];
        title.textContent = day + ', ' + (head ? head.querySelector('.tt-pname').textContent : 'period');
        form.elements.subject_id.value = l ? String(l.subject_id) : '';
        form.elements.staff_id.value = l ? String(l.staff_id || 0) : '0';
        form.elements.room.value = l ? l.room : '';
        clearBtn.hidden = !l;
        say('');
        editor.hidden = false;
        setStatus('Editing. What you choose shows in the box straight away; press Save to keep it.', 'edit');
        if (editor.scrollIntoView) { editor.scrollIntoView({ block: 'nearest', behavior: 'smooth' }); }
        form.elements.subject_id.focus({ preventScroll: true });
    }

    function restore(cell) {
        var l = lessonAt(cell.dataset.day, cell.dataset.period);
        paint(cell, l ? l.subject : '', l ? subLine(l) : '', false);
        cell.classList.remove('is-picked');
    }

    function closeEditor() {
        if (picked) { restore(picked.cell); }
        picked = null;
        if (editor) { editor.hidden = true; }
        setStatus('Select a box to add or change a lesson. Changes show straight away.', 'live');
    }

    if (canEdit) {
        root.addEventListener('click', function (e) {
            var cell = e.target.closest('.tt-cell'); if (cell && root.contains(cell)) { openEditor(cell); }
        });
        root.addEventListener('keydown', function (e) {
            if ((e.key === 'Enter' || e.key === ' ') && e.target.classList && e.target.classList.contains('tt-cell')) { e.preventDefault(); openEditor(e.target); }
            if (e.key === 'Escape' && picked) { closeEditor(); }
        });
        form.addEventListener('input', previewFromForm);
        form.addEventListener('change', previewFromForm);
        document.getElementById('tt-editor-close').addEventListener('click', closeEditor);

        form.addEventListener('submit', function (e) {
            e.preventDefault();
            if (!picked || busy) { return; }
            busy = true; saveBtn.disabled = true; say('Saving…');
            var f = form.elements;
            post('educbt_tt_save', { weekday: picked.day, period_id: picked.period, subject_id: f.subject_id.value, staff_id: f.staff_id.value, room: f.room.value })
                .then(function (r) {
                    if (!r.ok) { say(r.error || 'Could not save.', true); return; }
                    var cell = picked.cell; picked = null; cell.classList.remove('is-picked');
                    editor.hidden = true; draw(r);
                    cell.classList.add('just-saved'); setTimeout(function () { cell.classList.remove('just-saved'); }, 1600);
                    setStatus('Saved. Everyone it is meant for sees it now.', 'live');
                })
                .catch(function () { say('Could not reach the server. Check your connection and try again.', true); })
                .then(function () { busy = false; saveBtn.disabled = false; });
        });

        clearBtn.addEventListener('click', function () {
            if (!picked || busy) { return; }
            var l = lessonAt(picked.day, picked.period); if (!l) { return; }
            if (!window.confirm('Clear this lesson?')) { return; }
            busy = true; say('Clearing…');
            post('educbt_tt_clear', { lesson_id: l.id })
                .then(function (r) {
                    if (!r.ok) { say(r.error || 'Could not clear.', true); return; }
                    var cell = picked.cell; picked = null; cell.classList.remove('is-picked');
                    editor.hidden = true; draw(r); setStatus('Cleared.', 'live');
                })
                .catch(function () { say('Could not reach the server.', true); })
                .then(function () { busy = false; });
        });
    }

    // ---- live updates ----------------------------------------------------------------------------------------------------------
    function poll() {
        if (document.hidden || busy || (picked && editor && !editor.hidden)) { return; } // never move things under someone who is typing
        post('educbt_tt_state', {}).then(function (r) {
            if (!r || !r.ok) { setStatus('Live updates paused.', 'off'); return; }
            if (r.version !== version) { draw(r); setStatus('Updated just now.', 'live'); }
            else if (dot && dot.className.indexOf('is-live') === -1) { dot.className = 'tt-dot is-live'; }
        }).catch(function () { setStatus('Live updates paused. Reconnecting…', 'off'); });
    }

    // Seed from the server-rendered grid so the first poll compares like with like.
    post('educbt_tt_state', {}).then(function (r) { if (r && r.ok) { lessons = r.lessons || []; version = r.version || version; setStatus(canEdit ? 'Select a box to add or change a lesson. Changes show straight away.' : 'This timetable updates by itself when it changes.', 'live'); } });
    setInterval(poll, POLL_MS);
    document.addEventListener('visibilitychange', function () { if (!document.hidden) { poll(); } });
})();

/* School day editor.
 *
 * The office edits the day as one list: each row is a period or a break with a length in minutes. The start time of every row is
 * worked out from the one above, so the times shown here are the ones the server will save (the server works them out again).
 * Rows are posted in the order shown. An existing row keeps its hidden id wherever it is moved, which is what keeps its lessons on it.
 */
(function () {
    'use strict';
    var list = document.getElementById('tt-rows');
    if (!list) { return; }
    var start = document.getElementById('tt-day-start');
    var endNote = document.getElementById('tt-sched-end');

    function hhmm(total) { var h = Math.floor(total / 60), m = total % 60; return (h < 10 ? '0' : '') + h + ':' + (m < 10 ? '0' : '') + m; }

    function renumber() {
        var rows = list.querySelectorAll('.tt-row');
        var t = 0, parts = (start.value || '08:15').split(':'); t = (parseInt(parts[0], 10) || 0) * 60 + (parseInt(parts[1], 10) || 0);
        rows.forEach(function (li, i) {
            li.querySelectorAll('[data-f]').forEach(function (el) { el.name = 'row[' + i + '][' + el.getAttribute('data-f') + ']'; });
            var mins = parseInt(li.querySelector('[data-f="minutes"]').value, 10) || 0;
            var brk = li.querySelector('[data-f="is_break"]').checked;
            li.classList.toggle('is-break', brk);
            var time = li.querySelector('[data-time]');
            time.textContent = hhmm(t) + ' - ' + hhmm(t + Math.max(0, mins));
            t += Math.max(0, mins);
            li.querySelector('[data-act="up"]').disabled = i === 0;
            li.querySelector('[data-act="down"]').disabled = i === rows.length - 1;
        });
        if (endNote) { endNote.textContent = rows.length ? 'The day ends at ' + hhmm(t) + '.' : ''; }
    }

    function makeRow(isBreak) {
        var n = list.querySelectorAll('.tt-row').length;
        var lessonCount = Array.prototype.filter.call(list.querySelectorAll('.tt-row'), function (li) { return !li.querySelector('[data-f="is_break"]').checked; }).length;
        var li = document.createElement('li'); li.className = 'tt-row' + (isBreak ? ' is-break' : '');
        li.innerHTML =
            '<input type="hidden" data-f="id" value="0">' +
            '<span class="tt-row__time" data-time>--:--</span>' +
            '<input type="text" data-f="name" maxlength="60" required aria-label="Name">' +
            '<span class="tt-row__len"><input type="number" data-f="minutes" min="1" max="240" required aria-label="Minutes"><em>min</em></span>' +
            '<label class="tt-row__brk"><input type="checkbox" data-f="is_break" value="1"> <span>Break</span></label>' +
            '<span class="tt-row__tools"><button type="button" data-act="up" aria-label="Move up">&uarr;</button><button type="button" data-act="down" aria-label="Move down">&darr;</button><button type="button" data-act="remove" aria-label="Remove" class="is-danger">&times;</button></span>';
        li.querySelector('[data-f="name"]').value = isBreak ? (n === 0 ? 'Break' : 'Break ' + (list.querySelectorAll('.tt-row.is-break').length + 1)) : 'Period ' + (lessonCount + 1);
        li.querySelector('[data-f="minutes"]').value = isBreak ? 15 : 40;
        li.querySelector('[data-f="is_break"]').checked = !!isBreak;
        return li;
    }

    function uniqueName(li) {
        // The server refuses two rows with the same name; give a new row a free one so it can be saved as it is.
        var input = li.querySelector('[data-f="name"]'), base = input.value, used = {};
        list.querySelectorAll('.tt-row').forEach(function (o) { if (o !== li) { used[o.querySelector('[data-f="name"]').value.trim().toLowerCase()] = true; } });
        var name = base, k = 2; while (used[name.trim().toLowerCase()]) { name = base + ' (' + k++ + ')'; }
        input.value = name;
    }

    function add(isBreak) {
        var li = makeRow(isBreak); list.appendChild(li); uniqueName(li); renumber();
        var f = li.querySelector('[data-f="name"]'); f.focus(); f.select();
    }

    document.getElementById('tt-add-period').addEventListener('click', function () { add(false); });
    document.getElementById('tt-add-break').addEventListener('click', function () { add(true); });

    list.addEventListener('click', function (e) {
        var b = e.target.closest('button[data-act]'); if (!b) { return; }
        var li = b.closest('.tt-row'), act = b.getAttribute('data-act');
        if (act === 'up' && li.previousElementSibling) { list.insertBefore(li, li.previousElementSibling); }
        if (act === 'down' && li.nextElementSibling) { list.insertBefore(li.nextElementSibling, li); }
        if (act === 'remove') {
            var hasId = li.querySelector('[data-f="id"]').value !== '0';
            var nm = li.querySelector('[data-f="name"]').value || 'this row';
            if (!hasId || window.confirm('Remove "' + nm + '"? If it already holds lessons the school will refuse and nothing is lost.')) { li.remove(); }
        }
        renumber();
        var keep = list.querySelector('.tt-row [data-act="' + act + '"]'); void keep;
    });
    list.addEventListener('input', renumber);
    list.addEventListener('change', renumber);
    start.addEventListener('input', renumber);
    start.addEventListener('change', renumber);
    document.getElementById('tt-sched').addEventListener('submit', renumber);
    renumber();
})();
