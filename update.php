<?php
/**
 * WolfTV Panel — update from the command line.
 *
 *   php update.php            check and show the state
 *   php update.php --install  download, verify and install the latest release
 *
 * Run it as the web server user (e.g. sudo -u www-data php update.php
 * --install) so the replaced files keep the right owner. config.php, data/
 * and install/ are never touched; see inc/update.php.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('cli only');
}
require __DIR__ . '/inc/bootstrap.php';

$st = update_check();
echo 'WolfTV Panel ' . WOLFTV_PANEL_VERSION . ' — repository ' . update_repo() . PHP_EOL;
if (!empty($st['error'])) {
    fwrite(STDERR, 'check failed: ' . $st['error'] . PHP_EOL);
    exit(1);
}
$new = update_available();
echo $new ? "update available: {$new['latest']}" . PHP_EOL : 'up to date (latest release ' . ($st['latest'] ?? '?') . ')' . PHP_EOL;

if (in_array('--install', $argv, true)) {
    if (!$new) {
        exit(0);
    }
    $r = update_install();
    foreach ($r['log'] as $l) {
        echo '  ' . $l . PHP_EOL;
    }
    echo ($r['ok'] ? '' : 'FAILED: ') . $r['msg'] . PHP_EOL;
    exit($r['ok'] ? 0 : 1);
}
exit($new ? 2 : 0);   // 2 = an update is waiting (for scripts)
