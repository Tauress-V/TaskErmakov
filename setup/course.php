<?php
// Импорт учебного CSV через API Moodle. Не меняет пароли существующих пользователей.
define('CLI_SCRIPT', true);
require '/var/www/html/config.php';
require_once $CFG->dirroot.'/course/lib.php';
require_once $CFG->dirroot.'/user/lib.php';
\core\session\manager::set_user(get_admin());
if (empty($CFG->enablecompletion) || !get_string_manager()->translation_exists('ru')) {
    throw new RuntimeException('Сначала настройте русский язык и отслеживание выполнения.');
}
if (($CFG->smtphosts ?? '') !== 'mailpit:1025') {
    throw new RuntimeException('Настройте mailpit:1025 перед зачислением. Возможны приветственные письма.');
}
$course = $DB->get_record('course', ['shortname'=>'COURSE1']);
if (!$course) {
    $course = create_course((object)[
        'shortname'=>'COURSE1', 'fullname'=>'Основы защиты учётной записи',
        'idnumber'=>'lab-course1', 'category'=>core_course_category::get_default()->id,
        'format'=>'topics', 'numsections'=>1, 'visible'=>1, 'enablecompletion'=>1,
        'showcompletionconditions'=>1, 'startdate'=>time() - 300, 'enddate'=>0,
        'summary'=>'Разберите рекомендации из лекции, пройдите тест и отправьте решение задачи.',
        'summaryformat'=>FORMAT_HTML,
    ]);
    course_create_sections_if_missing($course, [1]);
    $section = get_fast_modinfo($course)->get_section_info(1, MUST_EXIST);
    course_update_section($course, $section, ['name'=>'Как защитить доступ к аккаунту']);
}
if ($course->idnumber !== 'lab-course1' || !$course->visible || !$course->enablecompletion) {
    throw new RuntimeException('Найден другой COURSE1 либо отключены видимость или выполнение. Проверьте курс вручную.');
}
$context = context_course::instance($course->id);
$plugin = enrol_get_plugin('manual');
$instances = array_filter(enrol_get_instances($course->id, true), fn($i) => $i->enrol === 'manual');
if (count($instances) !== 1) {
    throw new RuntimeException('Нужен один активный способ ручного зачисления.');
}
$instance = reset($instances);
$roles = ['teacher'=>'editingteacher','anna'=>'student','boris'=>'student'];
$csv = fopen(__DIR__.'/users.csv','r');
$header = fgetcsv($csv, 0, ',', '"', '');
$transaction = $DB->start_delegated_transaction();
while (($values = fgetcsv($csv, 0, ',', '"', '')) !== false) {
    if ($values === [null]) {
        continue;
    }
    $row = array_combine($header, $values);
    $name = $row['username'];
    if (!isset($roles[$name]) || $row['course1'] !== $course->shortname || $row['email'] !== $name.'@example.com') {
        throw new RuntimeException('Проверьте состав учебного CSV.');
    }
    $role = $DB->get_record('role',['shortname'=>$roles[$name]],'*',MUST_EXIST);
    $account = $DB->get_record('user',['username'=>$name, 'mnethostid'=>$CFG->mnet_localhost_id]);
    if (!$account) {
        $id = user_create_user((object)[
            'username'=>$name,'firstname'=>$row['firstname'],'lastname'=>$row['lastname'],
            'password'=>$row['password'],'email'=>$row['email'],'auth'=>'manual',
            'mnethostid'=>$CFG->mnet_localhost_id,'lang'=>'ru','confirmed'=>1,'idnumber'=>'lab-'.$name,
        ]);
        $account = core_user::get_user($id,'*',MUST_EXIST);
    }
    if ($account->idnumber !== 'lab-'.$name || $account->email !== $row['email'] || $account->suspended) {
        throw new RuntimeException('Найдена посторонняя или заблокированная запись. Импорт остановлен.');
    }
    if (!is_enrolled($context,$account,'',true)) {
        $plugin->enrol_user($instance, $account->id, $role->id);
    }
    $actual = array_column(get_user_roles($context, $account->id, false), 'shortname');
    if ($actual !== [$role->shortname] || !is_enrolled($context,$account,'',true)) {
        throw new RuntimeException('Проверьте зачисление и роли у '.$name);
    }
    echo "$name → $role->shortname\n";
    unset($roles[$name]);
}
fclose($csv);
if ($roles) {
    throw new RuntimeException('В файле отсутствуют участники.');
}
$transaction->allow_commit();
echo "COURSE1 · id=$course->id · зачислено три участника\n";
