<?php
/* Shared page shell (header, nav, CSS, footer). सभी पेज यहीं से बनते हैं। */

function ui_css(): string
{
    return <<<'CSS'
:root{color-scheme:dark;--bg:#0b0d12;--c:#151924;--c2:#1c2231;--bd:#2a3144;--t:#e8ecf4;--m:#97a1b8;--ac:#7c5cff;--ac2:#5b8cff;--ok:#2fd27a;--wait:#ffcf5a;--bad:#ff6b7a;--r:14px}
*{box-sizing:border-box}
html,body{margin:0;background:var(--bg);color:var(--t);font:15px/1.55 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif}
body{min-height:100vh;background:radial-gradient(900px 480px at 85% -8%,#3a2a7a55,transparent 60%),radial-gradient(700px 420px at -10% 10%,#0e4d6b44,transparent 60%),var(--bg)}
a{color:#a9c1ff;text-decoration:none}a:hover{text-decoration:underline}
code,pre,.mono{font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace}
.wrap{max-width:980px;margin:0 auto;padding:0 16px 40px}
header.top{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;padding:16px 0}
.brand{font-weight:800;font-size:1.1rem;color:var(--t)}.brand small{color:var(--m);font-weight:600;font-size:.75rem;margin-left:6px}
nav.links{display:flex;gap:8px;flex-wrap:wrap}
nav.links a{padding:7px 12px;border-radius:10px;background:var(--c2);color:var(--m);font-weight:600;font-size:.9rem;border:1px solid var(--bd)}
nav.links a.on,nav.links a:hover{color:#fff;text-decoration:none;background:linear-gradient(135deg,var(--ac),var(--ac2));border-color:transparent}
h1{font-size:1.35rem;margin:6px 0 14px}h2{font-size:1.05rem;margin:0 0 10px}h3{font-size:1rem;margin:0 0 8px}
.card{background:var(--c);border:1px solid var(--bd);border-radius:var(--r);padding:18px;margin-bottom:14px;animation:up .35s both}
@keyframes up{from{opacity:0;transform:translateY(8px)}to{opacity:1;transform:none}}
.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:12px;margin-bottom:14px}
.stat{background:var(--c);border:1px solid var(--bd);border-radius:var(--r);padding:14px}.stat span{color:var(--m);font-size:.82rem}.stat b{display:block;font-size:1.5rem;margin-top:4px}
.muted{color:var(--m);font-size:.86rem}.small{font-size:.8rem}.center{text-align:center}
.row{display:flex;gap:8px;flex-wrap:wrap;align-items:center}.between{justify-content:space-between}
.two{display:grid;grid-template-columns:1fr 1fr;gap:12px}@media(max-width:600px){.two{grid-template-columns:1fr}}
.btn{display:inline-flex;align-items:center;justify-content:center;gap:6px;background:linear-gradient(135deg,var(--ac),var(--ac2));color:#fff;border:0;border-radius:11px;padding:9px 15px;font:inherit;font-weight:700;cursor:pointer;text-decoration:none;transition:transform .12s,opacity .2s}
.btn:hover{text-decoration:none;opacity:.92}.btn:active{transform:scale(.97)}
.btn.g{background:linear-gradient(135deg,#1f9d5a,#2fd27a)}.btn.r{background:linear-gradient(135deg,#c2394a,#ff6b7a)}.btn.n{background:var(--c2);border:1px solid var(--bd);color:var(--t)}.btn.s{padding:6px 11px;font-size:.85rem;border-radius:9px}
.btn.block{width:100%}
input,textarea,select{width:100%;background:#0e1119;color:var(--t);border:1px solid var(--bd);border-radius:11px;padding:10px 12px;font:inherit;margin:4px 0 12px}
input:focus,textarea:focus,select:focus{outline:2px solid #7c5cff66;border-color:#7c5cff}
textarea{min-height:120px;font-family:ui-monospace,Menlo,Consolas,monospace;font-size:.86rem}
label{font-size:.84rem;color:var(--m);display:block}
input[type=checkbox]{width:auto;margin:0}
.pill{display:inline-flex;align-items:center;gap:4px;padding:3px 10px;border-radius:99px;font-size:.78rem;font-weight:700;background:var(--c2);color:var(--m);white-space:nowrap}
.pill.ok{background:#0f3a24;color:var(--ok)}.pill.wait{background:#3d3210;color:var(--wait)}.pill.bad{background:#40161d;color:var(--bad)}.pill.off{background:var(--c2);color:var(--m)}
.flash{padding:11px 14px;border-radius:12px;margin-bottom:12px;background:#0f3a24;color:#9bf7c4;border:1px solid #1f6e44}
.flash.err{background:#40161d;color:#ffc2c9;border-color:#7a2a36}
.alert{padding:12px 14px;border-radius:12px;background:#40161d;color:#ffc2c9;border:1px solid #7a2a36;margin:10px 0}
.alert.ok{background:#0f3a24;color:#9bf7c4;border-color:#1f6e44}
.alert.warn{background:#3d3210;color:#ffe49a;border-color:#7a6320}
pre.log{background:#06070a;border:1px solid var(--bd);border-radius:12px;padding:12px;height:52vh;min-height:220px;overflow:auto;white-space:pre-wrap;word-break:break-word;font:12.5px/1.45 ui-monospace,Menlo,Consolas,monospace;color:#c9f7d6;margin:0}
pre.err{background:#1d0c10;border:1px solid #7a2a36;color:#ffc2c9;border-radius:12px;padding:12px;white-space:pre-wrap;word-break:break-word;font:12.5px/1.45 ui-monospace,Menlo,monospace;max-height:320px;overflow:auto}
.tabs{display:flex;gap:6px;overflow-x:auto;margin:12px 0;padding-bottom:4px;scrollbar-width:thin}
.tabs a{white-space:nowrap;padding:8px 14px;border-radius:10px;background:var(--c2);color:var(--m);font-weight:600;border:1px solid var(--bd);font-size:.9rem}
.tabs a.on{background:linear-gradient(135deg,var(--ac),var(--ac2));color:#fff;border-color:transparent}
.kv{display:grid;grid-template-columns:150px 1fr;gap:8px 12px;font-size:.92rem}.kv div:nth-child(odd){color:var(--m)}
@media(max-width:520px){.kv{grid-template-columns:1fr}}
.tl{list-style:none;padding:0;margin:0}.tl li{position:relative;padding:0 0 14px 22px;border-left:2px solid var(--bd);margin-left:6px}
.tl li:last-child{border-left-color:transparent}.tl li::before{content:"";position:absolute;left:-7px;top:4px;width:12px;height:12px;border-radius:50%;background:var(--bd)}
.tl li.ok::before{background:var(--ok)}.tl li.bad::before{background:var(--bad)}.tl li.wait::before{background:var(--wait)}
.tw{overflow-x:auto}table{width:100%;border-collapse:collapse;font-size:.9rem}th,td{text-align:left;padding:9px 8px;border-bottom:1px solid var(--bd);vertical-align:top}th{color:var(--m);font-weight:600;font-size:.8rem}
.bot-card{display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;color:inherit}.bot-card:hover{text-decoration:none;border-color:#7c5cff88}
.gate{max-width:440px;margin:6vh auto 0;text-align:center}.gate .ic{font-size:2.6rem;margin-bottom:4px}
.gate .key{font:700 1.2rem ui-monospace,Menlo,monospace;letter-spacing:2px;text-align:center}
.plans{display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:10px;margin:10px 0}
.plan{display:flex;flex-direction:column;gap:4px;padding:14px;border-radius:12px;background:var(--c2);border:1px solid var(--bd);cursor:pointer}
.plan:has(input:checked){border-color:var(--ac);box-shadow:0 0 0 2px #7c5cff55}.plan input{position:absolute;opacity:0;pointer-events:none}
.plan b{font-size:1.2rem}.plan small{color:var(--m)}
.linkgrid{display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:10px}
.linkbox{display:block;padding:14px;border-radius:12px;background:var(--c2);border:1px solid var(--bd);color:var(--t)}.linkbox:hover{border-color:#7c5cff;text-decoration:none}
.linkbox small{display:block;color:var(--m);word-break:break-all;margin-top:4px}
footer.foot{text-align:center;color:var(--m);font-size:.78rem;margin-top:28px}
.blink{animation:bl 1.4s infinite}@keyframes bl{50%{opacity:.35}}
hr{border:0;border-top:1px solid var(--bd);margin:14px 0}
CSS;
}

/**
 * $o: nav => bool (site nav दिखाएँ), active => 'dashboard'|'bots'|'sites'|'admin'|'', admin => bool
 */
function page_start(string $title, array $o = []): void
{
    $f = flash(); // session पहले खुले, HTML छपने से पहले
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: same-origin');
    header("Content-Security-Policy: default-src 'self'; img-src 'self' data: https:; style-src 'self' 'unsafe-inline'; script-src 'self' 'unsafe-inline'; connect-src 'self'; frame-ancestors 'self'; base-uri 'self'; form-action 'self'");
    $active = $o['active'] ?? '';
    $user = $o['user'] ?? null;
    $admin = !empty($o['admin']);
    $brand = e(getenv('SITE_TITLE') ?: 'BotHost');
    echo '<!doctype html><html lang="hi"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<meta name="robots" content="noindex,nofollow"><meta name="theme-color" content="#0b0d12"><title>' . e($title) . ' · ' . $brand . '</title>'
        . '<style>' . ui_css() . '</style></head><body><div class="wrap">';
    if (!empty($o['nav'])) {
        $items = [
            'dashboard' => ['🏠 Home', 'dashboard.php'],
            'bots' => ['🤖 Bots', 'botdeck.php'],
            'sites' => ['🌐 Websites', 'websites.php'],
        ];
        echo '<header class="top"><a class="brand" href="dashboard.php">🚀 ' . $brand . '<small>Bot & Website Hosting</small></a><nav class="links">';
        foreach ($items as $k => [$label, $href]) {
            echo '<a class="' . ($active === $k ? 'on' : '') . '" href="' . $href . '">' . $label . '</a>';
        }
        if ($admin) echo '<a class="' . ($active === 'admin' ? 'on' : '') . '" href="panel.php">🛡️ Admin</a>';
        if ($user) echo '<a href="logout.php">⏻ ' . e($user['username']) . '</a>';
        echo '</nav></header>';
    }
    if ($f) echo '<div class="flash' . ($f[1] === 'err' ? ' err' : '') . '">' . e($f[0]) . '</div>';
}

function page_end(string $extra = ''): void
{
    echo '<footer class="foot">' . e(getenv('SITE_TITLE') ?: 'BotHost') . ' · सुरक्षित Hosting · Asia/Kolkata</footer>';
    echo '</div>' . $extra . '</body></html>';
}

/* Gate जैसे बिना nav वाले पेज (लॉगिन, Key) */
function page_plain(string $title, string $body, string $extra = ''): void
{
    page_start($title, []);
    echo $body;
    page_end($extra);
}
