<?php
/*
 * Hosted Website सर्व करने वाला पेज (URL: /s/{slug}/...).
 * सुरक्षा: सिर्फ़ स्टैटिक फाइलें (site_mime में लिस्ट), PHP या कोई भी script कभी execute नहीं होती,
 * HTML/SVG को sandbox में चलाया जाता है (साइट यूज़र के login/cookies तक पहुँच नहीं)।
 */
require_once __DIR__ . '/config.php';

function site_404(string $msg = 'साइट या फाइल नहीं मिली'): void
{
    http_response_code(404);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>404</title>'
        . '<body style="font-family:system-ui;background:#0b0d12;color:#e8ecf4;text-align:center;padding:60px 16px"><h1>404</h1><p>' . e($msg) . '</p></body>';
    exit;
}

$slug = strtolower(get('s'));
if (!preg_match('/^[a-z0-9-]{3,40}$/', $slug)) site_404();

$rel = str_replace('\\', '/', get('f'));
$rel = ltrim($rel, '/');
$path = (string)parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);

// /s/slug (बिना आख़िरी slash के) → /s/slug/ ताकि relative links सही चलें
if ($rel === '' && $path !== '' && substr($path, -1) !== '/' && strpos($path, '/s/') !== false) {
    redirect('/s/' . $slug . '/');
}
$isRoot = $rel === '';
if ($isRoot) $rel = 'index.html';

if (strpos($rel, "\0") !== false || preg_match('~(^|/)\.~', $rel) || strpos($rel, '..') !== false) site_404();

$baseReal = realpath(WEBSITES_DIR . '/' . $slug);
if ($baseReal === false || !is_dir($baseReal)) site_404();

$target = $baseReal . '/' . $rel;
if (is_dir($target)) $target .= '/index.html';
$real = realpath($target);
if ($real === false || !is_file($real) || strpos($real, $baseReal . DIRECTORY_SEPARATOR) !== 0) site_404();

$ext = strtolower(pathinfo($real, PATHINFO_EXTENSION));
$mime = site_mime($ext);
if ($mime === null) site_404('यह फाइल प्रकार सर्व नहीं होता');

if ($isRoot || $rel === 'index.html') {
    try {
        sdb()->prepare('UPDATE websites SET views = views + 1 WHERE slug = ?')->execute([$slug]);
    } catch (Throwable $ex) {
        error_log('[BotHost] views: ' . $ex->getMessage());
    }
}

header('Content-Type: ' . $mime);
header('X-Content-Type-Options: nosniff');
header('Content-Length: ' . filesize($real));
header('Cache-Control: public, max-age=60');
if (in_array($ext, ['html', 'htm', 'svg'], true)) {
    // sandbox: साइट का origin अलग रहता है, इसलिए वह हमारे login/cookies नहीं पढ़ सकती
    header("Content-Security-Policy: sandbox allow-scripts allow-forms allow-popups allow-modals allow-downloads");
}
readfile($real);
exit;
