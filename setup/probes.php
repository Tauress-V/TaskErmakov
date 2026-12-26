<?php
// Три отдельных профиля только для измерений. Поле idnumber исключает совпадение с чужой записью.
define('CLI_SCRIPT', true);
require '/var/www/html/config.php';
require_once $CFG->dirroot.'/user/lib.php';
\core\session\manager::set_user(get_admin());
$course = $DB->get_record('course',['shortname'=>'COURSE1','idnumber'=>'lab-course1'],'*',MUST_EXIST);
if ($CFG->smtphosts !== 'mailpit:1025') {
    throw new RuntimeException('Сначала проверьте настройки Mailpit.');
}
$ctx = context_course::instance($course->id);
$manual = enrol_get_plugin('manual');
$methods = array_filter(enrol_get_instances($course->id,true), fn($i)=>$i->enrol === 'manual');
if (count($methods)!==1) {
    throw new RuntimeException('Нужен один способ ручного зачисления.');
}
$role = $DB->get_field('role','id',['shortname'=>'student'],MUST_EXIST);
$secrets = json_decode(file_get_contents(__DIR__.'/probes.json'),true,512,JSON_THROW_ON_ERROR);
$tx = $DB->start_delegated_transaction();
foreach (['seektest'=>'Перемотка','worktest'=>'Задание','quiztest'=>'Тест'] as $name=>$label) {
    $old = $DB->get_record('user',['username'=>$name,'mnethostid'=>$CFG->mnet_localhost_id]);
    if ($old) {
        if ($old->idnumber!=='lab-'.$name || !is_enrolled($ctx,$old,'',true) ||
            !password_verify($secrets[$name],$old->password)) {
            throw new RuntimeException('Уже есть запись с другим доступом. Пароль и попытки сохранены.');
        }
        echo "$name · сохранён\n";
        continue;
    }
    $id = user_create_user((object)[
        'username'=>$name, 'firstname'=>$label, 'lastname'=>'Опыт','password'=>$secrets[$name],
        'email'=>$name.'@example.com','auth'=>'manual','lang'=>'ru','confirmed'=>1,
        'mnethostid'=>$CFG->mnet_localhost_id,'idnumber'=>'lab-'.$name,
    ]);
    $manual->enrol_user(reset($methods),$id,$role);
    echo "$name · зачислен\n";
}
$tx->allow_commit();
