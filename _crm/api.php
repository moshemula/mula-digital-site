<?php
// Mula CRM API. Data lives in SQLite outside the web root.
declare(strict_types=1);
define('DB_DIR', getenv('MULACRM_DIR') ?: '/home/muladigi/crm-data');
const DB_FILE = DB_DIR . '/crm.sqlite';
const ALLOWED_ORIGINS = ['https://muladigital.co.il', 'https://www.muladigital.co.il'];
// Google sign-in settings live in DB_DIR/config.json: {"google_client_id":"...","owner_emails":["..."]}
function cfg(): array { static $c; if ($c === null) { $f = DB_DIR . '/config.json'; $c = is_file($f) ? (json_decode((string)file_get_contents($f), true) ?: []) : []; } return $c; }
function cfg_save(array $add): void { $f = DB_DIR . '/config.json'; $c = is_file($f) ? (json_decode((string)file_get_contents($f), true) ?: []) : []; file_put_contents($f, json_encode($add + $c, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)); @chmod($f, 0600); }
function google_id(): string { return (string)(cfg()['google_client_id'] ?? ''); }

ini_set('display_errors', '0');
date_default_timezone_set('Asia/Jerusalem');
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

function out($d, int $code = 200): never { http_response_code($code); echo json_encode($d, JSON_UNESCAPED_UNICODE); exit; }
function body(): array { $b = json_decode(file_get_contents('php://input') ?: '[]', true); return is_array($b) ? $b : []; }
function now(): string { return gmdate('Y-m-d\TH:i:s\Z'); }
function uuid(): string { $d = random_bytes(16); $d[6] = chr(ord($d[6]) & 0x0f | 0x40); $d[8] = chr(ord($d[8]) & 0x3f | 0x80); return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($d), 4)); }

function db(): PDO {
  static $pdo;
  if ($pdo) return $pdo;
  if (!is_dir(DB_DIR)) { mkdir(DB_DIR, 0700, true); file_put_contents(DB_DIR . '/.htaccess', "Require all denied\n"); }
  $pdo = new PDO('sqlite:' . DB_FILE, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
  $pdo->exec('PRAGMA journal_mode=WAL; PRAGMA foreign_keys=ON; PRAGMA busy_timeout=4000;');
  $pdo->exec(<<<SQL
  CREATE TABLE IF NOT EXISTS workspaces (id TEXT PRIMARY KEY, name TEXT NOT NULL, intake_key TEXT NOT NULL UNIQUE, created_at TEXT NOT NULL);
  CREATE TABLE IF NOT EXISTS users (id TEXT PRIMARY KEY, email TEXT NOT NULL UNIQUE COLLATE NOCASE, name TEXT DEFAULT '', pass TEXT NOT NULL, created_at TEXT NOT NULL);
  CREATE TABLE IF NOT EXISTS members (workspace_id TEXT NOT NULL REFERENCES workspaces(id) ON DELETE CASCADE, user_id TEXT NOT NULL REFERENCES users(id) ON DELETE CASCADE, role TEXT NOT NULL DEFAULT 'member', PRIMARY KEY (workspace_id, user_id));
  CREATE TABLE IF NOT EXISTS contacts (id TEXT PRIMARY KEY, workspace_id TEXT NOT NULL, biz TEXT NOT NULL, name TEXT DEFAULT '', phone TEXT DEFAULT '', phone_digits TEXT DEFAULT '', email TEXT DEFAULT '', city TEXT DEFAULT '', industry TEXT DEFAULT '', source TEXT DEFAULT '', type TEXT DEFAULT 'ליד', owner_id TEXT, created_at TEXT NOT NULL);
  CREATE INDEX IF NOT EXISTS ix_c_phone ON contacts(workspace_id, phone_digits);
  CREATE TABLE IF NOT EXISTS deals (id TEXT PRIMARY KEY, workspace_id TEXT NOT NULL, contact_id TEXT NOT NULL REFERENCES contacts(id) ON DELETE CASCADE, stage INTEGER NOT NULL DEFAULT 0, service TEXT DEFAULT '', value INTEGER DEFAULT 0, next_step TEXT DEFAULT '', next_date TEXT, loss_reason TEXT DEFAULT '', owner_id TEXT, created_at TEXT NOT NULL);
  CREATE TABLE IF NOT EXISTS tasks (id TEXT PRIMARY KEY, workspace_id TEXT NOT NULL, contact_id TEXT REFERENCES contacts(id) ON DELETE CASCADE, title TEXT NOT NULL, note TEXT DEFAULT '', due_date TEXT NOT NULL, due_time TEXT DEFAULT '', done INTEGER DEFAULT 0, owner_id TEXT, created_at TEXT NOT NULL);
  CREATE TABLE IF NOT EXISTS events (id TEXT PRIMARY KEY, workspace_id TEXT NOT NULL, contact_id TEXT REFERENCES contacts(id) ON DELETE CASCADE, kind TEXT DEFAULT 'note', text TEXT NOT NULL, data TEXT DEFAULT '{}', created_by TEXT, created_at TEXT NOT NULL);
  CREATE INDEX IF NOT EXISTS ix_e_ws ON events(workspace_id, created_at);
  CREATE TABLE IF NOT EXISTS login_attempts (ip TEXT NOT NULL, at INTEGER NOT NULL);
  CREATE TABLE IF NOT EXISTS quotes (id TEXT PRIMARY KEY, workspace_id TEXT NOT NULL, contact_id TEXT REFERENCES contacts(id) ON DELETE SET NULL, deal_id TEXT, number INTEGER NOT NULL, token TEXT NOT NULL UNIQUE, status TEXT NOT NULL DEFAULT 'draft', title TEXT DEFAULT '', intro TEXT DEFAULT '', items TEXT DEFAULT '[]', discount INTEGER DEFAULT 0, terms TEXT DEFAULT '', valid_until TEXT, one_time INTEGER DEFAULT 0, monthly INTEGER DEFAULT 0, views INTEGER DEFAULT 0, first_view TEXT, last_view TEXT, sent_at TEXT, signed_at TEXT, signer_name TEXT DEFAULT '', signer_ip TEXT DEFAULT '', signature TEXT DEFAULT '', owner_id TEXT, created_at TEXT NOT NULL, updated_at TEXT NOT NULL);
  CREATE INDEX IF NOT EXISTS ix_q_ws ON quotes(workspace_id, number);
  CREATE TABLE IF NOT EXISTS sessions_log (sk TEXT PRIMARY KEY, user_id TEXT NOT NULL, ip TEXT DEFAULT '', ua TEXT DEFAULT '', method TEXT DEFAULT '', created_at TEXT NOT NULL, last_seen TEXT NOT NULL, revoked INTEGER NOT NULL DEFAULT 0);
  CREATE TABLE IF NOT EXISTS audit (id INTEGER PRIMARY KEY AUTOINCREMENT, workspace_id TEXT, user_id TEXT, who TEXT DEFAULT '', at TEXT NOT NULL, ip TEXT DEFAULT '', ua TEXT DEFAULT '', kind TEXT NOT NULL, title TEXT NOT NULL, target TEXT DEFAULT '', detail TEXT DEFAULT '');
  CREATE INDEX IF NOT EXISTS ix_a_ws ON audit(workspace_id, at);
  CREATE TABLE IF NOT EXISTS chat (id INTEGER PRIMARY KEY AUTOINCREMENT, workspace_id TEXT NOT NULL, ch TEXT NOT NULL, user_id TEXT, who TEXT DEFAULT '', at TEXT NOT NULL, kind TEXT DEFAULT 'msg', text TEXT NOT NULL, cid TEXT DEFAULT '', edited INTEGER DEFAULT 0, edited_at TEXT, reacts TEXT DEFAULT '');
  CREATE TABLE IF NOT EXISTS chat_channels (id TEXT NOT NULL, workspace_id TEXT NOT NULL, name TEXT NOT NULL, created_by TEXT, created_at TEXT NOT NULL, PRIMARY KEY (workspace_id, id));
  CREATE INDEX IF NOT EXISTS ix_chat ON chat(workspace_id, ch, id);
  CREATE TABLE IF NOT EXISTS catalog (id TEXT PRIMARY KEY, workspace_id TEXT NOT NULL, type TEXT NOT NULL DEFAULT 'item', name TEXT NOT NULL, descr TEXT DEFAULT '', price INTEGER DEFAULT 0, kind TEXT DEFAULT 'once', items TEXT DEFAULT '[]', sort INTEGER DEFAULT 0, created_at TEXT NOT NULL);
  CREATE TABLE IF NOT EXISTS push_subs (id INTEGER PRIMARY KEY AUTOINCREMENT, workspace_id TEXT NOT NULL, user_id TEXT NOT NULL REFERENCES users(id) ON DELETE CASCADE, endpoint TEXT NOT NULL UNIQUE, ua TEXT DEFAULT '', last_id INTEGER NOT NULL DEFAULT 0, created_at TEXT NOT NULL);
  CREATE TABLE IF NOT EXISTS notices (id INTEGER PRIMARY KEY AUTOINCREMENT, workspace_id TEXT NOT NULL, title TEXT NOT NULL, body TEXT DEFAULT '', url TEXT DEFAULT './', tag TEXT DEFAULT '', created_at TEXT NOT NULL);
  SQL);
  foreach (["ALTER TABLE deals ADD COLUMN fu TEXT DEFAULT ''", "ALTER TABLE deals ADD COLUMN sent_date TEXT DEFAULT ''", "ALTER TABLE deals ADD COLUMN loss_note TEXT DEFAULT ''", "ALTER TABLE quotes ADD COLUMN q_state TEXT DEFAULT ''", "ALTER TABLE quotes ADD COLUMN q_reason TEXT DEFAULT ''", "ALTER TABLE workspaces ADD COLUMN auto TEXT DEFAULT ''", "ALTER TABLE deals ADD COLUMN link TEXT DEFAULT ''", "ALTER TABLE contacts ADD COLUMN website TEXT DEFAULT ''", "ALTER TABLE contacts ADD COLUMN notes TEXT DEFAULT ''", "ALTER TABLE contacts ADD COLUMN ref_cid TEXT DEFAULT ''", "ALTER TABLE contacts ADD COLUMN ref_name TEXT DEFAULT ''", "ALTER TABLE contacts ADD COLUMN ref_reward TEXT DEFAULT ''", "ALTER TABLE contacts ADD COLUMN ref_status TEXT DEFAULT ''", "ALTER TABLE deals ADD COLUMN status_note TEXT DEFAULT ''", "ALTER TABLE deals ADD COLUMN details TEXT DEFAULT ''", "ALTER TABLE deals ADD COLUMN one_time INTEGER DEFAULT 0", "ALTER TABLE deals ADD COLUMN monthly INTEGER DEFAULT 0", "ALTER TABLE quotes ADD COLUMN excluded TEXT DEFAULT ''", "ALTER TABLE quotes ADD COLUMN sign_hash TEXT DEFAULT ''", "ALTER TABLE quotes ADD COLUMN signer_ua TEXT DEFAULT ''", "ALTER TABLE workspaces ADD COLUMN quote_seq INTEGER DEFAULT 1000", "ALTER TABLE workspaces ADD COLUMN catalog_seeded INTEGER DEFAULT 0", "ALTER TABLE tasks ADD COLUMN gcal TEXT DEFAULT ''"] as $m) { try { $pdo->exec($m); } catch (Throwable $e) {} }
  return $pdo;
}

// Columns the client may write, per table.
const COLS = [
  'contacts' => ['biz', 'name', 'phone', 'email', 'city', 'industry', 'source', 'type', 'website', 'notes', 'ref_cid', 'ref_name', 'ref_reward', 'ref_status'],
  'deals' => ['contact_id', 'stage', 'service', 'value', 'next_step', 'next_date', 'loss_reason', 'link', 'details', 'one_time', 'monthly', 'status_note', 'fu', 'sent_date', 'loss_note'],
  'tasks' => ['contact_id', 'title', 'note', 'due_date', 'due_time', 'done', 'gcal'],
  'events' => ['contact_id', 'text', 'kind'],
];

function session(): void {
  // Keep sessions for 30 days in our own folder, so the server's default 24-minute cleanup doesn't log users out.
  $dir = DB_DIR . '/sessions';
  if (!is_dir($dir)) mkdir($dir, 0700, true);
  ini_set('session.save_path', $dir);
  ini_set('session.gc_maxlifetime', (string)(60 * 60 * 24 * 30));
  session_name('mulacrm');
  session_set_cookie_params(['lifetime' => 60 * 60 * 24 * 30, 'path' => '/', 'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off', 'httponly' => true, 'samesite' => 'Strict']);
  session_start();
}
function me(): array {
  if (empty($_SESSION['uid'])) out(['error' => 'auth'], 401);
  $m = db()->prepare('SELECT m.workspace_id, m.role, u.name, u.email FROM members m JOIN users u ON u.id=m.user_id WHERE m.user_id=? LIMIT 1');
  $m->execute([$_SESSION['uid']]);
  $r = $m->fetch();
  if (!$r) out(['error' => 'auth'], 401);
  $pdo = db();
  if (empty($_SESSION['sk'])) { // a browser that signed in before this feature: give it a row now
    $sk = bin2hex(random_bytes(16)); $_SESSION['sk'] = $sk;
    $pdo->prepare('INSERT INTO sessions_log(sk,user_id,ip,ua,method,created_at,last_seen) VALUES(?,?,?,?,?,?,?)')->execute([$sk, $_SESSION['uid'], ip(), ua(), 'קודם', now(), now()]);
  } else {
    $q = $pdo->prepare('SELECT revoked, last_seen FROM sessions_log WHERE sk=?'); $q->execute([$_SESSION['sk']]); $s = $q->fetch();
    if (!$s || (int)$s['revoked'] === 1) { $_SESSION = []; session_destroy(); out(['error' => 'auth', 'kicked' => true], 401); }
    if (strtotime($s['last_seen']) < time() - 60) $pdo->prepare('UPDATE sessions_log SET last_seen=?, ip=? WHERE sk=?')->execute([now(), ip(), $_SESSION['sk']]);
  }
  return $r + ['uid' => $_SESSION['uid'], 'sk' => $_SESSION['sk']];
}
function csrf(): void { if (($_SERVER['HTTP_X_MULA'] ?? '') !== '1') out(['error' => 'csrf'], 403); }

// ---------- who is signed in, and a log of what happened (kept for a year) ----------
const AUDIT_DAYS = 365;
function ip(): string { return substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 64); }
function ua(): string { return substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 300); }
function audit(?string $ws, ?string $uid, string $who, string $kind, string $title, string $target = '', string $detail = ''): void {
  try {
    db()->prepare('INSERT INTO audit(workspace_id,user_id,who,at,ip,ua,kind,title,target,detail) VALUES(?,?,?,?,?,?,?,?,?,?)')
      ->execute([$ws, $uid, $who, now(), ip(), ua(), $kind, mb_substr($title, 0, 200), mb_substr($target, 0, 200), mb_substr($detail, 0, 2000)]);
  } catch (Throwable $e) { error_log('mulacrm audit: ' . $e->getMessage()); }
}
function user_row(string $uid): array {
  $q = db()->prepare('SELECT u.name, u.email, m.workspace_id FROM users u LEFT JOIN members m ON m.user_id=u.id WHERE u.id=? LIMIT 1'); $q->execute([$uid]);
  return $q->fetch() ?: ['name' => '', 'email' => '', 'workspace_id' => null];
}
function who_of(array $u): string { return trim((string)($u['name'] ?? '')) ?: (string)($u['email'] ?? ''); }
// Called right after a successful sign-in: gives this browser its own row, so it can be listed and disconnected.
function start_session(string $uid, string $method): void {
  session_regenerate_id(true); $_SESSION['uid'] = $uid;
  $sk = bin2hex(random_bytes(16)); $_SESSION['sk'] = $sk;
  db()->prepare('INSERT INTO sessions_log(sk,user_id,ip,ua,method,created_at,last_seen) VALUES(?,?,?,?,?,?,?)')->execute([$sk, $uid, ip(), ua(), $method, now(), now()]);
  $u = user_row($uid);
  audit($u['workspace_id'], $uid, who_of($u), 'login', 'נכנס למערכת', '', $method);
  if (random_int(1, 20) === 1) {
    db()->prepare('DELETE FROM audit WHERE at < ?')->execute([gmdate('Y-m-d\TH:i:s\Z', time() - AUDIT_DAYS * 86400)]);
    db()->prepare('DELETE FROM sessions_log WHERE last_seen < ?')->execute([gmdate('Y-m-d\TH:i:s\Z', time() - 40 * 86400)]);
  }
}

// ---------- notifications to the owner's own devices (web push) ----------
// The push itself carries no data. The device wakes up and asks this server what is new, with its own sign-in.
const PUSH_HOSTS = '/^(fcm\.googleapis\.com|([\w-]+\.)*push\.services\.mozilla\.com|([\w-]+\.)*notify\.windows\.com|web\.push\.apple\.com)$/';
function b64u(string $x): string { return rtrim(strtr(base64_encode($x), '+/', '-_'), '='); }
function push_ok(string $u): bool { $p = parse_url($u); return strlen($u) < 1200 && ($p['scheme'] ?? '') === 'https' && !isset($p['port']) && !isset($p['user']) && preg_match(PUSH_HOSTS, (string)($p['host'] ?? '')) === 1; }
function vapid(): array {
  $f = DB_DIR . '/push.json'; $k = is_file($f) ? json_decode((string)file_get_contents($f), true) : null;
  if (!is_array($k) || empty($k['pem'])) {
    $r = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']); openssl_pkey_export($r, $pem); $d = openssl_pkey_get_details($r)['ec'];
    $k = ['pem' => $pem, 'pub' => b64u("\x04" . str_pad($d['x'], 32, "\0", STR_PAD_LEFT) . str_pad($d['y'], 32, "\0", STR_PAD_LEFT))];
    file_put_contents($f, json_encode($k), LOCK_EX); @chmod($f, 0600);
  }
  return $k;
}
function vapid_jwt(string $endpoint): string {
  $p = parse_url($endpoint);
  $h = b64u('{"typ":"JWT","alg":"ES256"}') . '.' . b64u(json_encode(['aud' => 'https://' . $p['host'], 'exp' => time() + 43200, 'sub' => 'mailto:moshe@muladigital.co.il'], JSON_UNESCAPED_SLASHES));
  openssl_sign($h, $der, vapid()['pem'], OPENSSL_ALGO_SHA256);
  $o = 3; $l = ord($der[$o]); $a = substr($der, $o + 1, $l); $o += $l + 2; $b = substr($der, $o + 1, ord($der[$o])); // DER signature to raw r|s
  $fx = fn($x) => str_pad(ltrim($x, "\0"), 32, "\0", STR_PAD_LEFT);
  return $h . '.' . b64u($fx($a) . $fx($b));
}
function push_ping(array $subs): int {
  $ok = 0;
  foreach ($subs as $x) {
    if (!push_ok($x['endpoint'])) continue;
    $ch = curl_init($x['endpoint']);
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => '', CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 4, CURLOPT_TIMEOUT => 7,
      CURLOPT_HTTPHEADER => ['TTL: 86400', 'Urgency: high', 'Content-Length: 0', 'Authorization: vapid t=' . vapid_jwt($x['endpoint']) . ', k=' . vapid()['pub']]]);
    curl_exec($ch); $c = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    if ($c >= 200 && $c < 300) $ok++;
    elseif ($c === 404 || $c === 410) db()->prepare('DELETE FROM push_subs WHERE id=?')->execute([$x['id']]); // the device is gone
    else error_log('mulacrm push: ' . $c);
  }
  return $ok;
}
// Saves the notice, and wakes the devices after the reply has already gone out, so nobody waits for it.
function notice(string $ws, string $title, string $body, string $url = './', string $tag = ''): void {
  try {
    db()->prepare('INSERT INTO notices(workspace_id,title,body,url,tag,created_at) VALUES(?,?,?,?,?,?)')->execute([$ws, mb_substr($title, 0, 120), mb_substr($body, 0, 300), $url, $tag ?: 'n' . bin2hex(random_bytes(4)), now()]);
    db()->prepare('DELETE FROM notices WHERE created_at < ?')->execute([gmdate('Y-m-d\TH:i:s\Z', time() - 30 * 86400)]);
    register_shutdown_function(function () use ($ws) {
      if (function_exists('fastcgi_finish_request')) fastcgi_finish_request(); elseif (function_exists('litespeed_finish_request')) litespeed_finish_request();
      try { $q = db()->prepare('SELECT id, endpoint FROM push_subs WHERE workspace_id=?'); $q->execute([$ws]); push_ping($q->fetchAll()); } catch (Throwable $e) { error_log('mulacrm push: ' . $e->getMessage()); }
    });
  } catch (Throwable $e) { error_log('mulacrm notice: ' . $e->getMessage()); }
}
function auto_of(string $ws): array { $q = db()->prepare('SELECT auto FROM workspaces WHERE id=?'); $q->execute([$ws]); return (json_decode((string)$q->fetchColumn(), true) ?: []) + ['on' => 1, 'd1' => 3, 'd2' => 7]; }
// Quotes that are due for a reminder today. The same rule as fuInfo() on the screen.
function fu_due(string $ws): array {
  $a = auto_of($ws); if (!$a['on']) return []; $today = date('Y-m-d'); $res = [];
  $q = db()->prepare("SELECT d.*, c.biz FROM deals d JOIN contacts c ON c.id=d.contact_id WHERE d.workspace_id=? AND d.stage=3 ORDER BY d.one_time+d.monthly*12 DESC"); $q->execute([$ws]);
  foreach ($q->fetchAll() as $d) {
    if (!$d['sent_date']) continue; // no known date, no reminder
    $sent = strtotime($d['sent_date']);
    $f = json_decode((string)$d['fu'], true) ?: []; $at = (int)(($f['at'] ?? 0) / 1000); if ($at && $sent > $at) { $f = []; $at = 0; }
    if (!empty($f['stop'])) continue;
    $due = date('Y-m-d', !empty($f['n']) ? strtotime('+' . (int)$a['d2'] . ' days', $at) : strtotime('+' . (int)$a['d1'] . ' days', $sent));
    if ($d['next_date'] && $d['next_date'] > $due && $d['next_date'] > $today) $due = $d['next_date'];
    if ($due <= $today) $res[] = $d;
  }
  return $res;
}
function morning(string $ws): void {
  if (in_array((int)date('w'), [5, 6], true)) return; // Friday and Saturday are quiet
  $tag = 'morning-' . date('Y-m-d'); $q = db()->prepare('SELECT 1 FROM notices WHERE workspace_id=? AND tag=?'); $q->execute([$ws, $tag]); if ($q->fetchColumn()) return;
  $n = fn(string $sql, array $p) => (function () use ($sql, $p) { $q = db()->prepare($sql); $q->execute($p); return (int)$q->fetchColumn(); })();
  $fu = fu_due($ws); $leads = $n('SELECT COUNT(*) FROM deals WHERE workspace_id=? AND stage=0', [$ws]); $tasks = $n('SELECT COUNT(*) FROM tasks WHERE workspace_id=? AND done=0 AND due_date<=?', [$ws, date('Y-m-d')]);
  $p = [];
  if ($fu) { $names = array_map(fn($d) => $d['biz'], array_slice($fu, 0, 2)); $c = count($fu); $p[] = ($c === 1 ? 'הצעה אחת מחכה' : "$c הצעות מחכות") . ' לתזכורת: ' . implode(', ', $names) . ($c > 2 ? ' ועוד ' . ($c - 2) : ''); }
  if ($leads) $p[] = $leads === 1 ? 'ליד אחד עוד לא קיבל טיפול' : "$leads לידים עוד לא קיבלו טיפול";
  if ($tasks) $p[] = $tasks === 1 ? 'משימה אחת להיום' : "$tasks משימות להיום";
  if ((int)date('w') === 0) { // Sunday: what happened last week, and the main reason deals were lost
    $q = db()->prepare("SELECT e.text, d.loss_reason FROM events e JOIN deals d ON d.contact_id=e.contact_id AND d.stage=5 WHERE e.workspace_id=? AND e.created_at>? AND e.text LIKE '%לשלב \"לא רלוונטי\"%' AND COALESCE(d.loss_reason,'')<>'ספאם' GROUP BY d.id"); $q->execute([$ws, gmdate('Y-m-d\TH:i:s\Z', time() - 7 * 86400)]); $l = $q->fetchAll();
    if (count($l) > 1) { $c = array_count_values(array_filter(array_column($l, 'loss_reason'))); arsort($c); $p[] = count($l) . ' עסקאות לא נסגרו השבוע' . ($c ? ', בעיקר: ' . array_key_first($c) : ''); }
  }
  if ($p) notice($ws, 'בוקר טוב, זה מה שמחכה לך', implode("\n", $p), './#tasks', $tag);
}
// A daily copy of the whole database, kept for 14 days, next to the live one and outside the web root.
function backup_db(): bool {
  $dir = DB_DIR . '/backups'; if (!is_dir($dir)) mkdir($dir, 0700, true); $f = $dir . '/crm-' . date('Y-m-d') . '.sqlite'; if (is_file($f)) return true;
  $t = $f . '.tmp'; @unlink($t); db()->exec('VACUUM INTO ' . db()->quote($t));
  $c = new PDO('sqlite:' . $t); $ok = $c->query('PRAGMA integrity_check')->fetchColumn() === 'ok'; $c = null; if (!$ok) { @unlink($t); error_log('mulacrm backup: integrity'); return false; }
  @chmod($t, 0600); rename($t, $f); $all = glob($dir . '/crm-*.sqlite') ?: []; sort($all); foreach (array_slice($all, 0, -14) as $o) @unlink($o); return true;
}
if (defined('MULA_CRON')) return;

$action = $_GET['a'] ?? '';

// ---------- public lead intake (site forms, Make) ----------
if ($action === 'intake') {
  $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
  if (in_array($origin, ALLOWED_ORIGINS, true)) { header("Access-Control-Allow-Origin: $origin"); header('Vary: Origin'); }
  if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { header('Access-Control-Allow-Methods: POST'); header('Access-Control-Allow-Headers: content-type'); out(['ok' => true]); }
  if ($_SERVER['REQUEST_METHOD'] !== 'POST') out(['error' => 'method'], 405);
  // Make and other servers send the secret key. The site's own forms run in the visitor's browser, where any key
  // would be public anyway, so they are accepted by origin and land in the main workspace.
  if (($_GET['key'] ?? '') === '' && in_array($origin, ALLOWED_ORIGINS, true)) {
    $wsid = db()->query('SELECT id FROM workspaces ORDER BY created_at LIMIT 1')->fetchColumn();
    // The public form is open to anyone, so one address may not flood the board (and the phone) with leads.
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
      db()->prepare('DELETE FROM login_attempts WHERE at < ?')->execute([time() - 900]);
      $n = db()->prepare('SELECT COUNT(*) FROM login_attempts WHERE ip=?'); $n->execute(['i:' . ip()]); if ((int)$n->fetchColumn() >= 8) out(['error' => 'too_many'], 429);
      db()->prepare('INSERT INTO login_attempts(ip,at) VALUES(?,?)')->execute(['i:' . ip(), time()]);
    }
  } else {
    $ws = db()->prepare('SELECT id FROM workspaces WHERE intake_key=?');
    $ws->execute([$_GET['key'] ?? '']);
    $wsid = $ws->fetchColumn();
  }
  if (!$wsid) out(['error' => 'key'], 401);
  $b = str_contains($_SERVER['CONTENT_TYPE'] ?? '', 'json') ? body() : $_POST;
  $s = fn($k, $n = 200) => mb_substr(trim((string)($b[$k] ?? '')), 0, $n);
  if ($s('_honey') !== '') out(['ok' => true]);
  $phone = $s('phone', 30); $digits = preg_replace('/\D/', '', $phone);
  $source = $s('source', 40) ?: 'טופס באתר'; $service = $s('service', 80);
  $pdo = db(); $pdo->beginTransaction();
  $cid = null;
  if (strlen($digits) >= 9) { $q = $pdo->prepare('SELECT id FROM contacts WHERE workspace_id=? AND phone_digits=? LIMIT 1'); $q->execute([$wsid, $digits]); $cid = $q->fetchColumn() ?: null; }
  $isNew = !$cid;
  if ($isNew) {
    $cid = uuid();
    $pdo->prepare('INSERT INTO contacts(id,workspace_id,biz,name,phone,phone_digits,email,city,source,created_at) VALUES(?,?,?,?,?,?,?,?,?,?)')
      ->execute([$cid, $wsid, $s('biz') ?: ($s('name') ?: 'ליד ללא שם'), $s('name'), $phone, $digits, $s('email'), $s('city', 60), $source, now()]);
  }
  $msg = $s('message', 2000); $page = $s('page', 500);
  $det = trim(($msg !== '' ? "מה כתב בפנייה:\n" . $msg . "\n\n" : '') . ($service !== '' ? 'השירות שביקש: ' . $service . "\n" : '') . 'נכנס מ: ' . $source . ($page !== '' ? "\nמהעמוד: " . $page : '') . "\nתאריך: " . date('j.n.Y H:i'));
  $pdo->prepare('INSERT INTO deals(id,workspace_id,contact_id,stage,service,value,next_step,next_date,details,created_at) VALUES(?,?,?,0,?,?,?,?,?,?)')
    ->execute([uuid(), $wsid, $cid, $service, (int)preg_replace('/\D/', '', $s('value')), 'להתקשר ולהציג את עצמי', date('Y-m-d'), $det, now()]);
  if ($msg !== '') $pdo->prepare("UPDATE contacts SET notes=CASE WHEN COALESCE(notes,'')='' THEN ? ELSE notes || char(10) || char(10) || ? END WHERE id=?")->execute([$msg, date('j.n.Y') . ': ' . $msg, $cid]);
  $pdo->prepare('INSERT INTO events(id,workspace_id,contact_id,kind,text,data,created_at) VALUES(?,?,?,?,?,?,?)')
    ->execute([uuid(), $wsid, $cid, 'lead_in', 'ליד נכנס מ' . $source . ($service ? ': ' . $service : '') . ($isNew ? '' : ' (לקוח קיים)'), json_encode(['page' => $s('page', 500), 'message' => $s('message', 2000)], JSON_UNESCAPED_UNICODE), now()]);
  $pdo->commit();
  audit($wsid, null, 'מערכת', 'add', 'ליד חדש נכנס מ' . $source, $s('biz') ?: $s('name'), $phone);
  notice($wsid, 'ליד חדש: ' . ($s('biz') ?: ($s('name') ?: 'ללא שם')), trim(implode(' · ', array_filter([$service, $source, $phone]))) . ($msg !== '' ? "\n" . mb_substr($msg, 0, 120) : ''), './#' . $cid, 'lead-' . $cid);
  out(['ok' => true, 'new' => $isNew]);
}

session();

// ---------- quotes: the client-facing page (no login). The token in the link is the only key. ----------
const VAT = 18;
function q_by_token(string $t): ?array {
  if (!preg_match('/^[a-f0-9]{24}$/', $t)) return null;
  $q = db()->prepare('SELECT * FROM quotes WHERE token=?'); $q->execute([$t]); return $q->fetch() ?: null;
}
function q_public(array $q): array {
  $c = db()->prepare('SELECT biz, name FROM contacts WHERE id=?'); $c->execute([$q['contact_id'] ?? '']); $c = $c->fetch() ?: ['biz' => '', 'name' => ''];
  return ['number' => (int)$q['number'], 'status' => $q['status'], 'title' => $q['title'], 'intro' => $q['intro'], 'items' => json_decode($q['items'], true) ?: [],
    'discount' => (int)$q['discount'], 'terms' => $q['terms'], 'excluded' => (string)($q['excluded'] ?? ''), 'valid_until' => $q['valid_until'], 'one_time' => (int)$q['one_time'], 'monthly' => (int)$q['monthly'],
    'vat' => VAT, 'date' => substr((string)($q['sent_at'] ?: $q['created_at']), 0, 10), 'signed_at' => $q['signed_at'], 'signer_name' => $q['signer_name'], 'biz' => $c['biz'], 'name' => $c['name']];
}
function q_event(array $q, string $kind, string $text): void {
  db()->prepare('INSERT INTO events(id,workspace_id,contact_id,kind,text,data,created_at) VALUES(?,?,?,?,?,?,?)')
    ->execute([uuid(), $q['workspace_id'], $q['contact_id'], $kind, $text, json_encode(['quote' => $q['id']]), now()]);
}
function notify_owner(string $subject, string $line, string $url): void {
  // A short notification to the owner's own inbox only. Never to clients.
  $to = cfg()['owner_emails'] ?? []; if (!$to) return;
  $h = '<div dir="rtl" style="font-family:Arial,sans-serif;background:#F4F2F7;padding:24px"><div style="max-width:520px;margin:auto;background:#fff;border-radius:16px;overflow:hidden">'
    . '<div style="background:linear-gradient(120deg,#5A1FA8,#C72C7C,#F2522A);color:#fff;padding:18px 22px;font-weight:bold;letter-spacing:1px">MULA DIGITAL</div>'
    . '<div style="padding:22px;font-size:16px;line-height:1.7;color:#16121F">' . htmlspecialchars($line) . '<br><br><a href="' . htmlspecialchars($url) . '" style="color:#7A2BD4;font-weight:bold">לפתוח את המערכת</a></div>'
    . '<div style="padding:14px 22px;background:#F8F6FB;font-size:13px;color:#8F8AA0">muladigital.co.il · 050-8249824</div></div></div>';
  // Envelope sender = the From address, so SPF (which lists this server) passes and aligns. Gmail is strict about this.
  $hdr = "MIME-Version: 1.0\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\nFrom: =?UTF-8?B?" . base64_encode('מולה דיגיטל') . "?= <crm@muladigital.co.il>\r\nReply-To: moshe@muladigital.co.il\r\nDate: " . date('r') . "\r\nMessage-ID: <" . bin2hex(random_bytes(8)) . "@muladigital.co.il>\r\nX-Mailer: Mula CRM";
  foreach ($to as $rcpt) @mail($rcpt, '=?UTF-8?B?' . base64_encode($subject) . '?=', chunk_split(base64_encode($h)), $hdr, '-f crm@muladigital.co.il');
}
function base_url(): string { return 'https://' . preg_replace('/[^a-z0-9.:-]/i', '', $_SERVER['HTTP_HOST'] ?? 'crm.muladigital.co.il'); }

if ($action === 'q_get') {
  $q = q_by_token((string)($_GET['t'] ?? ''));
  $logged = !empty($_SESSION['uid']);
  if (!$q || ($q['status'] === 'draft' && !$logged) || $q['status'] === 'imported' || (($q['q_state'] ?? '') === 'cancelled' && !$logged)) out(['error' => 'not_found'], 404);
  if (!$logged && $q['status'] !== 'draft') {
    $first = !$q['first_view'];
    db()->prepare("UPDATE quotes SET views=views+1, first_view=COALESCE(first_view,?), last_view=?, status=CASE WHEN status='sent' THEN 'viewed' ELSE status END WHERE id=?")->execute([now(), now(), $q['id']]);
    if ($first) {
      q_event($q, 'quote_view', 'פתח את הצעת המחיר #' . $q['number'] . ' בפעם הראשונה');
      notice($q['workspace_id'], 'ההצעה נפתחה', q_public($q)['biz'] . ' פתח עכשיו את הצעה #' . $q['number'] . '. זה זמן טוב להתקשר.', './#' . $q['contact_id'], 'view-' . $q['id']);
      $c = q_public($q); notify_owner('הצעה #' . $q['number'] . ' נפתחה', $c['biz'] . ' פתח עכשיו את הצעת המחיר #' . $q['number'] . '. זה זמן טוב להרים טלפון.', base_url() . '/hatzaot.html');
    }
  }
  out(q_public($q) + ['preview' => $logged]);
}
if ($action === 'q_sign') {
  csrf();
  $pdo = db(); $ip = $_SERVER['REMOTE_ADDR'] ?? '';
  $pdo->prepare('DELETE FROM login_attempts WHERE at < ?')->execute([time() - 900]);
  $n = $pdo->prepare('SELECT COUNT(*) FROM login_attempts WHERE ip=?'); $n->execute(['q:' . $ip]);
  if ((int)$n->fetchColumn() >= 10) out(['error' => 'locked'], 429);
  $pdo->prepare('INSERT INTO login_attempts(ip,at) VALUES(?,?)')->execute(['q:' . $ip, time()]);
  $b = body(); $q = q_by_token((string)($b['t'] ?? ''));
  if (!$q || in_array($q['status'], ['draft', 'imported'], true) || ($q['q_state'] ?? '') === 'cancelled') out(['error' => 'not_found'], 404);
  if ($q['status'] === 'signed') out(['error' => 'signed'], 409);
  if ($q['valid_until'] && $q['valid_until'] < date('Y-m-d')) out(['error' => 'expired'], 410);
  $name = trim(mb_substr((string)($b['name'] ?? ''), 0, 80)); $sig = (string)($b['signature'] ?? '');
  if (mb_strlen($name) < 2 || empty($b['agree'])) out(['error' => 'bad'], 400);
  if (!str_starts_with($sig, 'data:image/png;base64,') || strlen($sig) > 400000 || !base64_decode(substr($sig, 22), true)) out(['error' => 'sig'], 400);
  // A fingerprint of exactly what was signed, so the signed version can always be proven later.
  $hash = hash('sha256', json_encode([$q['number'], $q['title'], $q['intro'], $q['items'], $q['discount'], $q['terms'], $q['excluded'] ?? '', $q['one_time'], $q['monthly'], $q['valid_until']], JSON_UNESCAPED_UNICODE));
  $pdo->beginTransaction();
  $u = $pdo->prepare("UPDATE quotes SET status='signed', signed_at=?, signer_name=?, signer_ip=?, signer_ua=?, signature=?, sign_hash=?, updated_at=? WHERE id=? AND status<>'signed'");
  $u->execute([now(), $name, $ip, mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 300), $sig, $hash, now(), $q['id']]);
  if ($u->rowCount() === 0) { $pdo->rollBack(); out(['error' => 'signed'], 409); }
  if ($q['deal_id']) $pdo->prepare("UPDATE deals SET stage=4, one_time=?, monthly=?, next_step='להפיק דרישת תשלום בסאמיט', next_date=? WHERE id=? AND workspace_id=?")->execute([$q['one_time'], $q['monthly'], date('Y-m-d'), $q['deal_id'], $q['workspace_id']]);
  if ($q['contact_id']) $pdo->prepare("UPDATE contacts SET type='לקוח פעיל' WHERE id=?")->execute([$q['contact_id']]);
  $pdo->prepare('INSERT INTO tasks(id,workspace_id,contact_id,title,note,due_date,created_at,owner_id) VALUES(?,?,?,?,?,?,?,?)')
    ->execute([uuid(), $q['workspace_id'], $q['contact_id'], 'להפיק דרישת תשלום להצעה #' . $q['number'], 'הלקוח חתם על ההצעה. להפיק דרישת תשלום בסאמיט ולשלוח לו.', date('Y-m-d'), now(), $q['owner_id']]);
  $pdo->prepare("UPDATE tasks SET done=1 WHERE workspace_id=? AND contact_id IS ? AND title=? AND done=0")->execute([$q['workspace_id'], $q['contact_id'], 'פולואפ על הצעה #' . $q['number']]);
  q_event($q, 'quote_signed', 'חתם על הצעת המחיר #' . $q['number'] . ' (' . $name . ')');
  $pdo->commit();
  notice($q['workspace_id'], 'הצעה נחתמה', q_public($q)['biz'] . ' חתם על הצעה #' . $q['number'], './#' . $q['contact_id'], 'sign-' . $q['id']);
  $c = q_public($q); notify_owner('נחתמה הצעה #' . $q['number'], $c['biz'] . ' חתם עכשיו על הצעת המחיר #' . $q['number'] . ' (' . $name . '). העסקה עברה לנסגר, ונוספה לך משימה להפיק דרישת תשלום.', base_url() . '/hatzaot.html');
  audit($q['workspace_id'] ?? null, null, 'הלקוח: ' . mb_substr((string)($b['name'] ?? ''), 0, 80), 'quote', 'הלקוח חתם על הצעה #' . ($q['number'] ?? ''), '', 'מהכתובת ' . ip());
  out(['ok' => true]);
}

// ---------- first-time setup: the first person to set up becomes the owner ----------
if ($action === 'status') {
  $n = (int)db()->query('SELECT COUNT(*) FROM users')->fetchColumn();
  out(['setup' => $n === 0, 'logged' => !empty($_SESSION['uid']), 'google' => google_id() ?: null]);
}
if ($action === 'setup') {
  csrf();
  $pdo = db();
  if ((int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn() > 0) out(['error' => 'done'], 409);
  $b = body(); $email = trim((string)($b['email'] ?? '')); $pass = (string)($b['password'] ?? '');
  // Once Google sign-in is configured, only the listed owner emails may create the first user.
  if (google_id() && !in_array(strtolower($email), array_map('strtolower', cfg()['owner_emails'] ?? []), true)) out(['error' => 'not_allowed'], 403);
  if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($pass) < 10) out(['error' => 'weak'], 400);
  $uid = uuid(); $ws = uuid();
  $pdo->beginTransaction();
  $pdo->prepare('INSERT INTO users(id,email,name,pass,created_at) VALUES(?,?,?,?,?)')->execute([$uid, $email, trim((string)($b['name'] ?? '')), password_hash($pass, PASSWORD_DEFAULT), now()]);
  $pdo->prepare('INSERT INTO workspaces(id,name,intake_key,created_at) VALUES(?,?,?,?)')->execute([$ws, 'מולה דיגיטל', bin2hex(random_bytes(18)), now()]);
  $pdo->prepare("INSERT INTO members(workspace_id,user_id,role) VALUES(?,?,'owner')")->execute([$ws, $uid]);
  $pdo->commit();
  start_session($uid, 'הקמה');
  out(['ok' => true]);
}
if ($action === 'login') {
  csrf();
  $pdo = db(); $ip = $_SERVER['REMOTE_ADDR'] ?? '';
  $pdo->prepare('DELETE FROM login_attempts WHERE at < ?')->execute([time() - 900]);
  $c = $pdo->prepare('SELECT COUNT(*) FROM login_attempts WHERE ip=?'); $c->execute([$ip]);
  if ((int)$c->fetchColumn() >= 8) out(['error' => 'locked'], 429);
  $b = body();
  $q = $pdo->prepare('SELECT id, pass FROM users WHERE email=?'); $q->execute([trim((string)($b['email'] ?? ''))]);
  $u = $q->fetch();
  if (!$u || !password_verify((string)($b['password'] ?? ''), $u['pass'])) {
    $pdo->prepare('INSERT INTO login_attempts(ip,at) VALUES(?,?)')->execute([$ip, time()]);
    $ws0 = $pdo->query('SELECT id FROM workspaces LIMIT 1')->fetchColumn() ?: null;
    audit($ws0, $u['id'] ?? null, mb_substr(trim((string)($b['email'] ?? '')), 0, 120), 'fail', 'ניסיון כניסה שנכשל', '', 'סיסמה שגויה');
    out(['error' => 'bad'], 401);
  }
  start_session($u['id'], 'סיסמה');
  out(['ok' => true]);
}
// ---------- sign in with Google: only listed owner emails, or emails that already have a user ----------
if ($action === 'google') {
  csrf();
  $cid = google_id(); if (!$cid) out(['error' => 'off'], 400);
  $tok = (string)(body()['credential'] ?? '');
  if ($tok === '' || strlen($tok) > 4096) out(['error' => 'bad'], 400);
  $ch = curl_init('https://oauth2.googleapis.com/tokeninfo?id_token=' . urlencode($tok));
  curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8]);
  $raw = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
  $t = $code === 200 ? json_decode((string)$raw, true) : null;
  if (!is_array($t) || ($t['aud'] ?? '') !== $cid || !in_array($t['iss'] ?? '', ['accounts.google.com', 'https://accounts.google.com'], true)
      || ($t['email_verified'] ?? '') !== 'true' || (int)($t['exp'] ?? 0) < time()) out(['error' => 'bad'], 401);
  $email = strtolower((string)$t['email']);
  $owners = array_map('strtolower', cfg()['owner_emails'] ?? []);
  $pdo = db();
  $q = $pdo->prepare('SELECT id FROM users WHERE email=?'); $q->execute([$email]); $uid = $q->fetchColumn();
  if (!$uid) {
    if (!in_array($email, $owners, true)) { audit($pdo->query('SELECT id FROM workspaces LIMIT 1')->fetchColumn() ?: null, null, $email, 'fail', 'ניסיון כניסה שנחסם', '', 'כתובת גוגל שאין לה הרשאה'); out(['error' => 'not_allowed'], 403); }
    $uid = uuid();
    $pdo->beginTransaction();
    $pdo->prepare('INSERT INTO users(id,email,name,pass,created_at) VALUES(?,?,?,?,?)')->execute([$uid, $email, (string)($t['name'] ?? ''), password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT), now()]);
    $ws = $pdo->query('SELECT id FROM workspaces LIMIT 1')->fetchColumn();
    if (!$ws) { $ws = uuid(); $pdo->prepare('INSERT INTO workspaces(id,name,intake_key,created_at) VALUES(?,?,?,?)')->execute([$ws, 'מולה דיגיטל', bin2hex(random_bytes(18)), now()]); }
    $pdo->prepare("INSERT INTO members(workspace_id,user_id,role) VALUES(?,?,'owner')")->execute([$ws, $uid]);
    $pdo->commit();
  }
  start_session($uid, 'גוגל');
  out(['ok' => true]);
}
if ($action === 'logout') {
  csrf();
  if (!empty($_SESSION['uid'])) { $u = user_row($_SESSION['uid']); audit($u['workspace_id'], $_SESSION['uid'], who_of($u), 'login', 'יצא מהמערכת'); }
  if (!empty($_SESSION['sk'])) db()->prepare('UPDATE sessions_log SET revoked=1 WHERE sk=?')->execute([$_SESSION['sk']]);
  $_SESSION = []; session_destroy(); out(['ok' => true]);
}

// ---------- signed-in actions ----------
$me = me(); session_write_close();
$WHO = trim((string)$me['name']) ?: (string)$me['email']; $OWNER = ($me['role'] ?? '') === 'owner';
function log_me(string $kind, string $title, string $target = '', string $detail = ''): void { global $me, $WHO; audit($me['workspace_id'], $me['uid'], $WHO, $kind, $title, $target, $detail); }

// Turns one saved row into a readable log line: what was added, changed (old → new) or deleted.
function audit_change(string $t, ?array $old, ?array $new, string $id): void {
  static $L = ['contacts' => ['biz' => 'שם העסק', 'name' => 'איש קשר', 'phone' => 'טלפון', 'email' => 'מייל', 'city' => 'עיר', 'industry' => 'תחום', 'source' => 'מקור', 'type' => 'סוג', 'website' => 'אתר', 'notes' => 'מה ביקש', 'ref_cid' => 'ממליץ', 'ref_name' => 'ממליץ', 'ref_reward' => 'תגמול', 'ref_status' => 'סטטוס תגמול'],
    'deals' => ['value' => 'שווי', 'stage' => 'שלב', 'service' => 'שירות', 'one_time' => 'חד־פעמי', 'monthly' => 'ריטיינר', 'next_step' => 'הצעד הבא', 'next_date' => 'תאריך הצעד הבא', 'status_note' => 'המצב', 'link' => 'קישור להצעה', 'details' => 'פירוט ההצעה', 'loss_reason' => 'סיבת אי־סגירה', 'loss_note' => 'פירוט הסיבה', 'sent_date' => 'תאריך שליחת ההצעה', 'created_at' => 'תאריך הגעת הליד', 'amount' => 'סכום'],
    'tasks' => ['title' => 'משימה', 'note' => 'פרטים', 'due_date' => 'תאריך', 'due_time' => 'שעה', 'done' => 'בוצעה', 'contact_id' => 'איש קשר']];
  static $ST = ['ליד חדש', 'נוצר קשר', 'פגישה או אבחון', 'הצעה נשלחה', 'נסגר', 'לא רלוונטי'];
  $pdo = db();
  $biz = function ($cid) use ($pdo) { if (!$cid) return ''; $q = $pdo->prepare('SELECT biz FROM contacts WHERE id=?'); $q->execute([$cid]); return (string)$q->fetchColumn(); };
  $r = $new ?? $old; $merged = ($old ?? []) + [];
  if ($new) foreach ($new as $k => $v) $merged[$k] = $v;
  $target = $t === 'contacts' ? (string)($merged['biz'] ?? '') : ($t === 'tasks' ? (string)($merged['title'] ?? '') . (($b = $biz($merged['contact_id'] ?? '')) ? ' · ' . $b : '') : $biz($merged['contact_id'] ?? ''));
  $noun = ['contacts' => 'איש קשר', 'deals' => 'עסקה', 'tasks' => 'משימה', 'events' => 'רישום בציר הזמן'][$t] ?? $t;
  if (!$old) { log_me('add', 'הוסיף ' . $noun, $target, $t === 'events' ? mb_substr((string)($new['text'] ?? ''), 0, 300) : ''); return; }
  if (!$new) { log_me('delete', 'מחק ' . $noun, $target, $t === 'events' ? mb_substr((string)($old['text'] ?? ''), 0, 300) : ''); return; }
  if ($t === 'events') return;
  $ch = [];
  foreach ($new as $k => $v) {
    if ($k === 'phone_digits' || $k === 'fu' || !array_key_exists($k, $old)) continue;
    $a = (string)($old[$k] ?? ''); $b = (string)($v ?? '');
    if ($k === 'done') { $a = $a ? 'כן' : 'לא'; $b = $b ? 'כן' : 'לא'; }
    if ($a === $b) continue;
    if ($k === 'stage') { $a = $ST[(int)$a] ?? $a; $b = $ST[(int)$b] ?? $b; }
    if ($k === 'ref_cid') { $a = $biz($a); $b = $biz($b); }
    $lab = $L[$t][$k] ?? $k;
    $cut = fn($x) => mb_strlen($x) > 80 ? mb_substr($x, 0, 80) . '…' : $x;
    $ch[] = $lab . ': ' . ($a === '' ? '(ריק)' : $cut($a)) . ' ← ' . ($b === '' ? '(ריק)' : $cut($b));
  }
  if (!$ch) return;
  $kind = ($t === 'deals' && isset($new['stage']) && (string)$old['stage'] !== (string)$new['stage']) ? 'stage' : 'edit';
  log_me($kind, 'עדכן ' . $noun, $target, implode("\n", $ch));
}
// ---------- internal chat, like a small Slack: channels, direct messages, a channel per client, and a private assistant ----------
// ch values: 'g:<id>' a channel · 'dm:<uid>:<uid>' direct messages · 'c:<contact id>' a client's thread · 'bot' the user's own assistant
function chat_ch(string $ch): string {
  global $me;
  if ($ch === 'bot') return 'bot:' . $me['uid'];
  if (preg_match('/^g:[a-z0-9-]{1,40}$/', $ch) || preg_match('/^c:[A-Za-z0-9-]{6,64}$/', $ch)) return $ch;
  if (preg_match('/^dm:([A-Za-z0-9-]+):([A-Za-z0-9-]+)$/', $ch, $m) && in_array($me['uid'], [$m[1], $m[2]], true)) { $p = [$m[1], $m[2]]; sort($p); return 'dm:' . $p[0] . ':' . $p[1]; }
  out(['error' => 'channel'], 400);
}
if ($action === 'chat_meta') {
  $pdo = db();
  $c = $pdo->prepare('SELECT id, name, created_at FROM chat_channels WHERE workspace_id=? ORDER BY created_at'); $c->execute([$me['workspace_id']]); $chs = $c->fetchAll();
  if (!$chs) { $pdo->prepare('INSERT INTO chat_channels(id,workspace_id,name,created_by,created_at) VALUES(?,?,?,?,?)')->execute(['general', $me['workspace_id'], 'כללי', $me['uid'], now()]); $chs = [['id' => 'general', 'name' => 'כללי', 'created_at' => now()]]; }
  $u = $pdo->prepare('SELECT u.id, u.name, u.email FROM users u JOIN members m ON m.user_id=u.id WHERE m.workspace_id=?'); $u->execute([$me['workspace_id']]);
  $l = $pdo->prepare("SELECT ch, MAX(id) AS last, COUNT(*) AS n FROM chat WHERE workspace_id=? AND (ch LIKE 'g:%' OR ch LIKE 'c:%' OR ch LIKE ? OR ch LIKE ? OR ch=?) GROUP BY ch");
  $l->execute([$me['workspace_id'], 'dm:' . $me['uid'] . ':%', 'dm:%:' . $me['uid'], 'bot:' . $me['uid']]);
  $last = []; foreach ($l->fetchAll() as $r) $last[str_starts_with($r['ch'], 'bot:') ? 'bot' : $r['ch']] = ['last' => (int)$r['last'], 'n' => (int)$r['n']];
  out(['channels' => $chs, 'users' => array_map(fn($x) => ['id' => $x['id'], 'name' => trim((string)$x['name']) ?: $x['email'], 'me' => $x['id'] === $me['uid']], $u->fetchAll()), 'last' => $last, 'me' => $me['uid']]);
}
if ($action === 'chat_newch') {
  csrf(); $b = body(); $name = trim(mb_substr(preg_replace('/\s+/u', ' ', (string)($b['name'] ?? '')), 0, 40)); if (mb_strlen($name) < 2) out(['error' => 'name'], 400);
  $id = substr(bin2hex(random_bytes(6)), 0, 10);
  db()->prepare('INSERT INTO chat_channels(id,workspace_id,name,created_by,created_at) VALUES(?,?,?,?,?)')->execute([$id, $me['workspace_id'], $name, $me['uid'], now()]);
  log_me('add', 'פתח ערוץ בצ\'אט', '#' . $name); out(['ok' => true, 'id' => $id]);
}
if ($action === 'chat_list') {
  $ch = chat_ch((string)($_GET['ch'] ?? 'g:general')); $after = max(0, (int)($_GET['after'] ?? 0));
  $q = db()->prepare('SELECT id, user_id, who, at, kind, text, cid, edited, reacts FROM chat WHERE workspace_id=? AND ch=? AND (id>? OR (edited_at IS NOT NULL AND edited_at > ?)) ORDER BY id DESC LIMIT 400');
  $q->execute([$me['workspace_id'], $ch, $after, (string)($_GET['since'] ?? '9999')]); $rows = array_reverse($q->fetchAll());
  foreach ($rows as &$r) { $r['mine'] = $r['user_id'] === $me['uid']; $r['uid'] = $r['user_id']; unset($r['user_id']); $r['reacts'] = json_decode((string)$r['reacts'], true) ?: new stdClass; }
  out(['rows' => $rows, 'now' => now()]);
}
if ($action === 'chat_send') {
  csrf(); $b = body(); $ch = chat_ch((string)($b['ch'] ?? 'g:general'));
  $text = trim(mb_substr((string)($b['text'] ?? ''), 0, 4000)); if ($text === '') out(['error' => 'empty'], 400);
  $kind = (($b['kind'] ?? '') === 'bot' && str_starts_with($ch, 'bot:')) ? 'bot' : 'msg';
  db()->prepare('INSERT INTO chat(workspace_id,ch,user_id,who,at,kind,text,cid) VALUES(?,?,?,?,?,?,?,?)')->execute([$me['workspace_id'], $ch, $kind === 'bot' ? null : $me['uid'], $kind === 'bot' ? 'העוזר' : $WHO, now(), $kind, $text, mb_substr((string)($b['cid'] ?? ''), 0, 64)]);
  out(['ok' => true, 'id' => (int)db()->lastInsertId()]);
}
if ($action === 'chat_edit' || $action === 'chat_del' || $action === 'chat_react') {
  csrf(); $b = body(); $id = (int)($b['id'] ?? 0);
  $g = db()->prepare('SELECT * FROM chat WHERE id=? AND workspace_id=?'); $g->execute([$id, $me['workspace_id']]); $m = $g->fetch();
  if (!$m) out(['error' => 'not_found'], 404);
  chat_ch(str_starts_with($m['ch'], 'bot:') ? 'bot' : $m['ch']); // the caller must be allowed in that channel
  if ($action === 'chat_react') {
    $e = mb_substr((string)($b['e'] ?? ''), 0, 8); $r = json_decode((string)$m['reacts'], true) ?: [];
    $list = $r[$e] ?? []; $list = in_array($WHO, $list, true) ? array_values(array_diff($list, [$WHO])) : array_merge($list, [$WHO]);
    if ($list) $r[$e] = $list; else unset($r[$e]);
    db()->prepare('UPDATE chat SET reacts=?, edited_at=? WHERE id=?')->execute([json_encode($r, JSON_UNESCAPED_UNICODE), now(), $id]); out(['ok' => true]);
  }
  if ($m['user_id'] !== $me['uid']) out(['error' => 'not_yours'], 403);
  if ($action === 'chat_edit') { $t = trim(mb_substr((string)($b['text'] ?? ''), 0, 4000)); if ($t === '') out(['error' => 'empty'], 400); db()->prepare('UPDATE chat SET text=?, edited=1, edited_at=? WHERE id=?')->execute([$t, now(), $id]); }
  else db()->prepare("UPDATE chat SET text='', kind='deleted', edited_at=? WHERE id=?")->execute([now(), $id]);
  out(['ok' => true]);
}
if ($action === 'merge') {
  // Two cards of the same client become one: everything moves to the card you keep, empty fields are filled from the other, and the other card is deleted.
  csrf(); if (!$OWNER) out(['error' => 'owner'], 403);
  $b = body(); $keep = (string)($b['keep'] ?? ''); $drop = (string)($b['drop'] ?? '');
  if ($keep === '' || $drop === '' || $keep === $drop) out(['error' => 'bad'], 400);
  $pdo = db(); $g = $pdo->prepare('SELECT * FROM contacts WHERE id=? AND workspace_id=?');
  $g->execute([$keep, $me['workspace_id']]); $K = $g->fetch(); $g->execute([$drop, $me['workspace_id']]); $D = $g->fetch();
  if (!$K || !$D) out(['error' => 'not_found'], 404);
  $pdo->beginTransaction();
  try {
    $fill = [];
    foreach (['name', 'phone', 'email', 'city', 'industry', 'source', 'website', 'ref_cid', 'ref_name', 'ref_reward', 'ref_status'] as $f) if (trim((string)($K[$f] ?? '')) === '' && trim((string)($D[$f] ?? '')) !== '') $fill[$f] = $D[$f];
    if (trim((string)($D['notes'] ?? '')) !== '' && trim((string)($D['notes'])) !== trim((string)($K['notes'] ?? ''))) $fill['notes'] = trim(trim((string)($K['notes'] ?? '')) . "\n\n" . trim((string)$D['notes']));
    if (($D['type'] ?? '') === 'לקוח פעיל') $fill['type'] = 'לקוח פעיל';
    if (isset($fill['phone'])) $fill['phone_digits'] = preg_replace('/\D/', '', (string)$fill['phone']);
    if ($fill) $pdo->prepare('UPDATE contacts SET ' . implode(',', array_map(fn($c) => "$c=?", array_keys($fill))) . ' WHERE id=?')->execute(array_merge(array_values($fill), [$keep]));
    foreach (['deals', 'tasks', 'events', 'quotes'] as $t) $pdo->prepare("UPDATE $t SET contact_id=? WHERE contact_id=? AND workspace_id=?")->execute([$keep, $drop, $me['workspace_id']]);
    $pdo->prepare("UPDATE contacts SET ref_cid=? WHERE ref_cid=? AND workspace_id=?")->execute([$keep, $drop, $me['workspace_id']]);
    $pdo->prepare('INSERT INTO events(id,workspace_id,contact_id,kind,text,created_at) VALUES(?,?,?,?,?,?)')->execute([uuid(), $me['workspace_id'], $keep, 'note', 'אוחד עם הכרטיס "' . $D['biz'] . '"', now()]);
    $pdo->prepare('DELETE FROM contacts WHERE id=?')->execute([$drop]);
    $pdo->commit();
  } catch (Throwable $e) { $pdo->rollBack(); error_log('mulacrm merge: ' . $e->getMessage()); out(['error' => 'save'], 500); }
  log_me('edit', 'איחד שני כרטיסים', $K['biz'], 'הכרטיס "' . $D['biz'] . '" אוחד לתוכו' . ($fill ? "\nהושלמו: " . implode(', ', array_diff(array_keys($fill), ['phone_digits'])) : ''));
  out(['ok' => true]);
}
if ($action === 'sessions') {
  $q = db()->prepare('SELECT s.sk, s.ip, s.ua, s.method, s.created_at, s.last_seen, u.name, u.email FROM sessions_log s JOIN users u ON u.id=s.user_id JOIN members m ON m.user_id=s.user_id WHERE m.workspace_id=? AND s.revoked=0 AND s.last_seen > ?' . ($OWNER ? '' : ' AND s.user_id=?') . ' ORDER BY s.last_seen DESC');
  $q->execute(array_merge([$me['workspace_id'], gmdate('Y-m-d\TH:i:s\Z', time() - 30 * 86400)], $OWNER ? [] : [$me['uid']]));
  $rows = array_map(fn($r) => ['id' => substr(hash('sha256', $r['sk']), 0, 20), 'me' => hash_equals($r['sk'], (string)$me['sk']), 'ip' => $r['ip'], 'ua' => $r['ua'], 'method' => $r['method'], 'since' => $r['created_at'], 'seen' => $r['last_seen'], 'who' => trim((string)$r['name']) ?: $r['email']], $q->fetchAll());
  out(['sessions' => $rows]);
}
if ($action === 'session_kill') {
  csrf(); $b = body(); $id = (string)($b['id'] ?? ''); $all = !empty($b['others']);
  $q = db()->prepare('SELECT s.sk, s.ua, s.ip, u.name, u.email FROM sessions_log s JOIN users u ON u.id=s.user_id JOIN members m ON m.user_id=s.user_id WHERE m.workspace_id=? AND s.revoked=0' . ($OWNER ? '' : ' AND s.user_id=?'));
  $q->execute(array_merge([$me['workspace_id']], $OWNER ? [] : [$me['uid']]));
  $n = 0;
  foreach ($q->fetchAll() as $r) {
    if (hash_equals($r['sk'], (string)$me['sk'])) continue;
    if (!$all && substr(hash('sha256', $r['sk']), 0, 20) !== $id) continue;
    db()->prepare('UPDATE sessions_log SET revoked=1 WHERE sk=?')->execute([$r['sk']]); $n++;
    log_me('security', 'ניתק חיבור', trim((string)$r['name']) ?: $r['email'], 'כתובת ' . $r['ip']);
  }
  out(['ok' => true, 'n' => $n]);
}
if ($action === 'audit_list') {
  if (!$OWNER) out(['error' => 'owner'], 403);
  $days = max(1, min(AUDIT_DAYS, (int)($_GET['days'] ?? 90)));
  $q = db()->prepare('SELECT id, who, at, ip, ua, kind, title, target, detail FROM audit WHERE workspace_id=? AND at > ? ORDER BY id DESC LIMIT 3000');
  $q->execute([$me['workspace_id'], gmdate('Y-m-d\TH:i:s\Z', time() - $days * 86400)]);
  out(['rows' => $q->fetchAll(), 'keep_days' => AUDIT_DAYS]);
}

$ws = $me['workspace_id']; $owner = $me['role'] === 'owner';

if ($action === 'profile') {
  csrf(); $n = trim(mb_substr((string)(body()['name'] ?? ''), 0, 60)); if (mb_strlen($n) < 2) out(['error' => 'name'], 400);
  db()->prepare('UPDATE users SET name=? WHERE id=?')->execute([$n, $me['uid']]); log_me('security', 'שינה את השם שלו', $n); out(['ok' => true]);
}
if ($action === 'password') {
  csrf();
  $p = (string)(body()['password'] ?? '');
  if (mb_strlen($p) < 10) out(['error' => 'weak'], 400);
  db()->prepare('UPDATE users SET pass=? WHERE id=?')->execute([password_hash($p, PASSWORD_DEFAULT), $me['uid']]);
  log_me('security', 'שינה סיסמה'); out(['ok' => true]);
}
// ---------- SUMIT (owner only). The API key is typed by the owner and stays on the server. ----------
const SUMIT_PATHS = ['accounting/documents/list', 'accounting/documents/getdebtreport', 'accounting/documents/getdetails', 'accounting/documents/getdebt', 'accounting/customers/list', 'accounting/customers/get'];
if ($action === 'sumit_status') { out(['connected' => !empty(cfg()['sumit_key']), 'company' => cfg()['sumit_company'] ?? null]); }
if ($action === 'sumit_save') {
  csrf(); if (!$owner) out(['error' => 'owner'], 403);
  $b = body(); $cid = (int)preg_replace('/\D/', '', (string)($b['company_id'] ?? '')); $key = trim((string)($b['api_key'] ?? ''));
  if (!$cid || strlen($key) < 10) out(['error' => 'bad'], 400);
  cfg_save(['sumit_company' => $cid, 'sumit_key' => $key]);
  log_me('security', 'חיבר או עדכן את סאמיט'); out(['ok' => true]);
}
if ($action === 'sumit') {
  csrf(); if (!$owner) out(['error' => 'owner'], 403);
  $c = cfg(); if (empty($c['sumit_key'])) out(['error' => 'not_connected'], 400);
  $b = body(); $path = trim((string)($b['path'] ?? ''), '/');
  if (!in_array($path, SUMIT_PATHS, true)) out(['error' => 'path'], 400);
  $payload = is_array($b['payload'] ?? null) ? $b['payload'] : [];
  $payload['Credentials'] = ['CompanyID' => (int)$c['sumit_company'], 'APIKey' => $c['sumit_key']];
  $ch = curl_init('https://api.sumit.co.il/' . $path . '/');
  curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 25, CURLOPT_POST => true, CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json'], CURLOPT_POSTFIELDS => json_encode($payload)]);
  $raw = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
  if ($raw === false) out(['error' => 'network'], 502);
  http_response_code($code === 200 ? 200 : 502); echo $raw; exit;
}

// ---------- quotes: owner side ----------
// Quote numbers only go up, even after a quote is deleted, so a number never points at two different quotes.
function q_next(PDO $pdo, string $ws): int {
  $m = (int)$pdo->query('SELECT COALESCE(MAX(number),1000) FROM quotes WHERE workspace_id=' . $pdo->quote($ws))->fetchColumn();
  $q = $pdo->prepare('SELECT COALESCE(quote_seq,1000) FROM workspaces WHERE id=?'); $q->execute([$ws]);
  $n = max($m, (int)$q->fetchColumn()) + 1;
  $pdo->prepare('UPDATE workspaces SET quote_seq=? WHERE id=?')->execute([$n, $ws]);
  return $n;
}
function cfg_ws_seeded(string $ws): bool { $q = db()->prepare('SELECT COALESCE(catalog_seeded,0) FROM workspaces WHERE id=?'); $q->execute([$ws]); return (bool)$q->fetchColumn(); }
function q_clean_items($items): array {
  $out = [];
  foreach (is_array($items) ? array_slice($items, 0, 60) : [] as $it) {
    if (!is_array($it)) continue;
    $name = trim(mb_substr((string)($it['name'] ?? ''), 0, 140)); if ($name === '') continue;
    $out[] = ['name' => $name, 'desc' => trim(mb_substr((string)($it['desc'] ?? ''), 0, 600)), 'qty' => max(1, min(999, (int)($it['qty'] ?? 1))),
      'price' => max(0, min(10000000, (int)($it['price'] ?? 0))), 'kind' => ($it['kind'] ?? '') === 'month' ? 'month' : 'once'];
  }
  return $out;
}
function q_row(array $r): array { unset($r['signature'], $r['signer_ip'], $r['signer_ua']); $r['items'] = json_decode($r['items'], true) ?: []; return $r; }
if ($action === 'q_list') {
  $q = db()->prepare('SELECT * FROM quotes WHERE workspace_id=?' . ($owner ? '' : ' AND owner_id=?') . ' ORDER BY number DESC');
  $q->execute($owner ? [$ws] : [$ws, $me['uid']]);
  $c = db()->prepare('SELECT id, biz, name, phone, email FROM contacts WHERE workspace_id=? ORDER BY biz'); $c->execute([$ws]);
  $pdo = db(); $cn = $pdo->prepare('SELECT COUNT(*) FROM catalog WHERE workspace_id=?'); $cn->execute([$ws]);
  if (!(int)$cn->fetchColumn() && !cfg_ws_seeded($ws)) {
    $seed = [['אחסון ותחזוקה שוטפת לאתר', 'שרת ישראלי מהיר ומאובטח, גיבויים קבועים, תעודת אבטחה, תוספים בתשלום כלולים, ותחזוקה שוטפת.', 120, 'month'], ['אבחון דיגיטלי', '', 1200, 'once'], ['צילום תדמית לעסק', '', 1500, 'once'], ['צילום מרפאה וצוות', '', 1990, 'once']];
    $ins = $pdo->prepare("INSERT INTO catalog(id,workspace_id,type,name,descr,price,kind,sort,created_at) VALUES(?,?,'item',?,?,?,?,?,?)");
    foreach ($seed as $i => $x) $ins->execute([uuid(), $ws, $x[0], $x[1], $x[2], $x[3], $i, now()]);
    $pdo->prepare('UPDATE workspaces SET catalog_seeded=1 WHERE id=?')->execute([$ws]);
  }
  $cat = $pdo->prepare('SELECT id,type,name,descr,price,kind,items,sort FROM catalog WHERE workspace_id=? ORDER BY type, sort, name'); $cat->execute([$ws]);
  $catalog = array_map(function ($r) { $r['items'] = json_decode($r['items'], true) ?: []; $r['price'] = (int)$r['price']; return $r; }, $cat->fetchAll());
  $dl = $pdo->prepare('SELECT id, stage, loss_reason, loss_note, sent_date FROM deals WHERE workspace_id=?'); $dl->execute([$ws]); $dm = array_column($dl->fetchAll(), null, 'id');
  $withDeal = function ($r) use ($dm) { $d = $dm[$r['deal_id'] ?? ''] ?? null; return q_row($r) + ['dstage' => $d ? (int)$d['stage'] : null, 'dloss' => $d['loss_reason'] ?? '', 'dnote' => $d['loss_note'] ?? '', 'dsent' => $d['sent_date'] ?? '']; };
  out(['quotes' => array_map($withDeal, $q->fetchAll()), 'contacts' => $c->fetchAll(), 'base' => base_url() . '/q/', 'catalog' => $catalog]);
}
if ($action === 'q_save') {
  csrf();
  $b = body(); $pdo = db(); $id = (string)($b['id'] ?? '');
  $items = q_clean_items($b['items'] ?? []);
  $ot = 0; $mo = 0; foreach ($items as $it) { if ($it['kind'] === 'month') $mo += $it['qty'] * $it['price']; else $ot += $it['qty'] * $it['price']; }
  $disc = max(0, min($ot, (int)($b['discount'] ?? 0))); $ot -= $disc;
  $cid = (string)($b['contact_id'] ?? '');
  $chk = $pdo->prepare('SELECT id FROM contacts WHERE id=? AND workspace_id=?'); $chk->execute([$cid, $ws]); if (!$chk->fetchColumn()) out(['error' => 'contact'], 400);
  $status = in_array($b['status'] ?? '', ['draft', 'sent'], true) ? $b['status'] : 'draft';
  $valid = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($b['valid_until'] ?? '')) ? $b['valid_until'] : null;
  $f = ['contact_id' => $cid, 'title' => mb_substr(trim((string)($b['title'] ?? '')), 0, 160), 'intro' => mb_substr(trim((string)($b['intro'] ?? '')), 0, 3000),
    'items' => json_encode($items, JSON_UNESCAPED_UNICODE), 'discount' => $disc, 'terms' => mb_substr(trim((string)($b['terms'] ?? '')), 0, 3000), 'excluded' => mb_substr(trim((string)($b['excluded'] ?? '')), 0, 2000), 'valid_until' => $valid, 'one_time' => $ot, 'monthly' => $mo, 'updated_at' => now()];
  $pdo->beginTransaction();
  $ex = null;
  if ($id !== '') { $e = $pdo->prepare('SELECT * FROM quotes WHERE id=? AND workspace_id=?'); $e->execute([$id, $ws]); $ex = $e->fetch() ?: null; if (!$ex) { $pdo->rollBack(); out(['error' => 'not_found'], 404); } }
  if ($ex && $ex['status'] === 'signed') { $pdo->rollBack(); out(['error' => 'signed'], 409); }
  // Link the quote to the contact's latest open deal, or open one.
  $deal = $ex['deal_id'] ?? null;
  if (!$deal || $ex['contact_id'] !== $cid) {
    $d = $pdo->prepare('SELECT id FROM deals WHERE workspace_id=? AND contact_id=? AND stage<4 ORDER BY created_at DESC LIMIT 1'); $d->execute([$ws, $cid]); $deal = $d->fetchColumn() ?: null;
    if (!$deal) { $deal = uuid(); $pdo->prepare('INSERT INTO deals(id,workspace_id,contact_id,stage,service,next_step,next_date,owner_id,created_at) VALUES(?,?,?,3,?,?,?,?,?)')->execute([$deal, $ws, $cid, $f['title'], 'פולואפ על ההצעה', date('Y-m-d', strtotime('+3 days')), $me['uid'], now()]); }
  }
  $f['deal_id'] = $deal;
  $wasSent = $ex && in_array($ex['status'], ['sent', 'viewed'], true);
  if ($status === 'sent') { $f['status'] = $wasSent ? $ex['status'] : 'sent'; if (!$wasSent) $f['sent_at'] = now(); $f['q_state'] = ''; $f['q_reason'] = ''; }
  elseif (!$wasSent) $f['status'] = 'draft';
  if ($ex) {
    $pdo->prepare('UPDATE quotes SET ' . implode(',', array_map(fn($k) => "$k=?", array_keys($f))) . ' WHERE id=?')->execute([...array_values($f), $id]);
  } else {
    $id = uuid(); $num = q_next($pdo, $ws);
    $f += ['id' => $id, 'workspace_id' => $ws, 'number' => $num, 'token' => bin2hex(random_bytes(12)), 'owner_id' => $me['uid'], 'created_at' => now()];
    $f['status'] = $f['status'] ?? 'draft';
    $pdo->prepare('INSERT INTO quotes(' . implode(',', array_keys($f)) . ') VALUES(' . implode(',', array_fill(0, count($f), '?')) . ')')->execute(array_values($f));
  }
  $r = $pdo->prepare('SELECT * FROM quotes WHERE id=?'); $r->execute([$id]); $row = $r->fetch();
  // The deal mirrors the quote: amounts, link, and "proposal sent" stage once it goes out.
  // A draft never touches the deal. Once the quote goes out, the deal mirrors it: amounts, link, stage.
  if (in_array($row['status'], ['sent', 'viewed'], true))
    $pdo->prepare('UPDATE deals SET one_time=?, monthly=?, link=?, service=CASE WHEN service=\'\' THEN ? ELSE service END, stage=CASE WHEN stage<3 THEN 3 ELSE stage END WHERE id=? AND workspace_id=?')
      ->execute([$ot, $mo, base_url() . '/q/' . $row['token'], $f['title'], $deal, $ws]);
  if ($status === 'sent' && !$wasSent) {
    q_event($row, 'quote_sent', 'נשלחה הצעת מחיר #' . $row['number'] . ($f['title'] ? ': ' . $f['title'] : ''));
    log_me('quote', 'שלח הצעת מחיר #' . $row['number'], (string)($f['title'] ?? ''));
    $fu = date('Y-m-d', strtotime('+3 days'));
    $pdo->prepare('INSERT INTO tasks(id,workspace_id,contact_id,title,note,due_date,created_at,owner_id) VALUES(?,?,?,?,?,?,?,?)')
      ->execute([uuid(), $ws, $cid, 'פולואפ על הצעה #' . $row['number'], 'לבדוק במערכת אם פתח את ההצעה, ולהרים טלפון.', $fu, now(), $me['uid']]);
    $pdo->prepare("UPDATE deals SET next_step=?, next_date=? WHERE id=? AND workspace_id=? AND stage<4")->execute(['פולואפ על הצעה #' . $row['number'], $fu, $deal, $ws]);
    $pdo->prepare("UPDATE deals SET sent_date=?, fu='' WHERE id=? AND workspace_id=?")->execute([date('Y-m-d'), $deal, $ws]);
  }
  $pdo->commit();
  out(['ok' => true, 'quote' => q_row($row)]);
}
// One status for the quote and its deal. Changing it here moves the deal on the board, with the same reason.
if ($action === 'q_state') {
  csrf(); if (!$owner) out(['error' => 'owner'], 403);
  $b = body(); $pdo = db(); $to = (string)($b['to'] ?? ''); if (!in_array($to, ['open', 'won', 'lost', 'cancelled'], true)) out(['error' => 'bad'], 400);
  $g = $pdo->prepare('SELECT * FROM quotes WHERE id=? AND workspace_id=?'); $g->execute([(string)($b['id'] ?? ''), $ws]); $q = $g->fetch();
  if (!$q) out(['error' => 'not_found'], 404); if ($q['status'] === 'signed') out(['error' => 'signed'], 409);
  $reason = trim(mb_substr((string)($b['reason'] ?? ''), 0, 60)); $note = trim(mb_substr((string)($b['note'] ?? ''), 0, 600));
  $sent = (string)($b['sent'] ?? ''); if ($sent !== '' && (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $sent) || $sent > date('Y-m-d'))) out(['error' => 'date'], 400);
  $ST = ['ליד חדש', 'נוצר קשר', 'פגישה או אבחון', 'הצעה נשלחה', 'נסגר', 'לא רלוונטי'];
  $ev = fn(string $t) => $pdo->prepare('INSERT INTO events(id,workspace_id,contact_id,kind,text,data,created_by,created_at) VALUES(?,?,?,?,?,?,?,?)')->execute([uuid(), $ws, $q['contact_id'], 'note', $t, json_encode(['quote' => $q['id']]), $me['uid'], now()]);
  $pdo->beginTransaction();
  $pdo->prepare('UPDATE quotes SET q_state=?, q_reason=?, updated_at=? WHERE id=?')->execute([$to === 'cancelled' ? 'cancelled' : '', $to === 'cancelled' ? $note : '', now(), $q['id']]);
  $d = $pdo->prepare('SELECT * FROM deals WHERE id=? AND workspace_id=?'); $d->execute([$q['deal_id'], $ws]); $d = $d->fetch();
  if ($d) {
    if ($sent !== (string)$d['sent_date']) $pdo->prepare('UPDATE deals SET sent_date=? WHERE id=?')->execute([$sent, $d['id']]);
    if ($to === 'cancelled') $ev('הצעה #' . $q['number'] . ' בוטלה' . ($note !== '' ? ' · סיבה: ' . $note : ''));
    else {
      $new = ['open' => 3, 'won' => 4, 'lost' => 5][$to]; $old = (int)$d['stage']; if ($to === 'open' && $old < 3 && $sent === '') $new = $old;
      $pdo->prepare('UPDATE deals SET stage=?, loss_reason=?, loss_note=? WHERE id=?')->execute([$new, $to === 'lost' ? $reason : '', $to === 'lost' ? $note : '', $d['id']]);
      if ($new !== $old) {
        $why = implode(': ', array_filter([$reason, $note])); $ev('עבר משלב "' . $ST[$old] . '" לשלב "' . $ST[$new] . '"' . ($to === 'lost' && $why !== '' ? ' · סיבה: ' . $why : ''));
        $w = $pdo->prepare('SELECT COUNT(*) FROM deals WHERE contact_id=? AND stage=4'); $w->execute([$d['contact_id']]);
        if ($new === 4) $pdo->prepare("UPDATE contacts SET type='לקוח פעיל' WHERE id=?")->execute([$d['contact_id']]);
        elseif ($old === 4 && !(int)$w->fetchColumn()) $pdo->prepare('UPDATE contacts SET type=? WHERE id=?')->execute([$new === 5 ? 'לקוח לשעבר' : 'ליד', $d['contact_id']]);
      }
    }
  }
  $pdo->commit();
  log_me('quote', 'עדכן סטטוס להצעה #' . $q['number'], ['open' => 'ממתינה לתשובה', 'won' => 'התקבלה', 'lost' => 'לא התקבלה', 'cancelled' => 'בוטלה'][$to], implode(': ', array_filter([$reason, $note])));
  out(['ok' => true]);
}
if ($action === 'mail_test') {
  csrf(); if (!$owner) out(['error' => 'owner'], 403);
  notify_owner('בדיקת התראות ממערכת הניהול', 'זה מייל בדיקה. אם הוא הגיע לתיבה הראשית, ההתראות על פתיחה וחתימה של הצעות יגיעו גם הן.', base_url() . '/hatzaot.html');
  out(['ok' => true, 'to' => cfg()['owner_emails'] ?? []]);
}
// Paying customers from SUMIT become closed deals, dated by their first payment. Safe to run again.
if ($action === 'import_paid') {
  csrf(); if (!$owner) out(['error' => 'owner'], 403);
  $pdo = db(); $pdo->beginTransaction(); $made = 0; $skipped = 0; $SVC = 'לקוח משלם (מסאמיט)';
  foreach (array_slice((array)(body()['items'] ?? []), 0, 200) as $it) {
    if (!is_array($it)) continue;
    $biz = trim(mb_substr((string)($it['biz'] ?? ''), 0, 160)); if ($biz === '') continue;
    $first = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($it['first'] ?? '')) ? $it['first'] . 'T09:00:00Z' : now();
    $cid = (string)($it['cid'] ?? '');
    if ($cid !== '') { $q = $pdo->prepare('SELECT id FROM contacts WHERE id=? AND workspace_id=?'); $q->execute([$cid, $ws]); $cid = (string)$q->fetchColumn(); }
    if ($cid === '') { $q = $pdo->prepare('SELECT id FROM contacts WHERE workspace_id=? AND biz=?'); $q->execute([$ws, $biz]); $cid = (string)$q->fetchColumn(); }
    if ($cid !== '') { $q = $pdo->prepare('SELECT 1 FROM deals WHERE contact_id=? AND service=?'); $q->execute([$cid, $SVC]); if ($q->fetchColumn()) { $skipped++; continue; } }
    $type = !empty($it['active']) ? 'לקוח פעיל' : 'לקוח לשעבר';
    if ($cid === '') { $cid = uuid(); $pdo->prepare("INSERT INTO contacts(id,workspace_id,biz,name,phone,phone_digits,email,city,industry,source,type,owner_id,created_at) VALUES(?,?,?,'','','','','','','',?,?,?)")->execute([$cid, $ws, $biz, $type, $me['uid'], $first]); }
    else $pdo->prepare('UPDATE contacts SET type=? WHERE id=?')->execute([$type, $cid]);
    $ot = max(0, (int)($it['one_time'] ?? 0)); $mo = max(0, (int)($it['monthly'] ?? 0));
    $pdo->prepare("INSERT INTO deals(id,workspace_id,contact_id,stage,service,value,next_step,next_date,details,one_time,monthly,owner_id,created_at) VALUES(?,?,?,4,?,?,'',NULL,?,?,?,?,?)")
      ->execute([uuid(), $ws, $cid, $SVC, $ot + $mo, mb_substr((string)($it['details'] ?? ''), 0, 2000), $ot, $mo, $me['uid'], $first]);
    $pdo->prepare('INSERT INTO events(id,workspace_id,contact_id,kind,text,data,created_at,created_by) VALUES(?,?,?,?,?,?,?,?)')
      ->execute([uuid(), $ws, $cid, 'import', 'לקוח משלם לפי סאמיט · עבר לשלב "נסגר"', '{}', $first, $me['uid']]);
    $made++;
  }
  $pdo->commit(); out(['ok' => true, 'made' => $made, 'skipped' => $skipped]);
}
if ($action === 'cat_save') {
  csrf(); if (!$owner) out(['error' => 'owner'], 403);
  $b = body(); $type = ($b['type'] ?? '') === 'pkg' ? 'pkg' : 'item';
  $name = trim(mb_substr((string)($b['name'] ?? ''), 0, 140)); if ($name === '') out(['error' => 'name'], 400);
  $f = ['type' => $type, 'name' => $name, 'descr' => trim(mb_substr((string)($b['descr'] ?? ''), 0, 600)), 'price' => max(0, min(10000000, (int)($b['price'] ?? 0))),
    'kind' => ($b['kind'] ?? '') === 'month' ? 'month' : 'once', 'items' => json_encode($type === 'pkg' ? q_clean_items($b['items'] ?? []) : [], JSON_UNESCAPED_UNICODE), 'sort' => (int)($b['sort'] ?? 0)];
  $id = (string)($b['id'] ?? ''); $pdo = db();
  if ($id !== '') { $u = $pdo->prepare('UPDATE catalog SET ' . implode(',', array_map(fn($k) => "$k=?", array_keys($f))) . ' WHERE id=? AND workspace_id=?'); $u->execute([...array_values($f), $id, $ws]); }
  else { $id = uuid(); $f += ['id' => $id, 'workspace_id' => $ws, 'created_at' => now()]; $pdo->prepare('INSERT INTO catalog(' . implode(',', array_keys($f)) . ') VALUES(' . implode(',', array_fill(0, count($f), '?')) . ')')->execute(array_values($f)); }
  out(['ok' => true, 'id' => $id]);
}
if ($action === 'cat_del') {
  csrf(); if (!$owner) out(['error' => 'owner'], 403);
  db()->prepare('DELETE FROM catalog WHERE id=? AND workspace_id=?')->execute([(string)(body()['id'] ?? ''), $ws]); out(['ok' => true]);
}
if ($action === 'q_del') {
  csrf(); if (!$owner) out(['error' => 'owner'], 403);
  $id = (string)(body()['id'] ?? '');
  $g = db()->prepare('SELECT token, deal_id FROM quotes WHERE id=? AND workspace_id=?'); $g->execute([$id, $ws]); $row = $g->fetch();
  if ($row) db()->prepare("UPDATE deals SET link='' WHERE id=? AND workspace_id=? AND link=?")->execute([$row['deal_id'], $ws, base_url() . '/q/' . $row['token']]);
  if ($row) { $n = db()->prepare('SELECT number, contact_id FROM quotes WHERE id=?'); $n->execute([$id]); $nr = $n->fetch();
    db()->prepare('DELETE FROM tasks WHERE workspace_id=? AND contact_id IS ? AND title=? AND done=0')->execute([$ws, $nr['contact_id'], 'פולואפ על הצעה #' . $nr['number']]); }
  db()->prepare('DELETE FROM quotes WHERE id=? AND workspace_id=?')->execute([$id, $ws]);
  log_me('delete', 'מחק הצעת מחיר', isset($nr['number']) ? '#' . $nr['number'] : ''); out(['ok' => true]);
}
if ($action === 'q_sig') {
  $q = db()->prepare("SELECT signature, signer_name, signer_ip, signer_ua, signed_at, sign_hash FROM quotes WHERE id=? AND workspace_id=? AND status='signed'"); $q->execute([(string)($_GET['id'] ?? ''), $ws]);
  out($q->fetch() ?: ['error' => 'not_found']);
}
// Turn the deals already on the board into archived quotes, so the builder learns real prices from day one. Safe to run again.
if ($action === 'q_import') {
  csrf(); if (!$owner) out(['error' => 'owner'], 403);
  $pdo = db(); $pdo->beginTransaction(); $n = 0;
  $ds = $pdo->prepare('SELECT d.* FROM deals d WHERE d.workspace_id=? AND (d.one_time>0 OR d.monthly>0) AND NOT EXISTS (SELECT 1 FROM quotes q WHERE q.deal_id=d.id)'); $ds->execute([$ws]);
  foreach ($ds->fetchAll() as $d) {
    $svc = trim((string)$d['service']) ?: 'הצעה';
    $items = []; if ($d['one_time'] > 0) $items[] = ['name' => $svc, 'desc' => '', 'qty' => 1, 'price' => (int)$d['one_time'], 'kind' => 'once'];
    if ($d['monthly'] > 0) $items[] = ['name' => $svc . ' (ריטיינר)', 'desc' => '', 'qty' => 1, 'price' => (int)$d['monthly'], 'kind' => 'month'];
    $num = q_next($pdo, $ws);
    $pdo->prepare("INSERT INTO quotes(id,workspace_id,contact_id,deal_id,number,token,status,title,intro,items,one_time,monthly,owner_id,created_at,updated_at) VALUES(?,?,?,?,?,?,'imported',?,?,?,?,?,?,?,?)")
      ->execute([uuid(), $ws, $d['contact_id'], $d['id'], $num, bin2hex(random_bytes(12)), $svc, (string)$d['details'], json_encode($items, JSON_UNESCAPED_UNICODE), (int)$d['one_time'], (int)$d['monthly'], $me['uid'], $d['created_at'], now()]);
    $n++;
  }
  $pdo->commit(); out(['ok' => true, 'imported' => $n]);
}
if ($action === 'push_key') { if (!$owner) out(['error' => 'owner'], 403); out(['key' => vapid()['pub']]); }
if ($action === 'push_sub') {
  csrf(); if (!$owner) out(['error' => 'owner'], 403);
  $b = body(); $u = (string)($b['endpoint'] ?? ''); if (!push_ok($u)) out(['error' => 'bad'], 400);
  $max = (int)db()->query('SELECT COALESCE(MAX(id),0) FROM notices')->fetchColumn();
  $q = db()->prepare('SELECT id FROM push_subs WHERE endpoint=?'); $q->execute([$u]); $new = !$q->fetchColumn();
  db()->prepare('INSERT INTO push_subs(workspace_id,user_id,endpoint,ua,last_id,created_at) VALUES(?,?,?,?,?,?) ON CONFLICT(endpoint) DO UPDATE SET workspace_id=excluded.workspace_id, user_id=excluded.user_id, ua=excluded.ua')->execute([$ws, $me['uid'], $u, ua(), $max, now()]);
  if ($new) log_me('security', 'הפעיל התראות במכשיר');
  $sent = 0;
  if (!empty($b['test'])) {
    db()->prepare('INSERT INTO notices(workspace_id,title,body,url,tag,created_at) VALUES(?,?,?,?,?,?)')->execute([$ws, 'ההתראות פועלות', 'מעכשיו ליד חדש, הצעה שנפתחה ותזכורות יגיעו לכאן.', './', 'test', now()]);
    $q->execute([$u]); $sent = push_ping([['id' => $q->fetchColumn(), 'endpoint' => $u]]);
  }
  out(['ok' => true, 'sent' => $sent]);
}
if ($action === 'push_unsub') { csrf(); db()->prepare('DELETE FROM push_subs WHERE endpoint=? AND user_id=?')->execute([(string)(body()['endpoint'] ?? ''), $me['uid']]); log_me('security', 'כיבה התראות במכשיר'); out(['ok' => true]); }
if ($action === 'push_next') {
  csrf(); $q = db()->prepare('SELECT id, last_id FROM push_subs WHERE endpoint=? AND user_id=?'); $q->execute([(string)(body()['endpoint'] ?? ''), $me['uid']]); $x = $q->fetch(); if (!$x) out(['list' => []]);
  $n = db()->prepare('SELECT id, title, body, url, tag FROM notices WHERE workspace_id=? AND id>? AND created_at>? ORDER BY id DESC LIMIT 5'); $n->execute([$ws, $x['last_id'], gmdate('Y-m-d\TH:i:s\Z', time() - 2 * 86400)]); $l = array_reverse($n->fetchAll());
  if ($l) db()->prepare('UPDATE push_subs SET last_id=? WHERE id=?')->execute([end($l)['id'], $x['id']]);
  out(['list' => $l]);
}
if ($action === 'auto_save') {
  csrf(); if (!$owner) out(['error' => 'owner'], 403);
  $b = body(); $t = fn($k) => trim(mb_substr((string)($b[$k] ?? ''), 0, 1500)); if ($t('t1') === '' || $t('t2') === '') out(['error' => 'empty'], 400);
  $a = ['on' => empty($b['on']) ? 0 : 1, 'd1' => max(1, min(60, (int)($b['d1'] ?? 3))), 'd2' => max(1, min(60, (int)($b['d2'] ?? 7))), 't1' => $t('t1'), 't2' => $t('t2')]; if ($t('t3') !== '') $a['t3'] = $t('t3');
  db()->prepare('UPDATE workspaces SET auto=? WHERE id=?')->execute([json_encode($a, JSON_UNESCAPED_UNICODE), $ws]); log_me('edit', 'עדכן את הגדרות התזכורות'); out(['ok' => true]);
}
if ($action === 'load') {
  $res = ['me' => ['name' => $me['name'], 'email' => $me['email'], 'role' => $me['role']], 'auto' => auto_of($ws)];
  foreach (['contacts', 'deals', 'tasks', 'events'] as $t) {
    $sql = "SELECT * FROM $t WHERE workspace_id=?" . ($owner || $t === 'events' ? '' : ' AND owner_id=?') . ' ORDER BY created_at';
    $q = db()->prepare($sql); $q->execute($owner || $t === 'events' ? [$ws] : [$ws, $me['uid']]);
    $res[$t] = $q->fetchAll();
  }
  if ($owner) { $k = db()->prepare('SELECT intake_key FROM workspaces WHERE id=?'); $k->execute([$ws]); $res['intake_key'] = $k->fetchColumn(); }
  out($res);
}

if ($action === 'sync') {
  csrf();
  $b = body(); $pdo = db(); $pdo->beginTransaction();
  try {
    foreach (COLS as $t => $cols) {
      foreach (($b[$t]['up'] ?? []) as $row) {
        if (!is_array($row) || !preg_match('/^[\w-]{6,40}$/', (string)($row['id'] ?? ''))) continue;
        $vals = [];
        foreach ($cols as $c) if (array_key_exists($c, $row)) $vals[$c] = $row[$c]; // a field an older screen does not send is left as it is
        if ($t === 'contacts') { if (array_key_exists('biz', $vals)) $vals['biz'] = trim((string)$vals['biz']) ?: 'ללא שם'; if (array_key_exists('phone', $vals)) $vals['phone_digits'] = preg_replace('/\D/', '', (string)$vals['phone']); }
        // Real dates can be corrected: when a lead arrived, and when something in the timeline happened.
        if (($t === 'deals' || $t === 'events') && preg_match('/^\d{4}-\d{2}-\d{2}T[\d:.]+Z$/', (string)($row['created_at'] ?? '')) && ($ct = strtotime($row['created_at'])) && $ct < time() + 86400) $vals['created_at'] = gmdate('Y-m-d\TH:i:s\Z', $ct);
        if ($t === 'tasks' && array_key_exists('done', $vals)) $vals['done'] = $vals['done'] ? 1 : 0;
        $ex = $pdo->prepare("SELECT * FROM $t WHERE id=?"); $ex->execute([$row['id']]); $old = $ex->fetch(); $wsOf = $old ? $old['workspace_id'] : false;
        if ($wsOf !== false && $wsOf !== $ws) continue; // never touch another workspace
        audit_change($t, $old ?: null, $vals, $row['id']);
        if ($wsOf === false) {
          $all = $vals + ['id' => $row['id'], 'workspace_id' => $ws, 'created_at' => now()];
          if ($t === 'events') $all['created_by'] = $me['uid']; else $all['owner_id'] = $me['uid'];
          $k = array_keys($all);
          $pdo->prepare("INSERT INTO $t(" . implode(',', $k) . ') VALUES(' . implode(',', array_fill(0, count($k), '?')) . ')')->execute(array_values($all));
        } elseif ($t === 'events') {
          if (($owner || $old['created_by'] === $me['uid']) && trim((string)($vals['text'] ?? $old['text'])) !== '') {
            $vals['text'] = $vals['text'] ?? $old['text'];
            $at = $vals['created_at'] ?? $old['created_at'];
            if ((string)$vals['text'] !== (string)$old['text'] || $at !== $old['created_at']) { $pdo->prepare('UPDATE events SET text=?, created_at=? WHERE id=? AND workspace_id=?')->execute([$vals['text'], $at, $row['id'], $ws]); log_me('edit', 'ערך רישום בציר הזמן', '', mb_substr((string)$old['text'], 0, 150) . ' ← ' . mb_substr((string)$vals['text'], 0, 150)); }
          }
        } elseif ($t !== 'events') {
          if (!$vals) continue;
          $set = implode(',', array_map(fn($c) => "$c=?", array_keys($vals)));
          $pdo->prepare("UPDATE $t SET $set WHERE id=? AND workspace_id=?" . ($owner ? '' : ' AND owner_id=?'))
            ->execute(array_merge(array_values($vals), [$row['id'], $ws], $owner ? [] : [$me['uid']]));
        }
      }
      $del = array_values(array_filter($b[$t]['del'] ?? [], fn($id) => is_string($id) && preg_match('/^[\w-]{6,40}$/', $id)));
      if ($del && ($owner || $t !== 'events')) {
        foreach ($del as $did) { $g = $pdo->prepare("SELECT * FROM $t WHERE id=? AND workspace_id=?"); $g->execute([$did, $ws]); if ($o = $g->fetch()) audit_change($t, $o, null, $did); }
        $pdo->prepare("DELETE FROM $t WHERE workspace_id=? AND id IN (" . implode(',', array_fill(0, count($del), '?')) . ')' . ($owner ? '' : ' AND owner_id=?'))
          ->execute(array_merge([$ws], $del, $owner ? [] : [$me['uid']]));
      }
    }
    $pdo->commit();
  } catch (Throwable $e) { $pdo->rollBack(); error_log('mulacrm sync: ' . $e->getMessage()); out(['error' => 'save'], 500); }
  out(['ok' => true]);
}

out(['error' => 'unknown'], 404);
