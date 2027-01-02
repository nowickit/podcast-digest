<?php
// Konto do listy "Na później" (lista.html, lista.js): logowanie kodem z maila i wspólna lista na wszystkich
// urządzeniach. Bez konta lista działa tak samo, tylko w jednej przeglądarce (localStorage).
//
// GET                                -> {enabled, logged}
// POST JSON {action: "code", email}         wysyła 6-cyfrowy kod (ważny 10 minut)
//      {action: "login", email, code}       zakłada konto przy pierwszym logowaniu, ustawia ciasteczko
//      {action: "sync", items: [...]}       scala listy (dla odcinka wygrywa nowsza zmiana) i zwraca całość
//      {action: "logout"} {action: "delete"}
//
// Adresu e-mail nie zapisujemy: w bazie jest tylko jego HMAC, więc z pliku nie da się go odczytać.
// Dane leżą poza katalogiem strony: ../podcast-digest-data/ (baza lista.sqlite, secret.key i config.json
// z kluczem smtp: user, pass, from). Bez config.json logowanie jest wyłączone, a strona go nie pokazuje.
// Repo strony jest publiczne: żadnych sekretów w tym pliku.

const CODE_MIN = 10;          // ważność kodu w minutach
const CODE_TRIES = 5;         // prób na jeden kod
const SESSION_DAYS = 180;     // od ostatniej wizyty
const MAX_ITEMS = 500;
const TOMBSTONE_DAYS = 180;   // tyle pamiętamy usunięcie, żeby inne urządzenie nie przywróciło odcinka
const COOKIE = 'ss_sesja';
// limity na godzinę: kody na adres e-mail, kody na IP, kody na całą stronę, próby logowania na IP, synchronizacje na konto
const LIMITS = ['mail' => 5, 'ip' => 10, 'all' => 60, 'try' => 30, 'sync' => 600];

header_remove('X-Powered-By');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function out(array $body, int $status = 200): never {
    http_response_code($status);
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
function fail(string $error, int $status = 400): never { out(['ok' => false, 'error' => $error], $status); }

function data_dir(): string { return getenv('SS_DATA') ?: dirname(__DIR__) . '/podcast-digest-data'; }
function config(): array {
    static $c = null;
    return $c ??= json_decode((string) @file_get_contents(data_dir() . '/config.json'), true) ?: [];
}
function enabled(): bool {
    $s = config()['smtp'] ?? [];
    return !empty(config()['mail_debug']) || (!empty($s['user']) && !empty($s['pass']));
}

function secret(): string {
    static $s = null;
    if ($s) return $s;
    $f = data_dir() . '/secret.key';
    if (!is_file($f) && ($fp = @fopen($f, 'x'))) {  // pierwsze żądanie
        fwrite($fp, bin2hex(random_bytes(32)));
        fclose($fp);
        @chmod($f, 0600);
    }
    $s = (string) @file_get_contents($f);
    // klucza, którego chwilowo nie da się odczytać, nie zastępujemy nowym: konta przestałyby pasować
    if (strlen($s) < 64) { $s = null; fail('serwer', 503); }
    return $s;
}
function sign(string $what): string { return hash_hmac('sha256', $what, secret()); }

function db(): PDO {
    static $p = null;
    if ($p) return $p;
    $p = new PDO('sqlite:' . data_dir() . '/lista.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_TIMEOUT => 8]);
    $p->exec('PRAGMA foreign_keys = ON');
    $p->exec('CREATE TABLE IF NOT EXISTS users (id INTEGER PRIMARY KEY, eh TEXT UNIQUE NOT NULL, created INTEGER NOT NULL)');
    $p->exec('CREATE TABLE IF NOT EXISTS codes (eh TEXT PRIMARY KEY, ch TEXT NOT NULL, expires INTEGER NOT NULL, tries INTEGER NOT NULL DEFAULT 0)');
    $p->exec('CREATE TABLE IF NOT EXISTS sessions (th TEXT PRIMARY KEY, uid INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE, seen INTEGER NOT NULL)');
    // t = chwila ostatniej zmiany (ms), d = 1: usunięty; n/c/s/l = tytuł, kanał, start i długość w sekundach
    // (kopia, bo data/odcinki.json ma tylko ostatnie 60 dni)
    $p->exec('CREATE TABLE IF NOT EXISTS items (uid INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE, id TEXT NOT NULL,
        t INTEGER NOT NULL, d INTEGER NOT NULL, n TEXT NOT NULL, c TEXT NOT NULL, s INTEGER NOT NULL, l INTEGER NOT NULL, PRIMARY KEY (uid, id))');
    $p->exec('CREATE TABLE IF NOT EXISTS limits (k TEXT PRIMARY KEY, n INTEGER NOT NULL, hour INTEGER NOT NULL)');
    return $p;
}
function q(string $sql, array $args = []): PDOStatement {
    $s = db()->prepare($sql);
    $s->execute($args);
    return $s;
}

/** Liczy zdarzenie; true, gdy mieści się w limicie na tę godzinę. Adres IP i konto tylko jako skrót. */
function hit(string $kind, string $key): bool {
    $hour = intdiv(time(), 3600);
    $k = $kind . ':' . substr(sign("limit|$hour|$key"), 0, 24);
    q('DELETE FROM limits WHERE hour < ?', [$hour]);
    q('INSERT INTO limits VALUES (?, 1, ?) ON CONFLICT (k) DO UPDATE SET n = n + 1', [$k, $hour]);
    return (int) q('SELECT n FROM limits WHERE k = ?', [$k])->fetchColumn() <= LIMITS[$kind];
}

function cookie(string $value, int $expires): void {
    setcookie(COOKIE, $value, ['expires' => $expires, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax',
        'secure' => !str_starts_with($_SERVER['HTTP_HOST'] ?? '', 'localhost')]);
}
function token(): string {
    $t = $_COOKIE[COOKIE] ?? '';
    return is_string($t) && preg_match('/^[a-f0-9]{64}$/', $t) ? $t : '';
}
function user(): ?int {
    if (!token()) return null;
    $th = hash('sha256', token());
    $r = q('SELECT uid, seen FROM sessions WHERE th = ? AND seen > ?', [$th, time() - SESSION_DAYS * 86400])->fetch();
    if (!$r) return null;
    if ($r['seen'] < time() - 86400) {  // raz na dobę przedłużamy sesję
        q('UPDATE sessions SET seen = ? WHERE th = ?', [time(), $th]);
        cookie(token(), time() + SESSION_DAYS * 86400);
    }
    return (int) $r['uid'];
}

// ---------- poczta ----------

/** Wysyłka przez SMTP (jak w Merdamy); '' albo powód błędu, nigdy hasło. mail() na OVH nie dochodzi do Gmaila. */
function smtp_send(array $c, string $to, string $message): string {
    $host = $c['host'] ?? 'smtp.mail.me.com';
    $port = (int) ($c['port'] ?? 587);
    $fp = @stream_socket_client(($port === 465 ? 'ssl://' : 'tcp://') . "$host:$port", $en, $es, 10);
    if (!$fp) return "połączenie: $es";
    stream_set_timeout($fp, 15);
    $cmd = function (string $line, array $ok, string $name) use ($fp): string {
        if ($line !== '') fwrite($fp, $line . "\r\n");
        $r = '';
        while (($l = fgets($fp, 1024)) !== false) {
            $r .= $l;
            if (strlen($l) < 4 || $l[3] === ' ') break;
        }
        return in_array((int) substr($r, 0, 3), $ok, true) ? '' : $name . ': ' . trim($r ?: 'brak odpowiedzi');
    };
    $ehlo = 'EHLO podcast-digest.novvicki.pl';
    $err = $cmd('', [220], 'powitanie') ?: $cmd($ehlo, [250], 'EHLO');
    if (!$err && $port !== 465) {
        $err = $cmd('STARTTLS', [220], 'STARTTLS')
            ?: (@stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT) ? '' : 'TLS')
            ?: $cmd($ehlo, [250], 'EHLO');
    }
    $err = $err ?: $cmd('AUTH LOGIN', [334], 'AUTH') ?: $cmd(base64_encode($c['user']), [334], 'login')
        ?: $cmd(base64_encode($c['pass']), [235], 'logowanie')
        ?: $cmd('MAIL FROM:<' . ($c['from'] ?? $c['user']) . '>', [250], 'MAIL FROM')
        ?: $cmd("RCPT TO:<$to>", [250, 251], 'RCPT TO') ?: $cmd('DATA', [354], 'DATA')
        ?: $cmd(preg_replace('/^\./m', '..', $message) . "\r\n.", [250], 'treść');
    @fwrite($fp, "QUIT\r\n");
    fclose($fp);
    return $err;
}

function send_code(string $to, string $code): bool {
    $subject = "$code to Twój kod do Samo Sedno";
    $body = "Kod logowania do listy „Na później” na podcast-digest.novvicki.pl:\n\n$code\n\n"
        . 'Jest ważny ' . CODE_MIN . " minut. Jeśli to nie Ty prosisz o kod, zignoruj tę wiadomość: bez niego nikt się nie zaloguje.\n\nSamo Sedno";
    if (!empty(config()['mail_debug'])) {  // testy: mail do pliku
        return file_put_contents(data_dir() . '/mail.txt', "To: $to\nSubject: $subject\n\n$body") !== false;
    }
    $c = config()['smtp'];
    $word = fn(string $s) => '=?UTF-8?B?' . base64_encode($s) . '?=';
    $message = implode("\r\n", [
        'Date: ' . date('r'), "To: <$to>", 'From: ' . $word('Samo Sedno') . ' <' . ($c['from'] ?? $c['user']) . '>',
        'Subject: ' . $word($subject), 'Message-ID: <' . bin2hex(random_bytes(12)) . '@podcast-digest.novvicki.pl>',
        'MIME-Version: 1.0', 'Content-Type: text/plain; charset=UTF-8', 'Content-Transfer-Encoding: base64',
        'Auto-Submitted: auto-generated', '', rtrim(chunk_split(base64_encode(str_replace("\n", "\r\n", $body)), 76, "\r\n"))]);
    $err = smtp_send($c, $to, $message);
    if ($err !== '') error_log("samo-sedno konto: SMTP $err");  // bez adresu odbiorcy
    return $err === '';
}

// ---------- lista ----------

function text(mixed $v, int $max): string {
    $t = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', is_string($v) ? $v : ''));
    return (string) preg_replace('/^(.{0,' . $max . '}).*$/us', '$1', $t);  // po znakach, bez mbstring
}

function sync(int $uid, array $in): array {
    $now = (int) (microtime(true) * 1000);
    foreach (array_slice($in, 0, MAX_ITEMS * 2) as $i) {
        if (!is_array($i) || !is_string($i['id'] ?? null) || !preg_match('/^[A-Za-z0-9_-]{11}$/D', $i['id']) || !is_int($i['t'] ?? null)) continue;
        $sec = fn($v) => is_int($v) ? max(0, min(86399, $v)) : 0;
        // zegar urządzenia może się spieszyć: zmiana z przyszłości wygrywałaby już zawsze
        q('INSERT INTO items VALUES (?, ?, ?, ?, ?, ?, ?, ?) ON CONFLICT (uid, id) DO UPDATE SET
            t = excluded.t, d = excluded.d, n = excluded.n, c = excluded.c, s = excluded.s, l = excluded.l WHERE excluded.t > items.t',
            [$uid, $i['id'], max(0, min($now, $i['t'])), empty($i['d']) ? 0 : 1, text($i['n'] ?? '', 200), text($i['c'] ?? '', 100), $sec($i['s'] ?? 0), $sec($i['l'] ?? 0)]);
    }
    q('DELETE FROM items WHERE uid = ? AND d = 1 AND t < ?', [$uid, $now - TOMBSTONE_DAYS * 86400000]);
    q('DELETE FROM items WHERE uid = ? AND id NOT IN (SELECT id FROM items WHERE uid = ? ORDER BY d, t DESC LIMIT ' . MAX_ITEMS . ')', [$uid, $uid]);
    return array_map(function ($r) {
        foreach (['t', 'd', 's', 'l'] as $k) $r[$k] = (int) $r[$k];
        return $r;
    }, q('SELECT id, t, d, n, c, s, l FROM items WHERE uid = ? ORDER BY t DESC', [$uid])->fetchAll());
}

// ---------- żądanie ----------

if (!enabled()) {
    if ($_SERVER['REQUEST_METHOD'] === 'GET') out(['enabled' => false, 'logged' => false]);
    fail('wylaczone', 503);
}
try {
    if ($_SERVER['REQUEST_METHOD'] === 'GET') out(['enabled' => true, 'logged' => user() !== null]);
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') { header('Allow: GET, POST'); fail('metoda', 405); }
    // żądania z innych stron: przeglądarka nie wyśle stamtąd JSON-a bez zgody CORS, której tu nie ma
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    if (!str_starts_with($_SERVER['CONTENT_TYPE'] ?? '', 'application/json')
        || ($origin !== '' && preg_replace('#^https?://#', '', $origin) !== ($_SERVER['HTTP_HOST'] ?? ''))) fail('zrodlo', 403);
    $raw = (string) file_get_contents('php://input', false, null, 0, 600001);
    $in = strlen($raw) <= 600000 ? json_decode($raw, true) : null;
    if (!is_array($in)) fail('dane');
    $action = $in['action'] ?? '';
    $ip = $_SERVER['REMOTE_ADDR'] ?? '';

    if ($action === 'code' || $action === 'login') {
        $email = strtolower(text($in['email'] ?? '', 200));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) fail('email');
        $eh = sign("email|$email");
        db()->exec('BEGIN IMMEDIATE');
        if ($action === 'code') {
            $ok = hit('ip', $ip) && hit('mail', $eh) && hit('all', '');
            $code = sprintf('%06d', random_int(0, 999999));
            if ($ok) {
                q('DELETE FROM codes WHERE expires < ?', [time()]);
                q('INSERT OR REPLACE INTO codes VALUES (?, ?, ?, 0)', [$eh, sign("code|$eh|$code"), time() + CODE_MIN * 60]);
            }
            db()->exec('COMMIT');  // wysyłka poza transakcją: SMTP trwa kilka sekund
            if (!$ok) fail('limit', 429);
            if (!send_code($email, $code)) fail('mail', 502);
            out(['ok' => true]);
        }
        $ok = hit('try', $ip);
        $r = q('SELECT ch, tries FROM codes WHERE eh = ? AND expires >= ?', [$eh, time()])->fetch();
        $good = $ok && $r && $r['tries'] < CODE_TRIES && hash_equals($r['ch'], sign("code|$eh|" . preg_replace('/\D/', '', text($in['code'] ?? '', 20))));
        if (!$good) {
            q('UPDATE codes SET tries = tries + 1 WHERE eh = ?', [$eh]);
            db()->exec('COMMIT');
            $ok ? fail('kod') : fail('limit', 429);
        }
        q('DELETE FROM codes WHERE eh = ?', [$eh]);
        q('INSERT OR IGNORE INTO users (eh, created) VALUES (?, ?)', [$eh, time()]);
        $uid = (int) q('SELECT id FROM users WHERE eh = ?', [$eh])->fetchColumn();
        $token = bin2hex(random_bytes(32));
        q('DELETE FROM sessions WHERE seen < ?', [time() - SESSION_DAYS * 86400]);
        q('INSERT INTO sessions VALUES (?, ?, ?)', [hash('sha256', $token), $uid, time()]);
        db()->exec('COMMIT');
        cookie($token, time() + SESSION_DAYS * 86400);
        out(['ok' => true]);
    }

    $uid = user();
    if ($action === 'logout') {
        q('DELETE FROM sessions WHERE th = ?', [hash('sha256', token())]);
        cookie('', 1);
        out(['ok' => true]);
    }
    if ($uid === null) fail('sesja', 401);
    if ($action === 'sync') {
        db()->exec('BEGIN IMMEDIATE');
        $ok = hit('sync', (string) $uid);
        $items = $ok ? sync($uid, is_array($in['items'] ?? null) ? $in['items'] : []) : [];
        db()->exec('COMMIT');
        $ok ? out(['ok' => true, 'items' => $items]) : fail('limit', 429);
    }
    if ($action === 'delete') {
        q('DELETE FROM users WHERE id = ?', [$uid]);  // sesje i lista kaskadowo
        cookie('', 1);
        out(['ok' => true]);
    }
    fail('dane');
} catch (PDOException $e) {
    error_log('samo-sedno konto: ' . $e->getMessage());
    fail('serwer', 503);
}
