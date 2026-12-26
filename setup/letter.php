<?php
// Отправку выполняем только по отдельной команде, после проверки адресата и транспорта.
define('CLI_SCRIPT', true);
require '/var/www/html/config.php';
\core\session\manager::set_user(get_admin());
$student = $DB->get_record('user', ['username'=>'anna', 'email'=>'anna@example.com', 'idnumber'=>'lab-anna'], '*', MUST_EXIST);
if ($CFG->smtphosts !== 'mailpit:1025' || !empty($CFG->smtpuser) || !empty($CFG->smtppass)
    || !empty($CFG->smtpsecure) || !empty($CFG->divertallemailsto) || !empty($CFG->noemailever)) {
    throw new RuntimeException('Сначала проверьте настройки Mailpit.');
}
$subject = 'COURSE1 — проверка почты Moodle';
$text = 'Анна, это тестовое письмо из учебного курса. Получение письма в Mailpit подтверждает работу локальной почты.';
if (!email_to_user($student, core_user::get_noreply_user(), $subject, $text)) {
    throw new RuntimeException('Moodle не принял сообщение к отправке.');
}
echo "Moodle принял письмо. Проверьте в Mailpit адрес anna@example.com и тему «{$subject}».\n";
