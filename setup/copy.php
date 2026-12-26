<?php
// Пробное восстановление только в новый курс, без студентов, попыток и отправленных работ.
define('CLI_SCRIPT', true);
require '/var/www/html/config.php';
require_once $CFG->dirroot.'/course/lib.php';
require_once $CFG->dirroot.'/backup/util/includes/backup_includes.php';
require_once $CFG->dirroot.'/backup/util/includes/restore_includes.php';
$admin = get_admin();
\core\session\manager::set_user($admin);
$course = $DB->get_record('course',['shortname'=>'COURSE1','idnumber'=>'lab-course1'],'*',MUST_EXIST);
$copy = $DB->get_record('course',['shortname'=>'COURSE1-COPY']);
if ($copy && $copy->idnumber!=='lab-restore') {
    throw new RuntimeException('Обнаружен сторонний курс COURSE1-COPY. Перезапись запрещена.');
}
if (!$copy) {
    $backup = new backup_controller(backup::TYPE_1COURSE, $course->id, backup::FORMAT_MOODLE,
        backup::INTERACTIVE_YES, backup::MODE_GENERAL, $admin->id);
    $plan = $backup->get_plan();
    $plan->get_setting('users')->set_value(0);
    $plan->get_setting('filename')->set_value('course1-check-'.bin2hex(random_bytes(6)).'.mbz');
    if ($plan->get_setting('users')->get_value()) {
        throw new RuntimeException('Не удалось исключить данные участников.');
    }
    $backup->finish_ui();
    $backup->execute_plan();
    $archive = $backup->get_results()['backup_destination'];
    $backup->destroy();
    if (!$archive) {
        throw new RuntimeException('Файл резервной копии не найден.');
    }
    $tmp = restore_controller::get_tempdir_name(SITEID, $admin->id);
    $path = make_backup_temp_directory($tmp);
    $packer = get_file_packer('application/vnd.moodle.backup');
    if (!$archive->extract_to_pathname($packer,$path)) {
        throw new RuntimeException('Не удалось извлечь резервную копию.');
    }
    $id = restore_dbops::create_new_course('Проверка восстановления COURSE1','COURSE1-COPY',$course->category);
    $restore = new restore_controller($tmp, $id, backup::INTERACTIVE_NO, backup::MODE_GENERAL,
        $admin->id, backup::TARGET_NEW_COURSE);
    if (!$restore->execute_precheck()) {
        $info = $restore->get_precheck_results();
        if (!empty($info['errors'])) {
            throw new RuntimeException('Ошибка предварительной проверки. Проверьте копию в Moodle.');
        }
    }
    $restore->execute_plan();
    $restore->destroy();
    update_course((object)['id'=>$id, 'shortname'=>'COURSE1-COPY', 'fullname'=>'Проверка восстановления COURSE1',
        'idnumber'=>'lab-restore','visible'=>0]);
    $copy = $DB->get_record('course',['id'=>$id],'*',MUST_EXIST);
}
function inspect_contents($obj) {
    global $DB;
    $result = ['completion'=>(bool)$obj->enablecompletion];
    foreach (get_fast_modinfo($obj)->get_cms() as $cm) {
        if (!in_array($cm->modname,['page','quiz','assign'],true)) {
            continue;
        }
        $item = ['name'=>$cm->name,'completion'=>(int)$cm->completion,'view'=>(bool)$cm->completionview,
            'grade'=>!is_null($cm->completiongradeitemnumber)];
        if ($cm->modname==='page') {
            $file = get_file_storage()->get_file(context_module::instance($cm->id)->id,
                'mod_page','content',0,'/','lecture.mp4');
            if (!$file) {
                throw new RuntimeException('Нет файла лекции.');
            }
            $item['bytes'] = (int)$file->get_filesize();
            $item['filehash'] = $file->get_contenthash();
        } elseif ($cm->modname==='quiz') {
            $item['questions'] = $DB->count_records('quiz_slots',['quizid'=>$cm->instance]);
        } else {
            $item['submit'] = (bool)$DB->get_field('assign','completionsubmit',['id'=>$cm->instance]);
        }
        $result[$cm->modname] = $item;
    }
    return $result;
}
$before = inspect_contents($course);
$after = inspect_contents($copy);
$count = count_enrolled_users(context_course::instance($copy->id));
$attempts = $DB->count_records_sql('SELECT COUNT(*) FROM {quiz_attempts} a JOIN {quiz} q ON q.id=a.quiz WHERE q.course=?',[$copy->id]);
$submissions = $DB->count_records_sql('SELECT COUNT(*) FROM {assign_submission} s JOIN {assign} a ON a.id=s.assignment WHERE a.course=?',[$copy->id]);
if ($before!=$after || $count || $attempts || $submissions || $copy->visible ||
    ($after['quiz']['questions'] ?? 0)!==5 || empty($after['page']['bytes']) || empty($after['assign']['submit'])) {
    throw new RuntimeException('Проверьте содержимое и зачисления в COURSE1-COPY.');
}
unset($after['page']['filehash']);
echo json_encode(['source'=>$course->shortname,'restored'=>$copy->shortname,'visible'=>(bool)$copy->visible,
    'contents'=>$after,'samefile'=>true,'enrolled'=>$count,'attempts'=>$attempts,'submissions'=>$submissions],
    JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)."\n";
