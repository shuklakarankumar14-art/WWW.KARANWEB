<?php
/* Dashboard: Bots, Websites, Admin के सेव किए Links, और (Admin हो तो) Links मैनेज करने का फ़ॉर्म */
require_once __DIR__ . '/keygate.php';
kg_guard();
$user = require_login();
$admin = is_admin_user();

/* Admin: Links जोड़ना/हटाना (इसी पेज से) */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_ok()) {
        flash('Session खत्म हो गया, दोबारा कोशिश करें', 'err');
    } elseif (!$admin) {
        flash('सिर्फ़ Admin Links बदल सकता है', 'err');
    } elseif (post('a') === 'addlink') {
        $title = mb_substr(post('title'), 0, 60);
        $url = post('url');
        if ($title === '' || !link_url_ok($url)) {
            flash('नाम भरें और सही http(s) link डालें', 'err');
        } else {
            q('INSERT INTO links(title,url,sort,created_at) VALUES(?,?,?,?)', [$title, $url, (int)post('sort', '0'), time()]);
            klog('site', 'Link जोड़ा · ' . $title . ' · ' . $user['username']);
            flash('✅ Link सेव हो गया');
        }
    } elseif (post('a') === 'dellink') {
        q('DELETE FROM links WHERE id = ?', [(int)post('id', '0')]);
        flash('🗑️ Link हटा दिया');
    }
    redirect('dashboard.php');
}

$myBots = array_values(array_filter(bot_all(), fn($m) => bot_can($m, $user, $admin)));
$running = 0;
foreach ($myBots as $m) if (bot_state((string)$m['id'])['status'] === 'running') $running++;
$stmt = sdb()->prepare('SELECT COUNT(*) FROM websites WHERE user_id = ?');
$stmt->execute([(int)$user['id']]);
$mySites = (int)$stmt->fetchColumn();
$links = links_all();

page_start('Dashboard', ['nav' => true, 'active' => 'dashboard', 'user' => $user, 'admin' => $admin]);

echo '<h1>नमस्ते, ' . e($user['username']) . ' 👋</h1>';
echo '<div class="grid">'
    . '<div class="stat"><span>🤖 मेरे Bots</span><b>' . count($myBots) . '</b></div>'
    . '<div class="stat"><span>🟢 चल रहे Bots</span><b>' . $running . '</b></div>'
    . '<div class="stat"><span>🌐 मेरी Websites</span><b>' . $mySites . '</b></div>'
    . '</div>';

echo '<div class="grid">'
    . '<a class="card" style="margin:0;color:inherit;border-top:3px solid #2aabee" href="botdeck.php"><h2>🤖 Telegram Bot Hosting</h2><p class="muted">Bot का कोड डालें, Deploy करें, Logs, Errors, Variables और Networking देखें।</p><span class="btn s">खोलें →</span></a>'
    . '<a class="card" style="margin:0;color:inherit;border-top:3px solid #7c5cff" href="websites.php"><h2>🌐 Website Hosting</h2><p class="muted">ZIP, HTML फाइल या कोड डालकर अपनी साइट लाइव करें।</p><span class="btn s">खोलें →</span></a>'
    . '</div>';

echo '<div class="card"><div class="row between"><h2>🔗 Useful Links</h2>' . ($admin ? '<span class="pill ok">Admin</span>' : '') . '</div>';
if (!$links) {
    echo '<p class="muted">अभी कोई Link नहीं जोड़ा गया है।</p>';
} else {
    echo '<div class="linkgrid">';
    foreach ($links as $l) {
        echo '<a class="linkbox" href="' . e($l['url']) . '" target="_blank" rel="noopener noreferrer">' . e($l['title']) . '<small>' . e(parse_url($l['url'], PHP_URL_HOST) ?: $l['url']) . '</small></a>';
    }
    echo '</div>';
}
echo '</div>';

if ($admin) {
    echo '<div class="card"><h2>🛠️ Admin: Links मैनेज करें</h2>'
        . '<form method="post" action="dashboard.php">' . csrf_field() . '<input type="hidden" name="a" value="addlink">'
        . '<div class="two"><div><label>Link का नाम</label><input name="title" maxlength="60" required placeholder="Support Group"></div>'
        . '<div><label>URL (https://…)</label><input name="url" maxlength="500" required placeholder="https://t.me/…"></div></div>'
        . '<div class="row"><div style="width:130px"><label>क्रम</label><input name="sort" type="number" value="0"></div><button class="btn" style="margin-top:14px">💾 सेव करें</button></div></form>';
    if ($links) {
        echo '<hr>';
        foreach ($links as $l) {
            echo '<div class="row between" style="padding:6px 0"><span>' . e($l['title']) . ' <span class="muted small mono">' . e($l['url']) . '</span></span>'
                . '<form method="post" action="dashboard.php" onsubmit="return confirm(\'Link हटाएँ?\')">' . csrf_field() . '<input type="hidden" name="a" value="dellink"><input type="hidden" name="id" value="' . (int)$l['id'] . '"><button class="btn s r">🗑️</button></form></div>';
        }
    }
    echo '<p class="muted small" style="margin-top:10px">Admin Panel के लिए <a href="panel.php">🛡️ Admin</a> खोलें।</p></div>';
}

page_end();
