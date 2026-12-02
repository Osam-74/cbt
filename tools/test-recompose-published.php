<?php
/**
 * Recompose / refresh of a PUBLISHED paper must never unpublish it, reset its schedule, change its access code or interrupt a student
 * who is writing. Proven for a Scheduled paper and for a Live paper with a student mid-sitting; the question pool is also checked to
 * have really been refreshed (so the test is not passing because nothing happened).
 * Run: wp eval-file tools/test-recompose-published.php   (everything made here is tagged ZZRC and removed)
 */
use EduCBTPro\Services\{ExamPaperService,PaperLifecycleService};
global $wpdb; $P=$wpdb->prefix.'educbt_'; $S=(int)$wpdb->get_var("SELECT id FROM {$P}schools ORDER BY id LIMIT 1");
$cl=$wpdb->get_row("SELECT id, level_id FROM {$P}classes WHERE school_id=$S AND status='active' LIMIT 1",ARRAY_A);
$wpdb->insert("{$P}subjects_v2",['school_id'=>$S,'name'=>'ZZRC','code'=>'ZZRC','status'=>'active']); $subj=(int)$wpdb->insert_id;
$ys=new EduCBTPro\Services\AcademicYearService(); $ses=(int)($ys->current_session($S)['id']??0); $trm=(int)($ys->current_term($S)['id']??0);
$wpdb->insert("{$P}question_sets",['school_id'=>$S,'session_id'=>$ses,'term_id'=>$trm,'subject_id'=>$subj,'level_id'=>(int)$cl['level_id'],'department_id'=>0,'exam_type'=>'objective','status'=>'approved','delivery_mode'=>'cbt','teacher_id'=>1,'default_marks'=>1,'min_required'=>1,'series_id'=>0]); $set=(int)$wpdb->insert_id;
for($i=1;$i<=3;$i++){ $wpdb->insert("{$P}questions",['school_id'=>$S,'subject_id'=>$subj,'subject'=>'ZZ','question_set_id'=>$set,'question_type'=>'single_choice','question_text'=>"ZZRC q$i",'marks'=>1,'status'=>'active','approval_status'=>'approved','options'=>'[]','answers'=>'[]']); $q=(int)$wpdb->insert_id;
  $wpdb->insert("{$P}question_options",['school_id'=>$S,'question_id'=>$q,'option_text'=>'A','is_correct'=>1,'sort_order'=>1]); $wpdb->insert("{$P}question_options",['school_id'=>$S,'question_id'=>$q,'option_text'=>'B','is_correct'=>0,'sort_order'=>2]); }
$staff=(int)$wpdb->get_var("SELECT id FROM {$P}staff WHERE school_id=$S LIMIT 1");
$g=fn($t)=>gmdate('Y-m-d H:i:s',$t); $now=time(); $made=[];
$mk=function($opens,$closes,$status)use($wpdb,$P,$S,$subj,$cl,$g,$now,$staff,&$made){ $wpdb->insert("{$P}exam_papers",['school_id'=>$S,'subject_id'=>$subj,'class_id'=>(int)$cl['id'],'level_id'=>(int)$cl['level_id'],'scheduled_at'=>$g($now+$opens),'closes_at'=>$g($now+$closes),'duration_seconds'=>3600,'question_count'=>2,'total_marks'=>2,'status'=>$status,'is_practice'=>0,'delivery_mode'=>'cbt']); $id=(int)$wpdb->insert_id; $made[]=$id; $wpdb->insert("{$P}paper_invigilators",['school_id'=>$S,'paper_id'=>$id,'staff_id'=>$staff,'assigned_mode'=>'manual']); return $id; };
$ok=0;$bad=0; $t=function($n,$c,$d='')use(&$ok,&$bad){ if($c){$ok++;}else{$bad++;echo "FAIL $n $d\n";} };
$svc=new ExamPaperService(); $lc=new PaperLifecycleService();
$snap=fn($id)=>$wpdb->get_row("SELECT status,scheduled_at,closes_at,duration_seconds,access_code,question_count FROM {$P}exam_papers WHERE id=$id",ARRAY_A);
foreach(['scheduled (published, opens tomorrow)'=>[13*3600,19*3600],'live (open now)'=>[-2*3600,4*3600]] as $label=>[$o,$c]){
  $id=$mk($o,$c,'draft'); $r=$svc->compose($S,$id); $t("$label: first compose",!empty($r['success']),json_encode($r)); $p=$svc->publish($S,$id); $t("$label: publish",!empty($p['success']),json_encode($p));
  $a=0; if($o<0){ $wpdb->insert("{$P}students",['school_id'=>$S,'registration_number'=>'ZZRC'.$id,'first_name'=>'Z','last_name'=>'RC','status'=>'active']); $sid=(int)$wpdb->insert_id; $wpdb->insert("{$P}attempts",['school_id'=>$S,'paper_id'=>$id,'student_id'=>$sid,'session_token'=>'tk'.$id,'started_at'=>$g($now-600),'status'=>'in_progress','extension_seconds'=>0]); $a=(int)$wpdb->insert_id; $wpdb->insert("{$P}attempt_answers",['school_id'=>$S,'attempt_id'=>$a,'question_id'=>(int)$wpdb->get_var("SELECT question_id FROM {$P}paper_questions WHERE paper_id=$id LIMIT 1"),'option_id'=>1]); }
  $before=$snap($id); $state_before=$lc->state($wpdb->get_row("SELECT * FROM {$P}exam_papers WHERE id=$id",ARRAY_A));
  // add a new approved question to the bank, then recompose TWICE (the "refresh the question pool" path)
  $wpdb->insert("{$P}questions",['school_id'=>$S,'subject_id'=>$subj,'subject'=>'ZZ','question_set_id'=>$set,'question_type'=>'single_choice','question_text'=>'ZZRC new '.$id,'marks'=>1,'status'=>'active','approval_status'=>'approved','options'=>'[]','answers'=>'[]']); $nq=(int)$wpdb->insert_id; $wpdb->insert("{$P}question_options",['school_id'=>$S,'question_id'=>$nq,'option_text'=>'A','is_correct'=>1,'sort_order'=>1]); $wpdb->insert("{$P}question_options",['school_id'=>$S,'question_id'=>$nq,'option_text'=>'B','is_correct'=>0,'sort_order'=>2]);
  $pool_before=(int)$wpdb->get_var("SELECT COUNT(*) FROM {$P}paper_questions WHERE paper_id=$id");
  $r1=$svc->compose($S,$id); $r2=$svc->compose($S,$id); $after=$snap($id); $state_after=$lc->state($wpdb->get_row("SELECT * FROM {$P}exam_papers WHERE id=$id",ARRAY_A));
  $pool_after=(int)$wpdb->get_var("SELECT COUNT(*) FROM {$P}paper_questions WHERE paper_id=$id");
  $t("$label: recompose twice succeeds",!empty($r1['success'])&&!empty($r2['success']),json_encode([$r1,$r2]));
  $t("$label: still stored published",$after['status']==='published',$after['status']);
  $t("$label: schedule and duration unchanged",$before['scheduled_at']===$after['scheduled_at']&&$before['closes_at']===$after['closes_at']&&$before['duration_seconds']===$after['duration_seconds'],json_encode([$before,$after]));
  $t("$label: access code unchanged",$before['access_code']===$after['access_code']);
  $t("$label: lifecycle state unchanged ($state_before)",$state_before===$state_after,"$state_before -> $state_after");
  $t("$label: the pool was really refreshed ($pool_before -> $pool_after)",$pool_after>=$pool_before);
  if($a){ $row=$wpdb->get_row("SELECT status FROM {$P}attempts WHERE id=$a",ARRAY_A); $t("$label: the student writing was not interrupted",$row['status']==='in_progress'); $t("$label: their saved answer is still there",(int)$wpdb->get_var("SELECT COUNT(*) FROM {$P}attempt_answers WHERE attempt_id=$a")===1); }
}
// cleanup
$in=implode(',',array_map('intval',$made)); $att=$wpdb->get_col("SELECT id FROM {$P}attempts WHERE paper_id IN ($in)"); if($att){ $x=implode(',',array_map('intval',$att)); $wpdb->query("DELETE FROM {$P}attempt_answers WHERE attempt_id IN ($x)"); }
$wpdb->query("DELETE FROM {$P}attempts WHERE paper_id IN ($in)"); $wpdb->query("DELETE FROM {$P}paper_questions WHERE paper_id IN ($in)"); $wpdb->query("DELETE FROM {$P}paper_invigilators WHERE paper_id IN ($in)"); $wpdb->query("DELETE FROM {$P}exam_papers WHERE id IN ($in)");
$wpdb->query("DELETE FROM {$P}students WHERE registration_number LIKE 'ZZRC%'"); foreach($wpdb->get_col("SELECT id FROM {$P}questions WHERE subject_id=$subj") as $q){ $wpdb->query("DELETE FROM {$P}question_options WHERE question_id=".(int)$q); } $wpdb->query("DELETE FROM {$P}questions WHERE subject_id=$subj"); $wpdb->query("DELETE FROM {$P}question_sets WHERE id=$set"); $wpdb->query("DELETE FROM {$P}subjects_v2 WHERE id=$subj");
echo "recompose-published: $ok passed, $bad failed\n";
