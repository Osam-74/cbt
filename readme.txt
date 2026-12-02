=== EduCBT Pro ===
Contributors: deodevs
Tags: education, cbt, school-management, exam, results
Requires at least: 6.8
Tested up to: 6.8
Requires PHP: 8.2
Stable tag: 3.41.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Enterprise multi-school CBT, school management, results processing, timetable automation, and academic intelligence for WordPress.

== Description ==

EduCBT Pro is an enterprise-ready education platform for WordPress that combines:

- Computer Based Testing (CBT)
- School and academic structure management
- Exam timetable scheduling and safeguards
- Question bank and submission verification workflows
- Result processing and reporting
- Integrity monitoring and risk-aware administration

It is designed for schools that need role-based control for administrators, teachers, students, and parents while keeping school data logically isolated.

= Key Features =

- Multi-school (tenant-aware) architecture
- Role and capability based access controls
- Student, teacher, class, and subject management
- Exam creation, question assignment, and CBT attempt lifecycle
- Subject-based timetable rules with daily cap safeguards
- Objective question verification with minimum threshold workflows
- Duplicate question preview and cleanup tools
- Intelligent pending-submission notifications for teachers
- Exam integrity events, threshold settings, and reporting
- REST API namespace for portal and integration workflows

= Privacy and Data Handling =

- This plugin stores education data inside your WordPress database.
- No third-party tracking service is required for core functionality.
- If you add custom integrations, you are responsible for legal disclosure and consent where required.

== Installation ==

1. Upload the plugin folder to your WordPress plugins directory.
2. Activate EduCBT Pro from the Plugins screen.
3. Ensure your environment meets requirements:
   - WordPress 6.8+
   - PHP 8.2+
   - MySQL 8+ or MariaDB 10.6+
4. Open the EduCBT Pro admin menu and configure your school context.
5. Set up classes, subjects, users, questions, exams, and timetable.

== Frequently Asked Questions ==

= Does EduCBT Pro support more than one school instance? =

Yes. The plugin is built with tenant-aware structures so school data can be scoped safely.

= Can teachers submit questions in batches? =

Yes. Objective questions can be submitted in batches, verified against minimum thresholds, and monitored for pending submission counts.

= Does verification affect theory questions? =

No. Objective verification and duplicate cleanup workflows are designed not to affect theory questions.

= Can I preview duplicates before deleting them? =

Yes. The admin duplicate-cleanup workflow includes preview and dry-run metrics before purge.

= Is there a frontend portal theme? =

Yes. EduCBT Frontend Portal theme is available for student/staff-facing workflows.

== Screenshots ==

1. EduCBT Pro admin dashboard
2. Exam timetable management and preview
3. Question verification and teacher attribution report
4. Integrity events and threshold operations
5. Frontend portal pages for login, exams, and dashboard

== Changelog ==

= 3.41.0 =
- Exam papers now show where they are in their life: Unpublished, Scheduled, Live or Closed. The state is worked out from the paper's publication and its opening and closing times, so nothing is stored for it and no existing paper, attempt, answer or score is changed.
  - Unpublished: not released to students. Scheduled: published, opens later. Live: open now. Closed: its closing time has passed.
  - A Closed paper is no longer mistaken for an Unpublished one, and it no longer disappears from students: it stays on their timetable marked Closed, with their own sitting shown as Completed when they finished.
- The buttons now follow the state and the person, and each paper shows only two: one main button and "More". The main button is Publish for an Unpublished paper, View details for a Scheduled one, View progress for a Live one and View attempts for a Closed one. Everything else is under More, which opens a panel directly beneath the paper (pushing the rows below it down) and holds, as the paper's state allows: Compose or Recompose, Reschedule, Unpublish, View details, Retake, Delete, and the paper's access code with a New code button. Staff who cannot manage papers see none of the management buttons. The old "Republish" button is gone: a paper that has closed has finished, and a paper that was withdrawn is simply Unpublished and can be published again.
- Unpublishing a LIVE paper now asks first. It says that students may be writing, how many are writing right now, and what will happen: each of those sittings is submitted straight away with the answers saved so far, marked as normal, and shown as Force-submitted under Sessions. Nothing is deleted. Before, the paper was withdrawn silently and the students were left mid-sitting. A paper that has already reached its closing time cannot be unpublished, because it has finished.
- Unpublishing a paper that has not opened yet takes one click and changes none of its dates.
- Automatic closure at the closing time and manual unpublishing are separate things: the first submits remaining sittings as "timeout" and leaves the paper Closed; the second submits them as "forced" and leaves it Unpublished.
- Reopening a sitting that was closed in error now follows the two clocks, so a sitting can never be brought back after its paper has closed.
- Students still never see an unpublished or withdrawn paper. A paper that reached its closing time stays on their timetable as Closed for the rest of the term (or for 30 days when it belongs to no examination).
- The Exam Papers list is now compact and works on a phone. The buttons are plain words, for people who are not technical. Hovering over (or focusing, or pressing and holding on a touch screen) a button shows a short sentence saying what it does. On a phone each paper is a card with two large buttons, and More opens inside its card. The examinations, continuous assessment and WAEC practice lists on the same page become cards on a phone too.
- The student timetable, student dashboard and guardian timetable show the state in words. The teacher dashboard no longer says "Live" for a test that has not opened yet.
- The Sessions page can show one exact paper (View attempts).
- No database change. Existing papers, attempts, answers, scores and timetable links are untouched.

= 3.40.3 =
- CORRECTION to 3.40.2. A student's time can never run past the paper's closing time. 3.40.2 let a student who had started keep their full time even after the paper closed; that was wrong and is reversed. Every student's deadline is now the EARLIER of (the moment they started plus their own minutes, plus any extra time given) and the paper's closing time. A student who starts at 1:30 PM on a paper that closes at 2:00 PM sees a 30 minute countdown and is submitted at 2:00 PM, not 2:30 PM. Extra time can never carry a student past the closing time either.
- Two independent clocks, kept apart. The PAPER clock (when it opens and when it closes) is set from Opens at and Paper closes at on the timetable, and no student's minutes ever enter it. The STUDENT clock (each student's own minutes from the moment they start) is "Each student's time". The rule that combines them lives in one place and is used by the on-screen countdown, saving answers, submitting, resuming and the server sweep, so they can no longer disagree.
- A paper opens at exactly its opening time. The 15 minute early entry is removed. Publishing a paper the evening before does not open it, and publishing no longer changes its dates: it used to move the opening time to "now" and erase a past closing time. Publishing a paper whose window is already over is now refused with a message to use Reschedule.
- When no closing time is set the paper closes at the end of its opening day (11:59 PM school time). Before, it was worked out from one student's minutes, which is the wrong clock. Set "Paper closes at" to choose a different time. The timetable generator already sets one (opening time plus two hours), so only older papers and papers made by hand are affected.
- The server submits students whose deadline has passed even if they closed the browser or lost connection, from the background check, from every page load and from the answer and submit requests. Submitting is safe to repeat: a student cannot be submitted or graded twice when both deadlines fall at the same moment.
- A student arriving after a paper was taken offline is told it has closed instead of the vague "not available".
- The timetable and retake forms now name the two clocks plainly and refuse a closing time that is not after the opening time.
- No database change. Existing papers and stored timetables are untouched; only papers with no closing time are read differently (see above).

= 3.40.2 =
- A published paper now goes offline at the closing time set for it, and not before. Before, a paper that was opened for a window (for example opens Monday 9:00, closes Wednesday 9:00) was taken offline as soon as the length of ONE sitting had passed after its opening time, whatever closing time had been set. Now "Closes at" is the moment the paper goes offline. A paper with no closing time set still goes offline when its first sitting is over, exactly as before.
- A student who has already started is no longer cut off when the paper's first sitting length ends. Each student keeps their own full time (counted from when they started, plus any extra time given), even if that runs past the closing time. The closing time only stops new students starting.
- "Recompose" on a paper that is already live no longer takes it offline. It used to put a published paper back to "scheduled", so students lost it in the middle of the exam. A live paper now stays live.
- The two places that end a student's sitting (the page-load check and the background check) now follow one rule, so they can no longer disagree.
- On the timetable, the "Closes at" box now says what it does: the last moment a student can start, with each student still getting their full time.
- Record Scores: for a paper whose theory is marked on paper, the Theory column now has a box for each student who sat, like the other score columns. It cannot go above the paper's theory total. A student whose theory was marked question by question on the marking sheet shows their total instead, so that work is never overwritten. The principal, vice principal and exam officer can type theory totals here too, and are no longer sent to a marking page that has no boxes.
- No database change. Nothing is lost or rewritten.

= 3.40.1 =
- A principal, vice principal or exam officer who has been given a subject can now submit it for approval like its teacher. Submitting does not approve anything: approval is still a separate step. Their own questions in that subject start pending instead of approving themselves. A subject that is not theirs behaves exactly as before (they can prepare it, and its teacher submits it), and a teacher gains no new permission.
- Theory marks on Record Scores: a paper whose theory is marked on paper now shows its Theory column even when the teacher ticked "answered on paper" after the paper was built. Before, such a paper showed only the Exam score. The paper now follows the teacher's choice when it is published and when Record Scores is opened. A paper that students have already sat is never changed, and a paper whose theory is typed on screen still shows no Theory column.
- No database change. Nothing is lost or rewritten except that stored on-paper flag on papers nobody has sat.

= 3.40.0 =
- Retake a whole class. Beside Schedule on the timetable there is now a Retake button. Management sets the new date and time, the paper is unpublished, the sat sessions are cleared for the class, and the questions are kept. You are then offered to regenerate the timetable. The first sitting's scores are not lost: each student's earlier result stays on record.
- Regenerate on the timetable is now safe. It no longer deletes papers that have already been sat.
- One mark for a whole theory question. In the question editor, a theory question with parts has a new box, "One mark for the whole question". When it is on, the question's marks (for example 10) cover the main question and all its parts together. The teacher types one total per student, the parts are shown to read and have no mark box, and the question counts as one question. When it is off, which is how every existing question stays, each part is marked separately exactly as before. The box cannot be changed once the question is in an exam paper.
- Record Scores and the Responses page follow the same rule: one box for a whole-question theory, and its parts listed without answer lines. A total above the question's marks is refused.
- Submitted Questions. The panel at the top of the Question Bank now shows what has been handed in and what has been approved, with a filter (All, Submitted, Approved, Returned, In progress) and a count per subject. Exam officers and administrators see every teacher's submissions, with the teacher named.
- The teacher dashboard entry for class recording now covers theory marks too, with a button into the recording session.
- Two small database additions (a retake date on the paper, and the whole-question switch on the question). Both are added only if missing and default to off. Nothing existing is changed or removed.

= 3.39.4 =
- Record Scores now has a Theory column for a subject whose exam is theory answered on paper. It shows each student's theory mark out of its total, "Not marked" when nothing has been entered, and "Not sat" for a student who did not sit. Where a student has one theory mark, the teacher types it in the box and presses Save scores. Where a question has parts (a, b, c), "Enter marks" opens the marking sheet and the total appears in the column as the parts are entered.
- Theory marks are not stored twice. They are the same marks entered on the marking sheet, and they already count inside the Exam column, so the Total does not add them again. Typing a theory mark above its maximum is refused, an empty box means not marked yet, and a typed 0 is a mark.
- A student who sat an on-paper paper no longer reads "Not yet sat" in the Exam column while their theory is waiting to be marked. It now reads "Theory not marked".
- Only the teacher of that class and subject can enter these marks from Record Scores, and entry locks once results are approved or published, the same as every other column.
- Confirmed again that a paper is built only from questions of its own level, including theory questions that have parts (1a, 1b): a part follows its parent, so no part from another level can come in.
- No database change. Nothing existing is removed.

= 3.39.3 =
- Scores are now out of what each student was given. Before, a student given 30 questions from a larger bank was scored out of the whole bank, for example 13 / 136, so the percentage was far too low and so was the exam mark that went onto the report. A student is now scored out of the questions in their own paper, and a theory question with parts counts its parts.
- The teacher's Responses page no longer numbers theory as if it were more questions. Objective questions are numbered 1, 2, 3 and the heading counts only those. Theory follows under its own heading, and each theory question shows its parts (a), (b), (c) with the student's answer and the marks for each part.
- The examination timetable no longer leaves the Class column blank for papers the timetable builder made. It shows the class level, for example SS 1.
- The class timetable now tells a teacher who cannot publish it who can. Only the class teacher of a class, with an active assignment, can publish its timetable. This rule is unchanged.
- Existing results are not changed when you update. Three tools are included to look at and correct results that were already saved with the wrong total: audit-attempt-totals.php only reports, remark-attempt-totals.php shows what it would change and changes nothing until you add the word apply, and undo-attempt-totals.php puts back exactly what it changed. They never touch a student's answers or raw marks, a student still writing, or a mark a teacher typed by hand. Also included: audit-class-timetable-access.php, which only reports.
- No database change. Nothing existing is removed.

= 3.39.2 =
- Moving a student to another class now actually moves them. Before, the screen said the move had worked but the student stayed in the old class. A student now has one place in a class for each session, and a move changes that place. If a move cannot be made, you are told so.
- Adding a student as a teacher now creates the pending enrolment that the school office approves. Before, the student was saved but the enrolment was not, so there was nothing to approve even though the screen said it had worked.
- Class teachers are now told when their class results are approved. Before, the notice was never sent.
- Subject Results (teacher): an exam's scores were shown as 0 beside the right percentage. They now show the real score, for example 37.5 / 50.
- The student's Save my subjects button now saves once, however many times it is tapped. Before, a slow connection could send the same save many times.
- The plugin no longer writes a line to the server log for every normal subject save. Failed saves are still logged.
- No database change. Nothing existing is read differently, changed or removed.

= 3.39.1 =
- Fixed, urgent: a student could be given questions written for a different class. A school's Mathematics bank holds the questions for SS1, SS2 and SS3 together, and when a paper was built it drew from the whole Mathematics bank, so SS1 and SS2 questions were mixed into the SS3 paper (and the same for every other subject taught at more than one level). A paper is now built only from the questions written for its own class level, for both objective and theory questions.
- A level's questions are found through the question set they were written in, which belongs to one level. An older question that belongs to no set is placed by the class named on it ("SS3", "SS 3" and "ss3" all mean SS 3). An older question whose class cannot be told is left out of every paper rather than guessed at.
- Two arms of one level (SS 3 A and SS 3 B) still share the level's questions. WAEC practice papers are not tied to one class level and work exactly as before.
- If a level does not have enough of its own questions, the paper now says so, counting that level's questions only, instead of quietly filling the gap from another class.
- A paper that was already built keeps its old question pool until it is rebuilt, and a paper that has started cannot be rebuilt. Two tools in the tools folder deal with that: audit-paper-level-leak.php lists every paper and every student attempt holding another level's questions (it changes nothing), and repair-paper-level-pool.php removes the other levels' questions from the pool of a paper so students who have not yet started get a clean paper. It never touches a student who has already started, and it refuses to run if removing them would leave too few questions.
- No database change. Nothing is added to, changed in or removed from a school's data.

= 3.39.0 =
- Document designs. The site administrator can now choose how each school's report card, transcript and broadsheet look when printed. There are six designs: Classic (the sheet every school has always printed), Heritage, Metro, Ledger, Royal and Bright. A school's design is chosen once, when the school is registered, and can be changed later on the school's edit form. Each document can have its own design.
- A new "Site-wide document designs" box above the school list sets the design for every school that has not been given its own. A school can be set to "Follow the site default".
- Principals, teachers, parents and students never see this and cannot change it. The design simply applies whenever a document is printed or saved as PDF.
- Nothing changes for an existing school. Classic is the default, and Classic adds nothing to a document, so a school that is never given a design prints exactly as before. The designs change only colour, type, borders, fills and the letterhead; they never touch column widths, the one-page fitting for long subject lists, the watermark or the page breaks.
- A school restored from a backup does not carry a design with it, and a backup file cannot set one. A restored school uses the site default until the administrator gives it a design.
- Database: three empty columns are added to the school record (one per document). Nothing existing is read, changed or removed, and a school with an empty column follows the site default.

= 3.38.0 =
- Theory questions: the teacher now decides how many theory questions each student answers. In the Question Bank, on a theory set, a new box "How many theory questions does each student answer?" sets it (leave it empty or 0 and every student answers every question, exactly as before).
- A theory question can be ticked Compulsory when it is added or edited. Every student is given every compulsory question, then the rest of their number is made up with a random pick from the other questions, so students on the same paper do not all get the same ones. Questions always appear in the order the teacher wrote them.
- If more questions are ticked compulsory than students answer, every ticked question is still given, and the teacher is told so on the page. A set cannot be handed in with fewer theory questions written than students are asked to answer.
- Students see "Answer all N of the theory questions on this paper" and a Compulsory note on the questions that are, whether they type their answers or answer on paper.
- Results: a student is marked out of the theory questions they were actually given, so a student who was dealt 3 of 5 is no longer left "incomplete" waiting for 2 questions they never saw. For theory answered on paper, the teacher is asked for marks only on the questions that student was given.
- Fixed: on a paper where theory is typed, a theory question with no sub-parts did not show a box to type the answer in. It does now. (Questions with parts, and essay questions, were not affected.)
- Database: three columns are added (a Compulsory flag on each question, and the number to answer on each theory set and on each paper), both defaulting to 0 so that existing sets, papers and results behave exactly as before. Nothing is removed or rewritten.

= 3.37.0 =
- WAEC English passages can now be corrected or removed the same way as any other passage. In a WAEC set the Question Bank now shows the passage list with a pencil (change the title, instructions and text) and a bin (delete, with the same warning of how many questions go with it). Before this, these two buttons were missing in WAEC sets.
- A passage you save from the Cloze, Comprehension or Summary screen now gets its pencil and bin straight away. Before, they only appeared after you reloaded the page.
- WAEC Cloze, Comprehension and Summary questions must now have a passage. If you try to save one without it you are told: "Cloze, comprehension and summary questions are written about a passage. Choose or add the passage first." The same applies when you move a question into one of these sections, or take its passage off. The Cloze, Comprehension and Summary screens already add the passage for you, so writing questions the usual way is unchanged. This matches the school platform.
- Questions already saved are not re-checked or changed, and other sections (such as Antonyms or Synonyms) need no passage.
- Nothing is added to or removed from the database by the update. Existing passages, questions, papers and results are unchanged.

= 3.36.0 =
- Comprehension passages in the Question Bank can now be corrected or removed. Each passage in the list has a pencil to change its title, instructions and text, and a bin to delete it. The questions already written on a passage stay linked when it is edited.
- Deleting a passage tells you exactly what will go: "All 3 questions already written on this passage will be deleted with it. This cannot be undone." Keeping it changes nothing. Once any question on the passage has been handed in or approved, or is already placed in an exam paper, the passage cannot be deleted or edited, and nothing at all is removed.
- Class teachers now see a "Student population" chart on their dashboard, showing only the class or classes they are class teacher of, with boys, girls and the total. Teachers who only teach a subject do not see it. The principal's chart still shows every class.
- The extra sentence above the school-day form on the Class Timetable ("Start from a typical school day...") is removed. The form itself is unchanged.
- Nothing is added to or removed from the database by the update. Existing passages, questions, papers and timetables are unchanged until someone chooses to edit or delete one.

= 3.35.1 =
- Academic Calendar now fills in every date for you. From a term's resumption date to its closing date, each Monday to Friday shows as a regular school day and each Saturday and Sunday as a weekend. Dates outside a term show nothing. Nobody has to set up any date, and the shading follows the term dates whenever they change.
- Change any date: select it and choose Public holiday, School holiday, Mid-term break, Special event or Other non-instructional day. The date is shaded and labelled in words as well as colour. "Restore default" puts a date back as it was. Special events show on the date but do not turn a school day into a non-school day.
- Set when a term resumes and closes from the calendar page itself, above the calendar, together with the session and term pickers. These are the same dates School Settings uses, so there is nothing to keep in step. Two terms of one session cannot overlap, and a closing date before the resumption date is refused. Only the school office can change them.
- Notifications now have one address. The bell and the Communications menu both open /portal/comms/. Old links, emails and bookmarks to /portal/account/notifications/ still work and are sent on to the new address.
- Nothing is added to or removed from the database. Existing events, exams, terms and notifications are unchanged.

= 3.35.0 =
- Theory answered on paper: when a teacher sets theory questions they can tick "Students answer this theory on paper". Students then take the objective part on the computer and see the theory questions on screen to read, with no answer box and a clear note to write on paper. Typed theory answers are refused by the server for these papers.
- The subject teacher marks the paper scripts by hand and types one mark per question part into the marking page, which now says "Enter marks" for these papers. Marks cannot go above each part's maximum, an empty box means "not marked yet" (different from a zero), and the objective marks plus the theory marks make the student's total. The paper appears in "Papers awaiting marking" on its own once students have submitted.
- The choice is made while the questions are still a draft and locks when they are handed in. A paper counts as "on paper" only when all of its theory comes from on-paper question sets, so a paper that mixes typed and paper theory still lets students type.
- Existing question sets and papers are not changed: the update adds one column (default off) to two tables and touches no existing row, so every school behaves exactly as before until a teacher ticks the box.

= 3.34.0 =
- Academic Calendar: click any date to see what is on it and, for the school office, add or edit an event right there. The event form now looks like the rest of the site, and classes and staff are chosen by tapping names that appear as pills.
- Class Timetable: laid out like a school timetable, with the days down the left and the periods and their times across the top (the day starts at 8:15). Click a box to set the subject and teacher, see the result at once, and save without the page reloading. Another browser open on the same class picks the change up by itself. Students and parents see nothing until it is published.
- The school day is a single list you edit: add, remove, reorder or retime any period or break, give each its own length, and the start times follow. A period that already holds a lesson cannot be removed or changed until its lessons are cleared.
- Students and teachers now see "My timetable" on their dashboard, with today highlighted. Only published timetables are shown.
- Students page: a new Arm column and a way to assign students to an arm (for example SS 1 to SS1A). Enrolments, scores and past terms are never changed, and a student whose results are already compiled for the current term is refused with the reason.
- Principal dashboard: a student population chart by class and gender, with coloured bars, slanted class names that shorten when long (the full name shows on hover or keyboard focus), and sideways scrolling on a narrow screen.
- Communications: the duplicate notification bell is gone. Calendar and timetable notices reach only the people they concern, and messages choose recipients as pills.
- Announcement and message forms: the message box and the fields now match the rest of the site (same height, border and green glow) and fill the width of the form on phones and computers.
- English comprehension passages: removed a redundant "+" beside the passage choice. The WAEC option now explains why it is hidden when it is not available for a class.
- WAEC practice: the school office can open a time-limited practice paper built only from approved WAEC questions. Students see it only once it is open, it closes by itself, it is kept apart from the school's own English paper, and it does not count towards results or the exam timetable. The WAEC option is shown for any senior class, whatever the class is named.
- A teacher can change a question's section while the set is a draft or has been returned; it locks once the questions are submitted and approved. A notice marks older questions saved as section "0".
- A WAEC practice set and the school's ordinary English set can now exist for the same class and subject.
- Fixed: the new Class Timetable replaced the older Exam Timetable service, which made the student dashboard and starting an exam fail. Both now work side by side.
- Everything in 3.33.0 is included (comprehension passages that stay together, CSV passage import, correct WAEC section saving, passages for comprehension and summary questions, marking guides in their own place).
- Updating changes the database only by additions. From 3.32.0: one optional column on passages, one column on exam papers (every existing paper stays an ordinary paper), and the question-set unique key is widened so a WAEC set and an ordinary set can coexist. From 3.31.0 or earlier it also adds the seven calendar and timetable tables. No existing school, student, question, result or timetable is changed or removed. Take a database backup first, as you would for any update.

= 3.33.0 =
- English comprehension passages: a teacher ticks "Comprehension passage" on the question form, writes the instruction and the passage once, and adds the questions that go with it. The instruction and passage stay on screen for every one of those questions, and the questions keep the order they were written in.
- A comprehension passage and its questions are never split. When a paper uses fewer questions than the question bank holds, each student now gets whole passages with all of their questions, or none of them. Before, a student could be given a passage with only some of its questions.
- CSV import understands passages: give the passage its own row with a label such as P1, and put the same label on each question that uses it. A label with no passage is stopped before anything is saved.
- When a paper is filled, you are told if a passage will reach students with fewer questions than were written (for example a question is not approved yet or has no correct answer marked), or if the paper's size cannot be met without splitting a passage.
- The old tick-and-link panel now shows only when there are questions that still need a passage, and the long explanation is gone.
- WAEC papers: a question's section was being saved as "0" instead of its name (Antonyms, Synonyms, Cloze, Essay and so on), so the paper structure panel showed nothing written, cloze gaps could be shuffled out of order and the five essay topics were not offered to the student as "answer one". Sections now save under their own names whether you type a question, paste it or import a CSV, and the panel, the cloze order and the essay choice work again.
- WAEC comprehension and summary questions are now attached to the passage you saved for them. Before, the questions were saved without it and the student saw questions with nothing to read.
- A theory question's marking guide is now saved in its own place for every section.
- Questions already saved with the section "0" cannot be told apart afterwards, so they are left exactly as they are. Nothing is removed or changed on update.
- One new optional column is added to passages on update. No existing school, student, question, passage or result is changed or removed.

= 3.32.0 =
- New "Calendar" menu: the Academic Calendar (a month view of terms, examinations, holidays and school events, with repeats, reminders and who each event is for) and the Class Timetable (a weekly grid per class). The school office runs the calendar and the bell schedule; a class teacher edits the timetable of their own class only. Nothing is visible to staff, students or parents until it is published.
- New "Communications" menu: Notifications, an Announcements board that every person can read (only the people an announcement was addressed to see it), and Messages between staff and parents (a parent can write only to their own children's teachers; students have no Messages).
- Seven new database tables are added on update. No existing table or record is changed, and school backup and restore now carry the calendar and timetable too.
- Exam dates and term dates on the calendar are read from the exam timetable and the terms, so a moved exam is already moved on the calendar.

= 3.31.0 =
- School backup and restore: a new "EduCBT Backup" menu, visible only to the WordPress administrator, downloads one school as a file and restores a school from such a file as a NEW school. Restore never overwrites or deletes an existing school. Backups leave out passwords unless you tick the option.
- Starting a new session now asks the principal to retain or review each teaching duty before the switch happens.
- Staff assignment: each class and subject mapping stays separate, so a teacher is no longer given extra classes.
- The teacher "Downloads" page is now "Docs and Records".
- No database changes. Existing data is untouched on update.

= 3.30.1 =
- Downloads: the question export now has two clearly separate versions. "Student copy (no answers)" is titled Examination Paper, shows only the questions and options, and has a Name / Class / Date line, so it can be printed and handed to pupils to write on. "Teacher copy (with answers)" is titled Marking Copy and ticks the correct options and shows the marking guide. The student copy never contains the answers, even in the page source.

= 3.30.0 =
- Staff assignment: duties are now assigned and shown per class arm. Several teachers can share one subject in one arm, other teachers can take the same subject in other arms, and one teacher can hold many subjects across many arms. Each duty (including class teacher) has its own Remove button, and editing a teacher no longer quietly widens their arms.
- Subject registration: the fixed 8-9 (senior) and 9-13 (junior) subject counts and the departmental minimum are gone. A student may register any number of offered subjects from one upward. Compulsory subjects are still required, and a school can still set its own limits.
- New Downloads page for teachers: a printable question paper (or a copy with answers), student performance for a class, and the recorded CA and exam scores. Each has the school's heading and the subject as the title, and is saved as a PDF with the browser's Save as PDF. A teacher only ever sees their own subjects, classes and questions.
- Staff page: download who teaches each subject, or who is class teacher, as a spreadsheet.
- No database changes. Existing data is untouched on update.

= 3.4.0 =
- Question sets are now scoped to class LEVEL plus department, not to individual arms. JS1 A and JS1 B sit the same paper, so a teacher entered identical questions once per arm and reviewers saw duplicates. The scope selector now offers "JS1" or "SS1 Science", matching the Create Class screen.
- A migration merges existing per-arm sets: the earliest survives, every question from its siblings is re-pointed at it and renumbered, and the emptied siblings are removed. No question is deleted.
- A teacher assigned to any one arm of a level may author that level's questions, since arms of the same level often have different teachers for a subject.
- class_id is retained on a set only as a representative arm for paper generation; it no longer identifies the set. Older links using class_id are resolved to their level.
- Examinations are now created for a session and term, with no subject, date, duration or question count asked up front — the schedule is an output of the process, not its input.
- Timetables are generated from the question sets actually approved for that examination's session and term, laid across weekday slots, skipping weekends. Re-running adds newly approved papers and leaves hand-adjusted entries alone.
- Added "Notify class teachers", which sends each class teacher only their own class's schedule.
- Exam overview now reads "Create examination" rather than "Schedule a paper".

= 3.3.1 =
- Portal pages now send no-cache headers and set DONOTCACHEPAGE. Every portal page is per-user, but nothing opted out of caching, so a host page cache (LiteSpeed on most shared hosts) served stale rendered pages — which is why the unread badge came back, new or deleted classes did not appear, and fixes looked like they had not applied.
- Portal pages now warn a school admin when a copy of the template in the active theme is shadowing the plugin's own, which silently defeats plugin updates.
- Normalised withdraw_set()/delete_set() to (school, set, actor) to match every other method; they took (school, actor, set), a transposition the type system could not catch.
- Report issue box no longer opens by itself: it relied on the `hidden` attribute, which loses to any CSS rule setting display on a form.
- Theory questions can now be edited in full — sub-questions and marking guide were missing from the edit form, so opening a theory question hid half of what had been entered. The sub-question total is reported, never written over the main question's marks.
- A partial question update can no longer wipe options or sub-questions it was not given.
- Unread notification preview added to every role's overview.
- Login page now shows "Welcome" instead of the site name, and the students/staff/parents hint has been removed.

= 3.3.0 =
- Minimum question rule now works. The page read quota keys that did not exist, and the server ignored quotas entirely and applied one school-wide number (20) to both exam types, so a school setting 4 theory questions was still refused until it had 20.
- Objective and theory now submit together as one paper. Submitting either checks both halves, names whichever is short, and submits both.
- Notifications rebuilt: subject line only, Open to read (which marks it read, fixing the stuck unread counter), then Review and Report issue. Review deep-links to the exact subject in the question bank.
- Theory: sub-question totals no longer overwrite the main question's marks, and "+ Add sub-question" no longer appears to erase everything already typed.
- Creating a class that was previously removed now works. The row is only soft-deleted, so the unique key silently rejected the insert while the duplicate check saw nothing.
- Send back for revision now moves the question set to "Returned for revision", records reviewer, comment and timestamp, appends a timestamped history entry, and confirms what happened.
- "Marking" now reads "Marking Status" for principals and exam officers, with a per-teacher outstanding list and a Notify teacher button that only sends a reminder.
- Live Exam Sessions no longer tells school-wide roles that nothing is running "for your subjects" — they have no subjects.
- Recent activity now records question submissions, review decisions, withdrawals and class creation, which were all missing.
- Student IDs can now be typed in. One is generated only when the field is left blank, and the ID can be edited later — the login username moves with it.

= 3.2.9 =
- Fixed the correct answer being mapped by position in a filtered list. Leaving any option blank shifted the answer key onto the wrong option or off the end entirely, which refused the save with "Mark which option is correct" on a form that plainly had one marked. Correctness now reads from each option row itself.
- Duplicate options are now rejected on save and on edit, and only one answer key can ever be stored per question.
- Added a repair migration that collapses already-duplicated option lists back to one row per option, renumbers the keys and leaves a single correct answer standing.
- Region C also de-duplicates on render, so no stale row can display a doubled list.
- Reads are now sent uncacheable. A host or browser cache serving a previous copy of the question list made a successful save look like nothing happened: the row was written, the reload returned the old list and the count never moved.
- "+ Add option" and the remove button no longer wipe every option already typed.

= 3.2.8 =
- Fixed Region C never listing saved questions. The two GET calls that load a question set were built by concatenating a query string onto rest_url(); on sites using plain permalinks that produced a URL with two "?" characters, so WordPress matched no route and returned 404. Every POST/PUT/DELETE has a clean path, which is why saving worked while the list stayed empty. URLs are now assembled correctly for both permalink forms.
- Region C reload failures are no longer swallowed silently — the page reports them instead of freezing on the empty state.
- Returning to a subject/class with existing work now confirms the resume: "Resumed draft — N questions already saved".
- Changing subject now clears the previous scope's draft from the screen instead of leaving stale questions visible.
- The class dropdown no longer stacks a duplicate change listener on every subject change, which was firing several overlapping loads per selection.
- Empty state now distinguishes "choose a subject and class" from "no questions yet in this set".

= 3.2.7 =
- Fixed fatal error "Call to undefined method SchoolService::get_settings()" when creating a question set — the real accessor is get_school_academic_settings().
- Swept the codebase for the same class of bug and fixed 11 further calls to methods that do not exist, each of which was a live fatal on its route:
  - Broadsheet REST endpoint called three generate_*_broadsheet() methods; rewritten against the real build()/to_rows() API using relational ids.
  - Promotion REST + admin screens called create_promotion()/list_promotions(); rewritten against propose()/review().
  - Transcript REST + admin screens called create_transcript()/list_transcripts(); rewritten against issue()/issuance_history().
  - Notification REST + admin screens called create_notification()/list_for_recipient()/get_unread_count(); rewritten against notify()/inbox()/unread_count().

= 3.2.6 =
- Fixed fatal error "Class EduCBTPro\Frontend\Schema not found" in PortalRouter — the Core\Schema class was never imported, taking down every portal page for users without an educbt_users row.
- Fixed "Save failed" in the Question Bank: term resolution no longer depends on terms.is_current being set, and now stays scoped to the current session.
- REST failures now reach the browser with their real message instead of a bare "Save failed — retry".
- Fixed an infinite retry loop when committing pasted or imported questions: one rejected row re-posted itself forever.
- Pasted/imported objective questions with no answer key are now blocked at preview instead of being submitted and silently rejected.
- Edits that would strip an objective question's answer key are now refused, and failed edits report why.
- Pending migrations now run even when the phase version has not changed, and a catch-up migration guarantees the question bank columns exist.
- Fixed the questions approval index, which named subject_id before that column was created and so was never applied.

= 2.1.0 =
- Added question submission verification enhancements for objective workflows.
- Added teacher-attributed pending-submission reporting and alerting.
- Added duplicate objective-question preview and purge tools with dry-run counts.
- Added timetable automation hardening and deterministic subject-to-exam mapping support.
- Improved integrity monitoring settings and admin operational experience.

= 2.0.0 =
- Expanded tenant-aware core modules and service/repository architecture.
- Added CBT exam lifecycle, results flow, and analytics-oriented services.
- Added admin management pages and REST API coverage for core entities.

= 1.0.0 =
- Initial release of EduCBT Pro foundational modules.

== Upgrade Notice ==

= 2.1.0 =
Recommended update for schools using objective-question verification and teacher submission workflows. Includes operational hardening and safer duplicate-management utilities.
