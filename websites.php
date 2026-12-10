<?php
/* Website Hosting: ZIP / HTML फाइल / सीधा कोड → लाइव साइट (/s/{slug}/) */
require_once __DIR__ . '/keygate.php';
kg_guard();
$user = require_login();
$admin = is_admin_user();
$uid = (int)$user['id'];

const SITE_RESERVED = ['admin', 'api', 'login', 'register', 'logout', 'panel', 'dashboard', 'botdeck', 'websites', 'hook', 'static', 'www', 'mail'];

/** ZIP को सुरक्षित तरीके से dest में निकालता है। error message या '' */
function site_unpack_zip(string $zipPath, string $dest): string
{
    $z = new ZipArchive();
    if ($z->open($zipPath) !== true) return 'ZIP खुल नहीं रहा (फाइल खराब हो सकती है)';
    $n = $z->numFiles;
    if ($n < 1 || $n > 1000) {
        $z->close();
        return 'ZIP में 1 से 1000 फाइलें होनी चाहिए';
    }
    $total = 0;
    for ($i = 0; $i < $n; $i++) {
        $st = $z->statIndex($i);
        $total += (int)($st['size'] ?? 0);
    }
    if ($total > SITE_MAX_BYTES * 3) {
        $z->close();
        return 'ZIP खोलने पर बहुत बड़ी हो जाती है (150 MB से ज़्यादा)';
    }
    $written = 0;
    for ($i = 0; $i < $n; $i++) {
        $name = str_replace('\\', '/', (string)$z->getNameIndex($i));
        if ($name === '' || substr($name, -1) === '/') continue;
        if (strpos($name, "\0") !== false || $name[0] === '/' || preg_match('~(^|/)\.\.?(/|$)~', $name) || preg_match('~^[A-Za-z]:~', $name)) continue;
        if (preg_match('~(^|/)\.~', $name)) continue; // dotfiles (.htaccess, .env) नहीं
        if (site_mime(pathinfo($name, PATHINFO_EXTENSION)) === null) continue;
        $in = $z->getStream($name);
        if ($in === false) continue;
        $target = $dest . '/' . $name;
        if (!is_dir(dirname($target))) mkdir(dirname($target), 0755, true);
        $out = fopen($target, 'wb');
        if ($out === false) {
            fclose($in);
            continue;
        }
        stream_copy_to_stream($in, $out);
        fclose($in);
        fclose($out);
        $written++;
    }
    $z->close();
    if ($written === 0) return 'ZIP में कोई वैध फाइल नहीं मिली (HTML, CSS, JS, इमेज आदि होनी चाहिए)';
    return '';
}

/** अगर ZIP में सब कुछ एक folder के अंदर है तो उसे बाहर ले आओ */
function site_flatten(string $dest): void
{
    if (is_file($dest . '/index.html') || is_file($dest . '/index.htm')) return;
    $items = array_values(array_diff(scandir($dest) ?: [], ['.', '..']));
    if (count($items) === 1 && is_dir($dest . '/' . $items[0])) {
        $inner = $dest . '/' . $items[0];
        foreach (array_diff(scandir($inner) ?: [], ['.', '..']) as $x) {
            rename($inner . '/' . $x, $dest . '/' . $x);
        }
        rmdir($inner);
    }
}

function site_delete_dir(string $dir): void
{
    if (!is_dir($dir)) return;
    foreach (array_diff(scandir($dir) ?: [], ['.', '..']) as $f) {
        $p = $dir . '/' . $f;
        is_dir($p) ? site_delete_dir($p) : @unlink($p);
    }
    @rmdir($dir);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_ok()) {
        flash('Session खत्म हो गया, दोबारा कोशिश करें', 'err');
        redirect('websites.php');
    }
    $a = post('a');
    if ($a === 'delete') {
        $id = (int)post('id', '0');
        $st = sdb()->prepare('SELECT * FROM websites WHERE id = ?');
        $st->execute([$id]);
        $site = $st->fetch();
        if (!$site || ((int)$site['user_id'] !== $uid && !$admin)) {
            flash('साइट नहीं मिली', 'err');
        } else {
            site_delete_dir(WEBSITES_DIR . '/' . $site['slug']);
            sdb()->prepare('DELETE FROM websites WHERE id = ?')->execute([$id]);
            flash('🗑️ साइट हटा दी गई');
        }
        redirect('websites.php');
    }

    if ($a === 'create') {
        $title = mb_substr(post('title'), 0, 60);
        $slug = slugify(post('slug') !== '' ? post('slug') : $title);
        $cs = sdb()->prepare('SELECT COUNT(*) FROM websites WHERE user_id = ?');
        $cs->execute([$uid]);
        $count = (int)$cs->fetchColumn();
        $mode = post('mode');
        $err = '';
        if (!$admin && $count >= SITES_MAX) $err = 'आप अधिकतम ' . SITES_MAX . ' साइटें बना सकते हैं';
        elseif ($title === '') $err = 'साइट का नाम लिखें';
        elseif (strlen($slug) < 3) $err = 'URL के लिए कम से कम 3 अक्षर (अंग्रेज़ी अक्षर, अंक, -) चाहिए';
        elseif (in_array($slug, SITE_RESERVED, true)) $err = 'यह URL नाम सुरक्षित है, कोई और चुनें';
        else {
            $exists = sdb()->prepare('SELECT 1 FROM websites WHERE slug = ?');
            $exists->execute([$slug]);
            if ($exists->fetch()) $err = 'यह URL नाम पहले से लिया हुआ है';
        }

        $dest = WEBSITES_DIR . '/' . $slug;
        if ($err === '') {
            if (!is_dir(WEBSITES_DIR)) mkdir(WEBSITES_DIR, 0750, true);
            mkdir($dest, 0755, true);
            if ($mode === 'code') {
                $html = (string)($_POST['html'] ?? '');
                if (trim($html) === '' || strlen($html) > 2000000) $err = 'HTML खाली है या 2 MB से बड़ा है';
                else file_put_contents($dest . '/index.html', $html);
            } else {
                $f = $_FILES['file'] ?? null;
                if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                    $err = 'फाइल अपलोड नहीं हुई (अधिकतम 50 MB)';
                } elseif ((int)$f['size'] > SITE_MAX_BYTES) {
                    $err = 'फाइल 50 MB से बड़ी है';
                } else {
                    $ext = strtolower(pathinfo((string)$f['name'], PATHINFO_EXTENSION));
                    if ($ext === 'zip') {
                        $err = site_unpack_zip((string)$f['tmp_name'], $dest);
                        if ($err === '') site_flatten($dest);
                    } elseif (in_array($ext, ['html', 'htm'], true)) {
                        if (!move_uploaded_file((string)$f['tmp_name'], $dest . '/index.html')) $err = 'फाइल सेव नहीं हो सकी';
                    } else {
                        $err = 'सिर्फ़ .zip, .html या .htm फाइल चलेगी';
                    }
                }
            }
            if ($err === '') {
                if (!is_file($dest . '/index.html') && is_file($dest . '/index.htm')) rename($dest . '/index.htm', $dest . '/index.html');
                if (!is_file($dest . '/index.html')) $err = 'ZIP के अंदर index.html नहीं मिली (मुख्य पेज का नाम index.html होना चाहिए)';
            }
            if ($err !== '') {
                site_delete_dir($dest);
            } else {
                sdb()->prepare('INSERT INTO websites(user_id, slug, title, views, created_at) VALUES(?,?,?,0,?)')
                    ->execute([$uid, $slug, $title, time()]);
                klog('site', 'वेबसाइट होस्ट · ' . $slug . ' · ' . $user['username']);
                owner_say("🌐 <b>नई वेबसाइट होस्ट हुई</b>\n" . e($title) . "\n👤 " . e($user['username']));
                flash('✅ साइट लाइव है: /s/' . $slug . '/');
                redirect('websites.php');
            }
        }
        flash($err, 'err');
        redirect('websites.php');
    }
    redirect('websites.php');
}

if ($admin) {
    $sites = sdb()->query('SELECT w.*, u.username FROM websites w LEFT JOIN users u ON u.id = w.user_id ORDER BY w.id DESC')->fetchAll();
} else {
    $stmt = sdb()->prepare('SELECT w.*, u.username FROM websites w LEFT JOIN users u ON u.id = w.user_id WHERE w.user_id = ? ORDER BY w.id DESC');
    $stmt->execute([$uid]);
    $sites = $stmt->fetchAll();
}
$mine = 0;
foreach ($sites as $s) if ((int)$s['user_id'] === $uid) $mine++;

page_start('Website Hosting', ['nav' => true, 'active' => 'sites', 'user' => $user, 'admin' => $admin]);
echo '<h1>🌐 Website Hosting</h1>';
echo '<div class="grid"><div class="stat"><span>मेरी साइटें</span><b>' . $mine . ' / ' . ($admin ? '∞' : SITES_MAX) . '</b></div></div>';

echo '<div class="card"><h2>➕ नई साइट</h2>';
echo '<form method="post" action="websites.php" enctype="multipart/form-data" id="fUp">' . csrf_field() . '<input type="hidden" name="a" value="create"><input type="hidden" name="mode" value="file">'
    . '<div class="two"><div><label>साइट का नाम</label><input name="title" maxlength="60" required placeholder="मेरी Portfolio"></div>'
    . '<div><label>URL नाम (ऑप्शनल, खाली छोड़ें तो नाम से बनेगा)</label><input name="slug" maxlength="40" placeholder="my-portfolio"></div></div>'
    . '<label>फाइल: ZIP (index.html के साथ) या सिर्फ़ HTML फाइल</label><input type="file" name="file" accept=".zip,.html,.htm" required>'
    . '<button class="btn" style="margin-top:8px">🚀 अपलोड करके लाइव करें</button></form>';
echo '<hr><details><summary style="cursor:pointer;font-weight:700">✍️ या सीधा HTML कोड पेस्ट करें</summary>'
    . '<form method="post" action="websites.php" style="margin-top:10px">' . csrf_field() . '<input type="hidden" name="a" value="create"><input type="hidden" name="mode" value="code">'
    . '<div class="two"><div><label>साइट का नाम</label><input name="title" maxlength="60" required></div><div><label>URL नाम (ऑप्शनल)</label><input name="slug" maxlength="40"></div></div>'
    . '<textarea name="html" style="min-height:200px" required placeholder="&lt;!doctype html&gt;&#10;&lt;h1&gt;Hello&lt;/h1&gt;"></textarea>'
    . '<button class="btn">🚀 लाइव करें</button></form></details>';
echo '<p class="muted small" style="margin-top:12px">सुरक्षा: PHP या script फाइलें सर्व नहीं होतीं। अनुमति वाले प्रकार: HTML, CSS, JS, JSON, इमेज, फ़ॉन्ट, ऑडियो/वीडियो।</p></div>';

echo '<div class="card"><h2>🌍 सभी साइटें</h2>';
if (!$sites) echo '<p class="muted">अभी कोई साइट नहीं है।</p>';
echo '<div class="tw"><table><tr><th>नाम</th><th>लिंक</th>' . ($admin ? '<th>मालिक</th>' : '') . '<th>Views</th><th>बनी</th><th></th></tr>';
foreach ($sites as $s) {
    $url = '/s/' . $s['slug'] . '/';
    $canDel = (int)$s['user_id'] === $uid || $admin;
    echo '<tr><td>' . e($s['title']) . '</td><td><a href="' . e($url) . '" target="_blank" rel="noopener">' . e($url) . '</a></td>'
        . ($admin ? '<td>' . e($s['username'] ?: '—') . '</td>' : '')
        . '<td>' . (int)$s['views'] . '</td><td>' . ts((int)$s['created_at']) . '</td><td>'
        . ($canDel ? '<form method="post" action="websites.php" onsubmit="return confirm(\'साइट हटाएँ?\')">' . csrf_field() . '<input type="hidden" name="a" value="delete"><input type="hidden" name="id" value="' . (int)$s['id'] . '"><button class="btn s r">🗑️</button></form>' : '')
        . '</td></tr>';
}
echo '</table></div></div>';
page_end();
