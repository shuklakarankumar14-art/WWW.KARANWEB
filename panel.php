<?php
/* Admin Panel: Keys · Plans/Orders · Links · Bots (फाइल अपलोड करके होस्ट) · Users · Logs · Settings */
require_once __DIR__ . '/keygate.php';
kg_boot_once();

$tab = get('t', 'home');
$tabs = [
    'home' => '📊 रिपोर्ट', 'keys' => '🔑 Keys', 'plans' => '💎 Plans & Orders', 'links' => '🔗 Links',
    'bots' => '🤖 Bots', 'users' => '👥 Users', 'logs' => '📜 Logs', 'settings' => '⚙️ Settings',
];
if (!isset($tabs[$tab])) $tab = 'home';

/* ---------- Login ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('a') === 'login') {
    if (!csrf_ok()) {
        flash('Session खत्म हो गया, दोबारा कोशिश करें', 'err');
    } elseif ((int)val('SELECT COUNT(*) FROM attempts WHERE ip = ? AND t > ?', ['p:' . client_ip(), time() - 600]) >= 6) {
        flash('बहुत ज़्यादा कोशिशें, 10 मिनट बाद आएँ', 'err');
    } elseif (panel_pw_env() === '' && cfg('pw_hash') === '') {
        flash('ADMIN_PASSWORD (Railway Variables) सेट नहीं है', 'err');
    } elseif (panel_pw_ok(post('pw'))) {
        app_start();
        session_regenerate_id(true);
        set_admin_cookie();
        klog('panel', 'Admin login · ' . client_ip());
        redirect('panel.php');
    } else {
        q('INSERT INTO attempts(ip,t) VALUES(?,?)', ['p:' . client_ip(), time()]);
        klog('panel', 'गलत Admin पासवर्ड · ' . client_ip());
        flash('पासवर्ड गलत है ❌', 'err');
    }
    redirect('panel.php');
}

if (!is_site_admin()) {
    $body = '<div class="card gate"><div class="ic">🛡️</div><h1>Admin Panel</h1>'
        . '<form method="post" action="panel.php">' . csrf_field() . '<input type="hidden" name="a" value="login">'
        . '<label>Admin पासवर्ड</label><input type="password" name="pw" autocomplete="current-password" autofocus required>'
        . '<button class="btn block">🔓 लॉगिन</button></form>'
        . '<p class="muted small" style="margin-top:12px"><a href="gate.php">⬅ वापस</a></p></div>';
    page_plain('Admin Login', $body);
    exit;
}

/* ---------- Actions (Admin के लिए POST) ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_ok()) {
        flash('Session खत्म हो गया, पेज दोबारा खोलें', 'err');
        redirect('panel.php?t=' . $tab);
    }
    $a = post('a');
    $id = (int)post('id', '0');
    $back = 'panel.php?t=' . $tab;
    klog('panel', $a . ($id ? ' #' . $id : ''));
    switch ($a) {
        case 'logout':
            setcookie('kg_a', '', ['expires' => time() - 3600, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax', 'secure' => is_https()]);
            logout_user();
            redirect('gate.php');
        case 'gen':
            $d = parse_dur(post('dur', '1d'));
            if ($d === null) { flash('समय गलत है (उदा. 30m, 2h, 7d, 1mo, life)', 'err'); break; }
            $n = max(1, min(500, (int)post('n', '1')));
            $codes = make_keys(0, $d, (float)str_replace(',', '.', post('price', '0')), $n, max(1, (int)post('dev', '1')), post('note'));
            flash($n . ' Key बन गई: ' . implode('  ', $codes));
            break;
        case 'rev': q('UPDATE keys SET revoked = 1 WHERE id = ?', [$id]); flash('🚫 Key बंद की गई'); break;
        case 'res': q('UPDATE keys SET revoked = 0 WHERE id = ?', [$id]); flash('♻️ Key फिर चालू'); break;
        case 'del':
            q('DELETE FROM sessions WHERE key_id = ?', [$id]);
            q('DELETE FROM keys WHERE id = ?', [$id]);
            flash('🗑️ Key हटाई गई');
            break;
        case 'addplan':
            $d = parse_dur(post('dur', '30d'));
            $nm = mb_substr(post('name'), 0, 40);
            if ($d === null || $nm === '') { flash('प्लान का नाम या समय गलत है', 'err'); break; }
            q('INSERT INTO plans(name,dur,price,dev) VALUES(?,?,?,?)', [$nm, $d, (float)str_replace(',', '.', post('price', '0')), max(1, (int)post('dev', '1'))]);
            flash('✅ प्लान जुड़ गया');
            break;
        case 'delplan': q('DELETE FROM plans WHERE id = ?', [$id]); flash('🗑️ प्लान हटा'); break;
        case 'okord':
            $c = approve_order($id);
            flash($c !== '' ? "✅ Approved · Key: $c" : 'Order नहीं मिला या पहले हो चुका', $c !== '' ? 'ok' : 'err');
            break;
        case 'noord': q("UPDATE orders SET status = 'rejected' WHERE id = ? AND status = 'pending'", [$id]); flash('❌ Order reject'); break;
        case 'addlink':
            $title = mb_substr(post('title'), 0, 60);
            $url = post('url');
            if ($title === '' || !link_url_ok($url)) { flash('नाम भरें और सही http(s) link डालें', 'err'); break; }
            q('INSERT INTO links(title,url,sort,created_at) VALUES(?,?,?,?)', [$title, $url, (int)post('sort', '0'), time()]);
            flash('✅ Link सेव हुआ');
            break;
        case 'dellink': q('DELETE FROM links WHERE id = ?', [$id]); flash('🗑️ Link हटा'); break;
        case 'bot_create':
            $name = mb_substr(post('name'), 0, 30) ?: 'My Bot';
            $res = bot_create(['owner' => 0, 'owner_name' => 'Panel', 'name' => $name, 'token' => post('token'), 'admin_id' => post('admin_id'), 'via' => 'panel']);
            if (!$res['ok']) { flash($res['msg'], 'err'); break; }
            $bid = $res['id'];
            $f = $_FILES['file'] ?? null;
            if ($f && ($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
                $err = bot_upload($bid, (string)$f['tmp_name'], (string)$f['name'], (int)$f['size'], post('req'));
                if ($err !== '') { bot_remove($bid); flash($err, 'err'); break; }
            } else {
                bot_stage($bid, 'bot.py', bot_template(), 'py', '');
            }
            flash('✅ Bot बन गया (' . $bid . ') — deploy हो रहा है, फिर ▶ Start दबाएँ');
            break;
        case 'bot_op':
            $bid = (string)post('bid');
            $op = post('op');
            if (!in_array($op, ['start', 'stop', 'restart', 'delete'], true)) { flash('गलत कमांड', 'err'); break; }
            flash(bot_op($bid, $op));
            break;
        case 'addadm':
            if ($id > 0) {
                q('INSERT OR IGNORE INTO admins(tg_id,name,added_by,created_at) VALUES(?,?,?,?)', [$id, mb_substr(post('name'), 0, 40), 0, time()]);
                flash('✅ Telegram Admin जुड़ गया');
            } else {
                flash('सही Telegram ID डालें', 'err');
            }
            break;
        case 'rmadm': q('DELETE FROM admins WHERE tg_id = ?', [$id]); flash('✅ Admin हटाया गया'); break;
        case 'save':
            foreach (['owner_id', 'tg_contact', 'site_title', 'currency', 'upi'] as $k) setcfg($k, post($k));
            $bu = ltrim(post('bot_user'), '@');
            if ($bu !== '') setcfg('bot_user', $bu);
            if (post('bot_token') !== '') setcfg('bot_token', post('bot_token'));
            $msg = 'Settings सेव हुईं';
            if (cfg('bot_token', 'BOT_TOKEN') !== '') {
                [$r] = set_webhook();
                $msg .= !empty($r['ok']) ? ' · 🤖 KeyGate बॉट चालू' : ' · ⚠️ Webhook नहीं लगा: ' . ($r['description'] ?? 'Token जाँचें');
            }
            flash($msg);
            break;
        case 'hook':
            [$r, $me] = set_webhook();
            flash(!empty($r['ok']) ? '✅ Webhook चालू! बॉट: @' . ($me['result']['username'] ?? '') : 'Webhook नहीं लगा: ' . ($r['description'] ?? 'BOT_TOKEN जाँचें'), !empty($r['ok']) ? 'ok' : 'err');
            break;
        case 'chpw':
            $np = (string)post('npw');
            if (strlen($np) < 8) { flash('पासवर्ड कम से कम 8 अक्षर का हो', 'err'); break; }
            setcfg('pw_hash', password_hash($np, PASSWORD_DEFAULT));
            set_admin_cookie();
            flash('✅ Panel पासवर्ड बदल गया');
            break;
    }
    redirect($back);
}

/* ---------- Page ---------- */
$cur = cur();
$o = '<h1>🛡️ Admin Panel</h1><div class="tabs">';
foreach ($tabs as $k => $v) $o .= '<a class="' . ($tab === $k ? 'on' : '') . '" href="panel.php?t=' . $k . '">' . $v . '</a>';
$o .= '</div>';
$o .= '<form method="post" action="panel.php" style="margin:0 0 10px">' . csrf_field() . '<input type="hidden" name="a" value="logout"><button class="btn s n">⏻ Admin Logout</button></form>';

if ($tab === 'home') {
    $s = stats(null);
    $grid = [['🔑', 'कुल Keys', $s['total']], ['🆕', 'Unused', $s['unused']], ['✅', 'Active', $s['active']], ['⌛', 'Expired', $s['expired']],
        ['🚫', 'Revoked', $s['revoked']], ['📱', 'Devices', $s['dev']], ['🤖', 'Bot Users', $s['users']], ['💰', 'कमाई', $cur . money($s['rev'])],
        ['🤖', 'होस्ट Bots', count(bot_all())], ['🌐', 'Websites', (int)sdb()->query('SELECT COUNT(*) FROM websites')->fetchColumn()],
        ['👤', 'Site Users', (int)sdb()->query('SELECT COUNT(*) FROM users')->fetchColumn()], ['🛒', 'Pending Orders', (int)val("SELECT COUNT(*) FROM orders WHERE status = 'pending'")]];
    $o .= '<div class="grid">';
    foreach ($grid as $x) $o .= '<div class="stat"><span>' . $x[0] . ' ' . $x[1] . '</span><b>' . e($x[2]) . '</b></div>';
    $o .= '</div><div class="card"><h2>📅 आज</h2><p>' . $s['today_new'] . ' Keys बनीं · ' . $s['today_act'] . ' Activate हुईं</p></div>';
    $o .= '<div class="card"><h2>📜 हाल की गतिविधि</h2><div class="tw"><table><tr><th>समय</th><th>कौन</th><th>क्या हुआ</th></tr>';
    foreach (all('SELECT * FROM logs ORDER BY id DESC LIMIT 10') as $r) $o .= '<tr><td>' . ts((int)$r['t']) . '</td><td>' . e($r['who']) . '</td><td>' . e($r['act']) . '</td></tr>';
    $o .= '</table></div></div>';
} elseif ($tab === 'keys') {
    $o .= '<div class="card"><h2>➕ नई Key बनाएँ</h2><form method="post" action="panel.php?t=keys">' . csrf_field() . '<input type="hidden" name="a" value="gen">'
        . '<div class="two"><div><label>समय (1h · 7d · 1mo · life)</label><input name="dur" value="1d" list="dl" required><datalist id="dl"><option value="1h"><option value="1d"><option value="7d"><option value="30d"><option value="life"></datalist></div>'
        . '<div><label>प्राइस (' . e($cur) . ')</label><input name="price" value="0"></div>'
        . '<div><label>कितनी Keys (1-500)</label><input name="n" type="number" min="1" max="500" value="1"></div>'
        . '<div><label>Max Devices</label><input name="dev" type="number" min="1" value="1"></div></div>'
        . '<label>नोट (ऑप्शनल)</label><input name="note" maxlength="80"><button class="btn">🔑 बनाएँ</button></form></div>';
    $qs = get('q');
    $rows = $qs !== ''
        ? all('SELECT k.*, (SELECT COUNT(*) FROM sessions s WHERE s.key_id = k.id) AS dev FROM keys k WHERE code LIKE ? OR note LIKE ? ORDER BY id DESC LIMIT 100', ["%$qs%", "%$qs%"])
        : all('SELECT k.*, (SELECT COUNT(*) FROM sessions s WHERE s.key_id = k.id) AS dev FROM keys k ORDER BY id DESC LIMIT 100');
    $o .= '<div class="card"><h2>🗝️ Keys</h2>'
        . '<form method="get" action="panel.php"><input type="hidden" name="t" value="keys"><input name="q" placeholder="🔍 Key या नोट खोजें" value="' . e($qs) . '"></form>'
        . '<div class="tw"><table><tr><th>Key</th><th>समय</th><th>प्राइस</th><th>Status</th><th>Devices</th><th>बचा</th><th></th></tr>';
    foreach ($rows as $r) {
        $st = kstat($r);
        $o .= '<tr><td class="mono">' . e($r['code']) . '</td><td>' . e(fmt_dur((int)$r['duration'])) . '</td><td>' . e($cur . money($r['price'])) . '</td><td><span class="pill ' . ($st === 'active' ? 'ok' : ($st === 'revoked' || $st === 'expired' ? 'bad' : 'off')) . '">' . e(KG_EMOJI[$st] . ' ' . $st) . '</span></td><td>' . (int)$r['dev'] . '/' . (int)$r['max_dev'] . '</td><td>' . e($r['activated_at'] ? left($r['expires_at']) : '—') . '</td><td>'
            . '<form method="post" action="panel.php?t=keys" style="display:inline">' . csrf_field() . '<input type="hidden" name="id" value="' . (int)$r['id'] . '"><input type="hidden" name="a" value="' . ($r['revoked'] ? 'res' : 'rev') . '"><button class="btn s n">' . ($r['revoked'] ? '♻️' : '🚫') . '</button></form> '
            . '<form method="post" action="panel.php?t=keys" style="display:inline" onsubmit="return confirm(\'Key हटाएँ?\')">' . csrf_field() . '<input type="hidden" name="id" value="' . (int)$r['id'] . '"><input type="hidden" name="a" value="del"><button class="btn s r">🗑️</button></form></td></tr>';
    }
    $o .= '</table></div></div>';
} elseif ($tab === 'plans') {
    $o .= '<div class="card"><h2>💎 नया प्लान</h2><form method="post" action="panel.php?t=plans">' . csrf_field() . '<input type="hidden" name="a" value="addplan">'
        . '<div class="two"><div><label>नाम</label><input name="name" required placeholder="1 महीना"></div><div><label>समय (1d · 30d · 1y · life)</label><input name="dur" value="30d" required></div>'
        . '<div><label>प्राइस</label><input name="price" value="99"></div><div><label>Max Devices</label><input name="dev" type="number" min="1" value="1"></div></div><button class="btn">➕ जोड़ें</button></form></div>';
    $o .= '<div class="card"><h2>प्लान</h2><div class="tw"><table><tr><th>नाम</th><th>समय</th><th>प्राइस</th><th>Devices</th><th></th></tr>';
    foreach (all('SELECT * FROM plans ORDER BY price') as $r) {
        $o .= '<tr><td>' . e($r['name']) . '</td><td>' . e(fmt_dur((int)$r['dur'])) . '</td><td>' . e($cur . money($r['price'])) . '</td><td>' . (int)$r['dev'] . '</td><td><form method="post" action="panel.php?t=plans">' . csrf_field() . '<input type="hidden" name="a" value="delplan"><input type="hidden" name="id" value="' . (int)$r['id'] . '"><button class="btn s r">🗑️</button></form></td></tr>';
    }
    $o .= '</table></div></div><div class="card"><h2>🛒 Orders</h2><div class="tw"><table><tr><th>Order</th><th>यूज़र</th><th>प्लान</th><th>Ref / UTR</th><th>Status</th><th></th></tr>';
    foreach (all('SELECT o.*, p.name AS pn, p.price AS pp FROM orders o LEFT JOIN plans p ON p.id = o.plan_id ORDER BY o.id DESC LIMIT 100') as $r) {
        $o .= '<tr><td class="mono">' . e($r['code']) . '</td><td>' . e($r['name']) . '<br><span class="muted small">' . e($r['contact']) . '</span></td><td>' . e($r['pn']) . ' · ' . e($cur . money($r['pp'])) . '</td><td>' . e($r['ref']) . '</td><td>' . e($r['status']) . '</td><td>';
        if ($r['status'] === 'pending') {
            $o .= '<form method="post" action="panel.php?t=plans" style="display:inline">' . csrf_field() . '<input type="hidden" name="a" value="okord"><input type="hidden" name="id" value="' . (int)$r['id'] . '"><button class="btn s g">✅</button></form> '
                . '<form method="post" action="panel.php?t=plans" style="display:inline">' . csrf_field() . '<input type="hidden" name="a" value="noord"><input type="hidden" name="id" value="' . (int)$r['id'] . '"><button class="btn s r">❌</button></form>';
        }
        $o .= '</td></tr>';
    }
    $o .= '</table></div></div>';
} elseif ($tab === 'links') {
    $o .= '<div class="card"><h2>🔗 नया Link</h2><p class="muted small">ये Links लॉगिन के बाद Dashboard पर सब यूज़र्स को दिखेंगे।</p><form method="post" action="panel.php?t=links">' . csrf_field() . '<input type="hidden" name="a" value="addlink">'
        . '<div class="two"><div><label>नाम (जैसे: Support Group)</label><input name="title" maxlength="60" required></div><div><label>URL (https://…)</label><input name="url" maxlength="500" required placeholder="https://"></div></div>'
        . '<label>क्रम (छोटी संख्या पहले)</label><input name="sort" type="number" value="0" style="max-width:140px"><button class="btn">💾 सेव करें</button></form></div>';
    $o .= '<div class="card"><h2>सेव हुए Links</h2>';
    $rows = links_all();
    if (!$rows) $o .= '<p class="muted">अभी कोई Link नहीं।</p>';
    foreach ($rows as $r) {
        $o .= '<div class="row between" style="padding:8px 0;border-bottom:1px solid var(--bd)"><div><b>' . e($r['title']) . '</b><div class="muted small mono">' . e($r['url']) . '</div></div>'
            . '<form method="post" action="panel.php?t=links" onsubmit="return confirm(\'Link हटाएँ?\')">' . csrf_field() . '<input type="hidden" name="a" value="dellink"><input type="hidden" name="id" value="' . (int)$r['id'] . '"><button class="btn s r">🗑️ हटाएँ</button></form></div>';
    }
    $o .= '</div>';
} elseif ($tab === 'bots') {
    $o .= '<div class="card"><h2>➕ नया Bot होस्ट करें</h2><p class="muted small">Bot का .py या .zip फाइल भी यहीं से अपलोड कर सकते हैं। फाइल न दें तो Starter Bot लगेगा।</p>'
        . '<form method="post" action="panel.php?t=bots" enctype="multipart/form-data">' . csrf_field() . '<input type="hidden" name="a" value="bot_create">'
        . '<div class="two"><div><label>Bot का नाम</label><input name="name" maxlength="30" placeholder="My Bot"></div><div><label>Admin Telegram ID</label><input name="admin_id" inputmode="numeric"></div></div>'
        . '<label>Bot Token (BotFather से)</label><input name="token" required autocomplete="off" placeholder="123456789:AA...">'
        . '<label>फाइल (.py या .zip, ऑप्शनल)</label><input type="file" name="file" accept=".py,.zip">'
        . '<label>requirements.txt (ऑप्शनल, हर लाइन में एक package)</label><textarea name="req" style="min-height:70px"></textarea>'
        . '<button class="btn">🚀 Bot बनाएँ</button></form></div>';
    $o .= '<div class="card"><h2>सभी Bots</h2>';
    $bots = bot_all();
    if (!$bots) $o .= '<p class="muted">अभी कोई Bot नहीं।</p>';
    foreach ($bots as $m) {
        $v = bot_view($m);
        $o .= '<div class="row between" style="padding:10px 0;border-bottom:1px solid var(--bd)"><div><b>' . e($m['name']) . '</b> <span class="mono muted small">' . e($m['id']) . '</span>'
            . '<div class="muted small">' . ($m['username'] ? '@' . e($m['username']) . ' · ' : '') . e($m['owner_name'] ?: '—') . ' · ' . e($v['up']) . '</div></div>'
            . '<div class="row"><span class="pill ' . e($v['cls']) . '">' . e($v['label']) . '</span>'
            . '<form method="post" action="panel.php?t=bots" style="display:inline">' . csrf_field() . '<input type="hidden" name="a" value="bot_op"><input type="hidden" name="bid" value="' . e($m['id']) . '"><input type="hidden" name="op" value="start"><button class="btn s g">▶</button></form>'
            . '<form method="post" action="panel.php?t=bots" style="display:inline">' . csrf_field() . '<input type="hidden" name="a" value="bot_op"><input type="hidden" name="bid" value="' . e($m['id']) . '"><input type="hidden" name="op" value="stop"><button class="btn s n">⏹</button></form>'
            . '<a class="btn s n" href="botdeck.php?bot=' . e($m['id']) . '">📜 खोलें</a>'
            . '<form method="post" action="panel.php?t=bots" style="display:inline" onsubmit="return confirm(\'Bot और उसका कोड हमेशा के लिए हटाएँ?\')">' . csrf_field() . '<input type="hidden" name="a" value="bot_op"><input type="hidden" name="bid" value="' . e($m['id']) . '"><input type="hidden" name="op" value="delete"><button class="btn s r">🗑️</button></form>'
            . '</div></div>';
    }
    $o .= '</div>';
} elseif ($tab === 'users') {
    $o .= '<div class="card"><h2>🛡️ Telegram Admin जोड़ें</h2><form method="post" action="panel.php?t=users">' . csrf_field() . '<input type="hidden" name="a" value="addadm">'
        . '<div class="two"><div><label>Telegram ID (बॉट में /start भेजने पर दिखती है)</label><input name="id" type="number" required></div><div><label>नाम</label><input name="name" maxlength="40"></div></div><button class="btn">➕ जोड़ें</button></form>';
    $o .= '<div class="tw" style="margin-top:12px"><table><tr><th>ID</th><th>नाम</th><th></th></tr>';
    $o .= '<tr><td class="mono">' . e(owner_id()) . '</td><td>👑 मालिक</td><td></td></tr>';
    foreach (all('SELECT * FROM admins ORDER BY tg_id') as $r) {
        $o .= '<tr><td class="mono">' . (int)$r['tg_id'] . '</td><td>' . e($r['name']) . '</td><td><form method="post" action="panel.php?t=users">' . csrf_field() . '<input type="hidden" name="a" value="rmadm"><input type="hidden" name="id" value="' . (int)$r['tg_id'] . '"><button class="btn s r">🗑️</button></form></td></tr>';
    }
    $o .= '</table></div></div>';
    $o .= '<div class="card"><h2>🌐 Website Users (आख़िरी 50)</h2><div class="tw"><table><tr><th>Username</th><th>Email</th><th>Admin</th><th>जुड़े</th><th>आख़िरी लॉगिन</th></tr>';
    foreach (sdb()->query('SELECT username, email, is_admin, created_at, last_login FROM users ORDER BY id DESC LIMIT 50')->fetchAll() as $r) {
        $o .= '<tr><td>' . e($r['username']) . '</td><td>' . e($r['email']) . '</td><td>' . ((int)$r['is_admin'] ? '✅' : '—') . '</td><td>' . ts((int)$r['created_at']) . '</td><td>' . ts((int)$r['last_login']) . '</td></tr>';
    }
    $o .= '</table></div></div>';
    $o .= '<div class="card"><h2>📱 Telegram Bot Users: ' . val('SELECT COUNT(*) FROM tg_users') . '</h2><div class="tw"><table><tr><th>ID</th><th>नाम</th><th>Username</th><th>आख़िरी बार</th></tr>';
    foreach (all('SELECT * FROM tg_users ORDER BY last_seen DESC LIMIT 50') as $r) {
        $o .= '<tr><td class="mono">' . (int)$r['tg_id'] . '</td><td>' . e($r['name']) . '</td><td>' . ($r['username'] ? '@' . e($r['username']) : '—') . '</td><td>' . ts((int)$r['last_seen']) . '</td></tr>';
    }
    $o .= '</table></div></div>';
} elseif ($tab === 'logs') {
    $o .= '<div class="card"><h2>📜 Activity Logs (आख़िरी 200)</h2><div class="tw"><table><tr><th>समय</th><th>कौन</th><th>क्या हुआ</th></tr>';
    foreach (all('SELECT * FROM logs ORDER BY id DESC LIMIT 200') as $r) $o .= '<tr><td>' . ts((int)$r['t']) . '</td><td>' . e($r['who']) . '</td><td>' . e($r['act']) . '</td></tr>';
    $o .= '</table></div></div>';
} else {
    $tk = cfg('bot_token', 'BOT_TOKEN');
    $o .= '<div class="card"><h2>⚙️ Settings</h2><form method="post" action="panel.php?t=settings">' . csrf_field() . '<input type="hidden" name="a" value="save">'
        . '<div class="two"><div><label>साइट का नाम</label><input name="site_title" value="' . e(cfg('site_title', '', 'KeyGate')) . '"></div>'
        . '<div><label>करेंसी चिन्ह</label><input name="currency" value="' . e($cur) . '"></div></div>'
        . '<div class="two"><div><label>मालिक (Owner) की Telegram ID</label><input name="owner_id" inputmode="numeric" value="' . e(owner_id()) . '"></div>'
        . '<div><label>Get Key किसके पास (@username या ID)</label><input name="tg_contact" value="' . e(cfg('tg_contact')) . '" placeholder="@yourname"></div></div>'
        . '<div class="two"><div><label>KeyGate Bot Username (ऑप्शनल)</label><input name="bot_user" value="' . e(cfg('bot_user')) . '" placeholder="MyKeyBot"></div>'
        . '<div><label>UPI ID (पेमेंट के लिए)</label><input name="upi" value="' . e(cfg('upi')) . '" placeholder="name@upi"></div></div>'
        . '<label>KeyGate Bot Token ' . ($tk !== '' ? '(सेट है: ••••' . e(substr($tk, -5)) . ' · खाली छोड़ें तो वही रहेगा)' : '(BotFather से)') . '</label><input name="bot_token" type="password" autocomplete="off">'
        . '<button class="btn">💾 सेव करें</button></form></div>';
    $o .= '<div class="card"><h2>🤖 KeyGate Bot का Webhook</h2><p class="muted small">' . (cfg('hook_for') === sha1(cfg('bot_token', 'BOT_TOKEN') . '|' . base_url()) ? '✅ Webhook चालू है' : '⚠️ Webhook सेट नहीं है — Token डालकर सेव करें') . '</p>'
        . '<p class="mono small">' . e(base_url()) . '/hook.php</p><form method="post" action="panel.php?t=settings">' . csrf_field() . '<input type="hidden" name="a" value="hook"><button class="btn g">🔗 Webhook सेट करें</button></form></div>';
    $o .= '<div class="card"><h2>🔐 Panel पासवर्ड बदलें</h2><form method="post" action="panel.php?t=settings">' . csrf_field() . '<input type="hidden" name="a" value="chpw">'
        . '<label>नया पासवर्ड (कम से कम 8 अक्षर)</label><input name="npw" type="password" minlength="8" autocomplete="new-password" required><button class="btn r">🔐 बदलें</button></form></div>';
}

page_start('Admin Panel', ['nav' => true, 'active' => 'admin', 'user' => current_user(), 'admin' => true]);
echo $o;
page_end();
