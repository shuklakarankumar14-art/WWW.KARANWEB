<?php
/*
 * KeyGate — Key सिस्टम + Telegram बॉट (मालिक/Admin कमांड, Orders, Reports, Bot Hosting).
 * यह सिर्फ़ लाइब्रेरी है; पेज gate.php, shop.php, panel.php, hook.php इसे इस्तेमाल करते हैं।
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/ui.php';
require_once __DIR__ . '/lib_bot.php';

const KG_EMOJI = ['unused' => '🆕', 'active' => '✅', 'expired' => '⌛', 'revoked' => '🚫'];

/* ---------- KeyGate database ---------- */
function kg(): PDO
{
    static $p = null;
    if ($p !== null) return $p;
    if (!is_dir(dirname(KEYGATE_DB))) mkdir(dirname(KEYGATE_DB), 0750, true);
    $p = new PDO('sqlite:' . KEYGATE_DB, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $p->exec('PRAGMA busy_timeout=5000; PRAGMA journal_mode=WAL;');
    $p->exec("CREATE TABLE IF NOT EXISTS settings(k TEXT PRIMARY KEY, v TEXT);
        CREATE TABLE IF NOT EXISTS admins(tg_id INTEGER PRIMARY KEY, name TEXT, added_by INTEGER, created_at INTEGER);
        CREATE TABLE IF NOT EXISTS tg_users(tg_id INTEGER PRIMARY KEY, name TEXT, username TEXT, first_seen INTEGER, last_seen INTEGER);
        CREATE TABLE IF NOT EXISTS keys(id INTEGER PRIMARY KEY AUTOINCREMENT, code TEXT UNIQUE, duration INTEGER, price REAL DEFAULT 0, max_dev INTEGER DEFAULT 1, note TEXT, created_by INTEGER DEFAULT 0, created_at INTEGER, activated_at INTEGER, expires_at INTEGER, revoked INTEGER DEFAULT 0);
        CREATE TABLE IF NOT EXISTS sessions(id INTEGER PRIMARY KEY AUTOINCREMENT, key_id INTEGER, token TEXT UNIQUE, ip TEXT, ua TEXT, first_at INTEGER, last_at INTEGER);
        CREATE TABLE IF NOT EXISTS state(chat INTEGER PRIMARY KEY, step TEXT, data TEXT);
        CREATE TABLE IF NOT EXISTS attempts(ip TEXT, t INTEGER);
        CREATE TABLE IF NOT EXISTS plans(id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, dur INTEGER, price REAL DEFAULT 0, dev INTEGER DEFAULT 1);
        CREATE TABLE IF NOT EXISTS orders(id INTEGER PRIMARY KEY AUTOINCREMENT, code TEXT UNIQUE, plan_id INTEGER, name TEXT, contact TEXT, tg_id INTEGER DEFAULT 0, ref TEXT, status TEXT DEFAULT 'pending', key_code TEXT, created_at INTEGER);
        CREATE TABLE IF NOT EXISTS logs(id INTEGER PRIMARY KEY AUTOINCREMENT, t INTEGER, who TEXT, act TEXT);
        CREATE TABLE IF NOT EXISTS links(id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL, url TEXT NOT NULL, sort INTEGER DEFAULT 0, created_at INTEGER);");
    if (cfg('hook_secret') === '') setcfg('hook_secret', bin2hex(random_bytes(16)));
    return $p;
}

function q(string $sql, array $a = []): PDOStatement
{
    $s = kg()->prepare($sql);
    $s->execute($a);
    return $s;
}

function one(string $sql, array $a = []): ?array
{
    return q($sql, $a)->fetch() ?: null;
}

function all(string $sql, array $a = []): array
{
    return q($sql, $a)->fetchAll();
}

function val(string $sql, array $a = [])
{
    $r = q($sql, $a)->fetchColumn();
    return $r === false || $r === null ? 0 : $r;
}

function cfg(string $k, string $env = '', string $def = ''): string
{
    $r = one('SELECT v FROM settings WHERE k = ?', [$k]);
    if ($r && $r['v'] !== '') return (string)$r['v'];
    $e = $env !== '' ? getenv($env) : false;
    return ($e !== false && $e !== '') ? (string)$e : $def;
}

function setcfg(string $k, string $v): void
{
    q('INSERT INTO settings(k,v) VALUES(?,?) ON CONFLICT(k) DO UPDATE SET v = excluded.v', [$k, $v]);
}

function klog(string $who, string $act): void
{
    try {
        q('INSERT INTO logs(t,who,act) VALUES(?,?,?)', [time(), $who, mb_substr($act, 0, 200)]);
    } catch (Throwable $e) {
        error_log('[KeyGate] log: ' . $e->getMessage());
    }
}

/* ---------- Owner / Admin / Panel access ---------- */
function owner_id(): string
{
    return cfg('owner_id', 'TG_ADMIN_ID');
}

function is_owner($id): bool
{
    $o = owner_id();
    return $o !== '' && (string)$id === $o;
}

function is_tg_admin($id): bool
{
    return is_owner($id) || (bool)one('SELECT 1 FROM admins WHERE tg_id = ?', [(int)$id]);
}

function panel_pw_env(): string
{
    return (string)(getenv('KEYGATE_PASSWORD') ?: getenv('ADMIN_PASSWORD') ?: '');
}

function panel_pw_ok(string $in): bool
{
    $h = cfg('pw_hash');
    if ($h !== '') return password_verify($in, $h);
    $e = panel_pw_env();
    return $e !== '' && hash_equals($e, $in);
}

function admin_token(): string
{
    return hash_hmac('sha256', 'site-admin', cfg('hook_secret') . '|' . (cfg('pw_hash') ?: panel_pw_env()));
}

function is_site_admin(): bool
{
    return !empty($_COOKIE['kg_a']) && hash_equals(admin_token(), (string)$_COOKIE['kg_a']);
}

function set_admin_cookie(): void
{
    setcookie('kg_a', admin_token(), ['expires' => time() + 2592000, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax', 'secure' => is_https()]);
}

/** Admin = Panel पासवर्ड से आया, या site पर admin अकाउंट */
function is_admin_user(): bool
{
    if (is_site_admin()) return true;
    $u = current_user();
    return $u !== null && (int)$u['is_admin'] === 1;
}

/* ---------- Keys ---------- */
function kstat(array $k): string
{
    if ((int)$k['revoked'] === 1) return 'revoked';
    if (empty($k['activated_at'])) return 'unused';
    if (!empty($k['expires_at']) && (int)$k['expires_at'] <= time()) return 'expired';
    return 'active';
}

function parse_dur(string $s): ?int
{
    $s = strtolower(trim($s));
    if (in_array($s, ['life', 'lifetime', 'forever', '0'], true)) return 0;
    if (!preg_match('/^(\d+)\s*(min|m|hr|h|d|w|mo|y)$/', $s, $m)) return null;
    $u = ['m' => 60, 'min' => 60, 'h' => 3600, 'hr' => 3600, 'd' => 86400, 'w' => 604800, 'mo' => 2592000, 'y' => 31536000];
    $v = (int)$m[1] * $u[$m[2]];
    return $v > 0 ? $v : null;
}

function fmt_dur(int $s): string
{
    if ($s <= 0) return 'Lifetime ♾️';
    $d = intdiv($s, 86400);
    $h = intdiv($s % 86400, 3600);
    $mi = intdiv($s % 3600, 60);
    $out = trim(($d ? "$d दिन " : '') . ($h ? "$h घंटे " : '') . ($mi ? "$mi मिनट" : ''));
    return $out !== '' ? $out : '1 मिनट से कम';
}

function left($exp): string
{
    if (empty($exp)) return '♾️';
    $r = (int)$exp - time();
    return $r <= 0 ? 'ख़त्म' : fmt_dur($r);
}

function norm_code(string $c): string
{
    $c = strtoupper((string)preg_replace('/[^A-Za-z0-9]/', '', $c));
    return strlen($c) === 12 ? implode('-', str_split($c, 4)) : $c;
}

function new_code(): string
{
    $alpha = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    do {
        $c = '';
        for ($i = 0; $i < 12; $i++) {
            $c .= $alpha[random_int(0, 31)];
            if ($i % 4 === 3 && $i < 11) $c .= '-';
        }
    } while (one('SELECT 1 FROM keys WHERE code = ?', [$c]));
    return $c;
}

function make_keys(int $by, int $dur, float $price, int $n, int $dev, string $note): array
{
    $out = [];
    kg()->beginTransaction();
    try {
        for ($i = 0; $i < $n; $i++) {
            $c = new_code();
            q('INSERT INTO keys(code,duration,price,max_dev,note,created_by,created_at) VALUES(?,?,?,?,?,?,?)', [$c, $dur, $price, $dev, mb_substr($note, 0, 80), $by, time()]);
            $out[] = $c;
        }
        kg()->commit();
    } catch (Throwable $e) {
        kg()->rollBack();
        throw $e;
    }
    return $out;
}

/** Key डालकर unlock करे। [ok, message] */
function redeem(string $code): array
{
    $ip = client_ip();
    $now = time();
    if ((int)val('SELECT COUNT(*) FROM attempts WHERE ip = ? AND t > ?', [$ip, $now - 600]) >= 8) {
        return [false, 'बहुत ज़्यादा गलत कोशिशें। 10 मिनट बाद फिर try करें।'];
    }
    $k = one('SELECT * FROM keys WHERE code = ?', [norm_code($code)]);
    if (!$k) {
        q('INSERT INTO attempts(ip,t) VALUES(?,?)', [$ip, $now]);
        klog('user', 'गलत Key कोशिश · ' . $ip);
        return [false, '❌ गलत Key'];
    }
    $st = kstat($k);
    if ($st === 'revoked') return [false, '🚫 यह Key बंद कर दी गई है'];
    if ($st === 'expired') return [false, '⌛ यह Key expire हो चुकी है'];
    $ua = substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 200);
    $old = one('SELECT id FROM sessions WHERE key_id = ? AND ip = ? AND ua = ?', [$k['id'], $ip, $ua]);
    $n = (int)val('SELECT COUNT(*) FROM sessions WHERE key_id = ?', [$k['id']]);
    if (!$old && $n >= (int)$k['max_dev']) return [false, '📵 इस Key की Device limit (' . $k['max_dev'] . ') पूरी हो चुकी है'];
    if (empty($k['activated_at'])) {
        $exp = (int)$k['duration'] > 0 ? $now + (int)$k['duration'] : null;
        q('UPDATE keys SET activated_at = ?, expires_at = ? WHERE id = ?', [$now, $exp, $k['id']]);
        $k['expires_at'] = $exp;
    }
    $tok = bin2hex(random_bytes(24));
    if ($old) {
        q('UPDATE sessions SET token = ?, last_at = ? WHERE id = ?', [$tok, $now, $old['id']]);
    } else {
        q('INSERT INTO sessions(key_id,token,ip,ua,first_at,last_at) VALUES(?,?,?,?,?,?)', [$k['id'], $tok, $ip, $ua, $now, $now]);
        owner_say("🔔 <b>Key इस्तेमाल हुई</b> <code>{$k['code']}</code>\n📱 Device " . ($n + 1) . '/' . $k['max_dev'] . "\n🌍 " . e($ip));
    }
    klog('user', 'Key इस्तेमाल: ' . $k['code'] . ' · ' . $ip);
    setcookie('kg_t', $tok, [
        'expires' => !empty($k['expires_at']) ? (int)$k['expires_at'] : $now + 31536000,
        'path' => '/', 'httponly' => true, 'samesite' => 'Lax', 'secure' => is_https(),
    ]);
    return [true, ''];
}

/** चालू Key वाला session (कुकी kg_t) */
function key_session(): ?array
{
    $t = (string)($_COOKIE['kg_t'] ?? '');
    if ($t === '') return null;
    $r = one('SELECT s.id AS sid, s.last_at, k.* FROM sessions s JOIN keys k ON k.id = s.key_id WHERE s.token = ?', [$t]);
    if (!$r || kstat($r) !== 'active') return null;
    if ((int)$r['last_at'] < time() - 60) q('UPDATE sessions SET last_at = ? WHERE id = ?', [time(), $r['sid']]);
    return $r;
}

/** हर लॉक्ड पेज की पहली लाइन: Key या Admin नहीं तो gate पर */
function kg_guard(): void
{
    kg_boot_once();
    if (is_site_admin() || key_session()) return;
    $page = basename((string)($_SERVER['SCRIPT_NAME'] ?? 'dashboard.php'));
    redirect('gate.php?next=' . rawurlencode($page));
}

function kg_boot_once(): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    kg();
    if (cfg('bot_token', 'BOT_TOKEN') !== '' && cfg('hook_for') !== sha1(cfg('bot_token', 'BOT_TOKEN') . '|' . base_url())) {
        // पहली बार Webhook अपने आप लगे (मिनट में एक बार से ज़्यादा नहीं)
        if (time() - (int)cfg('hook_try') >= 60) {
            setcfg('hook_try', (string)time());
            set_webhook();
        }
    }
}

function safe_next(string $n): string
{
    return preg_match('~^[A-Za-z0-9_-]+\.php(\?[A-Za-z0-9_=&.%-]*)?$~', $n) ? $n : 'dashboard.php';
}

/* ---------- Links (admin वेबसाइट के अंदर से सेव करता है) ---------- */
function links_all(): array
{
    return all('SELECT * FROM links ORDER BY sort, id');
}

function link_url_ok(string $u): bool
{
    return strlen($u) <= 500 && preg_match('~^https?://~i', $u) === 1 && filter_var($u, FILTER_VALIDATE_URL) !== false;
}

/* ---------- Telegram ---------- */
function tg(string $method, array $p = []): ?array
{
    $t = cfg('bot_token', 'BOT_TOKEN');
    if ($t === '') return null;
    $ch = curl_init('https://api.telegram.org/bot' . $t . '/' . $method);
    curl_setopt_array($ch, [
        CURLOPT_POST => 1,
        CURLOPT_POSTFIELDS => json_encode($p, JSON_UNESCAPED_UNICODE),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_RETURNTRANSFER => 1,
        CURLOPT_TIMEOUT => 10,
    ]);
    $r = curl_exec($ch);
    curl_close($ch);
    $j = is_string($r) ? json_decode($r, true) : null;
    return is_array($j) ? $j : null;
}

function say($chat, string $text, ?array $kb = null): ?array
{
    $p = ['chat_id' => $chat, 'text' => mb_substr($text, 0, 4000), 'parse_mode' => 'HTML', 'disable_web_page_preview' => true];
    if ($kb) $p['reply_markup'] = ['inline_keyboard' => $kb];
    return tg('sendMessage', $p);
}

function btn(string $t, string $d): array
{
    return ['text' => $t, 'callback_data' => $d];
}

/** @username, ID या पूरा link → खुलने वाला Telegram link */
function tg_link(string $x): string
{
    $x = trim($x);
    if (preg_match('~^https?://~i', $x)) return $x;
    if (preg_match('/^-?\d+$/', $x)) return 'tg://user?id=' . $x;
    return 'https://t.me/' . ltrim($x, '@');
}

function owner_say(string $t, ?array $kb = null): void
{
    $o = owner_id();
    if ($o !== '' && cfg('bot_token', 'BOT_TOKEN') !== '') {
        try {
            say($o, $t, $kb);
        } catch (Throwable $e) {
            error_log('[KeyGate] owner_say: ' . $e->getMessage());
        }
    }
}

function set_webhook(): array
{
    $r = tg('setWebhook', [
        'url' => base_url() . '/hook.php',
        'secret_token' => cfg('hook_secret'),
        'allowed_updates' => ['message', 'callback_query'],
        'drop_pending_updates' => true,
    ]);
    $me = tg('getMe');
    if (!empty($me['result']['username'])) setcfg('bot_user', (string)$me['result']['username']);
    if (!empty($r['ok'])) setcfg('hook_for', sha1(cfg('bot_token', 'BOT_TOKEN') . '|' . base_url()));
    return [$r ?? [], $me ?? []];
}

/** Telegram से फ़ाइल डाउनलोड (20 MB तक, Telegram की सीमा) */
function tg_download(array $doc): ?string
{
    if ((int)($doc['file_size'] ?? 0) > BOT_UPLOAD_MAX) return null;
    $f = tg('getFile', ['file_id' => (string)($doc['file_id'] ?? '')]);
    $path = (string)($f['result']['file_path'] ?? '');
    if ($path === '') return null;
    $ch = curl_init('https://api.telegram.org/file/bot' . cfg('bot_token', 'BOT_TOKEN') . '/' . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_TIMEOUT => 90]);
    $data = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    return ($code === 200 && is_string($data) && $data !== '') ? $data : null;
}

/* ---------- Telegram state (बातचीत का step) ---------- */
function setst(int $chat, string $step, array $data = []): void
{
    q('INSERT INTO state(chat,step,data) VALUES(?,?,?) ON CONFLICT(chat) DO UPDATE SET step = excluded.step, data = excluded.data', [$chat, $step, json_encode($data)]);
}

function clrst(int $chat): void
{
    q('DELETE FROM state WHERE chat = ?', [$chat]);
}

function getst(int $chat): ?array
{
    $r = one('SELECT * FROM state WHERE chat = ?', [$chat]);
    return $r ? ['step' => $r['step'], 'data' => json_decode((string)$r['data'], true) ?: []] : null;
}

/* ---------- Reports / Lists (Telegram + Panel दोनों) ---------- */
function stats(?int $sc = null): array
{
    $w = $sc !== null ? 'created_by = ' . (int)$sc : '1';
    $n = time();
    return [
        'total' => (int)val("SELECT COUNT(*) FROM keys WHERE $w"),
        'unused' => (int)val("SELECT COUNT(*) FROM keys WHERE $w AND revoked = 0 AND activated_at IS NULL"),
        'active' => (int)val("SELECT COUNT(*) FROM keys WHERE $w AND revoked = 0 AND activated_at IS NOT NULL AND (expires_at IS NULL OR expires_at > $n)"),
        'expired' => (int)val("SELECT COUNT(*) FROM keys WHERE $w AND revoked = 0 AND expires_at IS NOT NULL AND expires_at <= $n"),
        'revoked' => (int)val("SELECT COUNT(*) FROM keys WHERE $w AND revoked = 1"),
        'rev' => (float)val("SELECT COALESCE(SUM(price),0) FROM keys WHERE $w AND activated_at IS NOT NULL"),
        'dev' => (int)val("SELECT COUNT(*) FROM sessions WHERE key_id IN (SELECT id FROM keys WHERE $w)"),
        'users' => (int)val('SELECT COUNT(*) FROM tg_users'),
        'today_new' => (int)val("SELECT COUNT(*) FROM keys WHERE $w AND created_at >= ?", [strtotime('today')]),
        'today_act' => (int)val("SELECT COUNT(*) FROM keys WHERE $w AND activated_at >= ?", [strtotime('today')]),
    ];
}

function cur(): string
{
    return cfg('currency', '', '₹');
}

function money($x): string
{
    return rtrim(rtrim(number_format((float)$x, 2, '.', ''), '0'), '.') ?: '0';
}

function report_text(?int $sc): string
{
    $s = stats($sc);
    $o = "📊 <b>Report</b>" . ($sc === null ? ' (सभी)' : '') . "\n\n"
        . "🔑 कुल Keys: {$s['total']}\n🆕 Unused: {$s['unused']}\n✅ Active: {$s['active']}\n⌛ Expired: {$s['expired']}\n🚫 Revoked: {$s['revoked']}\n"
        . "📱 जुड़े Devices: {$s['dev']}\n💰 कमाई: " . cur() . money($s['rev']) . "\n\n"
        . "📅 आज: {$s['today_new']} Keys बनीं · {$s['today_act']} Activate हुईं";
    if ($sc === null) $o .= "\n🤖 Bot Users: {$s['users']}";
    return $o;
}

function keys_text(?int $sc): string
{
    $w = $sc !== null ? 'WHERE created_by = ' . (int)$sc : '';
    $rows = all("SELECT k.*, (SELECT COUNT(*) FROM sessions s WHERE s.key_id = k.id) AS dev FROM keys k $w ORDER BY id DESC LIMIT 15");
    if (!$rows) return '🗝️ अभी कोई Key नहीं है।';
    $o = "🗝️ <b>आख़िरी Keys</b>\n";
    foreach ($rows as $r) {
        $st = kstat($r);
        $o .= "\n" . KG_EMOJI[$st] . " <code>{$r['code']}</code>\n   ⏱ " . fmt_dur((int)$r['duration']) . ' · 💰 ' . money($r['price'])
            . " · 📱 {$r['dev']}/{$r['max_dev']} · " . ($r['activated_at'] ? '⏳ ' . left($r['expires_at']) : 'अनयूज़्ड');
    }
    return $o . "\n\n🚫 बंद करने के लिए: <code>/revoke KEY</code>";
}

function users_text(): string
{
    $o = "👥 <b>Users</b>\n\n📱 जुड़े Devices: " . val('SELECT COUNT(*) FROM sessions') . "\n🤖 Bot Users: " . val('SELECT COUNT(*) FROM tg_users');
    $o .= "\n\n🛡️ <b>Admins</b>";
    if (owner_id() !== '') $o .= "\n👑 मालिक: <code>" . e(owner_id()) . '</code>';
    foreach (all('SELECT * FROM admins ORDER BY tg_id') as $r) $o .= "\n🛡️ " . e($r['name']) . ' <code>' . $r['tg_id'] . '</code>';
    return $o . "\n\n➕ <code>/addadmin ID नाम</code> · ➖ <code>/rmadmin ID</code>";
}

function plans_text(): string
{
    $rows = all('SELECT * FROM plans ORDER BY price');
    if (!$rows) return '💎 अभी कोई प्लान नहीं।\nजोड़ें: <code>/addplan 30d 99 1 Monthly</code>';
    $o = "💎 <b>Plans</b>\n";
    foreach ($rows as $p) $o .= "\n#{$p['id']} <b>" . e($p['name']) . '</b> · ' . cur() . money($p['price']) . ' · ' . fmt_dur((int)$p['dur']) . " · 📱 {$p['dev']}";
    return $o . "\n\n🗑️ हटाएँ: <code>/delplan ID</code>";
}

function logs_text(): string
{
    $rows = all('SELECT * FROM logs ORDER BY id DESC LIMIT 15');
    if (!$rows) return '📜 अभी कोई log नहीं।';
    $o = "📜 <b>आख़िरी Logs</b>\n";
    foreach ($rows as $r) $o .= "\n" . date('d/m H:i', (int)$r['t']) . ' · ' . e($r['act']);
    return $o;
}

function orders_text(): string
{
    $rows = all("SELECT o.*, p.name AS pn, p.price AS pp FROM orders o LEFT JOIN plans p ON p.id = o.plan_id WHERE o.status = 'pending' ORDER BY o.id LIMIT 15");
    if (!$rows) return '🛒 कोई pending order नहीं है।';
    $o = "🛒 <b>Pending Orders</b>\n";
    foreach ($rows as $r) $o .= "\n<code>{$r['code']}</code> · " . e($r['name']) . ' · ' . e($r['pn']) . ' · ' . cur() . money($r['pp']) . "\n🧾 " . e($r['ref']) . "\n";
    return $o;
}

/* ---------- Orders ---------- */
function order_notify(string $code): void
{
    $o = one('SELECT o.*, p.name AS pn, p.price AS pp FROM orders o LEFT JOIN plans p ON p.id = o.plan_id WHERE o.code = ?', [$code]);
    if (!$o) return;
    owner_say("🛒 <b>नया Order</b> <code>{$o['code']}</code>\n👤 " . e($o['name']) . ($o['contact'] ? ' · ' . e($o['contact']) : '') . "\n💎 " . e($o['pn']) . ' · ' . cur() . money($o['pp']) . "\n🧾 " . e($o['ref']),
        [[btn('✅ Approve', 'ok:' . $o['id']), btn('❌ Reject', 'no:' . $o['id'])]]);
}

/** Order approve: नई Key बनाकर खरीदार को भेजे। Key या '' */
function approve_order(int $id): string
{
    $o = one('SELECT * FROM orders WHERE id = ?', [$id]);
    if (!$o || $o['status'] !== 'pending') return '';
    $p = one('SELECT * FROM plans WHERE id = ?', [(int)$o['plan_id']]);
    if (!$p) return '';
    $c = make_keys(0, (int)$p['dur'], (float)$p['price'], 1, (int)$p['dev'], 'Order ' . $o['code'])[0];
    q("UPDATE orders SET status = 'approved', key_code = ? WHERE id = ?", [$c, $id]);
    klog('panel', "Order {$o['code']} approved → $c");
    if ((int)$o['tg_id'] > 0) {
        try {
            say((int)$o['tg_id'], "✅ <b>Order approve हो गया!</b>\n🔑 <code>$c</code>\nवेबसाइट पर यह Key डालकर Unlock करें।");
        } catch (Throwable $e) {
            error_log('[KeyGate] approve notify: ' . $e->getMessage());
        }
    }
    return $c;
}

/* ---------- Telegram: Bot Hosting से जुड़े admin कमांड ---------- */
function bot_line(array $m): string
{
    $v = bot_view($m);
    return $v['label'] . ' · <b>' . e($m['name']) . '</b> <code>' . e($m['id']) . '</code>' . ($m['username'] ? ' @' . e($m['username']) : '');
}

function bots_text(): string
{
    $rows = bot_all();
    if (!$rows) return '🤖 अभी कोई Bot होस्ट नहीं है।\nनया बनाने के लिए फाइल के साथ <code>/host TOKEN ADMIN_ID नाम</code> भेजें।';
    $o = "🤖 <b>सभी Bots</b>\n";
    foreach ($rows as $m) $o .= "\n" . bot_line($m);
    return $o . "\n\n▶️ <code>/botstart ID</code> · ⏹ <code>/botstop ID</code> · 📜 <code>/botlogs ID</code>";
}

function bot_cmd_handle(int $chat, string $cmd, array $p): bool
{
    if (!in_array($cmd, ['/host', '/bots', '/botstart', '/botstop', '/botrestart', '/botlogs', '/botdel'], true)) return false;
    if ($cmd === '/bots') { say($chat, bots_text(), back_kb()); return true; }
    if ($cmd === '/host') return true;
    $id = (string)($p[1] ?? '');
    $m = bot_get($id);
    if (!$m) { say($chat, '❌ यह Bot नहीं मिला। ID देखने के लिए <code>/bots</code> भेजें।'); return true; }
    switch ($cmd) {
        case '/botstart':
            bot_tg_clear_hook((string)$m['token']);
            $m['desired'] = 'running';
            bot_put($m);
            bot_cmd('start', $id);
            say($chat, '▶️ Start भेज दिया: ' . e($m['name']));
            break;
        case '/botstop':
            $m['desired'] = 'stopped';
            bot_put($m);
            bot_cmd('stop', $id);
            say($chat, '⏹ Stop भेज दिया: ' . e($m['name']));
            break;
        case '/botrestart':
            bot_tg_clear_hook((string)$m['token']);
            $m['desired'] = 'running';
            bot_put($m);
            bot_cmd('restart', $id);
            say($chat, '🔄 Restart भेज दिया: ' . e($m['name']));
            break;
        case '/botlogs':
            $t = bot_tail($id, 3000);
            $t = $t === '' ? '(अभी कोई log नहीं)' : $t;
            say($chat, '📜 <b>' . e($m['name']) . "</b>\n<pre>" . e(mb_substr($t, -3000)) . '</pre>', back_kb());
            break;
        case '/botdel':
            bot_remove($id);
            say($chat, '🗑️ Bot हटा दिया: ' . e($m['name']));
            break;
    }
    return true;
}

function bot_tg_clear_hook(string $tok): void
{
    if ($tok !== '') tg_bot_raw($tok, 'deleteWebhook');
}

function tg_bot_raw(string $tok, string $method): void
{
    $ch = curl_init('https://api.telegram.org/bot' . $tok . '/' . $method);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_TIMEOUT => 8]);
    curl_exec($ch);
    curl_close($ch);
}

/** Admin ने फाइल (.py/.zip) + caption "/host TOKEN ADMIN_ID नाम" भेजी */
function tg_host(int $chat, int $id, array $m, string $text): void
{
    $p = preg_split('/\s+/', trim($text)) ?: [];
    $doc = $m['document'] ?? null;
    $tok = (string)($p[1] ?? '');
    $adm = (string)($p[2] ?? '');
    $name = trim(implode(' ', array_slice($p, 3)));
    if ($tok === '') {
        say($chat, "🤖 <b>Bot होस्ट करने का तरीका</b>\n\n1️⃣ Bot की <b>.py</b> या <b>.zip</b> फाइल भेजें\n2️⃣ फाइल के Caption में लिखें:\n<code>/host BOT_TOKEN ADMIN_ID नाम</code>\n\nबिना फाइल के सिर्फ़ Starter Bot चाहिए तो: <code>/host BOT_TOKEN ADMIN_ID</code>", back_kb());
        return;
    }
    $fname = (string)($doc['file_name'] ?? 'bot.py');
    if ($doc) {
        $ext = strtolower(pathinfo($fname, PATHINFO_EXTENSION));
        if (!in_array($ext, ['py', 'zip'], true)) {
            say($chat, '❌ सिर्फ़ .py या .zip फाइल चलेगी');
            return;
        }
    }
    $res = bot_create(['owner' => 0, 'owner_name' => 'TG:' . $id, 'name' => $name, 'token' => $tok, 'admin_id' => $adm, 'via' => 'telegram']);
    // Token वाला message हटाने की कोशिश (Telegram अनुमति दे तो)
    tg('deleteMessage', ['chat_id' => $chat, 'message_id' => (int)($m['message_id'] ?? 0)]);
    if (!$res['ok']) {
        say($chat, '❌ ' . e($res['msg']));
        return;
    }
    $bid = $res['id'];
    if ($doc) {
        $bytes = tg_download($doc);
        $err = $bytes === null ? 'फाइल Telegram से नहीं आई (20 MB तक)' : bot_upload_bytes($bid, $bytes, $fname, '');
        if ($err !== '') {
            bot_remove($bid);
            say($chat, '❌ ' . e($err));
            return;
        }
    } else {
        bot_stage($bid, 'bot.py', bot_template(), 'py', '');
    }
    say($chat, "✅ <b>Bot बन गया</b> — deploy हो रहा है।\n🤖 " . e($name ?: 'My Bot') . "\n🆔 <code>$bid</code>\n\n▶️ चालू करने के लिए: <code>/botstart $bid</code>\n📜 Log देखने के लिए: <code>/botlogs $bid</code>\n\n⚠️ Token वाला message हटाने की कोशिश की गई है। Token बदलना हो तो Panel → Bots से बदलें।", back_kb());
}

/* ---------- Telegram: मेनू और कमांड ---------- */
function main_kb(): array
{
    return [
        [btn('🔑 Key बनाएँ', 'gen'), btn('📊 Report', 'rep')],
        [btn('🗝️ Keys', 'keys'), btn('👥 Users', 'usr')],
        [btn('🤖 Bots', 'bots'), btn('🛒 Orders', 'ord')],
        [btn('💎 Plans', 'pln'), btn('📜 Logs', 'log')],
    ];
}

function back_kb(): array
{
    return [[btn('⬅️ Menu', 'menu')]];
}

function dur_kb(): array
{
    return [[btn('1 घंटा', 'd:1h'), btn('1 दिन', 'd:1d')], [btn('7 दिन', 'd:7d'), btn('30 दिन', 'd:30d')], [btn('♾️ Lifetime', 'd:life'), btn('✏️ कस्टम', 'dc')]];
}

function count_kb(): array
{
    return [[btn('1', 'c:1'), btn('5', 'c:5'), btn('10', 'c:10')], [btn('25', 'c:25'), btn('50', 'c:50'), btn('100', 'c:100')]];
}

function gen_send(int $chat, int $by, int $dur, float $price, int $n, int $dev, string $note): void
{
    $n = max(1, min(500, $n));
    $codes = make_keys($by, $dur, $price, $n, max(1, $dev), $note);
    $head = "✅ <b>$n Key बन गई</b>\n⏱ " . fmt_dur($dur) . ' · 💰 ' . cur() . money($price) . ' · 📱 ' . max(1, $dev) . " डिवाइस\n\n(कॉपी के लिए Key पर टैप करें)\n\n";
    foreach (array_chunk($codes, 40) as $i => $ch) {
        say($chat, ($i === 0 ? $head : '') . implode("\n", array_map(fn($x) => "<code>$x</code>", $ch)), $i === 0 ? back_kb() : null);
    }
}

function admin_text(int $chat, int $id, string $tx): void
{
    $st = $tx !== '' && $tx[0] !== '/' ? getst($chat) : null;
    if ($st) {
        $d = $st['data'];
        if ($st['step'] === 'dur') {
            $x = parse_dur($tx);
            if ($x === null) { say($chat, '❌ समझ नहीं आया। उदा: <code>7d</code>, <code>12h</code>, <code>life</code>'); return; }
            setst($chat, 'price', ['d' => $x]);
            say($chat, '💰 अब <b>प्राइस</b> भेजें (मुफ़्त हो तो 0):');
            return;
        }
        if ($st['step'] === 'price') {
            $p = str_replace(',', '.', $tx);
            if (!is_numeric($p) || (float)$p < 0) { say($chat, '❌ सिर्फ़ संख्या भेजें, जैसे 99'); return; }
            setst($chat, 'count', ['d' => $d['d'], 'p' => (float)$p]);
            say($chat, 'कितनी Keys बनानी हैं? (बटन दबाएँ या 1-500 लिखें)', count_kb());
            return;
        }
        if ($st['step'] === 'count') {
            $n = (int)$tx;
            if ($n < 1 || $n > 500) { say($chat, '❌ 1 से 500 के बीच संख्या भेजें'); return; }
            clrst($chat);
            gen_send($chat, $id, (int)$d['d'], (float)$d['p'], $n, 1, '');
            return;
        }
    }
    $p = preg_split('/\s+/', trim($tx)) ?: [];
    $cmd = strtolower(explode('@', (string)$p[0])[0]);
    clrst($chat);
    $sc = is_owner($id) ? null : $id;
    if (bot_cmd_handle($chat, $cmd, $p)) return;
    switch ($cmd) {
        case '/menu':
        case '/start':
            say($chat, "🛡️ <b>Admin Menu</b>\n🆔 आपकी ID: <code>$id</code>", main_kb());
            break;
        case '/genkey':
            $d = parse_dur((string)($p[1] ?? ''));
            if ($d === null || !isset($p[2]) || !is_numeric($p[2])) {
                say($chat, "उपयोग: <code>/genkey समय कीमत [संख्या] [डिवाइस] [नोट]</code>\nउदा: <code>/genkey 7d 99 10 1 Premium</code>\nसमय: 30m · 2h · 7d · 1mo · life");
                break;
            }
            gen_send($chat, $id, $d, (float)$p[2], (int)($p[3] ?? 1), (int)($p[4] ?? 1), implode(' ', array_slice($p, 5)));
            break;
        case '/revoke':
            $k = one('SELECT * FROM keys WHERE code = ?', [norm_code((string)($p[1] ?? ''))]);
            if (!$k || ($sc !== null && (int)$k['created_by'] !== $sc)) say($chat, '❌ Key नहीं मिली');
            else {
                q('UPDATE keys SET revoked = 1 WHERE id = ?', [$k['id']]);
                say($chat, "🚫 <code>{$k['code']}</code> बंद कर दी गई");
            }
            break;
        case '/addadmin':
            $n = (int)($p[1] ?? 0);
            if ($n <= 0) { say($chat, 'उपयोग: <code>/addadmin ID नाम</code>'); break; }
            q('INSERT OR IGNORE INTO admins(tg_id,name,added_by,created_at) VALUES(?,?,?,?)', [$n, mb_substr(implode(' ', array_slice($p, 2)), 0, 40), $id, time()]);
            say($n, '🛡️ आपको Admin बनाया गया है। /start भेजें।');
            say($chat, "✅ Admin जुड़ गया: <code>$n</code>");
            break;
        case '/rmadmin':
            $n = (int)($p[1] ?? 0);
            $r = one('SELECT * FROM admins WHERE tg_id = ?', [$n]);
            if (!$r) say($chat, '❌ यह Admin नहीं मिला (मालिक को हटाया नहीं जा सकता)');
            elseif (!is_owner($id) && (int)$r['added_by'] !== $id) say($chat, '⛔ सिर्फ़ मालिक या जोड़ने वाला Admin हटा सकता है');
            else {
                q('DELETE FROM admins WHERE tg_id = ?', [$n]);
                say($chat, "✅ Admin हटा दिया: <code>$n</code>");
            }
            break;
        case '/admins':
        case '/users':
            say($chat, users_text(), back_kb());
            break;
        case '/orders':
            if (!is_owner($id)) { say($chat, '⛔ सिर्फ़ मालिक'); break; }
            $rows = all("SELECT o.id FROM orders o WHERE o.status = 'pending' ORDER BY o.id LIMIT 15");
            say($chat, orders_text(), back_kb());
            foreach ($rows as $r) {
                $o = one('SELECT o.*, p.name AS pn FROM orders o LEFT JOIN plans p ON p.id = o.plan_id WHERE o.id = ?', [$r['id']]);
                if ($o) say($chat, "🛒 <code>{$o['code']}</code> · " . e($o['pn']), [[btn('✅ Approve', 'ok:' . $o['id']), btn('❌ Reject', 'no:' . $o['id'])]]);
            }
            break;
        case '/plans':
            say($chat, plans_text(), back_kb());
            break;
        case '/logs':
            say($chat, logs_text(), back_kb());
            break;
        case '/addplan':
            if (!is_owner($id)) { say($chat, '⛔ सिर्फ़ मालिक'); break; }
            $d = parse_dur((string)($p[1] ?? ''));
            $pn = trim(implode(' ', array_slice($p, 4)));
            if ($d === null || !isset($p[2]) || !is_numeric($p[2]) || $pn === '') {
                say($chat, "उपयोग: <code>/addplan समय कीमत डिवाइस नाम</code>\nउदा: <code>/addplan 30d 99 1 Monthly</code>");
                break;
            }
            q('INSERT INTO plans(name,dur,price,dev) VALUES(?,?,?,?)', [mb_substr($pn, 0, 40), $d, (float)$p[2], max(1, (int)($p[3] ?? 1))]);
            say($chat, '✅ प्लान जुड़ गया', back_kb());
            break;
        case '/delplan':
            if (!is_owner($id)) { say($chat, '⛔ सिर्फ़ मालिक'); break; }
            q('DELETE FROM plans WHERE id = ?', [(int)($p[1] ?? 0)]);
            say($chat, '🗑️ प्लान हटा', back_kb());
            break;
        case '/setupi':
            if (is_owner($id) && !empty($p[1])) { setcfg('upi', (string)$p[1]); say($chat, '✅ UPI सेव'); }
            break;
        case '/setcontact':
            if (is_owner($id) && !empty($p[1])) { setcfg('tg_contact', (string)$p[1]); say($chat, '✅ Get Key का contact सेव'); }
            break;
        case '/stats':
        case '/report':
            say($chat, report_text($sc), back_kb());
            break;
        case '/keys':
            say($chat, keys_text($sc), back_kb());
            break;
        default:
            say($chat, "🛡️ <b>Admin Menu</b>\n🆔 आपकी ID: <code>$id</code>", main_kb());
    }
}

function admin_cb(int $chat, int $id, string $d): bool
{
    $sc = is_owner($id) ? null : $id;
    if ($d === 'menu') { clrst($chat); say($chat, '🛡️ <b>Admin Menu</b>', main_kb()); return true; }
    if ($d === 'gen') { setst($chat, 'dur'); say($chat, '⏱ Key की समय-सीमा चुनें या लिखें (जैसे 7d):', dur_kb()); return true; }
    if ($d === 'dc') { setst($chat, 'dur'); say($chat, 'समय लिखें: <code>12h</code>, <code>7d</code>, <code>1mo</code>, <code>life</code>'); return true; }
    if (strpos($d, 'd:') === 0) {
        $x = parse_dur(substr($d, 2));
        if ($x === null) return true;
        setst($chat, 'price', ['d' => $x]);
        say($chat, '💰 अब <b>प्राइस</b> भेजें (मुफ़्त हो तो 0):');
        return true;
    }
    if (strpos($d, 'c:') === 0) {
        $st = getst($chat);
        if (!$st || $st['step'] !== 'count') { say($chat, 'पहले 🔑 Key बनाएँ दबाएँ'); return true; }
        clrst($chat);
        gen_send($chat, $id, (int)$st['data']['d'], (float)$st['data']['p'], (int)substr($d, 2), 1, '');
        return true;
    }
    if ($d === 'rep') { say($chat, report_text($sc), back_kb()); return true; }
    if ($d === 'keys') { say($chat, keys_text($sc), back_kb()); return true; }
    if ($d === 'usr') { say($chat, users_text(), back_kb()); return true; }
    if ($d === 'log') { say($chat, logs_text(), back_kb()); return true; }
    if ($d === 'bots') { say($chat, bots_text(), back_kb()); return true; }
    if ($d === 'pln') { say($chat, plans_text(), back_kb()); return true; }
    if ($d === 'ord') {
        if (!is_owner($id)) { say($chat, '⛔ सिर्फ़ मालिक'); return true; }
        say($chat, orders_text(), back_kb());
        return true;
    }
    if (preg_match('/^(ok|no):(\d+)$/', $d, $mm)) {
        if (!is_owner($id)) { say($chat, '⛔ सिर्फ़ मालिक'); return true; }
        $oid = (int)$mm[2];
        if ($mm[1] === 'ok') {
            $k = approve_order($oid);
            say($chat, $k !== '' ? "✅ Approved · <code>$k</code>" : '❌ Order नहीं मिला या पहले हो चुका');
        } else {
            q("UPDATE orders SET status = 'rejected' WHERE id = ? AND status = 'pending'", [$oid]);
            say($chat, '❌ Order reject कर दिया');
        }
        return true;
    }
    return false;
}

/* ---------- Telegram: यूज़र (खरीदार) ---------- */
function user_home(int $chat, int $id): void
{
    say($chat, '👋 <b>' . e(cfg('site_title', '', 'KeyGate')) . "</b> में स्वागत है!\n\nKey खरीदें और वेबसाइट Unlock करें।\n\n🆔 आपकी Telegram ID: <code>$id</code>",
        [[btn('💎 Key खरीदें', 'buy')], [btn('🔎 मेरी Key जाँचें', 'kchk')]]);
}

function user_cb(int $chat, int $id, string $d): void
{
    if ($d === 'buy') {
        $pl = all('SELECT * FROM plans ORDER BY price');
        if (!$pl) { say($chat, 'अभी कोई प्लान उपलब्ध नहीं है।', [[btn('⬅️ Menu', 'umenu')]]); return; }
        $kb = [];
        foreach ($pl as $p) $kb[] = [btn($p['name'] . ' · ' . cur() . money($p['price']) . ' · ' . fmt_dur((int)$p['dur']), 'plan:' . $p['id'])];
        say($chat, '💎 <b>प्लान चुनें</b>', $kb);
        return;
    }
    if (strpos($d, 'plan:') === 0) {
        $p = one('SELECT * FROM plans WHERE id = ?', [(int)substr($d, 5)]);
        if (!$p) return;
        setst($chat, 'utr', ['p' => (int)$p['id']]);
        $upi = cfg('upi');
        say($chat, '💎 <b>' . e($p['name']) . '</b> · ' . cur() . money($p['price']) . "\n⏱ " . fmt_dur((int)$p['dur']) . "\n\n"
            . ($upi !== '' ? '💳 UPI: <code>' . e($upi) . "</code>\n" : '') . 'पेमेंट करके अपना <b>UTR / Payment Ref</b> नंबर यहाँ भेजें।');
        return;
    }
    if ($d === 'kchk') { setst($chat, 'kchk'); say($chat, '🔎 अपनी Key भेजें (जैसे <code>ABCD-EFGH-JKLM</code>)'); return; }
    if ($d === 'umenu') { clrst($chat); user_home($chat, $id); }
}

function user_text(int $chat, int $id, string $name, ?array $from, string $tx): void
{
    $st = getst($chat);
    if ($st && $tx !== '' && $tx[0] !== '/') {
        if ($st['step'] === 'utr') {
            clrst($chat);
            $p = one('SELECT * FROM plans WHERE id = ?', [(int)($st['data']['p'] ?? 0)]);
            if (!$p) { say($chat, 'प्लान नहीं मिला, /start से दोबारा शुरू करें'); return; }
            $code = strtoupper(bin2hex(random_bytes(4)));
            q('INSERT INTO orders(code,plan_id,name,contact,tg_id,ref,created_at) VALUES(?,?,?,?,?,?,?)',
                [$code, $p['id'], mb_substr($name, 0, 40), isset($from['username']) ? '@' . $from['username'] : '', $id, mb_substr($tx, 0, 40), time()]);
            klog('user', "बॉट order $code · {$p['name']} · $name");
            say($chat, "✅ <b>Order मिल गया</b> <code>$code</code>\nPayment जाँचकर Admin approve करेंगे, Key यहीं बॉट में आ जाएगी।", [[btn('⬅️ Menu', 'umenu')]]);
            order_notify($code);
            return;
        }
        if ($st['step'] === 'kchk') {
            clrst($chat);
            $k = one('SELECT * FROM keys WHERE code = ?', [norm_code($tx)]);
            if (!$k) { say($chat, '❌ यह Key नहीं मिली', [[btn('⬅️ Menu', 'umenu')]]); return; }
            $s = kstat($k);
            say($chat, "🔑 <code>{$k['code']}</code>\nस्थिति: " . KG_EMOJI[$s] . " $s\n⏳ " . ($k['activated_at'] ? 'बचा समय: ' . left($k['expires_at']) : 'अभी चालू नहीं (' . fmt_dur((int)$k['duration']) . ')'), [[btn('⬅️ Menu', 'umenu')]]);
            return;
        }
    }
    clrst($chat);
    if (stripos($tx, '/start buy') === 0) { user_cb($chat, $id, 'buy'); return; }
    user_home($chat, $id);
}

/* ---------- Webhook entry ---------- */
function cb_handle(array $cb): void
{
    $id = (int)($cb['from']['id'] ?? 0);
    $chat = (int)($cb['message']['chat']['id'] ?? 0);
    $d = (string)($cb['data'] ?? '');
    tg('answerCallbackQuery', ['callback_query_id' => (string)($cb['id'] ?? '')]);
    if (!$chat || !$id) return;
    if (is_tg_admin($id) && admin_cb($chat, $id, $d)) return;
    user_cb($chat, $id, $d);
}

function msg_handle(array $m): void
{
    $from = $m['from'] ?? [];
    $chat = (int)($m['chat']['id'] ?? 0);
    $id = (int)($from['id'] ?? 0);
    if (!$chat || !$id) return;
    $name = trim(((string)($from['first_name'] ?? '')) . ' ' . ((string)($from['last_name'] ?? '')));
    q('INSERT INTO tg_users(tg_id,name,username,first_seen,last_seen) VALUES(?,?,?,?,?) ON CONFLICT(tg_id) DO UPDATE SET name = excluded.name, username = excluded.username, last_seen = excluded.last_seen',
        [$id, mb_substr($name, 0, 60), (string)($from['username'] ?? ''), time(), time()]);
    $text = trim((string)($m['text'] ?? $m['caption'] ?? ''));
    $admin = is_tg_admin($id);
    if ($admin && !empty($m['document'])) {
        $p = preg_split('/\s+/', $text) ?: [];
        if (strtolower(explode('@', (string)($p[0] ?? ''))[0]) === '/host') tg_host($chat, $id, $m, $text);
        else say($chat, '📁 फाइल Bot के लिए है? Caption में <code>/host TOKEN ADMIN_ID नाम</code> लिखकर फिर से भेजें।', back_kb());
        return;
    }
    if ($text === '') return;
    if ($admin) {
        if ($text[0] !== '/' && getst($chat)) { admin_text($chat, $id, $text); return; }
        if (preg_match('~^/host(\s|$)~i', $text)) { tg_host($chat, $id, $m, $text); return; }
        admin_text($chat, $id, $text);
        return;
    }
    user_text($chat, $id, $name, $from, $text);
}

function hook_handle(): void
{
    $sec = (string)($_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] ?? '');
    if (cfg('hook_secret') === '' || !hash_equals(cfg('hook_secret'), $sec)) {
        http_response_code(403);
        exit('forbidden');
    }
    $u = json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($u)) exit('ok');
    try {
        if (isset($u['callback_query'])) cb_handle($u['callback_query']);
        elseif (isset($u['message'])) msg_handle($u['message']);
    } catch (Throwable $e) {
        error_log('[KeyGate] hook: ' . $e->getMessage());
    }
    echo 'ok';
}
