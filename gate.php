<?php
/* Key Gate: यहीं Key डालकर साइट Unlock होती है। Get Key और Buy Key बटन हमेशा दिखते हैं। */
require_once __DIR__ . '/keygate.php';
kg_boot_once();

$next = safe_next(get('next', post('next', 'dashboard.php')));
if (is_site_admin() || key_session()) redirect($next);

$err = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_ok()) {
        $err = 'Session खत्म हो गया। पेज दोबारा खोलकर फिर कोशिश करें।';
    } else {
        [$ok, $msg] = redeem(post('key'));
        if ($ok) redirect($next);
        $err = $msg;
    }
}

$title = cfg('site_title', '', 'KeyGate');
$contact = cfg('tg_contact');
$bot = cfg('bot_user');
$getKey = $contact !== '' ? tg_link($contact) : ($bot !== '' ? 'https://t.me/' . $bot : 'shop.php');
$buyKey = 'shop.php';

$body = '<div class="card gate">'
    . '<div class="ic">🔐</div>'
    . '<h1>' . e($title) . '</h1>'
    . '<p class="muted">वेबसाइट खोलने के लिए अपनी Access Key डालें</p>'
    . ($err !== '' ? '<div class="alert">' . e($err) . '</div>' : '')
    . '<form method="post" action="gate.php">' . csrf_field()
    . '<input type="hidden" name="next" value="' . e($next) . '">'
    . '<label>Access Key</label>'
    . '<input class="key" name="key" placeholder="XXXX-XXXX-XXXX" maxlength="20" autocomplete="off" autocapitalize="characters" autofocus required>'
    . '<button class="btn block">🚀 Unlock करें</button></form>'
    . '<div class="row" style="margin-top:14px">'
    . '<a class="btn n" style="flex:1" href="' . e($getKey) . '"' . (str_starts_with($getKey, 'http') ? ' target="_blank" rel="noopener"' : '') . '>🔑 Get Key</a>'
    . '<a class="btn g" style="flex:1" href="' . e($buyKey) . '">💎 Buy Key</a></div>'
    . ($bot !== '' ? '<p class="muted small" style="margin-top:12px">Telegram पर खरीदना हो तो <a href="https://t.me/' . e($bot) . '?start=buy" target="_blank" rel="noopener">@' . e($bot) . '</a> खोलें</p>' : '')
    . '<p class="muted small" style="margin-top:14px"><a href="panel.php">Admin Login</a></p>'
    . '</div>';

page_plain($title, $body);
