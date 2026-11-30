<?php
// Samo Sedno: licznik sesji. Strona wysyła tu sygnał przy pierwszym wejściu w sesji
// przeglądarki, a skrypt dodaje 1 do metryki samo_sedno.sessions w Splunk Observability Cloud.
// Token do wysyłania (tylko ingest) jest w pliku samo-sedno.ini w katalogu domowym hostingu,
// poza katalogiem strony i poza repozytorium. Nigdy nie trafia do przeglądarki.

header('Cache-Control: no-store');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit;
}

$config_file = getenv('SAMO_SEDNO_CONFIG') ?: dirname(__DIR__, 2) . '/samo-sedno.ini';
$config = is_readable($config_file) ? parse_ini_file($config_file) : false;
if (!$config || empty($config['splunk_ingest_token'])) {
    http_response_code(503);
    exit;
}
$realm = $config['splunk_realm'] ?? 'us1';
$url = $config['ingest_url'] ?? "https://ingest.$realm.signalfx.com/v2/datapoint";

// tylko znane wartości wymiarów, żeby nikt nie zaśmiecał metryk dowolnymi danymi
$hosts = ['podcast-digest.novvicki.pl', 'nowickit.github.io'];
$pages = ['index', 'skrot', 'odcinki', 'tytuly', 'tworcy'];
$host = in_array($_GET['host'] ?? '', $hosts, true) ? $_GET['host'] : 'inny';
$page = in_array($_GET['page'] ?? '', $pages, true) ? $_GET['page'] : 'inna';

$body = json_encode(['counter' => [[
    'metric' => 'samo_sedno.sessions',
    'value' => 1,
    'dimensions' => ['host' => $host, 'page' => $page],
]]]);

$ch = curl_init($url);
curl_setopt_array($ch, [
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => $body,
    CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-SF-Token: ' . $config['splunk_ingest_token']],
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT => 5,
]);
curl_exec($ch);
$status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
curl_close($ch);

http_response_code($status >= 200 && $status < 300 ? 204 : 502);
