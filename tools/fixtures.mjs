// Shared test fixtures for the browser suites: every suite starts from a known state instead of trusting what an earlier run left.
// The English teacher's world: school 819, English Language (5889), SS1 level (1530), class 3180, teacher 4927.
import { execSync } from 'node:child_process';
export const sql=q=>execSync(`mysql wp_test -N -e "${q.replace(/"/g,'\\"')}"`,{cwd:'/app/conversations/6aa0f8fb35533b8915a1d696/plugin/wp'}).toString().trim();
import { writeFileSync } from 'node:fs';
const WINPHP='/tmp/educbt-open-window.php';
writeFileSync(WINPHP,"<?php $w=(new \\EduCBTPro\\Services\\QuestionWindowService())->current(819); echo json_encode(['series_id'=>$w['series_id']??0]),\"\\n\";");
const S=819, SUBJECT=5889, LEVEL=1530, CLASS=3180, TEACHER=4927;
/** Remove every question set, question, option, passage, paper link and answer in the test school, in an order that leaves nothing dangling. */
export function wipeQuestions(){
  sql(`delete from wp_educbt_attempt_answers where school_id=${S} and question_id in (select id from wp_educbt_questions where school_id=${S})`);
  sql(`delete from wp_educbt_paper_questions where school_id=${S}`);
  sql(`delete from wp_educbt_exam_questions where school_id=${S}`);
  sql(`delete from wp_educbt_question_sub_items where question_id in (select id from wp_educbt_questions where school_id=${S})`);
  sql(`delete from wp_educbt_question_options where question_id in (select id from wp_educbt_questions where school_id=${S})`);
  sql(`delete from wp_educbt_questions where school_id=${S}`);
  sql(`delete from wp_educbt_question_sets where school_id=${S}`);
  sql(`delete from wp_educbt_passages where school_id=${S}`);
}
/** The question set the English teacher works in. waec=1 makes it a WAEC set. Returns its id. */
export function makeEnglishSet({waec=0, status='draft'}={}){
  // Ask the plugin which exam window is open (that is the series the teacher's page works in), so the fixture always matches what the page sees.
  const win=JSON.parse(execSync(`php ../wp-cli.phar --allow-root eval-file ${WINPHP} 2>/dev/null | grep '^{'`,{cwd:'/app/conversations/6aa0f8fb35533b8915a1d696/plugin/wp',shell:'/bin/bash'}).toString().trim());
  const ctx=[ +sql(`select id from wp_educbt_academic_sessions where school_id=${S} and is_current=1 limit 1`), +sql(`select id from wp_educbt_terms where school_id=${S} and is_current=1 limit 1`), +(win.series_id||0) ];
  sql(`insert into wp_educbt_question_sets (school_id,session_id,term_id,subject_id,level_id,department_id,class_id,exam_type,delivery_mode,objective_per_student,waec_mode,teacher_id,default_marks,series_id,status,min_required) values (${S},${ctx[0]},${ctx[1]},${SUBJECT},${LEVEL},0,${CLASS},'objective','cbt',0,${waec},${TEACHER},1.00,${ctx[2]},'${status}',20)`);
  return +sql(`select max(id) from wp_educbt_question_sets where school_id=${S}`);
}
/** Add one objective question (4 options, option 1 correct) to a set. section is stored as given ('0' simulates a legacy row). */
export function addQuestion(setId,text,section='0',{passageId=null,approved=false}={}){
  sql(`insert into wp_educbt_questions (school_id,question_set_id,subject,subject_id,question_text,question_type,section,passage_id,status,approval_status,marks,created_by_staff) values (${S},${setId},'English Language',${SUBJECT},'${text.replace(/'/g,"''")}','single_choice','${section}',${passageId===null?'NULL':passageId},'active','${approved?'approved':'pending'}',1,${TEACHER})`);
  const id=+sql(`select max(id) from wp_educbt_questions where school_id=${S} and question_set_id=${setId}`);
  for (let i=1;i<=4;i++) sql(`insert into wp_educbt_question_options (school_id,question_id,option_key,option_text,is_correct,sort_order) values (${S},${id},'${'ABCD'[i-1]}','Option ${i}',${i===1?1:0},${i})`);
  return id;
}
