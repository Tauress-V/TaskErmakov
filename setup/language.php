<?php
// Запуск из CLI изолированного учебного контейнера.
define('CLI_SCRIPT', true);
require '/var/www/html/config.php';
require_once $CFG->dirroot.'/user/lib.php';
$admin = get_admin();
\core\session\manager::set_user($admin);
if (!get_string_manager()->translation_exists('ru')) {
    $installer = new \tool_langimport\controller();
    $installer->install_languagepacks(['ru']);
    get_string_manager()->reset_caches();
}
if (!get_string_manager()->translation_exists('ru')) {
    throw new RuntimeException('Пакет ru не установлен. Проверьте доступ к download.moodle.org.');
}
set_config('lang', 'ru');
set_config('autolang', 0);
set_config('enablecompletion', 1);
if ($admin->lang !== 'ru') {
    user_update_user((object)['id'=>$admin->id, 'lang'=>'ru'], false);
}
echo "Язык сайта и администратора — ru. Отслеживание выполнения включено.\n";
