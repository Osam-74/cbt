<?php
/** Student population by class and gender. Run: wp eval-file tools/test-population.php */
use EduCBTPro\Services\PopulationService as P;
$pass=0; $fail=0; $ok=static function(string $n,bool $c,string $d='') use(&$pass,&$fail){ if($c){$pass++;}else{$fail++;echo "FAIL  $n  $d\n";} };

foreach ( [ 'male'=>'male','Male'=>'male',' MALE '=>'male','m'=>'male','M'=>'male','female'=>'female','Female'=>'female','f'=>'female',' F '=>'female','FEMALE'=>'female','' =>'unknown','other'=>'unknown','x'=>'unknown','mal'=>'unknown' ] as $in=>$want ) {
    $ok("normalise '$in'", P::normalise_gender( (string) $in )===$want, P::normalise_gender( (string) $in ) );
}
$ok('null is not stated', P::normalise_gender(null)==='unknown');

$f = P::fold([
  ['class_id'=>1,'class_name'=>'SS1A','gender'=>'male','n'=>10],
  ['class_id'=>1,'class_name'=>'SS1A','gender'=>'Female','n'=>8],
  ['class_id'=>1,'class_name'=>'SS1A','gender'=>'','n'=>2],
  ['class_id'=>1,'class_name'=>'SS1A','gender'=>'M','n'=>3],
  ['class_id'=>2,'class_name'=>'SS1B','gender'=>'female','n'=>'5'],
]);
$ok('two classes, in order', count($f)===2 && $f[0]['name']==='SS1A' && $f[1]['name']==='SS1B');
$ok('"male" and "M" are added together', $f[0]['male']===13);
$ok('female, and blank counted as not stated', $f[0]['female']===8 && $f[0]['unknown']===2);
$ok('the total is the sum of all three', $f[0]['total']===23);
$ok('a string count is read as a number', $f[1]['female']===5 && $f[1]['total']===5 && $f[1]['male']===0);
$ok('nothing in, nothing out', P::fold([])===[]);
$t=P::totals($f);
$ok('school totals', $t['male']===13 && $t['female']===13 && $t['unknown']===2 && $t['total']===28, json_encode($t));
$ok('male + female + not stated always equals total', $t['male']+$t['female']+$t['unknown']===$t['total']);

// against the database: the chart must agree with the count the Students page and the dashboard tiles use
global $wpdb; $P=$wpdb->prefix.'educbt_';
$S=(int)$wpdb->get_var("SELECT id FROM {$P}schools ORDER BY id LIMIT 1");
$sess=(new \EduCBTPro\Services\AcademicYearService())->current_session($S); $SID=(int)$sess['id'];
$classes=(new P())->by_class($S); $sum=P::totals($classes);
$direct=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(DISTINCT en.student_id) FROM {$P}enrollments en JOIN {$P}students s ON s.id=en.student_id AND s.status='active' WHERE en.school_id=%d AND en.session_id=%d AND en.status='active'",$S,$SID));
$ok('the chart total equals the number of actively enrolled students', $sum['total']===$direct, "chart {$sum['total']} vs direct $direct");
$ok('every class listed has at least one student', !array_filter($classes,fn($c)=>$c['total']<1));
$ok('no class appears twice', count($classes)===count(array_unique(array_column($classes,'class_id'))));

// a withdrawn student and one in a past session must not be counted
$before=$sum['total'];
$wpdb->insert("{$P}students",['school_id'=>$S,'student_id'=>'ZZPOP1','full_name'=>'Pop Withdrawn','admission_number'=>'ZZPOP1','registration_number'=>'ZZPOPR1','first_name'=>'Pop','last_name'=>'Withdrawn','status'=>'withdrawn','gender'=>'male']); $w=(int)$wpdb->insert_id;
$wpdb->insert("{$P}students",['school_id'=>$S,'student_id'=>'ZZPOP2','full_name'=>'Pop Old','admission_number'=>'ZZPOP2','registration_number'=>'ZZPOPR2','first_name'=>'Pop','last_name'=>'Old','status'=>'active','gender'=>'female']); $o=(int)$wpdb->insert_id;
$cls=(int)$classes[0]['class_id'];
$wpdb->insert("{$P}enrollments",['school_id'=>$S,'student_id'=>$w,'class_id'=>$cls,'session_id'=>$SID,'status'=>'active']); $e1=(int)$wpdb->insert_id;
$wpdb->insert("{$P}enrollments",['school_id'=>$S,'student_id'=>$o,'class_id'=>$cls,'session_id'=>$SID+9999,'status'=>'active']); $e2=(int)$wpdb->insert_id;
$after=P::totals((new P())->by_class($S))['total'];
$ok('a withdrawn student and a past-session enrolment are not counted', $after===$before, "$before -> $after");
// another school's students never appear
$wpdb->insert("{$P}schools",['school_name'=>'ZZ Pop Other','school_code'=>'ZZ-POP-TEST']); $S2=(int)$wpdb->insert_id;
$ok('another school sees none of this school\'s classes', (new P())->by_class($S2)===[]);
// a student enrolled in the OTHER school never shows up in this school's chart
$wpdb->insert("{$P}class_levels",['school_id'=>$S2,'name'=>'ZZ L','code'=>'ZZL','stage'=>'senior','level_order'=>1]); $lv2=(int)$wpdb->insert_id;
$wpdb->insert("{$P}classes",['school_id'=>$S2,'class_name'=>'ZZ P','arm'=>'','display_name'=>'ZZ P','level_id'=>$lv2,'status'=>'active']); $c2=(int)$wpdb->insert_id;
$wpdb->insert("{$P}students",['school_id'=>$S2,'student_id'=>'ZZPOP3','full_name'=>'Pop Other','admission_number'=>'ZZPOP3','registration_number'=>'ZZPOPR3','first_name'=>'Pop','last_name'=>'Other','status'=>'active','gender'=>'male']); $s3=(int)$wpdb->insert_id;
$wpdb->insert("{$P}academic_sessions",['school_id'=>$S2,'title'=>'ZZ 2026','is_current'=>1]); $sess2=(int)$wpdb->insert_id;
$wpdb->insert("{$P}enrollments",['school_id'=>$S2,'student_id'=>$s3,'class_id'=>$c2,'session_id'=>$sess2,'status'=>'active']); $e3=(int)$wpdb->insert_id;
$mine=P::totals((new P())->by_class($S))['total']; $theirs=(new P())->by_class($S2);
$ok("the other school's student is not in this school's chart", $mine===$before, "$mine vs $before");
$ok('the other school sees only its own class', count($theirs)===1 && $theirs[0]['name']==='ZZ P' && $theirs[0]['total']===1, json_encode($theirs));
// a mismatched row (enrolment in this school, but pointing at the other school's class / student) is ignored, not counted
$wpdb->insert("{$P}students",['school_id'=>$S2,'student_id'=>'ZZPOP4','full_name'=>'Pop Cross','admission_number'=>'ZZPOP4','registration_number'=>'ZZPOPR4','first_name'=>'Pop','last_name'=>'Cross','status'=>'active','gender'=>'female']); $s4=(int)$wpdb->insert_id;
$wpdb->insert("{$P}enrollments",['school_id'=>$S,'student_id'=>$s4,'class_id'=>$cls,'session_id'=>$SID,'status'=>'active']); $e4=(int)$wpdb->insert_id;
$wpdb->insert("{$P}enrollments",['school_id'=>$S,'student_id'=>$s3,'class_id'=>$c2,'session_id'=>$SID,'status'=>'active']); $e5=(int)$wpdb->insert_id;
$ok("an enrolment that points at another school's student or class is not counted", P::totals((new P())->by_class($S))['total']===$before, P::totals((new P())->by_class($S))['total'].' vs '.$before);
$wpdb->query("DELETE FROM {$P}enrollments WHERE id IN ($e4,$e5)"); $wpdb->query("DELETE FROM {$P}students WHERE id=$s4");
$wpdb->query("DELETE FROM {$P}enrollments WHERE id=$e3"); $wpdb->query("DELETE FROM {$P}students WHERE id=$s3"); $wpdb->query("DELETE FROM {$P}classes WHERE id=$c2"); $wpdb->query("DELETE FROM {$P}class_levels WHERE id=$lv2"); $wpdb->query("DELETE FROM {$P}academic_sessions WHERE id=$sess2");
$wpdb->query("DELETE FROM {$P}enrollments WHERE id IN ($e1,$e2)"); $wpdb->query("DELETE FROM {$P}students WHERE id IN ($w,$o)"); $wpdb->query("DELETE FROM {$P}schools WHERE id=$S2");
echo "\n$pass passed, $fail failed\n";
