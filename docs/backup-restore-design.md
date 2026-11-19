# School backup and restore (plugin) - design

Mirrors the SaaS feature (educbt `src/lib/school-backup/`). Decisions from the owner (2026-11-18):
platform admin only; no passwords by default, opt-in to carry Argon2/WP password hashes (file is then
sensitive); restore ONLY ADDS a new school and never overwrites or deletes an existing one.
Installing this plugin version must change no existing data (no schema change).

## File format (one gzip JSON document, checksummed)
format 'educbt-school-backup', version, createdAt, plugin version, credentials 'none'|'password-hashes',
school (row minus identity), tables {name: rows[]}, uploads {old_url: {mime, base64}}, counts, sha256 checksum
of the canonical document. Verified BEFORE any row is written: gzip, size caps, JSON, format, version,
counts match rows, checksum.

## Traps specific to the plugin (found by inspecting the live schema)
1. Photos are real files in wp-content/uploads (wp_handle_upload) and the DB holds a URL. Files must be
   embedded in the backup and re-saved on restore, with URLs rewritten.
2. Two generations of tables travel together: subjects + subjects_v2, exams/exam_attempts/results (legacy)
   + exam_papers/attempts (new).
3. Links held as TEXT, not ids, that an id remap would silently break: students.class/arm/department/
   session_year, results/exam_timetables names, question_drafts.batch_id (string), announcements.audience_ref
   (JSON), message_threads.participants (JSON of user ids), attempts.question_order / exam_attempts.question_order
   (JSON of question ids), questions.options JSON, migration_map.
4. WordPress users live outside the plugin tables: staff/students/guardians.wp_user_id, the plugin users table,
   usermeta (_educbt_school_id, _educbt_must_change_password, educbt_student_record_id). Restore creates NEW WP
   users. Never reuse or overwrite an existing WP account.
5. Tables with no school_id: schools (the school itself), grade_bands (via scale_id -> grading_scales),
   trial_attempts/trial_questions (platform content, NOT school data: excluded).
6. Self-references: questions.parent_id, class_levels.next_level_id (second pass).
7. Never carried: 2FA/recovery material, sessions, invite tokens, license keys, email queue, audit_logs ids.

## Order of work
A. Registry + pure format + remap engine, unit tested, no WordPress.
B. Export (read-only, safe): download one school's backup.
C. Restore engine into a NEW school, inside one DB transaction, tested with round trips and tampering.
D. WP users + usermeta + uploaded files.
E. Platform-admin UI: Download backup, Restore from backup (chunked upload), progress, audit log.
F. Upgrade test over the previous version proving existing data is untouched.

## Hosting reality check (measured 2026-11-18) - changes the architecture
- Typical WordPress hosts allow a 2-8 MB upload (this test site: upload_max_filesize 2M, post_max_size 8M)
  and 40-256 MB of PHP memory with a 30-300 s request limit.
- A large school (1,500 students, several years of sittings and answers) is ~450 MB raw, ~55 MB gzipped.
- A 697 KB "zip bomb" that expands to 700 MB crashed the first Format::open (fatal memory error). Bounded
  gzread() steps stop it, but ANY design that holds a whole school in memory is wrong for this platform.

Consequences:
1. Upload is CHUNKED (well under the host's post limit), reassembled on disk, never in one request.
2. Export and restore are STREAMED and BATCHED: table by table, N rows at a time, resumable across requests
   (WP-Cron would be a bad fit per the owner's rules; the browser drives progress by polling a step endpoint).
3. The file format must be streamable: newline-delimited JSON records inside the gzip, with the checksum
   computed incrementally, instead of one big JSON document.
4. Restore verifies the WHOLE file (streaming pass 1, writes nothing) before writing any row (pass 2).

## Rows with school_id = 0 (found 2026-11-19 in a real install)
3 questions in the demo install have school_id = 0: no school at all (written before multi-school support).
No plugin query treats 0 as "shared", so they are invisible inside the plugin but are still the site's data.
Exporter rule: on a site with exactly ONE school they belong to it, so they ARE exported and the report says so.
On a site with several schools the exporter cannot know whose they are, so it must NOT guess: it lists them in the
export report and the person chooses which school receives them (never silently dropped, never silently assigned).

## Exporter (built 2026-11-19)
`includes/Backup/Exporter.php`: read-only, streamed in batches of 500 by id (memory is one batch, not the school).
- New record type `wpuser` (a person's WordPress account). The Writer refuses to write a `user_pass` into a file whose
  header says `credentials: none`, and the Reader refuses a file that holds one anyway. Footer now counts `wp_users`.
- Only four columns mean "this account IS this person" (users/staff/students/guardians .wp_user_id). Other user
  columns (entered_by, approved_by, created_by...) name whoever acted, usually the site administrator, and do NOT
  cause an account to be exported. Found by reading a real export: the first version exported `admin`.
- A site administrator (manage_options / super admin) is never exported, even if a row links to one.
- Live secrets are blanked by the registry `strip` rule (guardian invite tokens, exam access codes, sitting session
  tokens); FORBIDDEN_COLUMNS (user_pass, user_activation_key, session_tokens, two_factor_secret, totp_secret) are
  removed from every row even if a future plugin version adds them to a table.
- Photos: only real files under wp-content/uploads and only images; a URL that climbs out of uploads is reported
  missing, never read. rows with school_id 0 follow the rule above (single school: included; several: listed, not guessed).
- harness/test-exporter.php: 111 checks against the live database; every expectation is read from the database,
  never from the exporter's own report. Mutation-tested (other school's rows, admin export, hashes when not asked,
  login-column rule, path traversal, strip rule, forbidden columns): each fails the suite.
