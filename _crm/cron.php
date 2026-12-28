<?php
// Morning reminder. Runs from the server's scheduler only, never from the web.
if (isset($_SERVER['REQUEST_METHOD']) || isset($_SERVER['REMOTE_ADDR'])) { http_response_code(404); exit; }
define('MULA_CRON', 1);
require __DIR__ . '/api.php';
backup_db();
backup_out(); // the encrypted copy to the owner's mailbox, once a week or once a day
if ((int)date('G') !== 9 && ($argv[1] ?? '') !== 'now') exit; // checked every hour, so 9:00 Israel time holds in summer and winter
foreach (db()->query('SELECT id FROM workspaces')->fetchAll() as $w) morning($w['id']);
