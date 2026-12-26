<?php
// Состав курса добавляется одной транзакцией. Повторный запуск оставляет попытки и оценки на месте.
define('CLI_SCRIPT', true);
require '/var/www/html/config.php';
require_once $CFG->dirroot.'/course/lib.php';
require_once $CFG->dirroot.'/course/modlib.php';
require_once $CFG->dirroot.'/mod/quiz/locallib.php';
require_once $CFG->libdir.'/questionlib.php';
require_once $CFG->libdir.'/resourcelib.php';
\core\session\manager::set_user(get_admin());
$course = $DB->get_record('course', ['shortname'=>'COURSE1', 'idnumber'=>'lab-course1'], '*', MUST_EXIST);
$PAGE->set_course($course);
if (!$course->enablecompletion || !$CFG->enablecompletion) {
    throw new RuntimeException('Проверьте отслеживание выполнения курса и сайта.');
}
function activity($kind, $name, $options) {
    global $DB, $course;
    $fields = [
        'modulename'=>$kind, 'module'=>$DB->get_field('modules','id',['name'=>$kind],MUST_EXIST),
        'name'=>$name, 'section'=>1, 'visible'=>1, 'cmidnumber'=>'lab-'.$kind,
        'completion'=>COMPLETION_TRACKING_AUTOMATIC, 'intro'=>'', 'introformat'=>FORMAT_HTML,
        'groupmode'=>0, 'groupingid'=>0, 'showdescription'=>0,
    ];
    return add_moduleinfo((object)array_merge($fields, $options), $course);
}
function rich($text) {
    return ['text'=>$text, 'format'=>FORMAT_HTML];
}
function add_questions($quizmodule, $bank) {
    global $DB;
    $quiz = $DB->get_record('quiz', ['id'=>$quizmodule->instance], '*', MUST_EXIST);
    $ctx = context_module::instance($quizmodule->coursemodule);
    $category = question_get_default_category($ctx->id, true);
    foreach ($bank as $q) {
        $form = (object)[
            'category'=>(string)$category->id, 'name'=>$q->name, 'defaultmark'=>1,
            'questiontext'=>rich($q->text), 'generalfeedback'=>rich($q->time.' · '.$q->explanation),
            'single'=>1,'shuffleanswers'=>1,'answernumbering'=>'abc','penalty'=>0,
            'correctfeedback'=>rich('Верно.'),'incorrectfeedback'=>rich('Вернитесь к указанному фрагменту лекции.'),
            'partiallycorrectfeedback'=>rich(''), 'shownumcorrect'=>0, 'status'=>'ready',
        ];
        foreach ($q->answers as $i=>$answer) {
            $form->answer[] = rich($answer);
            $form->fraction[] = $i === $q->correct ? 1 : 0;
            $form->feedback[] = rich('');
        }
        $question = question_bank::get_qtype('multichoice')->save_question((object)['qtype'=>'multichoice'], $form);
        if (quiz_add_quiz_question($question->id, $quiz, 0, 1) === false) {
            throw new RuntimeException('Не удалось добавить вопрос в тест.');
        }
    }
    \mod_quiz\quiz_settings::create($quiz->id)->get_grade_calculator()->recompute_quiz_sumgrades();
}
rebuild_course_cache($course->id, true);
$existing = [];
foreach (get_fast_modinfo($course)->get_cms() as $cm) {
    if (in_array($cm->modname,['page','quiz','assign'],true)) {
        $existing[] = $cm->idnumber;
    }
}
sort($existing);
if ($existing === ['lab-assign','lab-page','lab-quiz']) {
    echo "Материалы уже есть. Повторное создание пропущено.\n";
    exit(0);
}
if ($existing) {
    throw new RuntimeException('В курсе уже есть свои материалы. Проверьте их вручную.');
}
$bank = json_decode(file_get_contents(__DIR__.'/questions.json'),false,512,JSON_THROW_ON_ERROR);
if (count($bank) !== 5) {
    throw new RuntimeException('Нужно ровно пять вопросов.');
}
$transaction = $DB->start_delegated_transaction();
$page = activity('page','Надёжный пароль за две минуты',[
    'completionview'=>COMPLETION_VIEW_REQUIRED, 'display'=>RESOURCELIB_DISPLAY_AUTO,
    'printintro'=>0, 'printlastmodified'=>0, 'contentformat'=>FORMAT_HTML,
    'content'=>'<p>Посмотрите лекцию. Затем пройдите тест и отправьте домашнюю работу.</p>'
        .'<video controls preload="metadata" width="720" style="max-width:100%;height:auto">'
        .'<source src="@@PLUGINFILE@@/lecture.mp4" type="video/mp4"></video>',
]);
$ctx = context_module::instance($page->coursemodule);
get_file_storage()->create_file_from_pathname([
    'contextid'=>$ctx->id, 'component'=>'mod_page', 'filearea'=>'content', 'itemid'=>0,
    'filepath'=>'/', 'filename'=>'lecture.mp4', 'userid'=>get_admin()->id,
], __DIR__.'/lecture.mp4');
$options = [
    'intro'=>'<p>Выберите один ответ в каждом из пяти вопросов. После отправки вы увидите оценку и пояснения.</p>',
    'completionusegrade'=>1,'completionpassgrade'=>0, 'preferredbehaviour'=>'deferredfeedback',
    'grade'=>5, 'sumgrades'=>0, 'attempts'=>0, 'attemptonlast'=>0, 'grademethod'=>QUIZ_GRADEHIGHEST,
    'questionsperpage'=>0, 'shuffleanswers'=>1,'decimalpoints'=>2, 'questiondecimalpoints'=>-1,
    'quizpassword'=>'','subnet'=>'','browsersecurity'=>'-', 'timeopen'=>0,'timeclose'=>0,'duedate'=>0,
    'timelimit'=>0,'overduehandling'=>'autosubmit','graceperiod'=>0,'navmethod'=>QUIZ_NAVMETHOD_FREE,
    'delay1'=>0,'delay2'=>0,'showuserpicture'=>0,'showblocks'=>0,'canredoquestions'=>0,
];
foreach (['attempt','correctness','maxmarks','marks','specificfeedback','generalfeedback','rightanswer'] as $field) {
    foreach (['immediately','open','closed'] as $period) {
        $options[$field.$period] = 1;
    }
}
$quiz = activity('quiz','Тест по лекции',$options);
add_questions($quiz,$bank);
$task = activity('assign','Домашняя работа по лекции',[
    'intro'=>'<p>У студента один пароль для почты и учебного портала. Ему звонят и просят код из сообщения.</p>'
        .'<p>В одном файле назовите два риска, предложите три действия и объясните их связь с лекцией. '
        .'Не прикладывайте настоящие пароли, коды и личные данные. После сохранения черновика отправьте работу на проверку.</p>',
    'completionsubmit'=>1,'assignsubmission_file_enabled'=>1,'assignsubmission_file_maxfiles'=>1,
    'assignsubmission_file_maxsizebytes'=>0,'assignsubmission_file_filetypes'=>'',
    'assignsubmission_onlinetext_enabled'=>0,'submissiondrafts'=>1,'requiresubmissionstatement'=>0,
    'alwaysshowdescription'=>1,'sendnotifications'=>0,'sendstudentnotifications'=>0,'sendlatenotifications'=>0,
    'duedate'=>0,'cutoffdate'=>0,'gradingduedate'=>0,'allowsubmissionsfromdate'=>0,'grade'=>100,
    'teamsubmission'=>0,'requireallteammemberssubmit'=>0,'blindmarking'=>0,'markingworkflow'=>0,
    'markingallocation'=>0,'maxattempts'=>1,'activityformat'=>FORMAT_HTML,
]);
$transaction->allow_commit();
rebuild_course_cache($course->id,true);
echo "COURSE1 · page=$page->coursemodule · quiz=$quiz->coursemodule · assign=$task->coursemodule · 5 вопросов\n";
