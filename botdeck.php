<?php
/* Telegram Bot Hosting — Bots की सूची, Deploy, Logs, Errors, Variables, Networking, Settings */
require_once __DIR__ . '/keygate.php';
kg_guard();
$user = require_login();
$admin = is_admin_user();
$uid = (int)$user['id'];
$owner = (string)$user['username'];

function bot_own_or_404(?string $id, ?array $user, bool $admin): ?array
{
    $m = $id !== null ? bot_get($id) : null;
    return ($m && bot_can($m, $user, $admin)) ? $m : null;
}

/* ---------- JSON API (live status / logs) ---------- */
if (isset($_GET['api'])) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    if ($_GET['api'] === 'list') {
        $out = [];
        foreach (bot_all() as $m) {
            if (!bot_can($m, $user, $admin)) continue;
            $v = bot_view($m);
            $out[$m['id']] = ['label' => $v['label'], 'cls' => $v['cls'], 'up' => $v['up']];
        }
        echo json_encode($out, JSON_UNESCAPED_UNICODE);
        exit;
    }
    $m = bot_own_or_404(get('bot'), $user, $admin);
    if (!$m) {
        http_response_code(404);
        echo '{}';
        exit;
    }
    $v = bot_view($m);
    echo json_encode([
        'log' => bot_tail((string)$m['id']),
        'label' => $v['label'], 'cls' => $v['cls'], 'up' => $v['up'],
        'msg' => (string)$v['state']['msg'],
        'err' => bot_errors((string)$m['id']),
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

/* ---------- Actions ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_ok()) {
        flash('Session खत्म हो गया, पेज दोबारा खोलें', 'err');
        redirect('botdeck.php');
    }
    $a = post('a');
    $bid = post('bid');

    if ($a === 'create') {
        $mine = array_filter(bot_all(), fn($m) => bot_can($m, $user, false));
        if (!$admin && count($mine) >= BOTDECK_MAX) {
            flash('आप अधिकतम ' . BOTDECK_MAX . ' Bots बना सकते हैं', 'err');
            redirect('botdeck.php');
        }
        $res = bot_create([
            'owner' => $uid, 'owner_name' => $owner, 'name' => post('name'),
            'token' => post('token'), 'admin_id' => post('admin_id'), 'via' => 'web',
        ]);
        if (!$res['ok']) {
            flash($res['msg'], 'err');
            redirect('botdeck.php');
        }
        if (post('tpl') === '1') bot_stage($res['id'], 'bot.py', bot_template(), 'py', '');
        flash('✅ Bot बन गया' . (post('tpl') === '1' ? ' — Starter कोड deploy हो रहा है। फिर ▶ Start दबाएँ।' : ' — अब Deployments टैब से कोड डालें।'));
        redirect('botdeck.php?bot=' . $res['id'] . '&tab=deploy');
    }

    $m = bot_own_or_404($bid, $user, $admin);
    if (!$m) {
        flash('Bot नहीं मिला या आपको इसकी अनुमति नहीं है', 'err');
        redirect('botdeck.php');
    }
    $back = 'botdeck.php?bot=' . $bid;

    switch ($a) {
        case 'op':
            $op = post('op');
            if (!in_array($op, ['start', 'stop', 'restart'], true)) break;
            flash(bot_op($bid, $op));
            redirect($back . ($op === 'stop' ? '' : '&tab=logs'));
        case 'delete':
            bot_remove($bid);
            flash('🗑️ Bot, उसका कोड और Logs हटा दिए गए');
            redirect('botdeck.php');
        case 'clearlogs':
            @file_put_contents(bot_path('logs', $bid . '.log'), '');
            flash('🧹 Logs साफ़ हो गए');
            redirect($back . '&tab=logs');
        case 'vars':
            $m['env'] = bot_parse_env(post('vars'));
            bot_put($m);
            $running = bot_state($bid)['status'] === 'running';
            if ($running) bot_cmd('restart', $bid);
            flash('✅ Variables सेव' . ($running ? ' — Bot restart हो रहा है' : ''));
            redirect($back . '&tab=vars');
        case 'save':
            $m['name'] = mb_substr(post('name'), 0, 30) ?: $m['name'];
            $m['admin_id'] = preg_replace('/\D/', '', post('admin_id'));
            $entry = post('entry', 'bot.py');
            if (preg_match('/^[\w.\/-]+\.py$/', $entry) && strpos($entry, '..') === false) $m['entry'] = $entry;
            $tok = post('token');
            if ($tok !== '' && !hash_equals((string)$m['token'], $tok)) {
                [$ok, $un] = bot_check_token($tok);
                if (!$ok) { flash($un, 'err'); redirect($back . '&tab=settings'); }
                if (bot_token_used($tok, $bid)) { flash('यह Token पहले से किसी दूसरे Bot में लगा है', 'err'); redirect($back . '&tab=settings'); }
                $m['token'] = $tok;
                $m['username'] = $un;
            }
            bot_put($m);
            $running = bot_state($bid)['status'] === 'running';
            if ($running) bot_cmd('restart', $bid);
            flash('✅ Settings सेव' . ($running ? ' — Bot restart हो रहा है' : ''));
            redirect($back . '&tab=settings');
        case 'deploy':
            $mode = post('mode');
            $req = trim(post('req'));
            if ($mode === 'tpl') {
                bot_stage($bid, 'bot.py', bot_template(), 'py', $req);
                $m['entry'] = 'bot.py';
                bot_put($m);
                flash('📦 Starter कोड deploy हो रहा है');
                redirect($back . '&tab=logs');
            }
            if ($mode === 'code') {
                $code = (string)($_POST['code'] ?? '');
                if (trim($code) === '' || strlen($code) > 2000000) { flash('कोड खाली है या बहुत बड़ा है', 'err'); redirect($back . '&tab=deploy'); }
                bot_stage($bid, 'bot.py', $code, 'py', $req);
                $m['entry'] = 'bot.py';
                bot_put($m);
                flash('📦 Deploy हो रहा है');
                redirect($back . '&tab=logs');
            }
            $f = $_FILES['file'] ?? null;
            if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                flash('फाइल अपलोड नहीं हुई (अधिकतम 20 MB)', 'err');
                redirect($back . '&tab=deploy');
            }
            $err = bot_upload($bid, (string)$f['tmp_name'], (string)$f['name'], (int)$f['size'], $req);
            if ($err !== '') { flash($err, 'err'); redirect($back . '&tab=deploy'); }
            flash('📦 फाइल deploy हो रही है');
            redirect($back . '&tab=logs');
    }
    redirect($back);
}

/* ---------- Page ---------- */
$flashed = null; // flash page_start में दिखता है
$bid = get('bot');
$B = $bid !== '' ? bot_own_or_404($bid, $user, $admin) : null;
if ($bid !== '' && !$B) {
    flash('यह Bot नहीं मिला', 'err');
    redirect('botdeck.php');
}
$tabs = ['logs' => '📜 Logs', 'deploy' => '🚀 Deployments', 'vars' => '🔧 Variables', 'network' => '🌐 Networking', 'settings' => '⚙️ Settings'];
$tab = array_key_exists(get('tab'), $tabs) ? get('tab') : 'logs';

page_start($B ? $B['name'] : 'Telegram Bot Hosting', ['nav' => true, 'active' => 'bots', 'user' => $user, 'admin' => $admin]);

if (!$B) {
    $mine = array_values(array_filter(bot_all(), fn($m) => bot_can($m, $user, $admin)));
    echo '<h1>🤖 Telegram Bot Hosting</h1>';
    echo '<p class="muted">हर Bot अलग सुरक्षित Linux user में चलता है। Server पर Python 3 तैयार है; <code>BOT_TOKEN</code> और <code>ADMIN_ID</code> अपने आप मिल जाते हैं।</p>';
    if (!$mine) echo '<div class="card muted">अभी कोई Bot नहीं है। नीचे से पहला Bot बनाएँ 👇</div>';
    foreach ($mine as $m) {
        $v = bot_view($m);
        echo '<a class="card bot-card" href="botdeck.php?bot=' . e($m['id']) . '"><div><h3>🤖 ' . e($m['name']) . ($m['username'] ? ' <span class="muted small">@' . e($m['username']) . '</span>' : '') . '</h3>'
            . '<div class="muted small">' . ($admin ? '👤 ' . e($m['owner_name'] ?: '—') . ' · ' : '') . 'चल रहा: <span data-up="' . e($m['id']) . '">' . e($v['up']) . '</span> · entry <code>' . e($m['entry']) . '</code></div></div>'
            . '<span class="pill ' . e($v['cls']) . '" data-id="' . e($m['id']) . '">' . e($v['label']) . '</span></a>';
    }
    $limit = $admin ? '' : ' अधिकतम ' . BOTDECK_MAX . ' Bots।';
    echo '<div class="card"><h2>➕ नया Bot बनाएँ</h2><form method="post" action="botdeck.php">' . csrf_field() . '<input type="hidden" name="a" value="create">'
        . '<div class="two"><div><label>Bot का नाम</label><input name="name" maxlength="30" placeholder="My Bot"></div><div><label>आपकी Telegram ID (Admin)</label><input name="admin_id" inputmode="numeric" placeholder="123456789"></div></div>'
        . '<label>Bot Token (BotFather से)</label><input name="token" required autocomplete="off" placeholder="123456789:AA...">'
        . '<label style="display:flex;gap:8px;align-items:center;color:var(--t)"><input type="checkbox" name="tpl" value="1" checked> ✨ Starter Bot कोड डालो (बाद में बदल सकते हैं)</label>'
        . '<button class="btn block" style="margin-top:10px">🚀 Bot बनाएँ</button></form>'
        . '<p class="muted small" style="margin-bottom:0">' . $limit . '</p></div>';
    echo '<script>setInterval(function(){fetch("botdeck.php?api=list",{credentials:"same-origin"}).then(function(r){return r.json()}).then(function(j){for(var id in j){var p=document.querySelector(\'[data-id="\'+id+\'"]\');if(p){p.textContent=j[id].label;p.className="pill "+j[id].cls}var u=document.querySelector(\'[data-up="\'+id+\'"]\');if(u)u.textContent=j[id].up}}).catch(function(){})},4000)</script>';
    page_end();
    exit;
}

$v = bot_view($B);
$id = (string)$B['id'];
$isRunning = $v['state']['status'] === 'running';
$errText = bot_errors($id);
echo '<div class="card"><div class="row between"><div><h1 style="margin:0">🤖 ' . e($B['name']) . '</h1>'
    . '<div class="muted small">' . ($B['username'] ? '<a href="https://t.me/' . e($B['username']) . '" target="_blank" rel="noopener">@' . e($B['username']) . '</a> · ' : '')
    . 'चल रहा: <span id="up">' . e($v['up']) . '</span>' . ($admin ? ' · 👤 ' . e($B['owner_name'] ?: '—') : '') . ' · entry <code>' . e($B['entry']) . '</code></div></div>'
    . '<span class="pill ' . e($v['cls']) . '" id="st">' . e($v['label']) . '</span></div>'
    . '<div class="row" style="margin-top:12px">'
    . '<form method="post" action="botdeck.php">' . csrf_field() . '<input type="hidden" name="a" value="op"><input type="hidden" name="bid" value="' . e($id) . '"><input type="hidden" name="op" value="start"><button class="btn g">▶ Start</button></form>'
    . '<form method="post" action="botdeck.php">' . csrf_field() . '<input type="hidden" name="a" value="op"><input type="hidden" name="bid" value="' . e($id) . '"><input type="hidden" name="op" value="stop"><button class="btn r">■ Stop</button></form>'
    . '<form method="post" action="botdeck.php">' . csrf_field() . '<input type="hidden" name="a" value="op"><input type="hidden" name="bid" value="' . e($id) . '"><input type="hidden" name="op" value="restart"><button class="btn n">↻ Restart</button></form>'
    . '</div></div>';

echo '<div class="tabs">';
foreach ($tabs as $k => $label) {
    echo '<a class="' . ($tab === $k ? 'on' : '') . '" href="botdeck.php?bot=' . e($id) . '&tab=' . $k . '">' . $label . '</a>';
}
echo '</div>';

if ($tab === 'logs') {
    echo '<div id="errbox" class="card" style="' . ($errText === '' ? 'display:none;' : '') . 'border-color:#7a2a36"><h2 style="color:#ffc2c9">🔴 Error</h2><pre class="err" id="errtxt">' . e($errText) . '</pre></div>';
    echo '<div class="card"><pre class="log" id="lg">' . e(bot_tail($id)) . '</pre>'
        . '<div class="row between" style="margin-top:10px"><form method="post" action="botdeck.php">' . csrf_field() . '<input type="hidden" name="a" value="clearlogs"><input type="hidden" name="bid" value="' . e($id) . '"><button class="btn s n">🧹 Logs साफ़ करें</button></form>'
        . '<span class="muted small"><span class="blink">●</span> लाइव · हर 2.5 सेकंड में अपडेट</span></div></div>';
    $js = 'var BOT=' . json_encode($id) . ',el=document.getElementById("lg"),eb=document.getElementById("errbox"),et=document.getElementById("errtxt");'
        . 'el.scrollTop=el.scrollHeight;'
        . 'function poll(){fetch("botdeck.php?api=logs&bot="+encodeURIComponent(BOT),{credentials:"same-origin",cache:"no-store"}).then(function(r){return r.json()}).then(function(j){'
        . 'var near=el.scrollHeight-el.scrollTop-el.clientHeight<80;el.textContent=j.log||"(अभी कोई log नहीं)";if(near)el.scrollTop=el.scrollHeight;'
        . 'var s=document.getElementById("st");s.textContent=j.label;s.className="pill "+j.cls;document.getElementById("up").textContent=j.up;'
        . 'if(j.err){eb.style.display="";et.textContent=j.err}else{eb.style.display="none"}'
        . '}).catch(function(){})}setInterval(poll,2500);';
    page_end('<script>(function(){' . $js . '})()</script>');
    exit;
}

if ($tab === 'deploy') {
    $hist = array_reverse(array_slice((array)($v['state']['hist'] ?? []), -15));
    echo '<div class="card"><h2>🕘 Deployment इतिहास</h2>';
    if (!$hist) echo '<p class="muted">अभी कोई deployment नहीं हुआ। नीचे से कोड डालें।</p>';
    echo '<ul class="tl">';
    foreach ($hist as $h) {
        $cls = !empty($h['ok']) ? 'ok' : (($h['ev'] ?? '') === 'crash' || empty($h['ok']) ? 'bad' : 'wait');
        echo '<li class="' . e($cls) . '"><b>' . e($h['ev'] ?? '') . '</b> <span class="muted small">' . ts((int)($h['t'] ?? 0)) . '</span><div class="small">' . e($h['msg'] ?? '') . '</div></li>';
    }
    echo '</ul></div>';
    echo '<div class="card"><h2>📁 फाइल अपलोड (.py या .zip, 20 MB तक)</h2><form method="post" action="botdeck.php" enctype="multipart/form-data">' . csrf_field()
        . '<input type="hidden" name="a" value="deploy"><input type="hidden" name="bid" value="' . e($id) . '"><input type="hidden" name="mode" value="file">'
        . '<input type="file" name="file" accept=".py,.zip" required>'
        . '<label>requirements.txt (ऑप्शनल — हर लाइन में एक package, जैसे pyTelegramBotAPI)</label><textarea name="req" style="min-height:70px" placeholder="pyTelegramBotAPI==4.19.0"></textarea>'
        . '<button class="btn" style="margin-top:8px">🚀 Deploy</button></form></div>';
    echo '<div class="card"><h2>✍️ कोड पेस्ट करें (bot.py)</h2><form method="post" action="botdeck.php">' . csrf_field()
        . '<input type="hidden" name="a" value="deploy"><input type="hidden" name="bid" value="' . e($id) . '"><input type="hidden" name="mode" value="code">'
        . '<textarea name="code" style="min-height:220px" placeholder="import os&#10;TOKEN = os.environ[&quot;BOT_TOKEN&quot;]" required></textarea>'
        . '<label>requirements.txt (ऑप्शनल)</label><textarea name="req" style="min-height:60px"></textarea>'
        . '<button class="btn" style="margin-top:8px">🚀 Deploy</button></form></div>';
    echo '<div class="card"><h2>✨ Starter Bot</h2><p class="muted">/start, /id, /ping, /help और Admin के लिए /admin वाला तैयार Bot।</p>'
        . '<form method="post" action="botdeck.php">' . csrf_field() . '<input type="hidden" name="a" value="deploy"><input type="hidden" name="bid" value="' . e($id) . '"><input type="hidden" name="mode" value="tpl"><button class="btn n">✨ Starter कोड डालें</button></form></div>';
    page_end();
    exit;
}

if ($tab === 'vars') {
    $lines = '';
    foreach (($B['env'] ?? []) as $k => $val) $lines .= $k . '=' . $val . "\n";
    echo '<div class="card"><h2>🔧 Environment Variables</h2>'
        . '<p class="muted small"><code>BOT_TOKEN</code> और <code>ADMIN_ID</code> अपने आप मिलते हैं (इन्हें यहाँ नहीं बदल सकते, Settings से बदलें)। बाकी हर लाइन में <code>KEY=VALUE</code>। सेव करने पर चालू Bot restart होगा।</p>'
        . '<form method="post" action="botdeck.php">' . csrf_field() . '<input type="hidden" name="a" value="vars"><input type="hidden" name="bid" value="' . e($id) . '">'
        . '<textarea name="vars" style="min-height:240px" placeholder="API_KEY=abc123&#10;DEBUG=0">' . e($lines) . '</textarea>'
        . '<button class="btn">💾 सेव करें</button></form></div>';
    page_end();
    exit;
}

if ($tab === 'network') {
    $net = bot_network($B);
    $apiTxt = ['ok' => '🟢 Telegram से जुड़ा है', 'unreachable' => '🟡 Telegram तक पहुँच नहीं हुई (Server का network जाँचें)', 'bad_token' => '🔴 Token गलत है'][$net['api']] ?? $net['api'];
    echo '<div class="card"><h2>🌐 Networking</h2><div class="kv">'
        . '<div>कनेक्शन का तरीका</div><div>Long polling (कोई inbound port नहीं चाहिए)</div>'
        . '<div>Telegram API</div><div>' . e($apiTxt) . ($net['username'] ? ' · @' . e($net['username']) : '') . '</div>'
        . '<div>Webhook</div><div>' . ($net['webhook'] === '' ? '✅ खाली (polling के लिए सही)' : '⚠️ ' . e($net['webhook']) . ' — Start दबाने पर हट जाएगा') . '</div>'
        . '<div>Pending updates</div><div>' . (int)$net['pending'] . '</div>'
        . '<div>आख़िरी Telegram error</div><div>' . ($net['last_error'] !== '' ? '<span style="color:#ffb0b8">' . e($net['last_error']) . '</span>' : '—') . '</div>'
        . '<div>Process</div><div>' . e($v['label']) . ($v['state']['pid'] ? ' · PID ' . (int)$v['state']['pid'] : '') . '</div>'
        . '</div><p class="muted small" style="margin-top:12px">Bot Telegram से खुद जुड़ता है, इसलिए अलग से domain या port की ज़रूरत नहीं।</p>'
        . '<form method="post" action="botdeck.php">' . csrf_field() . '<input type="hidden" name="a" value="op"><input type="hidden" name="bid" value="' . e($id) . '"><input type="hidden" name="op" value="restart"><button class="btn n">↻ Restart करके फिर जाँचें</button></form></div>';
    page_end();
    exit;
}

/* settings */
echo '<div class="card"><h2>⚙️ Settings</h2><form method="post" action="botdeck.php">' . csrf_field() . '<input type="hidden" name="a" value="save"><input type="hidden" name="bid" value="' . e($id) . '">'
    . '<label>Bot का नाम</label><input name="name" value="' . e($B['name']) . '" maxlength="30">'
    . '<label>Bot Token (अभी सेट है: ••••' . e(substr((string)$B['token'], -5)) . ' — बदलना हो तो नया डालें)</label><input name="token" placeholder="नया Token (ख़ाली छोड़ें तो वही रहेगा)" autocomplete="off">'
    . '<div class="two"><div><label>Admin Telegram ID (ADMIN_ID)</label><input name="admin_id" inputmode="numeric" value="' . e($B['admin_id']) . '"></div>'
    . '<div><label>Entry फाइल</label><input name="entry" value="' . e($B['entry']) . '"></div></div>'
    . '<button class="btn">💾 सेव करें</button></form></div>';
echo '<div class="card" style="border-color:#7a2a36"><h2 style="color:#ffb0b8">⚠️ Danger Zone</h2><p class="muted">Bot, उसका कोड और Logs हमेशा के लिए हट जाएँगे।</p>'
    . '<form method="post" action="botdeck.php" onsubmit="return confirm(\'पक्का? यह वापस नहीं आएगा\')">' . csrf_field() . '<input type="hidden" name="a" value="delete"><input type="hidden" name="bid" value="' . e($id) . '"><button class="btn r">🗑️ Bot हटाएँ</button></form></div>';
page_end();
