<?php
/*
 * BotHost core: paths, site database (users + websites), session, CSRF, flash messages, small helpers.
 * KeyGate (key system + Telegram bot) keygate.php में है; Bot hosting lib_bot.php में है।
 */
date_default_timezone_set(getenv('TZ_NAME') ?: 'Asia/Kolkata');
ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

define('DATA_DIR', rtrim(getenv('DATA_DIR') ?: '/data', '/'));
define('DB_FILE', getenv('DB_FILE') ?: DATA_DIR . '/database.db');
define('KEYGATE_DB', getenv('KEYGATE_DB') ?: DATA_DIR . '/keygate.db');
define('BOTDECK_DIR', rtrim(getenv('BOTDECK_DIR') ?: DATA_DIR . '/botdeck', '/'));
define('BOTRUN_DIR', rtrim(getenv('BOTRUN_DIR') ?: DATA_DIR . '/botrun', '/'));
define('WEBSITES_DIR', rtrim(getenv('WEBSITES_DIR') ?: DATA_DIR . '/websites', '/'));
define('BOTDECK_MAX', max(1, (int)(getenv('BOTDECK_MAX') ?: 3)));
define('SITES_MAX', max(1, (int)(getenv('SITES_MAX') ?: 5)));
define('SITE_MAX_BYTES', 50 * 1024 * 1024);
define('SESSION_DAYS', 7);

set_exception_handler(function (Throwable $ex) {
    error_log('[BotHost] ' . get_class($ex) . ': ' . $ex->getMessage() . ' @ ' . $ex->getFile() . ':' . $ex->getLine());
    if (!headers_sent()) http_response_code(500);
    echo '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<body style="font-family:system-ui;background:#0d0f14;color:#e8ecf4;padding:24px">'
        . '<h2>⚠️ कुछ गड़बड़ हो गई</h2><p>थोड़ी देर बाद दोबारा कोशिश करें। अगर बार-बार हो, तो Railway के Logs देखें।</p>'
        . '<p><a style="color:#9ab4ff" href="dashboard.php">⬅ Dashboard</a></p></body>';
});

function e($s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function is_https(): bool
{
    if (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https') return true;
    return !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
}

function client_ip(): string
{
    $x = (string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '');
    $ip = $x !== '' ? trim(explode(',', $x)[0]) : (string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
    return substr($ip, 0, 45);
}

function base_url(): string
{
    $dir = rtrim(dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/')), '/\\');
    return (is_https() ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . $dir;
}

function redirect(string $to): void
{
    header('Location: ' . $to);
    exit;
}

function post(string $k, string $d = ''): string
{
    return trim((string)($_POST[$k] ?? $d));
}

function get(string $k, string $d = ''): string
{
    return trim((string)($_GET[$k] ?? $d));
}

function ts(int $t): string
{
    return $t > 0 ? date('d M Y, h:i A', $t) : '—';
}

function fmt_bytes(int $n): string
{
    if ($n >= 1048576) return round($n / 1048576, 1) . ' MB';
    if ($n >= 1024) return round($n / 1024) . ' KB';
    return $n . ' B';
}

function slugify(string $s): string
{
    $s = strtolower(trim($s));
    $s = preg_replace('/[^a-z0-9]+/', '-', $s);
    return trim(substr((string)$s, 0, 40), '-');
}

/* ---------- Session ---------- */
function app_start(): void
{
    if (session_status() !== PHP_SESSION_NONE) return;
    session_name('bh_sess');
    session_set_cookie_params([
        'lifetime' => SESSION_DAYS * 86400, 'path' => '/', 'secure' => is_https(),
        'httponly' => true, 'samesite' => 'Lax',
    ]);
    ini_set('session.use_strict_mode', '1');
    session_start();
}

function flash(?string $msg = null, string $type = 'ok'): ?array
{
    app_start();
    if ($msg !== null) {
        $_SESSION['flash'] = [$msg, $type];
        return null;
    }
    $f = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    return $f;
}

function csrf_token(): string
{
    app_start();
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
    return $_SESSION['csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="_csrf" value="' . e(csrf_token()) . '">';
}

function csrf_ok(): bool
{
    app_start();
    $sent = (string)($_POST['_csrf'] ?? '');
    return $sent !== '' && !empty($_SESSION['csrf']) && hash_equals($_SESSION['csrf'], $sent);
}

/* ---------- Site database (users, websites) ---------- */
function sdb(): PDO
{
    static $pdo = null;
    if ($pdo !== null) return $pdo;
    if (!is_dir(dirname(DB_FILE))) mkdir(dirname(DB_FILE), 0750, true);
    $pdo = new PDO('sqlite:' . DB_FILE, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec('PRAGMA busy_timeout=5000; PRAGMA journal_mode=WAL; PRAGMA foreign_keys=ON;');
    $pdo->exec("CREATE TABLE IF NOT EXISTS users(
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        username TEXT UNIQUE NOT NULL,
        email TEXT UNIQUE NOT NULL,
        password TEXT NOT NULL,
        is_admin INTEGER NOT NULL DEFAULT 0,
        created_at INTEGER NOT NULL,
        last_login INTEGER)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS websites(
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id INTEGER NOT NULL,
        slug TEXT UNIQUE NOT NULL,
        title TEXT NOT NULL,
        views INTEGER NOT NULL DEFAULT 0,
        created_at INTEGER NOT NULL,
        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE)");

    // ADMIN_USERNAME + ADMIN_PASSWORD से admin अकाउंट (सिर्फ़ पहली बार बनता है, पासवर्ड कभी ओवरराइट नहीं होता)
    $adminUser = (string)(getenv('ADMIN_USERNAME') ?: '');
    $adminPass = (string)(getenv('ADMIN_PASSWORD') ?: '');
    if ($adminUser !== '') {
        $st = $pdo->prepare('SELECT id FROM users WHERE username = ?');
        $st->execute([$adminUser]);
        if (!$st->fetch() && $adminPass !== '') {
            try {
                $ins = $pdo->prepare('INSERT INTO users(username,email,password,is_admin,created_at) VALUES(?,?,?,1,?)');
                $ins->execute([$adminUser, (string)(getenv('ADMIN_EMAIL') ?: 'admin@localhost.invalid'), password_hash($adminPass, PASSWORD_DEFAULT), time()]);
            } catch (PDOException $ex) {
                error_log('[BotHost] admin account नहीं बना: ' . $ex->getMessage());
            }
        }
        $pdo->prepare('UPDATE users SET is_admin = 1 WHERE username = ?')->execute([$adminUser]);
    }
    return $pdo;
}

/* ---------- Hosted websites: सिर्फ़ इन extensions की फाइलें सर्व होंगी (PHP/script कभी नहीं) ---------- */
function site_mime(string $ext): ?string
{
    $map = [
        'html' => 'text/html; charset=utf-8', 'htm' => 'text/html; charset=utf-8',
        'css' => 'text/css; charset=utf-8', 'js' => 'text/javascript; charset=utf-8', 'mjs' => 'text/javascript; charset=utf-8',
        'json' => 'application/json; charset=utf-8', 'map' => 'application/json; charset=utf-8',
        'webmanifest' => 'application/manifest+json', 'xml' => 'application/xml; charset=utf-8',
        'txt' => 'text/plain; charset=utf-8', 'md' => 'text/plain; charset=utf-8',
        'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'gif' => 'image/gif',
        'webp' => 'image/webp', 'svg' => 'image/svg+xml', 'ico' => 'image/x-icon', 'avif' => 'image/avif',
        'woff' => 'font/woff', 'woff2' => 'font/woff2', 'ttf' => 'font/ttf', 'otf' => 'font/otf',
        'mp3' => 'audio/mpeg', 'wav' => 'audio/wav', 'ogg' => 'audio/ogg',
        'mp4' => 'video/mp4', 'webm' => 'video/webm',
    ];
    return $map[strtolower($ext)] ?? null;
}

/* ---------- Auth (site login) ---------- */
function current_user(): ?array
{
    app_start();
    $id = (int)($_SESSION['uid'] ?? 0);
    if ($id <= 0) return null;
    $st = sdb()->prepare('SELECT id, username, is_admin FROM users WHERE id = ?');
    $st->execute([$id]);
    $u = $st->fetch();
    if (!$u) {
        unset($_SESSION['uid']);
        return null;
    }
    return $u;
}

function login_user(array $u): void
{
    app_start();
    session_regenerate_id(true);
    $_SESSION['uid'] = (int)$u['id'];
    $_SESSION['uname'] = (string)$u['username'];
    sdb()->prepare('UPDATE users SET last_login = ? WHERE id = ?')->execute([time(), (int)$u['id']]);
}

function logout_user(): void
{
    app_start();
    $_SESSION = [];
    session_destroy();
}

function require_login(): array
{
    $u = current_user();
    if (!$u) redirect('login.php');
    return $u;
}
