<?php
/* Login: पहले Key Gate, फिर Username/Email + पासवर्ड */
require_once __DIR__ . '/keygate.php';
kg_guard();

if (current_user()) redirect('dashboard.php');

$err = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $ip = client_ip();
    if (!csrf_ok()) {
        $err = 'Session खत्म हो गया। पेज दोबारा खोलें।';
    } elseif ((int)val('SELECT COUNT(*) FROM attempts WHERE ip = ? AND t > ?', ['l:' . $ip, time() - 600]) >= 10) {
        $err = 'बहुत ज़्यादा गलत कोशिशें। 10 मिनट बाद फिर try करें।';
    } else {
        $login = post('login');
        $pass = (string)($_POST['password'] ?? '');
        $st = sdb()->prepare('SELECT id, username, password, is_admin FROM users WHERE username = ? OR email = ?');
        $st->execute([$login, $login]);
        $u = $st->fetch();
        if ($u && $login !== '' && password_verify($pass, (string)$u['password'])) {
            login_user($u);
            klog('site', 'लॉगिन · ' . $u['username']);
            redirect('dashboard.php');
        }
        q('INSERT INTO attempts(ip,t) VALUES(?,?)', ['l:' . $ip, time()]);
        $err = 'यूज़रनेम/ईमेल या पासवर्ड गलत है';
    }
}

$flash = flash();
$body = '<div class="card gate"><div class="ic">🔑</div><h1>Login</h1><p class="muted">अपने अकाउंट में लॉगिन करें</p>'
    . ($flash ? '<div class="flash' . ($flash[1] === 'err' ? ' err' : '') . '">' . e($flash[0]) . '</div>' : '')
    . ($err !== '' ? '<div class="alert">' . e($err) . '</div>' : '')
    . '<form method="post" action="login.php">' . csrf_field()
    . '<label>Username या Email</label><input name="login" value="' . e(post('login')) . '" autocomplete="username" autofocus required>'
    . '<label>पासवर्ड</label><input name="password" type="password" autocomplete="current-password" required>'
    . '<button class="btn block">🚀 Login</button></form>'
    . '<p class="muted small" style="margin-top:14px">नया अकाउंट? <a href="register.php">Register करें</a></p></div>';
page_plain('Login', $body);
