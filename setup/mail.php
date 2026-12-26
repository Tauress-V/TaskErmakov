<?php
// Установить транспорт без внешней доставки для учебной сети Compose.
define('CLI_SCRIPT', true);
require '/var/www/html/config.php';
\core\session\manager::set_user(get_admin());
foreach (['smtphosts'=>'mailpit:1025', 'smtpuser'=>'', 'smtppass'=>'', 'smtpsecure'=>''] as $key=>$value) {
    set_config($key,$value);
}
if ($CFG->smtphosts !== 'mailpit:1025' || $CFG->smtpuser !== '' || $CFG->smtpsecure !== '' || $CFG->smtppass !== '') {
    throw new RuntimeException('Проверьте настройки SMTP, включая значения в config.php.');
}
echo "SMTP — mailpit:1025, без авторизации и шифрования внутри Compose.\n";
