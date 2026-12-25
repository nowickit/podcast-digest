<?php
// Zapis na Samo Sedno z formularza na stronie głównej (index.html, sekcja #zapis).
// Zgłoszenie idzie mailem do właściciela (podcast-digest@novvicki.pl), z gotową linią do odbiorcy.txt;
// samo dopisanie (odbiorca SMTP w Home Assistant + podcast-digest/odbiorcy.txt) dalej robi się ręcznie.
// Do osoby zapisującej nic stąd nie wychodzi: formularza nie da się użyć do wysyłania maili na cudzy adres.
// Ochrona przed spamem: ukryte pole "www" (boty je wypełniają) i limit zgłoszeń na godzinę dla całej strony.
// Repo strony jest publiczne: żadnych sekretów w tym pliku.
//
// Odpowiedź: JSON {ok, error} dla fetch z Accept: application/json, inaczej przekierowanie na ./?zapis=ok|blad#zapis.

const TO = 'podcast-digest@novvicki.pl';
const DAYS = ['poniedziałek' => 'pon', 'wtorek' => 'wt', 'środa' => 'śr', 'czwartek' => 'czw',
              'piątek' => 'pt', 'sobota' => 'sob', 'niedziela' => 'nd'];  // skróty jak w odbiorcy.txt
const LIMIT_PER_HOUR = 20;

$json = str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json');

function finish(bool $ok, string $error = ''): never {
    global $json;
    header('Cache-Control: no-store');
    if ($json) {
        http_response_code($ok ? 200 : ($error === 'limit' ? 429 : ($error === 'mail' ? 500 : 400)));
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => $ok, 'error' => $error]);
    } else {
        header('Location: ./?zapis=' . ($ok ? 'ok' : 'blad') . '#zapis', true, 303);
    }
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit;
}

// bot wypełnił ukryte pole: udajemy sukces i nic nie wysyłamy
if (trim((string) ($_POST['www'] ?? '')) !== '') {
    finish(true);
}

// tekst z formularza: bez znaków sterujących (żadnych nowych linii w nagłówkach maila), przycięty
function clean(mixed $value, int $max): string {
    $text = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', is_string($value) ? $value : ''));
    return (string) preg_replace('/^(.{0,' . $max . '}).*$/us', '$1', $text);  // przycięcie po znakach, bez mbstring
}

$email = clean($_POST['email'] ?? '', 200);
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    finish(false, 'email');
}
$name = clean($_POST['imie'] ?? '', 60);
$channels = array_values(array_filter(array_map(fn($c) => clean($c, 100),
    array_slice(is_array($_POST['kanal'] ?? null) ? $_POST['kanal'] : [], 0, 50))));
$picked = is_array($_POST['dzien'] ?? null) ? $_POST['dzien'] : [];
$days = array_values(array_filter(array_keys(DAYS), fn($d) => in_array($d, $picked, true)));
if (!$channels || !$days) {
    finish(false, 'wybor');
}
$all = ($_POST['wszystkie'] ?? '') === '1';

// limit dla całej strony: plik w katalogu tymczasowym serwera, licznik zerowany co godzinę
$fh = @fopen(sys_get_temp_dir() . '/samo-sedno-zapis.json', 'c+');
if ($fh && flock($fh, LOCK_EX)) {
    $state = json_decode((string) stream_get_contents($fh), true) ?: [];
    $hour = gmdate('Y-m-d\TH');
    if (($state['hour'] ?? '') !== $hour) {
        $state = ['hour' => $hour, 'n' => 0];
    }
    $over = $state['n'] >= LIMIT_PER_HOUR;
    if (!$over) {
        $state['n']++;
        ftruncate($fh, 0);
        rewind($fh);
        fwrite($fh, json_encode($state));
    }
    flock($fh, LOCK_UN);
    fclose($fh);
    if ($over) {
        finish(false, 'limit');
    }
}

$short = implode(' ', array_map(fn($d) => DAYS[$d], $days));
$body = "Nowy zapis z formularza na podcast-digest.novvicki.pl\n\n"
    . "E-mail: $email\n"
    . 'Imię: ' . ($name !== '' ? $name : '-') . "\n"
    . 'Dni: ' . implode(', ', $days) . "\n"
    . 'Kanały:' . ($all ? ' wszystkie' : "\n- " . implode("\n- ", $channels)) . "\n\n"
    . "Linia do odbiorcy.txt (po dodaniu odbiorcy SMTP w Home Assistant):\n"
    . "notify.<encja>: $short" . ($all ? '' : ' | ' . implode(', ', $channels)) . "\n";

$headers = [
    'From' => 'Samo Sedno <' . TO . '>',
    'Reply-To' => $email,  // FILTER_VALIDATE_EMAIL nie przepuszcza nowych linii
    'MIME-Version' => '1.0',
    'Content-Type' => 'text/plain; charset=UTF-8',
    'Content-Transfer-Encoding' => '8bit',
];
$subject = '=?UTF-8?B?' . base64_encode('Zapis na Samo Sedno: ' . $email) . '?=';  // RFC 2047, bez mbstring

$sent = @mail(TO, $subject, $body, $headers);  // błąd = false, bez ostrzeżenia w odpowiedzi
finish($sent, $sent ? '' : 'mail');
