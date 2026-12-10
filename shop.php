<?php
/* Buy Key: प्लान चुनो → पेमेंट करो → UTR डालो → Admin approve करे तो Key यहीं दिखे। */
require_once __DIR__ . '/keygate.php';
kg_boot_once();

$cur = cur();
$orderCode = strtoupper(get('o'));

if ($orderCode !== '') {
    $o = one('SELECT o.*, p.name AS pn FROM orders o LEFT JOIN plans p ON p.id = o.plan_id WHERE o.code = ?', [$orderCode]);
    if (!$o) {
        page_plain('Order', '<div class="card gate"><div class="ic">❓</div><h1>Order नहीं मिला</h1><a class="btn" href="shop.php">⬅ वापस</a></div>');
        exit;
    }
    $extra = '';
    $inner = '<div class="card gate"><h1>🧾 Order <code>' . e($o['code']) . '</code></h1><p class="muted">' . e($o['pn']) . '</p>';
    if ($o['status'] === 'approved') {
        $inner .= '<div class="ic">🎉</div><div class="alert ok">Approve हो गया! आपकी Key:</div>'
            . '<p class="mono" style="font-size:1.3rem;font-weight:700;letter-spacing:2px">' . e($o['key_code']) . '</p>'
            . '<a class="btn g block" href="gate.php">🔓 अभी Unlock करें</a>';
    } elseif ($o['status'] === 'rejected') {
        $inner .= '<div class="ic">❌</div><div class="alert">Order reject हुआ। Payment जाँचकर दोबारा order करें।</div><a class="btn block" href="shop.php">🛒 फिर से</a>';
    } else {
        $inner .= '<div class="ic blink">⏳</div><p>Payment की जाँच चल रही है। Approve होते ही Key यहीं दिखेगी (पेज अपने आप refresh होता है)।</p><p class="muted small">इस पेज का लिंक सेव रखें।</p>';
        $extra = '<script>setTimeout(function(){location.reload()},15000)</script>';
    }
    page_plain('Order ' . $o['code'], $inner . '</div>', $extra);
    exit;
}

$err = '';
$ok = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_ok()) {
        $err = 'Session खत्म हो गया। पेज दोबारा खोलें।';
    } else {
        $ip = client_ip();
        $plan = one('SELECT * FROM plans WHERE id = ?', [(int)post('plan', '0')]);
        $name = mb_substr(post('name'), 0, 40);
        $contact = mb_substr(post('contact'), 0, 60);
        $ref = mb_substr(post('ref'), 0, 40);
        $tg = (int)preg_replace('/\D/', '', post('tg'));
        if ((int)val('SELECT COUNT(*) FROM attempts WHERE ip = ? AND t > ?', ['o:' . $ip, time() - 3600]) >= 5) {
            $err = 'बहुत ज़्यादा orders। 1 घंटे बाद फिर कोशिश करें।';
        } elseif (!$plan || $name === '' || $ref === '') {
            $err = 'प्लान, नाम और Payment Ref / UTR ज़रूर भरें।';
        } else {
            $code = strtoupper(bin2hex(random_bytes(4)));
            q('INSERT INTO orders(code,plan_id,name,contact,tg_id,ref,created_at) VALUES(?,?,?,?,?,?,?)', [$code, $plan['id'], $name, $contact, $tg, $ref, time()]);
            q('INSERT INTO attempts(ip,t) VALUES(?,?)', ['o:' . $ip, time()]);
            klog('user', "नया order $code · {$plan['name']} · $name");
            order_notify($code);
            redirect('shop.php?o=' . $code);
        }
    }
}

$plans = all('SELECT * FROM plans ORDER BY price');
$upi = cfg('upi');
$body = '<div class="card" style="max-width:720px;margin:4vh auto 0"><h1>💎 Premium Key खरीदें</h1>'
    . '<p class="muted">प्लान चुनें → पेमेंट करें → Payment Ref (UTR) डालें → Admin approve करते ही Key मिलेगी।</p>'
    . ($err !== '' ? '<div class="alert">' . e($err) . '</div>' : '');
if (!$plans) {
    $body .= '<p>अभी कोई प्लान उपलब्ध नहीं है।</p><a class="btn n" href="gate.php">⬅ वापस</a></div>';
    page_plain('Buy Key', $body);
    exit;
}
$body .= '<form method="post" action="shop.php">' . csrf_field() . '<div class="plans">';
foreach ($plans as $p) {
    $body .= '<label class="plan"><input type="radio" name="plan" value="' . (int)$p['id'] . '" required>'
        . '<span>' . e($p['name']) . '</span><b>' . e($cur . money($p['price'])) . '</b>'
        . '<small>⏱ ' . e(fmt_dur((int)$p['dur'])) . '<br>📱 ' . (int)$p['dev'] . ' device</small></label>';
}
$body .= '</div>';
if ($upi !== '') $body .= '<div class="alert ok">💳 UPI: <code>' . e($upi) . '</code></div>';
$body .= '<label>आपका नाम</label><input name="name" maxlength="40" required>'
    . '<label>फ़ोन / Telegram username (ऑप्शनल)</label><input name="contact" maxlength="60">'
    . '<label>Telegram ID (ऑप्शनल, Key बॉट में भी मिलेगी)</label><input name="tg" inputmode="numeric" maxlength="20">'
    . '<label>Payment Ref / UTR नंबर</label><input name="ref" maxlength="40" required>'
    . '<button class="btn block">🛒 Order भेजें</button></form>'
    . '<p class="muted small" style="margin-top:12px"><a href="gate.php">⬅ Key Gate पर वापस</a></p></div>';
page_plain('Buy Key', $body);
