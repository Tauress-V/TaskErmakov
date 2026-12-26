<?php
// Снимок штатных метрик Moodle. Не открывает элементы от имени студентов.
define('CLI_SCRIPT', true);
require '/var/www/html/config.php';
require_once $CFG->libdir.'/completionlib.php';
\core\session\manager::set_user(get_admin());
$course = $DB->get_record('course',['shortname'=>'COURSE1'],'*',MUST_EXIST);
$context = context_course::instance($course->id);
$completion = new completion_info($course);
$tracked = $completion->get_activities();
$report = ['release'=>$CFG->release, 'url'=>$CFG->wwwroot,'course'=>$course->shortname,
    'courseid'=>(int)$course->id,'language'=>$CFG->lang,'completion'=>(bool)$course->enablecompletion,
    'mailpit'=>($CFG->smtphosts ?? '')==='mailpit:1025', 'activities'=>[],'users'=>[]];
$cmids = [];
foreach ($tracked as $cm) {
    $row = ['cm'=>(int)$cm->id,'type'=>$cm->modname,'view'=>(bool)$cm->completionview,
            'grade'=>!is_null($cm->completiongradeitemnumber)];
    if ($cm->modname === 'quiz') {
        $row['questions'] = $DB->count_records('quiz_slots',['quizid'=>$cm->instance]);
    } else if ($cm->modname === 'page') {
        $file = get_file_storage()->get_file(context_module::instance($cm->id)->id,
            'mod_page','content',0,'/','lecture.mp4');
        $row['mp4bytes'] = $file ? $file->get_filesize() : 0;
    } else if ($cm->modname === 'assign') {
        $row['submit'] = (bool)$DB->get_field('assign','completionsubmit',['id'=>$cm->instance]);
    }
    $report['activities'][] = $row;
    $cmids[$cm->modname] = $cm->instance;
}
foreach (['teacher','anna','boris','seektest','worktest','quiztest'] as $name) {
    $user = $DB->get_record('user',['username'=>$name,'mnethostid'=>$CFG->mnet_localhost_id]);
    if (!$user || !is_enrolled($context,$user,'',true)) {
        continue;
    }
    $row = ['lang'=>$user->lang,'roles'=>array_values(array_column(get_user_roles($context,$user->id,false),'shortname'))];
    if (in_array('student',$row['roles'],true)) {
        foreach ($tracked as $cm) {
            $row[$cm->modname] = (int)$completion->get_data($cm,false,$user->id)->completionstate;
        }
        $progress = \core_completion\progress::get_course_progress_percentage($course,$user->id);
        $row['percent'] = is_null($progress) ? null : round($progress,2);
        if (isset($cmids['quiz'])) {
            $grade = $DB->get_field('quiz_grades','grade',['quiz'=>$cmids['quiz'],'userid'=>$user->id]);
            $row['score'] = $grade === false ? null : (float)$grade;
        }
        if (isset($cmids['assign'])) {
            $row['submission'] = $DB->get_field('assign_submission','status',
                ['assignment'=>$cmids['assign'],'userid'=>$user->id,'latest'=>1]) ?: null;
        }
    }
    $report['users'][$name] = $row;
}
echo json_encode($report, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)."\n";
