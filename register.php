<?php
/* Register: पहले Key Gate, फिर नया अकाउंट */
require_once __DIR__ . '/keygate.php';
kg_guard();

if (current_user()) redirect('dashboard.php');

$err = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = post('username');
    $email = post('email');
    $pass = (string)($_POST['password'] ?? '');
    $pass2 = (string)($_POST['confirm_password'] ?? '');
    if (!csrf_ok()) {
        $err = 'Session खत्म हो गया। पेज दोबारा खोलें।';
    } elseif (!preg_match('/^[A-Za-z0-9_.-]{3,30}$/', $username)) {
        $err = 'Username 3-30 अक्षर का हो (सिर्फ़ अंग्रेज़ी अक्षर, अंक, _ . -)';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $err = 'सही Email डालें';
    } elseif (strlen($pass) < 8) {
        $err = 'पासवर्ड कम से कम 8 अक्षर का हो';
    } elseif (!hash_equals($pass, $pass2)) {
        $err = 'दोनों पासवर्ड एक जैसे नहीं हैं';
    } else {
        try {
            sdb()->prepare('INSERT INTO users(username,email,password,is_admin,created_at) VALUES(?,?,?,0,?)')
                ->execute([$username, $email, password_hash($pass, PASSWORD_DEFAULT), time()]);
            klog('site', 'नया यूज़र · ' . $username);
            owner_say("👤 <b>नया यूज़र रजिस्टर हुआ</b>\n" . e($username) . "\n📧 " . e($email));
            flash('✅ अकाउंट बन गया! अब Login करें।');
            redirect('login.php');
        } catch (PDOException $ex) {
            $err = 'यह Username या Email पहले से है';
        }
    }
}

$body = '<div class="card gate"><div class="ic">✨</div><h1>Register</h1><p class="muted">नया अकाउंट बनाएँ</p>'
    . ($err !== '' ? '<div class="alert">' . e($err) . '</div>' : '')
    . '<form method="post" action="register.php">' . csrf_field()
    . '<label>Username</label><input name="username" value="' . e(post('username')) . '" minlength="3" maxlength="30" autocomplete="username" required>'
    . '<label>Email</label><input name="email" type="email" value="' . e(post('email')) . '" maxlength="120" autocomplete="email" required>'
    . '<label>पासवर्ड (कम से कम 8 अक्षर)</label><input name="password" type="password" minlength="8" autocomplete="new-password" required>'
    . '<label>पासवर्ड दोबारा</label><input name="confirm_password" type="password" minlength="8" autocomplete="new-password" required>'
    . '<button class="btn block">✨ Register करें</button></form>'
    . '<p class="muted small" style="margin-top:14px">पहले से अकाउंट है? <a href="login.php">Login करें</a></p></div>';
page_plain('Register', $body);
