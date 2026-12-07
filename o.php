<?php
// Krótki link do odcinka z licznikiem kliknięć: /o/<id>?t=<sekunda>&s=<źródło>&k=<rodzaj>
// (reguła w .htaccess). Liczy i przekierowuje wspólny skrypt novvicki.pl/api/click.php
// (token w web.ini poza repo). Bez niego zwykłe przekierowanie na YouTube: link nigdy nie jest martwy.
$click = dirname(__DIR__) . '/www/api/click.php';
if (is_readable($click)) {
    require $click;
    exit;
}
$id = (string) ($_GET['v'] ?? '');
$t = (int) ($_GET['t'] ?? 0);
header('Cache-Control: no-store');
header('Location: ' . (preg_match('/^[A-Za-z0-9_-]{11}$/', $id)
    ? "https://youtu.be/$id" . ($t > 0 && $t < 86400 ? "?t=$t" : '') : '/'), true, 302);
