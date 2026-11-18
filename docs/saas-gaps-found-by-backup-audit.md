# Plugin data the SaaS has no home for (verified 2026-11-18, corrected after checking real columns)

Owner rule (confirmed): nothing the plugin holds may be dropped. Where the SaaS lacks a home, the SaaS gets
one: new tables or columns, a migration, and the feature that uses them.

## Real gaps (plugin has it, SaaS cannot hold it)
1. term_results  per student per term: subjects_offered, total_score, average_score, class_position,
   class_size, class_teacher_remark, principal_remark, status workflow (draft/submitted/approved/published)
   with submitted_by/at, approved_by/at, published_at.  Used by 7 services. SaaS has the workflow only per
   subject (subject_results) and remarks in report_remarks.
2. question_sub_items  marks per labelled part (a), (b) of a theory question. SaaS: part_label only.
3. grade pass flag  grade_bands.is_pass decides pass/fail in GradingService. SaaS bands are {min, grade,
   remark} with no pass concept and no explicit max.
4. school-wide remark ranges  remark_ranges is per school + role. SaaS staff_remark_ranges is per staff member.

## Checked and NOT gaps
- paper_invigilators: UNIQUE(paper_id) in the plugin, so one invigilator per paper, same as the SaaS
  exam_papers.invigilator_staff_id. (My first audit said otherwise: wrong.)
- signatures -> staff_signatures, same data, different column names.
- grading_scales/grade_bands -> grading_scale_versions.snapshot, same data except the pass flag (gap 3).
- class_subjects: never used by the plugin. question_drafts: transient import staging.
- days_present/days_total: in the plugin schema only, nothing reads or writes them. Carried inside
  term_results anyway so no column is lost.
- exams/exam_attempts/results/exam_timetables: older generation, superseded by exam_papers/attempts in both.

## Refinement after reading how the SaaS really works
The SaaS derives class position, average and totals live from subject_results when it renders a report
(reports/[studentId]/page.tsx), and has its own class-level workflow (compiled -> reviewed -> published ->
locked, lib/results/workflow.ts). So a stored copy of computed figures would duplicate, and could disagree
with, what the SaaS calculates. What the SaaS genuinely cannot hold from term_results is the HUMAN data:

  A. term_results  -> new SaaS table `term_summaries`: per student per term, class_teacher_remark,
     principal_remark, days_present, days_total, submitted_by/at, approved_by/at. The computed totals,
     average, position and size are imported as a snapshot (so an old report is reproducible) but the
     report page keeps calculating live. Unique (school, student, term).
  B. question_sub_items -> new SaaS table `question_parts`: question_id, label, text, marks, sequence.
  C. grade pass flag -> add `pass` (boolean) and `max` to each band in the grading scale snapshot, default
     derived from the existing grade (F9/E8-style fail) so existing SaaS schools are unchanged.
  D. school-wide remark ranges -> new SaaS table `school_remark_ranges`: school, role, min_avg, max_avg,
     remark, sort_order, status.

Each needs: schema, migration (additive only, defaults, nothing dropped), backup registry entry, test.

## How the SaaS decides pass/fail today (so gap C is additive)
promotion.ts uses a school-set passMark (default 40) against a subject average. There is no per-band flag.
Gap C therefore adds an OPTIONAL `pass` boolean per band. Absent => the existing passMark rule applies, so
every current SaaS school behaves exactly as before. Present (imported from a plugin school) => used.

## Build order (each step additive, tested, nothing dropped)
1. SaaS migration 0027: term_summaries, question_parts, school_remark_ranges (+ RLS like every school table).
2. SaaS: optional band.pass / band.max in GradingScale, gradeFor() unchanged for old scales.
3. SaaS: backup registry gains the three tables so SaaS<->SaaS backups carry them too.
4. SaaS: screens/features that read and write them (remarks entry, theory part marks, remark ranges).
5. Plugin exporter and importer for the same data. Cross-import test: plugin file -> SaaS school.
