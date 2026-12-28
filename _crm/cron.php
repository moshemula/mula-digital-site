<?php
// Morning reminder. Runs from the server's scheduler only, never from the web.
if (isset($_SERVER['REQUEST_METHOD']) || isset($_SERVER['REMOTE_ADDR'])) { http_response_code(404); exit; }
define('MULA_CRON', 1);
require __DIR__ . '/api.php';
foreach (db()->query('SELECT id FROM workspaces')->fetchAll() as $w) morning($w['id']);
