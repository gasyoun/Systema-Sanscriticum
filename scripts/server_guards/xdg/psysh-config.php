<?php
// Управляется из репозитория: scripts/server_guards/xdg/psysh-config.php →
// /etc/xdg/psysh/config.php (scripts/server_guards/manifest.psv,
// server_guards_apply.sh). На машине не править.
//
// PsySH (php artisan tinker) хранит историю и маркер update-check под
// $XDG_CONFIG_HOME или $HOME/.config. 17-12-2026 сессия tinker от www-data с
// HOME=/var/www/html записала .config/psysh/ в веб-рут, и systema-git-integrity
// с 18-12 ежедневно обрабатывает её как «tamper suspect».
//
// Правило: если home отсутствует, не абсолютен или лежит под /var/www (на этом
// хосте это не домашний каталог), PsySH ничего в него не пишет: истории нет,
// маркер уходит в scratch-каталог. Настоящие home (например, /root) PsySH
// обрабатывает как раньше.
$psyshHome = getenv('XDG_CONFIG_HOME') ?: getenv('HOME') ?: '';
$psyshRealHome = $psyshHome !== '' &&
    $psyshHome[0] === '/' &&
    $psyshHome !== '/' &&
    strncmp($psyshHome . '/', '/var/www/', 9) !== 0;

return $psyshRealHome ? [] : [
    'historyFile' => '/dev/null',
    'configDir'   => '/var/tmp/psysh-nohome',
    'dataDir'     => '/var/tmp/psysh-nohome',
];
