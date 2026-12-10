<?php
/*
 * Telegram Bot Hosting — core लाइब्रेरी।
 * PHP सिर्फ़ फाइलें और कमांड (queue) लिखता है; असली start/stop/deploy supervisor.py (root) करता है।
 * हर Bot अपने अलग Linux UID में चलता है, उसे दूसरे Bots या database तक पहुँच नहीं।
 */
require_once __DIR__ . '/config.php';

const BOT_RESERVED_ENV = ['PATH', 'HOME', 'PYTHONPATH', 'PYTHONHOME', 'PYTHONUNBUFFERED', 'PYTHONIOENCODING', 'LD_PRELOAD', 'LD_LIBRARY_PATH', 'BOT_TOKEN', 'ADMIN_ID', 'TZ'];
const BOT_UPLOAD_MAX = 20 * 1048576;

function bot_path(string $sub, string $file = ''): string
{
    return BOTDECK_DIR . '/' . $sub . ($file !== '' ? '/' . $file : '');
}

function bot_dirs(): void
{
    foreach (['meta', 'queue', 'inbox', 'state', 'logs'] as $d) {
        if (!is_dir(bot_path($d))) @mkdir(bot_path($d), 0770, true);
    }
}

function bot_id_ok(string $id): bool
{
    return preg_match('/^b[0-9a-f]{8}$/', $id) === 1;
}

function bot_get(string $id): ?array
{
    if (!bot_id_ok($id)) return null;
    $f = bot_path('meta', $id . '.json');
    if (!is_file($f)) return null;
    $m = json_decode((string)file_get_contents($f), true);
    return is_array($m) ? $m : null;
}

function bot_put(array $m): void
{
    bot_dirs();
    $f = bot_path('meta', $m['id'] . '.json');
    $tmp = $f . '.tmp' . bin2hex(random_bytes(3));
    file_put_contents($tmp, json_encode($m, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
    rename($tmp, $f);
}

function bot_all(): array
{
    bot_dirs();
    $o = [];
    foreach (glob(bot_path('meta', 'b*.json')) ?: [] as $f) {
        $m = json_decode((string)file_get_contents($f), true);
        if (is_array($m) && bot_id_ok((string)($m['id'] ?? ''))) $o[] = $m;
    }
    usort($o, fn($a, $b) => ($b['created'] ?? 0) <=> ($a['created'] ?? 0));
    return $o;
}

/** यूज़र अपना Bot देखे/बदले; admin सब देखे */
function bot_can(array $m, ?array $user, bool $admin): bool
{
    if ($admin) return true;
    return $user !== null && (int)($m['owner'] ?? 0) === (int)$user['id'];
}

function bot_state(string $id): array
{
    $f = bot_path('state', $id . '.json');
    $s = is_file($f) ? (json_decode((string)file_get_contents($f), true) ?: []) : [];
    return $s + ['status' => 'stopped', 'pid' => 0, 'started' => 0, 'msg' => '', 'hist' => []];
}

function bot_cmd(string $op, string $id): void
{
    bot_dirs();
    $name = sprintf('%.6f', microtime(true)) . '-' . $op . '-' . bin2hex(random_bytes(3)) . '.json';
    file_put_contents(bot_path('queue', $name), json_encode(['op' => $op, 'id' => $id]));
}

function bot_next_uid(): int
{
    bot_dirs();
    $fp = fopen(bot_path('counter'), 'c+');
    if (!$fp) throw new RuntimeException('counter file नहीं खुली');
    flock($fp, LOCK_EX);
    $n = (int)stream_get_contents($fp) + 1;
    ftruncate($fp, 0);
    rewind($fp);
    fwrite($fp, (string)$n);
    fflush($fp);
    flock($fp, LOCK_UN);
    fclose($fp);
    return 20000 + $n;
}

function bot_tg(string $tok, string $method): ?array
{
    $ch = curl_init('https://api.telegram.org/bot' . $tok . '/' . $method);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_TIMEOUT => 8]);
    $r = curl_exec($ch);
    curl_close($ch);
    $j = is_string($r) ? json_decode($r, true) : null;
    return is_array($j) ? $j : null;
}

/** [ok(bool), username या error message] */
function bot_check_token(string $tok): array
{
    if (!preg_match('/^\d{6,12}:[A-Za-z0-9_-]{30,}$/', $tok)) {
        return [false, 'Token का फॉर्मेट गलत है (BotFather से मिला पूरा Token डालें)'];
    }
    $r = bot_tg($tok, 'getMe');
    if ($r === null) return [true, '']; // Telegram अभी नहीं पहुँचा; Start पर पक्का हो जाएगा
    if (empty($r['ok'])) return [false, 'Telegram कहता है यह Token सही नहीं है'];
    return [true, (string)($r['result']['username'] ?? '')];
}

function bot_token_used(string $tok, string $except = ''): bool
{
    foreach (bot_all() as $m) {
        if ($m['id'] !== $except && hash_equals((string)$m['token'], $tok)) return true;
    }
    return false;
}

function bot_parse_env(string $text): array
{
    $o = [];
    foreach (preg_split('/\r\n|\r|\n/', $text) ?: [] as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#' || strpos($line, '=') === false) continue;
        [$k, $v] = explode('=', $line, 2);
        $k = trim($k);
        $v = trim($v);
        if (preg_match('/^(["\'])(.*)\1$/', $v, $mm)) $v = $mm[2];
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,40}$/', $k) && !in_array(strtoupper($k), BOT_RESERVED_ENV, true)) {
            $o[$k] = mb_substr($v, 0, 500);
        }
    }
    return $o;
}

/** नया कोड inbox में रखकर supervisor को deploy का आदेश */
function bot_stage(string $id, string $name, string $content, string $kind, string $req): void
{
    bot_dirs();
    $dir = bot_path('inbox', $id);
    if (is_dir($dir)) {
        foreach (glob($dir . '/*') ?: [] as $f) @unlink($f);
    } else {
        mkdir($dir, 0770, true);
    }
    file_put_contents($dir . '/' . $name, $content);
    file_put_contents($dir . '/deploy.json', json_encode(['kind' => $kind, 'name' => $name, 'req' => $req], JSON_UNESCAPED_UNICODE));
    bot_cmd('deploy', $id);
}

/**
 * नया Bot बनाए। $d: name, token, admin_id, owner (int), owner_name, via
 * @return array{ok:bool,id:string,msg:string}
 */
function bot_create(array $d): array
{
    $name = mb_substr(trim((string)($d['name'] ?? '')), 0, 30) ?: 'My Bot';
    $tok = trim((string)($d['token'] ?? ''));
    $adm = preg_replace('/\D/', '', (string)($d['admin_id'] ?? ''));
    [$ok, $un] = bot_check_token($tok);
    if (!$ok) return ['ok' => false, 'id' => '', 'msg' => $un];
    if (bot_token_used($tok)) return ['ok' => false, 'id' => '', 'msg' => 'यह Token पहले से किसी Bot में लगा है'];
    $id = 'b' . bin2hex(random_bytes(4));
    bot_put([
        'id' => $id,
        'owner' => (int)($d['owner'] ?? 0),
        'owner_name' => (string)($d['owner_name'] ?? ''),
        'name' => $name,
        'token' => $tok,
        'username' => $un,
        'admin_id' => $adm,
        'env' => [],
        'entry' => 'bot.py',
        'desired' => 'stopped',
        'uid' => bot_next_uid(),
        'created' => time(),
        'via' => (string)($d['via'] ?? 'web'),
    ]);
    return ['ok' => true, 'id' => $id, 'msg' => ''];
}

/** तैयार Starter Bot (Python 3, long polling) */
function bot_template(): string
{
    return <<<'PY'
import os, json, time, urllib.request

TOKEN = os.environ.get("BOT_TOKEN", "")
ADMIN = os.environ.get("ADMIN_ID", "")
API = "https://api.telegram.org/bot" + TOKEN + "/"
started = time.time()


def call(method, **params):
    req = urllib.request.Request(API + method, json.dumps(params).encode(), {"Content-Type": "application/json"})
    with urllib.request.urlopen(req, timeout=60) as r:
        data = json.load(r)
    if not data.get("ok"):
        raise RuntimeError(method + " ✗ " + str(data.get("description")))
    return data["result"]


def send(chat, text):
    call("sendMessage", chat_id=chat, text=text)


def handle(msg):
    text = (msg.get("text") or "").strip()
    chat = msg.get("chat", {}).get("id")
    if not text or not chat:
        return
    print("msg from", chat, ":", text[:50], flush=True)
    if text.startswith("/start"):
        send(chat, "👋 नमस्ते! मैं आपका Bot हूँ।\n/id · /ping · /help")
    elif text == "/help":
        send(chat, "/id आपकी ID\n/ping जाँच\n/admin सिर्फ़ Admin के लिए")
    elif text == "/id":
        send(chat, "🆔 आपकी ID: %s" % chat)
    elif text == "/ping":
        send(chat, "🏓 pong")
    elif text == "/admin":
        if str(chat) == ADMIN:
            send(chat, "⏱ चल रहा: %d सेकंड" % int(time.time() - started))
        else:
            send(chat, "⛔ यह कमांड सिर्फ़ Admin के लिए है")
    else:
        send(chat, "आपने लिखा: " + text)


def main():
    if not TOKEN:
        raise SystemExit("BOT_TOKEN सेट नहीं है। Variables में डालें।")
    me = call("getMe")
    print("Bot चालू: @" + me["username"], flush=True)
    offset, fails = 0, 0
    while True:
        try:
            for u in call("getUpdates", offset=offset, timeout=30):
                offset = u["update_id"] + 1
                try:
                    handle(u.get("message") or {})
                except Exception as e:
                    print("handler error:", e, flush=True)
            fails = 0
        except Exception as e:
            fails += 1
            print("error:", e, flush=True)
            time.sleep(min(60, 2 ** min(fails, 6)))


if __name__ == "__main__":
    main()
PY;
}

function bot_label(string $status): array
{
    $map = [
        'running' => ['🟢 Running', 'ok'],
        'starting' => ['🟡 Starting', 'wait'],
        'restarting' => ['🟡 Restarting', 'wait'],
        'installing' => ['🟡 Installing', 'wait'],
        'deploying' => ['🟡 Deploying', 'wait'],
        'stopped' => ['⚪ Stopped', 'off'],
        'crashed' => ['🔴 Crashed', 'bad'],
        'failed' => ['🔴 Failed', 'bad'],
    ];
    return $map[$status] ?? ['⚪ ' . $status, 'off'];
}

function bot_uptime(array $st): string
{
    if ($st['status'] !== 'running' || empty($st['started'])) return '—';
    $s = max(0, time() - (int)$st['started']);
    if ($s >= 86400) return intdiv($s, 86400) . ' दिन ' . intdiv($s % 86400, 3600) . ' घंटे';
    if ($s >= 3600) return intdiv($s, 3600) . ' घंटे ' . intdiv($s % 3600, 60) . ' मिनट';
    if ($s >= 60) return intdiv($s, 60) . ' मिनट ' . ($s % 60) . ' सेकंड';
    return $s . ' सेकंड';
}

function bot_tail(string $id, int $max = 60000): string
{
    $f = bot_path('logs', $id . '.log');
    if (!is_file($f)) return '';
    $sz = (int)filesize($f);
    $fp = fopen($f, 'rb');
    if (!$fp) return '';
    if ($sz > $max) fseek($fp, -$max, SEEK_END);
    $t = (string)stream_get_contents($fp);
    fclose($fp);
    return $sz > $max ? (string)preg_replace('/^[^\n]*\n/', '', $t, 1) : $t;
}

/** आख़िरी Traceback या error लाइनें (Errors सेक्शन के लिए) */
function bot_errors(string $id): string
{
    $t = bot_tail($id, 200000);
    $p = strrpos($t, 'Traceback (most recent call last)');
    if ($p !== false) return trim(substr($t, $p, 3000));
    $lines = array_values(array_filter(explode("\n", $t), fn($l) => preg_match('/error|exception|💥|❌|✗/iu', $l)));
    return trim(implode("\n", array_slice($lines, -8)));
}

/** Telegram की तरफ़ से Bot की नेटवर्क जाँच */
function bot_network(array $m): array
{
    $me = bot_tg((string)$m['token'], 'getMe');
    $wh = bot_tg((string)$m['token'], 'getWebhookInfo');
    if ($me === null) $api = 'unreachable';
    elseif (!empty($me['ok'])) $api = 'ok';
    else $api = 'bad_token';
    return [
        'api' => $api,
        'username' => (string)($me['result']['username'] ?? ''),
        'webhook' => (string)($wh['result']['url'] ?? ''),
        'pending' => (int)($wh['result']['pending_update_count'] ?? 0),
        'last_error' => (string)($wh['result']['last_error_message'] ?? ''),
    ];
}

/** फ़ाइल अपलोड (web से) की जाँच + stage; error message या '' */
function bot_upload(string $id, string $tmpPath, string $origName, int $size, string $req): string
{
    $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
    if ($size <= 0 || $size > BOT_UPLOAD_MAX) return 'फाइल खाली है या 20 MB से बड़ी है';
    $data = (string)file_get_contents($tmpPath);
    if ($ext === 'zip') {
        if (substr($data, 0, 2) !== 'PK') return 'यह सही ZIP फाइल नहीं है';
        bot_stage($id, 'upload.zip', $data, 'zip', $req);
        return '';
    }
    if ($ext === 'py') {
        $name = preg_replace('/[^A-Za-z0-9_.-]/', '_', basename($origName));
        bot_stage($id, $name, $data, 'py', $req);
        $m = bot_get($id);
        if ($m) {
            $m['entry'] = $name;
            bot_put($m);
        }
        return '';
    }
    return 'सिर्फ़ .py या .zip फाइल चलेगी';
}

/** Telegram से भेजी गई फ़ाइल (bytes) की stage */
function bot_upload_bytes(string $id, string $data, string $origName, string $req): string
{
    $tmp = tempnam(sys_get_temp_dir(), 'bh');
    if ($tmp === false) return 'temp फाइल नहीं बन सकी';
    file_put_contents($tmp, $data);
    $err = bot_upload($id, $tmp, $origName, strlen($data), $req);
    @unlink($tmp);
    return $err;
}

/** Bot पर लगाने लायक सारी जानकारी (UI के लिए) */
function bot_view(array $m): array
{
    $st = bot_state((string)$m['id']);
    [$label, $cls] = bot_label((string)$st['status']);
    return ['state' => $st, 'label' => $label, 'cls' => $cls, 'up' => bot_uptime($st)];
}

function bot_remove(string $id): void
{
    bot_cmd('delete', $id);
    @unlink(bot_path('meta', $id . '.json'));
}

/** start / stop / restart / delete — सबके लिए एक ही जगह। Message लौटाता है। */
function bot_op(string $id, string $op): string
{
    $m = bot_get($id);
    if (!$m) return 'Bot नहीं मिला';
    if ($op === 'start' || $op === 'restart') {
        bot_tg((string)$m['token'], 'deleteWebhook'); // polling के लिए webhook हटाना ज़रूरी है
        $m['desired'] = 'running';
        bot_put($m);
        bot_cmd($op, $id);
        return $op === 'start' ? '▶️ Start भेज दिया' : '🔄 Restart भेज दिया';
    }
    if ($op === 'stop') {
        $m['desired'] = 'stopped';
        bot_put($m);
        bot_cmd('stop', $id);
        return '⏹ Stop भेज दिया';
    }
    if ($op === 'delete') {
        bot_remove($id);
        return '🗑️ Bot हटा दिया';
    }
    return 'गलत कमांड';
}
