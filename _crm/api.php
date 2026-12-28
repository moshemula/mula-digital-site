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
  CREATE TABLE IF NOT EXISTS meetings (id TEXT PRIMARY KEY, workspace_id TEXT NOT NULL, contact_id TEXT REFERENCES contacts(id) ON DELETE CASCADE, token TEXT NOT NULL UNIQUE, start_at TEXT NOT NULL, mins INTEGER NOT NULL DEFAULT 30, kind TEXT NOT NULL, name TEXT DEFAULT '', phone TEXT DEFAULT '', phone_digits TEXT DEFAULT '', email TEXT DEFAULT '', note TEXT DEFAULT '', status TEXT NOT NULL DEFAULT 'ok', gcal TEXT DEFAULT '', created_at TEXT NOT NULL);
  CREATE INDEX IF NOT EXISTS ix_m_ws ON meetings(workspace_id, start_at);
  CREATE TABLE IF NOT EXISTS debts (workspace_id TEXT NOT NULL, cust TEXT NOT NULL, contact_id TEXT DEFAULT '', n INTEGER DEFAULT 0, at TEXT DEFAULT '', promise TEXT DEFAULT '', stop INTEGER DEFAULT 0, note TEXT DEFAULT '', PRIMARY KEY (workspace_id, cust));
  CREATE TABLE IF NOT EXISTS debt_skip (workspace_id TEXT NOT NULL, doc_id TEXT NOT NULL, at TEXT NOT NULL, PRIMARY KEY (workspace_id, doc_id));
  CREATE TABLE IF NOT EXISTS push_subs (id INTEGER PRIMARY KEY AUTOINCREMENT, workspace_id TEXT NOT NULL, user_id TEXT NOT NULL REFERENCES users(id) ON DELETE CASCADE, endpoint TEXT NOT NULL UNIQUE, ua TEXT DEFAULT '', last_id INTEGER NOT NULL DEFAULT 0, created_at TEXT NOT NULL);
  CREATE TABLE IF NOT EXISTS notices (id INTEGER PRIMARY KEY AUTOINCREMENT, workspace_id TEXT NOT NULL, title TEXT NOT NULL, body TEXT DEFAULT '', url TEXT DEFAULT './', tag TEXT DEFAULT '', created_at TEXT NOT NULL);
  SQL);
  // What already happened before the inbox existed counts as handled, except the last three days.
  try { $pdo->exec("ALTER TABLE events ADD COLUMN st TEXT DEFAULT ''"); $pdo->prepare("UPDATE events SET st='done' WHERE created_at < ?")->execute([gmdate('Y-m-d\TH:i:s\Z', time() - 3 * 86400)]); } catch (Throwable $e) {}
  foreach (["ALTER TABLE workspaces ADD COLUMN book TEXT DEFAULT ''", "ALTER TABLE contacts ADD COLUMN rev TEXT DEFAULT ''", "ALTER TABLE deals ADD COLUMN fu TEXT DEFAULT ''", "ALTER TABLE deals ADD COLUMN sent_date TEXT DEFAULT ''", "ALTER TABLE deals ADD COLUMN loss_note TEXT DEFAULT ''", "ALTER TABLE quotes ADD COLUMN q_state TEXT DEFAULT ''", "ALTER TABLE quotes ADD COLUMN q_reason TEXT DEFAULT ''", "ALTER TABLE workspaces ADD COLUMN auto TEXT DEFAULT ''", "ALTER TABLE deals ADD COLUMN link TEXT DEFAULT ''", "ALTER TABLE contacts ADD COLUMN website TEXT DEFAULT ''", "ALTER TABLE contacts ADD COLUMN notes TEXT DEFAULT ''", "ALTER TABLE contacts ADD COLUMN ref_cid TEXT DEFAULT ''", "ALTER TABLE contacts ADD COLUMN ref_name TEXT DEFAULT ''", "ALTER TABLE contacts ADD COLUMN ref_reward TEXT DEFAULT ''", "ALTER TABLE contacts ADD COLUMN ref_status TEXT DEFAULT ''", "ALTER TABLE deals ADD COLUMN status_note TEXT DEFAULT ''", "ALTER TABLE deals ADD COLUMN details TEXT DEFAULT ''", "ALTER TABLE deals ADD COLUMN one_time INTEGER DEFAULT 0", "ALTER TABLE deals ADD COLUMN monthly INTEGER DEFAULT 0", "ALTER TABLE quotes ADD COLUMN excluded TEXT DEFAULT ''", "ALTER TABLE quotes ADD COLUMN sign_hash TEXT DEFAULT ''", "ALTER TABLE quotes ADD COLUMN signer_ua TEXT DEFAULT ''", "ALTER TABLE workspaces ADD COLUMN quote_seq INTEGER DEFAULT 1000", "ALTER TABLE workspaces ADD COLUMN catalog_seeded INTEGER DEFAULT 0", "ALTER TABLE tasks ADD COLUMN gcal TEXT DEFAULT ''"] as $m) { try { $pdo->exec($m); } catch (Throwable $e) {} }
  return $pdo;
}

// Columns the client may write, per table.
const COLS = [
  'contacts' => ['biz', 'name', 'phone', 'email', 'city', 'industry', 'source', 'type', 'website', 'notes', 'ref_cid', 'ref_name', 'ref_reward', 'ref_status', 'rev'],
  'deals' => ['contact_id', 'stage', 'service', 'value', 'next_step', 'next_date', 'loss_reason', 'link', 'details', 'one_time', 'monthly', 'status_note', 'fu', 'sent_date', 'loss_note'],
  'tasks' => ['contact_id', 'title', 'note', 'due_date', 'due_time', 'done', 'gcal'],
  'events' => ['contact_id', 'text', 'kind', 'st'],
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
  $q = db()->prepare("SELECT name, start_at FROM meetings WHERE workspace_id=? AND status='ok' AND substr(start_at,1,10)=? ORDER BY start_at"); $q->execute([$ws, date('Y-m-d')]); $mt = $q->fetchAll();
  if ($mt) array_unshift($p, (count($mt) === 1 ? 'פגישה אחת היום' : count($mt) . ' פגישות היום') . ', הראשונה ב־' . substr($mt[0]['start_at'], 11) . ' עם ' . $mt[0]['name']);
  try { $db = debts($ws, true); $du = $db ? array_filter($db['list'], fn($x) => $x['due']) : []; if ($du) $p[] = (count($du) === 1 ? 'לקוח אחד מחכה' : count($du) . ' לקוחות מחכים') . ' לתזכורת תשלום, ' . number_format(array_sum(array_column($du, 'sum'))) . ' ₪'; } catch (Throwable $e) { error_log('mulacrm debts: ' . $e->getMessage()); }
  if ($tasks) $p[] = $tasks === 1 ? 'משימה אחת להיום' : "$tasks משימות להיום";
  if ((int)date('w') === 0) { // Sunday: what happened last week, and the main reason deals were lost
    $q = db()->prepare("SELECT e.text, d.loss_reason FROM events e JOIN deals d ON d.contact_id=e.contact_id AND d.stage=5 WHERE e.workspace_id=? AND e.created_at>? AND e.text LIKE '%לשלב \"לא רלוונטי\"%' AND COALESCE(d.loss_reason,'')<>'ספאם' GROUP BY d.id"); $q->execute([$ws, gmdate('Y-m-d\TH:i:s\Z', time() - 7 * 86400)]); $l = $q->fetchAll();
    if (count($l) > 1) { $c = array_count_values(array_filter(array_column($l, 'loss_reason'))); arsort($c); $p[] = count($l) . ' עסקאות לא נסגרו השבוע' . ($c ? ', בעיקר: ' . array_key_first($c) : ''); }
  }
  if ($p) notice($ws, 'בוקר טוב, זה מה שמחכה לך', implode("\n", $p), './#tasks', $tag);
}
// ---------- meetings: a public page where a client picks a free hour ----------
const HOLIDAYS = '2027-04-21 2027-04-22 2027-04-27 2027-04-28 2027-05-12 2027-06-10 2027-06-11 2027-10-01 2027-10-02 2027-10-03 2027-10-10 2027-10-11 2027-10-15 2027-10-16 2027-10-22 2027-10-23 2028-04-10 2028-04-11 2028-04-16 2028-04-17 2028-05-02 2028-05-30 2028-05-31 2028-09-20 2028-09-21 2028-09-22 2028-09-29 2028-09-30 2028-10-04 2028-10-05 2028-10-11 2028-10-12 2029-03-30 2029-03-31 2029-04-05 2029-04-06 2029-04-19 2029-05-19 2029-05-20 2029-09-09 2029-09-10 2029-09-11 2029-09-18 2029-09-19 2029-09-23 2029-09-24 2029-09-30 2029-10-01';
const MEET_KINDS = ['phone' => 'שיחת טלפון', 'video' => 'שיחת וידאו', 'office' => 'פגישה במשרד'];
function book_of(string $ws): array {
  $q = db()->prepare('SELECT book FROM workspaces WHERE id=?'); $q->execute([$ws]); $b = json_decode((string)$q->fetchColumn(), true) ?: [];
  return $b + ['on' => 0, 'days' => ['0' => ['09:00', '17:00'], '1' => ['09:00', '17:00'], '2' => ['09:00', '17:00'], '3' => ['09:00', '17:00'], '4' => ['09:00', '17:00']], 'mins' => 30, 'gap' => 15, 'lead' => 4, 'ahead' => 21, 'kinds' => ['phone', 'video', 'office'], 'place' => 'אלי הורוביץ 27, קומה 1, רחובות', 'off' => [], 'hol' => 1, 'ics' => ''];
}
function book_save(string $ws, array $b): void { db()->prepare('UPDATE workspaces SET book=? WHERE id=?')->execute([json_encode($b, JSON_UNESCAPED_UNICODE), $ws]); }
function ics_url_ok(string $u): bool { return preg_match('#^https://calendar\.google\.com/calendar/ical/[^\s"\'<>]{5,300}/basic\.ics$#', $u) === 1; }
function ics_time(string $v, string $par): ?int {
  try {
    if (preg_match('/^\d{8}$/', $v)) return (new DateTime($v, new DateTimeZone('Asia/Jerusalem')))->getTimestamp();
    if (!preg_match('/^(\d{8})T(\d{6})(Z?)$/', $v, $m)) return null;
    $tz = $m[3] ? 'UTC' : (preg_match('/TZID="?([^;:"]+)/', $par, $z) ? $z[1] : 'Asia/Jerusalem'); if (!in_array($tz, timezone_identifiers_list(DateTimeZone::ALL_WITH_BC), true)) $tz = 'Asia/Jerusalem';
    return DateTime::createFromFormat('Ymd His', $m[1] . ' ' . $m[2], new DateTimeZone($tz))->getTimestamp();
  } catch (Throwable $e) { return null; }
}
// The busy hours between two moments, from a calendar's private address. Titles and people are never read or kept.
function ics_busy(string $txt, int $from, int $to): array {
  $txt = preg_replace("/\r?\n[ \t]/", '', $txt); $ev = []; $cur = null;
  foreach (preg_split('/\r?\n/', $txt) as $l) {
    if ($l === 'BEGIN:VEVENT') { $cur = ['ex' => []]; continue; }
    if ($l === 'END:VEVENT') { if ($cur !== null) $ev[] = $cur; $cur = null; continue; }
    if ($cur === null || !preg_match('/^([A-Z-]+)((?:;[^:"]*(?:"[^"]*")?[^:"]*)*):(.*)$/', $l, $m)) continue;
    [$x, $k, $par, $v] = $m;
    if ($k === 'DTSTART') { $cur['s'] = ics_time($v, $par); $cur['all'] = strlen($v) === 8; $cur['tz'] = preg_match('/TZID="?([^;:"]+)/', $par, $z) ? $z[1] : (str_ends_with($v, 'Z') ? 'UTC' : 'Asia/Jerusalem'); }
    elseif ($k === 'DTEND') $cur['e'] = ics_time($v, $par);
    elseif ($k === 'DURATION' && preg_match('/^P(?:(\d+)W)?(?:(\d+)D)?(?:T(?:(\d+)H)?(?:(\d+)M)?)?/', $v, $d)) $cur['dur'] = (int)($d[1] ?? 0) * 604800 + (int)($d[2] ?? 0) * 86400 + (int)($d[3] ?? 0) * 3600 + (int)($d[4] ?? 0) * 60;
    elseif ($k === 'RRULE') { parse_str(str_replace(';', '&', $v), $r); $cur['r'] = $r; }
    elseif ($k === 'EXDATE') foreach (explode(',', $v) as $y) $cur['ex'][] = ics_time($y, $par);
    elseif ($k === 'RECURRENCE-ID') $cur['rid'] = ics_time($v, $par);
    elseif ($k === 'UID') $cur['uid'] = $v;
    elseif ($k === 'STATUS' || $k === 'TRANSP') $cur[$k] = $v;
  }
  $moved = []; foreach ($ev as $e) if (isset($e['rid'], $e['uid'])) $moved[$e['uid']][$e['rid']] = 1;
  $out = []; $WD = ['SU', 'MO', 'TU', 'WE', 'TH', 'FR', 'SA'];
  foreach ($ev as $e) {
    if (empty($e['s']) || ($e['STATUS'] ?? '') === 'CANCELLED' || ($e['TRANSP'] ?? '') === 'TRANSPARENT') continue;
    $dur = isset($e['e']) ? max(0, $e['e'] - $e['s']) : ($e['dur'] ?? ($e['all'] ? 86400 : 0)); if (!$dur) continue;
    $put = function (int $s) use (&$out, $dur, $from, $to) { if ($s < $to && $s + $dur > $from) $out[] = [$s, $s + $dur]; };
    if (empty($e['r'])) { $put($e['s']); continue; }
    $r = $e['r']; $f = $r['FREQ'] ?? ''; $iv = max(1, (int)($r['INTERVAL'] ?? 1)); $cnt = (int)($r['COUNT'] ?? 0); $until = isset($r['UNTIL']) ? (ics_time($r['UNTIL'], '') ?? $to) + (strlen($r['UNTIL']) === 8 ? 86399 : 0) : PHP_INT_MAX;
    $by = array_filter(explode(',', $r['BYDAY'] ?? '')); $md = array_map('intval', array_filter(explode(',', $r['BYMONTHDAY'] ?? ''))); $mo = array_map('intval', array_filter(explode(',', $r['BYMONTH'] ?? '')));
    try { $tz = new DateTimeZone($e['tz']); } catch (Throwable $x) { $tz = new DateTimeZone('Asia/Jerusalem'); }
    $d = (new DateTime('@' . $e['s']))->setTimezone($tz); $s0 = clone $d; $wks = array_search($r['WKST'] ?? 'MO', $WD, true) ?: 0; $wk0 = (clone $s0)->modify('-' . (((int)$s0->format('w') - $wks + 7) % 7) . ' days')->setTime(12, 0); $n = 0;
    for ($i = 0; $i < 11000; $i++, $d->modify('+1 day')) {
      $t = $d->getTimestamp(); if ($t >= $to || $t > $until || ($cnt && $n >= $cnt)) break;
      $w = $WD[(int)$d->format('w')]; $dom = (int)$d->format('j'); $last = (int)$d->format('t'); $mdiff = ((int)$d->format('Y') - (int)$s0->format('Y')) * 12 + (int)$d->format('n') - (int)$s0->format('n');
      $nth = function () use ($by, $w, $dom, $last) { foreach ($by as $b) { if (substr($b, -2) !== $w) continue; $k = (int)substr($b, 0, -2); if (!$k || ($k > 0 && (int)ceil($dom / 7) === $k) || ($k < 0 && (int)ceil(($last - $dom + 1) / 7) === -$k)) return true; } return false; };
      $okd = $md ? in_array($dom, $md, true) || in_array($dom - $last - 1, $md, true) : ($by ? $nth() : $dom === (int)$s0->format('j'));
      if (isset($r['BYSETPOS']) && $by && $f === 'MONTHLY') { $c = []; for ($z = 1; $z <= $last; $z++) if (in_array($WD[(int)(clone $d)->setDate((int)$d->format('Y'), (int)$d->format('n'), $z)->format('w')], $by, true)) $c[] = $z; $p = (int)$r['BYSETPOS']; $okd = ($p > 0 ? ($c[$p - 1] ?? 0) : ($c[count($c) + $p] ?? 0)) === $dom; }
      if ($f === 'DAILY') $hit = $i % $iv === 0 && (!$by || in_array($w, $by, true));
      elseif ($f === 'WEEKLY') $hit = intdiv((int)round(((clone $d)->setTime(12, 0)->getTimestamp() - $wk0->getTimestamp()) / 86400), 7) % $iv === 0 && ($by ? in_array($w, $by, true) : $w === $WD[(int)$s0->format('w')]);
      elseif ($f === 'MONTHLY') $hit = $mdiff % $iv === 0 && $okd;
      elseif ($f === 'YEARLY') $hit = $mdiff % (12 * $iv) === 0 || $mo ? ((int)$d->format('Y') - (int)$s0->format('Y')) % $iv === 0 && in_array((int)$d->format('n'), $mo ?: [(int)$s0->format('n')], true) && $okd : false;
      else $hit = $i === 0;
      if ($mo && $f !== 'YEARLY' && !in_array((int)$d->format('n'), $mo, true)) $hit = false;
      if (!$hit) continue;
      $n++; if (in_array($t, $e['ex'], true) || isset($moved[$e['uid'] ?? ''][$t])) continue;
      $put($t);
    }
  }
  return $out;
}
// Reads the calendar at most every 3 minutes. If Google does not answer, the last copy is used and the error is shown to the owner.
function cal_busy(array $b, int $from, int $to, bool $fresh = false): array {
  if (!$b['ics']) return [];
  $f = DB_DIR . '/calendar.ics'; $h = DB_DIR . '/calendar.json'; $st = is_file($h) ? (json_decode((string)file_get_contents($h), true) ?: []) : []; $same = ($st['k'] ?? '') === hash('sha256', $b['ics']);
  if ($fresh || !$same || ($st['try'] ?? 0) < time() - 180) {
    $ch = curl_init(getenv('MULA_ICS') ?: $b['ics']); curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 4, CURLOPT_TIMEOUT => 10, CURLOPT_FOLLOWLOCATION => false]);
    $x = curl_exec($ch); $ok = curl_getinfo($ch, CURLINFO_HTTP_CODE) === 200 && is_string($x) && str_contains($x, 'BEGIN:VCALENDAR'); curl_close($ch);
    if ($ok) { file_put_contents($f, $x, LOCK_EX); @chmod($f, 0600); $st['ok'] = time(); } elseif (!$same) { @unlink($f); $st = []; }
    $st = ['k' => hash('sha256', $b['ics']), 'try' => time(), 'ok' => $st['ok'] ?? 0, 'err' => $ok ? 0 : 1]; file_put_contents($h, json_encode($st), LOCK_EX); @chmod($h, 0600);
  }
  return is_file($f) ? ics_busy((string)file_get_contents($f), $from, $to) : [];
}
function cal_state(): array { $h = DB_DIR . '/calendar.json'; return is_file($h) ? (json_decode((string)file_get_contents($h), true) ?: []) : []; }
// Free hours: working hours, minus meetings, timed tasks, the calendar, holidays and days off.
function book_slots(string $ws, array $b, string $skip = ''): array {
  $now = time(); $end = strtotime('today +' . ((int)$b['ahead'] + 1) . ' days'); $busy = cal_busy($b, $now, $end); $pdo = db();
  $q = $pdo->prepare("SELECT start_at, mins FROM meetings WHERE workspace_id=? AND status='ok' AND start_at>=? AND id<>?"); $q->execute([$ws, date('Y-m-d'), $skip]);
  foreach ($q->fetchAll() as $m) { $s = strtotime($m['start_at']); $busy[] = [$s, $s + $m['mins'] * 60]; }
  $q = $pdo->prepare("SELECT due_date, due_time FROM tasks WHERE workspace_id=? AND done=0 AND due_time<>'' AND due_date>=?"); $q->execute([$ws, date('Y-m-d')]);
  foreach ($q->fetchAll() as $t) if ($s = strtotime($t['due_date'] . ' ' . $t['due_time'])) $busy[] = [$s, $s + 1800];
  $off = array_flip(array_merge($b['off'] ?: [], $b['hol'] ? explode(' ', HOLIDAYS) : [])); $res = []; $len = $b['mins'] * 60; $gap = $b['gap'] * 60; $min = $now + $b['lead'] * 3600;
  for ($i = 0; $i <= $b['ahead']; $i++) {
    $day = date('Y-m-d', strtotime("today +$i days")); $h = $b['days'][date('w', strtotime($day))] ?? null; if (!$h || isset($off[$day])) continue;
    $l = []; $to = strtotime("$day $h[1]");
    for ($s = strtotime("$day $h[0]"); $s + $len <= $to; $s += 1800) {
      if ($s < $min) continue; $ok = true;
      foreach ($busy as [$x, $y]) if ($s < $y + $gap && $s + $len + $gap > $x) { $ok = false; break; }
      if ($ok) $l[] = date('H:i', $s);
    }
    if ($l) $res[] = ['d' => $day, 't' => $l];
  }
  return $res;
}
function he_when(string $at): string { $t = strtotime($at); return 'יום ' . ['ראשון', 'שני', 'שלישי', 'רביעי', 'חמישי', 'שישי', 'שבת'][(int)date('w', $t)] . ', ' . date('j.n', $t) . ' בשעה ' . date('H:i', $t); }

// ---------- open payments: read from SUMIT, grouped by client ----------
function sumit_post(string $path, array $payload, int $timeout = 25): ?array {
  $c = cfg(); if (empty($c['sumit_key'])) return null;
  $payload['Credentials'] = ['CompanyID' => (int)$c['sumit_company'], 'APIKey' => $c['sumit_key']];
  $ch = curl_init((getenv('MULA_SUMIT') ?: 'https://api.sumit.co.il/') . $path . '/');
  curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $timeout, CURLOPT_POST => true, CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json'], CURLOPT_POSTFIELDS => json_encode($payload)]);
  $raw = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch); $j = $code === 200 ? json_decode((string)$raw, true) : null;
  return is_array($j) && ($j['Status'] ?? 1) === 0 ? $j : null;
}
function sumit_docs(bool $fresh = false): ?array {
  $f = DB_DIR . '/sumit-docs.json'; $c = is_file($f) ? json_decode((string)file_get_contents($f), true) : null;
  if (!$fresh && $c && $c['t'] > time() - 900) return $c;
  $all = []; $start = 0;
  for ($i = 0; $i < 5; $i++) {
    $j = sumit_post('accounting/documents/list', ['DocumentTypes' => [0, 1, 2, 3, 5, 6, 7, 13], 'DateFrom' => date('Y-m-01', strtotime('first day of -17 months')) . 'T00:00:00', 'DateTo' => date('Y-m-d', time() + 86400) . 'T00:00:00', 'Paging' => ['StartIndex' => $start, 'PageSize' => 1000]]);
    if (!$j) return null; // never remind from a partial or an old list
    foreach ($j['Data']['Documents'] ?? [] as $d) if (empty($d['IsDraft'])) $all[] = ['id' => (string)$d['DocumentID'], 'no' => $d['DocumentNumber'] ?? '', 'type' => (int)$d['Type'], 'date' => substr((string)$d['Date'], 0, 10), 'due' => substr((string)($d['DueDate'] ?? ''), 0, 10), 'cust' => trim((string)($d['CustomerName'] ?? '')) ?: 'ללא שם', 'val' => (float)($d['DocumentValue'] ?? 0), 'closed' => $d['IsClosed'] ?? null, 'pay' => (string)($d['DocumentPaymentURL'] ?? ''), 'pdf' => (string)($d['DocumentDownloadURL'] ?? '')];
    if (empty($j['Data']['HasNextPage'])) break; $start += 1000;
  }
  $c = ['t' => time(), 'd' => $all]; file_put_contents($f, json_encode($c, JSON_UNESCAPED_UNICODE), LOCK_EX); @chmod($f, 0600); return $c;
}
// The same rule as the finance screen: a later receipt of the same client covers the oldest open document first, up to 180 days.
function open_docs(array $docs): array {
  $rc = []; usort($docs, fn($a, $b) => strcmp($a['date'], $b['date'])); foreach ($docs as $x) if (in_array($x['type'], [1, 2], true)) $rc[$x['cust']][] = ['t' => strtotime($x['date']), 'left' => $x['val']];
  $out = [];
  foreach ($docs as $d) {
    if (!in_array($d['type'], [0, 3, 13], true) || $d['closed'] !== false) continue;
    $need = $d['val']; $t0 = strtotime($d['date']);
    foreach ($rc[$d['cust']] ?? [] as $k => $r) { if ($need <= 0.5) break; if ($r['left'] <= 0.5 || $r['t'] < $t0 || $r['t'] > $t0 + 180 * 86400 + 3600) continue; $take = min($r['left'], $need); $rc[$d['cust']][$k]['left'] -= $take; $need -= $take; }
    if ($need <= max(1, $d['val'] * 0.01)) continue;
    $out[] = $d + ['open' => round($need, 2), 'age' => (int)floor((strtotime('today') - strtotime($d['due'] ?: $d['date'])) / 86400)];
  }
  return $out;
}
function norm_name(string $s): string { return trim(preg_replace('/\s+/u', ' ', preg_replace('/[^\p{L}\p{N} ]+/u', ' ', str_replace(['בע"מ', 'בע״מ', "בע'מ", 'בעמ'], ' ', mb_strtolower($s))))); }
function debts(string $ws, bool $fresh = false): ?array {
  $c = sumit_docs($fresh); if (!$c) return null; $pdo = db();
  $g = function ($sql) use ($pdo, $ws) { $q = $pdo->prepare($sql); $q->execute([$ws]); return $q->fetchAll(); };
  $skip = array_column($g('SELECT doc_id, at FROM debt_skip WHERE workspace_id=?'), 'at', 'doc_id'); $st = array_column($g('SELECT * FROM debts WHERE workspace_id=?'), null, 'cust');
  $nm = []; foreach ($g('SELECT id, biz, name FROM contacts WHERE workspace_id=?') as $x) foreach (array_unique([norm_name($x['biz']), norm_name((string)$x['name'])]) as $k) if (mb_strlen($k) > 2) $nm[$k][] = $x['id'];
  $R = []; $hid = [];
  foreach (open_docs($c['d']) as $d) {
    if (isset($skip[$d['id']])) { $hid[] = $d; continue; }
    if (!isset($R[$d['cust']])) { $s = $st[$d['cust']] ?? []; $m = $nm[norm_name($d['cust'])] ?? []; $R[$d['cust']] = ['cust' => $d['cust'], 'cid' => ($s['contact_id'] ?? '') ?: (count($m) === 1 ? $m[0] : ''), 'n' => (int)($s['n'] ?? 0), 'at' => $s['at'] ?? '', 'promise' => $s['promise'] ?? '', 'stop' => (int)($s['stop'] ?? 0), 'note' => $s['note'] ?? '', 'sum' => 0, 'age' => 0, 'docs' => []]; }
    $R[$d['cust']]['docs'][] = $d; $R[$d['cust']]['sum'] += $d['open']; $R[$d['cust']]['age'] = max($R[$d['cust']]['age'], $d['age']);
  }
  $today = date('Y-m-d');
  foreach ($R as &$r) { // the same client, only the newest debt counts for how many reminders were sent
    $next = $r['at'] ? date('Y-m-d', strtotime(substr($r['at'], 0, 10) . ' +7 days')) : date('Y-m-d', strtotime('today ' . (7 - $r['age']) . ' days')); if ($r['promise']) $next = max($next, date('Y-m-d', strtotime($r['promise'] . ' +1 day')));
    $r['next'] = $next; $r['due'] = !$r['stop'] && $next <= $today;
  } unset($r);
  usort($R, fn($a, $b) => [$b['due'], $b['sum']] <=> [$a['due'], $a['sum']]);
  return ['t' => $c['t'], 'list' => $R, 'hidden' => $hid];
}

// ---------- a copy of the data outside this server: an encrypted file, to the owner's own mailbox ----------
function backup_zip(string $pass): ?string {
  if (!class_exists('ZipArchive') || !method_exists('ZipArchive', 'setEncryptionName') || strlen($pass) < 8) return null;
  if (!backup_db()) return null; $src = DB_DIR . '/backups/crm-' . date('Y-m-d') . '.sqlite'; $f = DB_DIR . '/backups/out-' . bin2hex(random_bytes(6)) . '.zip';
  $tmp = $f . '.db'; db()->exec('VACUUM INTO ' . db()->quote($tmp)); // the state right now, not this morning's
  $z = new ZipArchive(); if ($z->open($f, ZipArchive::CREATE) !== true) { @unlink($tmp); return null; }
  $n = 'mula-crm-' . date('Y-m-d') . '.sqlite'; $ok = $z->addFile($tmp, $n) && $z->setEncryptionName($n, ZipArchive::EM_AES_256, $pass); $ok = $z->close() && $ok; @unlink($tmp);
  if (!$ok) { @unlink($f); return null; } @chmod($f, 0600); return $f;
}
function backup_mail(): bool {
  $c = cfg(); $to = $c['owner_emails'][0] ?? ''; if (!$to || empty($c['backup_pass'])) return false; $f = backup_zip((string)$c['backup_pass']); if (!$f) return false;
  $raw = (string)file_get_contents($f); @unlink($f); if (strlen($raw) > 18 * 1048576) { error_log('mulacrm backup: too big for mail'); return false; }
  $b = 'b' . bin2hex(random_bytes(12)); $name = 'mula-crm-' . date('Y-m-d') . '.zip';
  $h = '<div dir="rtl" style="font-family:Arial,sans-serif;background:#F4F2F7;padding:24px"><div style="max-width:520px;margin:auto;background:#fff;border-radius:16px;overflow:hidden"><div style="background:linear-gradient(120deg,#5A1FA8,#C72C7C,#F2522A);color:#fff;padding:18px 22px;font-weight:bold;letter-spacing:1px">MULA DIGITAL</div><div style="padding:22px;font-size:16px;line-height:1.7;color:#16121F"><b>הגיבוי של מערכת הלקוחות, ' . date('j.n.Y') . '</b><br>הקובץ המצורף מכיל את כל הלקוחות, העסקאות, ההצעות והפגישות. הוא נעול בסיסמת הגיבוי שבחרת.<br>לא צריך לעשות איתו כלום, רק להשאיר את המייל בתיבה.</div><div style="padding:14px 22px;background:#F8F6FB;font-size:13px;color:#6B6580">muladigital.co.il · 050-8249824</div></div></div>';
  $body = "--$b\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($h)) . "--$b\r\nContent-Type: application/zip; name=\"$name\"\r\nContent-Transfer-Encoding: base64\r\nContent-Disposition: attachment; filename=\"$name\"\r\n\r\n" . chunk_split(base64_encode($raw)) . "--$b--";
  $hdr = "MIME-Version: 1.0\r\nContent-Type: multipart/mixed; boundary=\"$b\"\r\nFrom: =?UTF-8?B?" . base64_encode('מולה דיגיטל') . "?= <crm@muladigital.co.il>\r\nDate: " . date('r') . "\r\nMessage-ID: <" . bin2hex(random_bytes(8)) . "@muladigital.co.il>";
  $ok = @mail($to, '=?UTF-8?B?' . base64_encode('גיבוי מערכת הלקוחות ' . date('j.n.Y')) . '?=', $body, $hdr, '-f crm@muladigital.co.il');
  cfg_save($ok ? ['backup_at' => now(), 'backup_err' => 0] : ['backup_err' => 1]); return $ok;
}
function backup_out(): void {
  foreach (glob(DB_DIR . '/backups/out-*') ?: [] as $x) if (filemtime($x) < time() - 3600) @unlink($x);
  $c = cfg(); if (empty($c['backup_pass'])) return; $gap = ($c['backup_every'] ?? 'week') === 'day' ? 1 : 7;
  if (empty($c['backup_at']) || strtotime($c['backup_at']) < time() - $gap * 86400 + 5400) backup_mail();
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

// ---------- meetings: what the client's page may ask, with no login ----------
if (in_array($action, ['book_info', 'book', 'book_cancel'], true)) {
  $pdo = db(); $W = (string)$pdo->query('SELECT id FROM workspaces ORDER BY created_at LIMIT 1')->fetchColumn(); if (!$W) out(['error' => 'closed'], 404);
  $B = book_of($W); $b = $action === 'book_info' ? [] : body(); $tok = (string)($action === 'book_info' ? ($_GET['m'] ?? '') : ($b['m'] ?? '')); $M = null;
  if ($tok !== '') { if (preg_match('/^[a-f0-9]{24}$/', $tok)) { $q = $pdo->prepare('SELECT * FROM meetings WHERE token=? AND workspace_id=?'); $q->execute([$tok, $W]); $M = $q->fetch() ?: null; } if (!$M) out(['error' => 'not_found'], 404); }
  $pub = fn($m) => ['at' => $m['start_at'], 'mins' => (int)$m['mins'], 'kind' => $m['kind'], 'name' => $m['name'], 'status' => $m['status'], 'past' => strtotime($m['start_at']) < time(), 'm' => $m['token']];
  $kinds = array_intersect_key(MEET_KINDS, array_flip($B['kinds']));
  if ($action === 'book_info') { $res = ['on' => (int)$B['on'], 'mins' => (int)$B['mins'], 'kinds' => $kinds, 'place' => in_array('office', $B['kinds'], true) || ($M && $M['kind'] === 'office') ? $B['place'] : '', 'days' => $B['on'] ? book_slots($W, $B, $M['id'] ?? '') : []]; if ($M) $res['meet'] = $pub($M); out($res); }
  csrf(); // the page's own header, so another site cannot post here
  $pdo->prepare('DELETE FROM login_attempts WHERE at < ?')->execute([time() - 900]);
  $n = $pdo->prepare('SELECT COUNT(*) FROM login_attempts WHERE ip=?'); $n->execute(['b:' . ip()]); if ((int)$n->fetchColumn() >= 10) out(['error' => 'too_many'], 429);
  $pdo->prepare('INSERT INTO login_attempts(ip,at) VALUES(?,?)')->execute(['b:' . ip(), time()]);
  $ev = fn(string $c, string $k, string $t, string $msg = '') => $pdo->prepare('INSERT INTO events(id,workspace_id,contact_id,kind,text,data,created_at) VALUES(?,?,?,?,?,?,?)')->execute([uuid(), $W, $c, $k, $t, json_encode(['message' => $msg], JSON_UNESCAPED_UNICODE), now()]);
  if ($action === 'book_cancel') {
    if (!$M) out(['error' => 'not_found'], 404); if (strtotime($M['start_at']) < time()) out(['error' => 'past'], 409);
    if ($M['status'] === 'ok') { $pdo->prepare("UPDATE meetings SET status='cancelled' WHERE id=?")->execute([$M['id']]); $ev($M['contact_id'], 'meet_cancel', 'הפגישה בוטלה על ידי הלקוח: ' . he_when($M['start_at'])); notice($W, 'פגישה בוטלה', $M['name'] . ', ' . he_when($M['start_at']), './#cal', 'meet-' . $M['id']); }
    out(['ok' => true]);
  }
  if (!$B['on']) out(['error' => 'closed'], 409);
  $s = fn($k, $n = 100) => trim(preg_replace('/[\x00-\x09\x0B-\x1F]/u', '', mb_substr((string)($b[$k] ?? ''), 0, $n)));
  if ($s('site') !== '') out(['ok' => true]); // a hidden field only robots fill
  $at = $s('at', 16); if (!preg_match('/^(\d{4}-\d{2}-\d{2}) (\d{2}:\d{2})$/', $at, $mm)) out(['error' => 'bad'], 400);
  if ($M) { if ($M['status'] !== 'ok' || strtotime($M['start_at']) < time()) out(['error' => 'past'], 409); $kind = $M['kind']; }
  else {
    $name = $s('name', 80); $phone = $s('phone', 24); $dg = preg_replace('/\D/', '', $phone); if (str_starts_with($dg, '972')) $dg = '0' . substr($dg, 3); $email = $s('email', 120); $note = $s('note', 1000); $kind = $s('kind', 10); $biz = $s('biz', 80);
    if (mb_strlen($name) < 2) out(['error' => 'name'], 400); if (!preg_match('/^0\d{8,9}$/', $dg)) out(['error' => 'phone'], 400); if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) out(['error' => 'email'], 400); if (!isset($kinds[$kind])) out(['error' => 'kind'], 400);
  }
  cal_busy($B, time(), time() + 60); // read the calendar before taking the lock
  $pdo->exec('BEGIN IMMEDIATE'); // two people cannot take the same hour
  $free = false; foreach (book_slots($W, $B, $M['id'] ?? '') as $d) if ($d['d'] === $mm[1] && in_array($mm[2], $d['t'], true)) $free = true;
  if (!$free) { $pdo->exec('ROLLBACK'); out(['error' => 'taken'], 409); }
  if ($M) {
    $pdo->prepare('UPDATE meetings SET start_at=?, mins=? WHERE id=?')->execute([$at, $B['mins'], $M['id']]); $ev($M['contact_id'], 'meet_new', 'הלקוח העביר את הפגישה ל' . he_when($at)); $pdo->exec('COMMIT');
    notice($W, 'פגישה הועברה', $M['name'] . ', עכשיו ב' . he_when($at), './#cal', 'meet-' . $M['id']); out(['ok' => true, 'meet' => $pub(['start_at' => $at, 'mins' => $B['mins']] + $M)]);
  }
  $q = $pdo->prepare("SELECT COUNT(*) FROM meetings WHERE workspace_id=? AND status='ok' AND start_at>? AND phone_digits=?"); $q->execute([$W, date('Y-m-d H:i'), $dg]); if ((int)$q->fetchColumn() >= 2) { $pdo->exec('ROLLBACK'); out(['error' => 'many'], 409); }
  $q = $pdo->prepare("SELECT id FROM contacts WHERE workspace_id=? AND substr(phone_digits,-9)=? AND length(phone_digits)>=9 LIMIT 1"); $q->execute([$W, substr($dg, -9)]); $cid = $q->fetchColumn() ?: null; $new = !$cid; $when = he_when($at); $kt = MEET_KINDS[$kind];
  if ($new) {
    $cid = uuid(); $pdo->prepare('INSERT INTO contacts(id,workspace_id,biz,name,phone,phone_digits,email,source,notes,created_at) VALUES(?,?,?,?,?,?,?,?,?,?)')->execute([$cid, $W, $biz ?: $name, $name, $phone, $dg, $email, 'קביעת פגישה', $note, now()]);
    $pdo->prepare('INSERT INTO deals(id,workspace_id,contact_id,stage,next_step,next_date,details,created_at) VALUES(?,?,?,2,?,?,?,?)')->execute([uuid(), $W, $cid, $kt . ' שנקבעה דרך הקישור', $mm[1], $note !== '' ? "מה כתב כשקבע:\n" . $note : '', now()]);
  } else {
    $q = $pdo->prepare('SELECT id, stage FROM deals WHERE contact_id=? AND stage<2 ORDER BY created_at DESC LIMIT 1'); $q->execute([$cid]);
    if ($d = $q->fetch()) { $pdo->prepare('UPDATE deals SET stage=2, next_step=?, next_date=? WHERE id=?')->execute([$kt . ' שנקבעה דרך הקישור', $mm[1], $d['id']]); $ev($cid, 'note', 'עבר משלב "' . ['ליד חדש', 'נוצר קשר'][(int)$d['stage']] . '" לשלב "פגישה או אבחון"'); }
  }
  $id = uuid(); $t = bin2hex(random_bytes(12));
  $pdo->prepare("INSERT INTO meetings(id,workspace_id,contact_id,token,start_at,mins,kind,name,phone,phone_digits,email,note,status,created_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,'ok',?)")->execute([$id, $W, $cid, $t, $at, $B['mins'], $kind, $name, $phone, $dg, $email, $note, now()]);
  $ev($cid, 'meet_new', 'נקבעה ' . $kt . ' דרך הקישור: ' . $when, $note); $pdo->exec('COMMIT');
  audit($W, null, 'הלקוח: ' . $name, 'add', 'קבע פגישה דרך הקישור', $biz ?: $name, $when);
  notice($W, 'נקבעה פגישה', ($biz ?: $name) . ' · ' . $kt . "\n" . $when, './#cal', 'meet-' . $id);
  out(['ok' => true, 'meet' => ['at' => $at, 'mins' => (int)$B['mins'], 'kind' => $kind, 'name' => $name, 'status' => 'ok', 'past' => false, 'm' => $t]]);
}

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
    if ($k === 'phone_digits' || $k === 'fu' || $k === 'rev' || !array_key_exists($k, $old)) continue;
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
// ---------- meetings, open payments and backups: owner side ----------
function meet_rows(string $ws): array { $q = db()->prepare("SELECT id,contact_id,token,start_at,mins,kind,name,phone,email,note,status,gcal FROM meetings WHERE workspace_id=? AND start_at>=? ORDER BY start_at"); $q->execute([$ws, date('Y-m-d', strtotime('-60 days'))]); return $q->fetchAll(); }
function book_pub(string $ws): array { $b = book_of($ws); $s = cal_state(); $b['cal'] = $b['ics'] ? 1 : 0; $b['cal_ok'] = $b['ics'] ? (int)($s['ok'] ?? 0) : 0; $b['cal_err'] = $b['ics'] ? (int)($s['err'] ?? 0) : 0; unset($b['ics']); return $b; }
if ($action === 'book_set') {
  csrf(); if (!$owner) out(['error' => 'owner'], 403); $b = body(); $o = book_of($ws); $n = fn($k, $a, $z) => max($a, min($z, (int)($b[$k] ?? $o[$k]))); $days = [];
  foreach ((array)($b['days'] ?? []) as $k => $h) if (preg_match('/^[0-6]$/', (string)$k) && is_array($h) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string)($h[0] ?? '')) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string)($h[1] ?? '')) && $h[0] < $h[1]) $days[(string)$k] = [$h[0], $h[1]];
  $kinds = array_values(array_intersect(array_keys(MEET_KINDS), (array)($b['kinds'] ?? []))); if (!empty($b['on']) && (!$days || !$kinds)) out(['error' => 'empty'], 400);
  $ics = $o['ics']; if (!empty($b['ics_off'])) $ics = ''; elseif (trim((string)($b['ics'] ?? '')) !== '') { $ics = trim((string)$b['ics']); if (!ics_url_ok($ics)) out(['error' => 'ics'], 400); }
  $v = ['on' => empty($b['on']) ? 0 : 1, 'days' => $days ?: new stdClass(), 'mins' => $n('mins', 15, 120), 'gap' => $n('gap', 0, 60), 'lead' => $n('lead', 0, 168), 'ahead' => $n('ahead', 3, 60), 'kinds' => $kinds, 'place' => trim(mb_substr((string)($b['place'] ?? $o['place']), 0, 160)), 'off' => array_values(array_unique(array_filter((array)($b['off'] ?? []), fn($d) => is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && $d >= date('Y-m-d')))), 'hol' => empty($b['hol']) ? 0 : 1, 'ics' => $ics];
  if ($ics !== $o['ics']) { @unlink(DB_DIR . '/calendar.ics'); @unlink(DB_DIR . '/calendar.json'); if ($ics) { cal_busy($v + $o, time(), time() + 86400, true); if (!empty(cal_state()['err'])) out(['error' => 'ics_read'], 400); } }
  book_save($ws, $v); log_me('edit', 'עדכן את הגדרות הפגישות'); out(['ok' => true, 'book' => book_pub($ws)]);
}
if ($action === 'meet_save') {
  csrf(); if (!$owner) out(['error' => 'owner'], 403); $b = body(); $pdo = db(); $at = (string)($b['at'] ?? ''); $kind = (string)($b['kind'] ?? ''); if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $at) || !strtotime($at) || !isset(MEET_KINDS[$kind])) out(['error' => 'bad'], 400);
  $c = $pdo->prepare('SELECT * FROM contacts WHERE id=? AND workspace_id=?'); $c->execute([(string)($b['cid'] ?? ''), $ws]); $c = $c->fetch(); if (!$c) out(['error' => 'contact'], 400);
  $s0 = strtotime($at); $mins = max(10, min(480, (int)($b['mins'] ?? 30))); $id = (string)($b['id'] ?? ''); $hit = $pdo->prepare("SELECT name, start_at, mins FROM meetings WHERE workspace_id=? AND status='ok' AND id<>? AND substr(start_at,1,10)=?"); $hit->execute([$ws, $id, substr($at, 0, 10)]);
  if (empty($b['force'])) foreach ($hit->fetchAll() as $h) { $x = strtotime($h['start_at']); if ($s0 < $x + $h['mins'] * 60 && $s0 + $mins * 60 > $x) out(['error' => 'busy', 'with' => $h['name'], 'at' => substr($h['start_at'], 11)], 409); }
  $note = trim(mb_substr((string)($b['note'] ?? ''), 0, 1000)); $nm = $c['name'] ?: $c['biz'];
  if ($id) { $u = $pdo->prepare('UPDATE meetings SET start_at=?, mins=?, kind=?, note=? WHERE id=? AND workspace_id=?'); $u->execute([$at, $mins, $kind, $note, $id, $ws]); if (!$u->rowCount()) out(['error' => 'not_found'], 404); $t = 'הפגישה עודכנה: '; }
  else { $id = uuid(); $pdo->prepare("INSERT INTO meetings(id,workspace_id,contact_id,token,start_at,mins,kind,name,phone,phone_digits,email,note,status,created_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,'ok',?)")->execute([$id, $ws, $c['id'], bin2hex(random_bytes(12)), $at, $mins, $kind, $nm, $c['phone'], $c['phone_digits'], $c['email'], $note, now()]); $t = 'נקבעה ' . MEET_KINDS[$kind] . ': '; }
  $pdo->prepare("INSERT INTO events(id,workspace_id,contact_id,kind,text,data,created_by,created_at,st) VALUES(?,?,?,'note',?,'{}',?,?,'done')")->execute([uuid(), $ws, $c['id'], $t . he_when($at), $me['uid'], now()]);
  log_me('edit', rtrim($t, ': '), $c['biz'], he_when($at)); out(['ok' => true, 'id' => $id, 'meets' => meet_rows($ws)]);
}
if ($action === 'meet_set') {
  csrf(); if (!$owner) out(['error' => 'owner'], 403); $b = body(); $pdo = db(); $q = $pdo->prepare('SELECT * FROM meetings WHERE id=? AND workspace_id=?'); $q->execute([(string)($b['id'] ?? ''), $ws]); $m = $q->fetch(); if (!$m) out(['error' => 'not_found'], 404);
  if (isset($b['gcal'])) $pdo->prepare('UPDATE meetings SET gcal=? WHERE id=?')->execute([mb_substr((string)$b['gcal'], 0, 1000), $m['id']]);
  $st = (string)($b['status'] ?? ''); $T = ['cancelled' => 'הפגישה בוטלה: ', 'done' => 'הפגישה התקיימה: ', 'noshow' => 'הפגישה לא התקיימה: ', 'ok' => 'הפגישה חזרה ליומן: '];
  if (isset($T[$st]) && $st !== $m['status']) { $pdo->prepare('UPDATE meetings SET status=? WHERE id=?')->execute([$st, $m['id']]); $pdo->prepare("INSERT INTO events(id,workspace_id,contact_id,kind,text,data,created_by,created_at,st) VALUES(?,?,?,'note',?,'{}',?,?,'done')")->execute([uuid(), $ws, $m['contact_id'], $T[$st] . he_when($m['start_at']), $me['uid'], now()]); log_me('edit', rtrim($T[$st], ': '), $m['name'], he_when($m['start_at'])); }
  out(['ok' => true, 'meets' => meet_rows($ws)]);
}
if ($action === 'debts') { if (!$owner) out(['error' => 'owner'], 403); if (empty(cfg()['sumit_key'])) out(['off' => 1]); $d = debts($ws, !empty($_GET['fresh'])); if (!$d) out(['error' => 'sumit'], 502); out($d); }
if ($action === 'debt_set') {
  csrf(); if (!$owner) out(['error' => 'owner'], 403); $b = body(); $pdo = db();
  if (isset($b['doc'])) { $doc = mb_substr((string)$b['doc'], 0, 60); if (empty($b['on'])) $pdo->prepare('DELETE FROM debt_skip WHERE workspace_id=? AND doc_id=?')->execute([$ws, $doc]); else $pdo->prepare('INSERT OR REPLACE INTO debt_skip(workspace_id,doc_id,at) VALUES(?,?,?)')->execute([$ws, $doc, now()]); log_me('edit', empty($b['on']) ? 'החזיר מסמך לרשימת הגבייה' : 'סימן מסמך כשולם', mb_substr((string)($b['label'] ?? ''), 0, 120)); out(['ok' => true]); }
  $cust = mb_substr(trim((string)($b['cust'] ?? '')), 0, 200); if ($cust === '') out(['error' => 'bad'], 400);
  $q = $pdo->prepare('SELECT * FROM debts WHERE workspace_id=? AND cust=?'); $q->execute([$ws, $cust]); $o = $q->fetch() ?: ['contact_id' => '', 'n' => 0, 'at' => '', 'promise' => '', 'stop' => 0, 'note' => ''];
  if (isset($b['cid'])) { $c = $pdo->prepare('SELECT id FROM contacts WHERE id=? AND workspace_id=?'); $c->execute([(string)$b['cid'], $ws]); $o['contact_id'] = (string)$c->fetchColumn(); }
  foreach (['promise', 'at'] as $k) if (isset($b[$k]) && ($b[$k] === '' || preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$b[$k]))) $o[$k] = (string)$b[$k];
  if (isset($b['n'])) $o['n'] = max(0, min(99, (int)$b['n'])); if (isset($b['stop'])) $o['stop'] = $b['stop'] ? 1 : 0; if (isset($b['note'])) $o['note'] = mb_substr((string)$b['note'], 0, 300);
  $pdo->prepare('INSERT OR REPLACE INTO debts(workspace_id,cust,contact_id,n,at,promise,stop,note) VALUES(?,?,?,?,?,?,?,?)')->execute([$ws, $cust, $o['contact_id'], $o['n'], $o['at'], $o['promise'], $o['stop'], $o['note']]);
  log_me('edit', 'עדכן גבייה', $cust, (string)($b['log'] ?? '')); out(['ok' => true]);
}
if ($action === 'backup_info') { if (!$owner) out(['error' => 'owner'], 403); $c = cfg(); $l = glob(DB_DIR . '/backups/crm-*.sqlite') ?: []; sort($l); out(['local' => count($l), 'last' => $l ? substr(basename(end($l)), 4, 10) : '', 'set' => !empty($c['backup_pass']), 'auto' => (int)($c['backup_auto'] ?? 0), 'every' => $c['backup_every'] ?? 'week', 'at' => $c['backup_at'] ?? '', 'err' => (int)($c['backup_err'] ?? 0), 'to' => $c['owner_emails'][0] ?? '', 'can' => class_exists('ZipArchive') && method_exists('ZipArchive', 'setEncryptionName')]); }
if ($action === 'backup_save') {
  csrf(); if (!$owner) out(['error' => 'owner'], 403); $b = body(); $p = (string)($b['pass'] ?? ''); $a = ['backup_every' => ($b['every'] ?? '') === 'day' ? 'day' : 'week'];
  if (!empty($b['auto']) && empty(cfg()['backup_pass'])) { // the server makes its own key; nobody types it, and it goes to the owner in a mail of its own
    $abc = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789'; $p = ''; for ($i = 0; $i < 20; $i++) $p .= ($i && $i % 5 === 0 ? '-' : '') . $abc[random_int(0, strlen($abc) - 1)];
    cfg_save($a + ['backup_pass' => $p, 'backup_auto' => 1]); log_me('security', 'הפעיל גיבוי חיצוני');
    notify_owner('קוד לפתיחת הגיבויים של מערכת הלקוחות', 'זה הקוד שפותח את קובצי הגיבוי: ' . $p . ' . צריך אותו רק אם יום אחד יהיה צורך לשחזר. לא למחוק את המייל הזה.', base_url() . '/'); out(['ok' => true]);
  }
  if ($p !== '') { if (mb_strlen($p) < 10) out(['error' => 'weak'], 400); $a['backup_pass'] = $p; $a['backup_auto'] = 0; } elseif (empty(cfg()['backup_pass'])) out(['error' => 'weak'], 400);
  cfg_save($a); log_me('security', 'עדכן את הגיבוי החיצוני'); out(['ok' => true]);
}
if ($action === 'backup_key') { csrf(); if (!$owner) out(['error' => 'owner'], 403); log_me('security', 'הציג את קוד הגיבוי'); out(['key' => !empty(cfg()['backup_auto']) ? (string)(cfg()['backup_pass'] ?? '') : '']); }
if ($action === 'backup_send') { csrf(); if (!$owner) out(['error' => 'owner'], 403); $c = cfg(); if (!empty($c['backup_at']) && strtotime($c['backup_at']) > time() - 60) out(['error' => 'wait'], 429); if (!backup_mail()) out(['error' => 'send'], 500); log_me('security', 'שלח גיבוי למייל'); out(['ok' => true, 'to' => $c['owner_emails'][0] ?? '']); }
if ($action === 'backup_dl') {
  if (!$owner) out(['error' => 'owner'], 403); $p = (string)(cfg()['backup_pass'] ?? ''); $f = $p !== '' ? backup_zip($p) : null; if (!$f) out(['error' => 'pass'], 400); log_me('security', 'הוריד גיבוי');
  header('Content-Type: application/zip'); header('Content-Disposition: attachment; filename="mula-crm-' . date('Y-m-d') . '.zip"'); header('Content-Length: ' . filesize($f)); readfile($f); @unlink($f); exit;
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
  $res = ['me' => ['name' => $me['name'], 'email' => $me['email'], 'role' => $me['role']], 'auto' => auto_of($ws)]; if ($owner) $res += ['meets' => meet_rows($ws), 'book' => book_pub($ws)];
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
            $at = $vals['created_at'] ?? $old['created_at']; if (isset($vals['st']) && in_array($vals['st'], ['', 'done'], true) && $vals['st'] !== $old['st']) $pdo->prepare('UPDATE events SET st=? WHERE id=? AND workspace_id=?')->execute([$vals['st'], $row['id'], $ws]);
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
