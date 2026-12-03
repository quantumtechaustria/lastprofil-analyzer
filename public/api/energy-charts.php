<?php
declare(strict_types=1);

require __DIR__ . '/lib.php';

/**
 * Day-Ahead-Spotpreise von Energy-Charts mit gemeinsamem Zwischenspeicher.
 * Abgeschlossene Tage werden nur einmal von der API geholt und danach für alle
 * Benutzer aus der Datenbank geliefert. Das schont das Rate-Limit der API.
 *
 * GET ?startDate=YYYY-MM-DD&endDate=YYYY-MM-DD (Tage in österreichischer Zeit)
 */

const UPSTREAM_URL = 'https://api.energy-charts.info/price';
const MAX_RANGE_DAYS = 370;
const OPEN_DAY_TTL = 900;           // heutige und künftige Tage höchstens alle 15 Minuten neu holen
const MIN_VALUES_FOR_FULL_DAY = 23; // Stundenauflösung am Tag der Zeitumstellung
const RETRY_WAITS = [2, 4];         // Sekunden vor den Wiederholungen
const CACHE_INSERT_CHUNK = 400;

require_user();

$tz = new DateTimeZone('Europe/Vienna');
$start = parse_day($_GET['startDate'] ?? '', $tz);
$end = parse_day($_GET['endDate'] ?? '', $tz);

if ($start === null || $end === null) {
    fail(400, 'startDate und endDate im Format YYYY-MM-DD erforderlich');
}
if ($end < $start) fail(400, 'endDate liegt vor startDate');
if ($start->diff($end)->days > MAX_RANGE_DAYS) fail(400, 'Zeitraum zu groß');
if ($start->format('Y') < 2015) fail(400, 'Zeitraum zu weit in der Vergangenheit');

$pdo = db();
$now = time();
$today = (new DateTimeImmutable('now', $tz))->format('Y-m-d');
$zone = (string)(config()['bidding_zone'] ?? 'AT');

// Welche Tage fehlen im Zwischenspeicher oder sind noch offen und veraltet?
$stmt = $pdo->prepare('SELECT day, fetched_at, is_final FROM spot_cache_days WHERE day BETWEEN ? AND ?');
$stmt->execute([$start->format('Y-m-d'), $end->format('Y-m-d')]);
$known = [];
foreach ($stmt->fetchAll() as $row) {
    $known[$row['day']] = $row;
}

$missing = [];
for ($d = $start; $d <= $end; $d = $d->modify('+1 day')) {
    $day = $d->format('Y-m-d');
    $entry = $known[$day] ?? null;
    $fresh = $entry && ((int)$entry['is_final'] === 1 || $now - (int)$entry['fetched_at'] < OPEN_DAY_TTL);
    if (!$fresh) $missing[] = $day;
}

$license = 'CC BY 4.0 (creativecommons.org/licenses/by/4.0) from Bundesnetzagentur | SMARD.de';

if ($missing) {
    $fetchStart = $missing[0];
    $fetchEnd = $missing[count($missing) - 1];
    $result = fetch_upstream($zone, $fetchStart, $fetchEnd);

    if (!$result['ok']) {
        // Status durchreichen, damit die App Rate-Limits erkennt und später wiederholt
        fail($result['status'] === 429 ? 429 : 502, $result['error']);
    }

    if (!empty($result['license'])) $license = $result['license'];
    store_prices($pdo, $result['ts'], $result['price']);

    // Anzahl gelieferter Werte je Tag (lokale Zeit)
    $perDay = [];
    foreach ($result['ts'] as $t) {
        $day = (new DateTimeImmutable('@' . $t))->setTimezone($tz)->format('Y-m-d');
        $perDay[$day] = ($perDay[$day] ?? 0) + 1;
    }

    $mark = $pdo->prepare('REPLACE INTO spot_cache_days (day, fetched_at, is_final) VALUES (?, ?, ?)');
    for ($d = new DateTimeImmutable($fetchStart, $tz); $d->format('Y-m-d') <= $fetchEnd; $d = $d->modify('+1 day')) {
        $day = $d->format('Y-m-d');
        // Endgültig ist nur ein vergangener Tag, für den die API vollständig geliefert hat
        $final = ($day < $today && ($perDay[$day] ?? 0) >= MIN_VALUES_FOR_FULL_DAY) ? 1 : 0;
        $mark->execute([$day, $now, $final]);
    }
}

$fromTs = $start->getTimestamp();
$toTs = $end->modify('+1 day')->getTimestamp();
$stmt = $pdo->prepare('SELECT ts, price_eur_mwh FROM spot_cache WHERE ts >= ? AND ts < ? ORDER BY ts');
$stmt->execute([$fromTs, $toTs]);

$seconds = [];
$prices = [];
while ($row = $stmt->fetch(PDO::FETCH_NUM)) {
    $seconds[] = (int)$row[0];
    $prices[] = (float)$row[1];
}

send_json([
    'license_info' => $license,
    'unix_seconds' => $seconds,
    'price' => $prices,
    'unit' => 'EUR / MWh',
]);

function parse_day($value, DateTimeZone $tz): ?DateTimeImmutable
{
    if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) return null;
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, $tz);
    if ($date === false || $date->format('Y-m-d') !== $value) return null;
    return $date;
}

function store_prices(PDO $pdo, array $ts, array $price): void
{
    $rows = [];
    foreach ($ts as $i => $t) {
        $rows[] = [$t, $price[$i]];
    }

    $pdo->beginTransaction();
    try {
        foreach (array_chunk($rows, CACHE_INSERT_CHUNK) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '(?, ?)'));
            $params = [];
            foreach ($chunk as [$t, $p]) {
                $params[] = $t;
                $params[] = $p;
            }
            $pdo->prepare("REPLACE INTO spot_cache (ts, price_eur_mwh) VALUES $placeholders")->execute($params);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        error_log('Lastprofil Spotpreis-Cache: ' . $e->getMessage());
        fail(500, 'Zwischenspeichern der Spotpreise fehlgeschlagen');
    }
}

/**
 * Holt Preise von Energy-Charts; wiederholt bei Rate-Limit, Server- und Netzwerkfehlern.
 * Noch nicht veröffentlichte Preise (null) werden ausgelassen.
 */
function fetch_upstream(string $zone, string $start, string $end): array
{
    $url = UPSTREAM_URL . '?' . http_build_query(['bzn' => $zone, 'start' => $start, 'end' => $end]);
    $status = 0;
    $error = 'Energy-Charts API nicht erreichbar';

    for ($attempt = 0; $attempt <= count(RETRY_WAITS); $attempt++) {
        if ($attempt > 0) sleep(RETRY_WAITS[$attempt - 1]);

        [$status, $body] = http_get($url);

        if ($status === 200) {
            $data = json_decode($body, true);
            if (!is_array($data) || !isset($data['unix_seconds'], $data['price'])
                || !is_array($data['unix_seconds']) || !is_array($data['price'])
                || count($data['unix_seconds']) !== count($data['price'])) {
                return ['ok' => false, 'status' => 502, 'error' => 'Ungültige Antwort der Energy-Charts API'];
            }

            $ts = [];
            $price = [];
            foreach ($data['unix_seconds'] as $i => $t) {
                $p = $data['price'][$i];
                if (!is_int($t) || !(is_int($p) || is_float($p))) continue;
                $ts[] = $t;
                $price[] = (float)$p;
            }
            return [
                'ok' => true,
                'ts' => $ts,
                'price' => $price,
                'license' => is_string($data['license_info'] ?? null) ? $data['license_info'] : '',
            ];
        }

        $error = $status === 429
            ? 'API Rate Limit erreicht. Bitte versuchen Sie es später erneut.'
            : ($status === 0 ? 'Energy-Charts API nicht erreichbar' : "Energy-Charts API Fehler: $status");

        // Nur vorübergehende Fehler wiederholen
        if (!($status === 0 || $status === 429 || $status >= 500)) break;
    }

    return ['ok' => false, 'status' => $status, 'error' => $error];
}

/** @return array{0:int,1:string} HTTP-Status (0 bei Netzwerkfehler) und Antworttext */
function http_get(string $url): array
{
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 25,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
            CURLOPT_USERAGENT => 'lastprofil-analyzer',
        ]);
        $body = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        return [$body === false ? 0 : $status, $body === false ? '' : (string)$body];
    }

    $context = stream_context_create(['http' => [
        'timeout' => 25,
        'ignore_errors' => true,
        'header' => "Accept: application/json\r\nUser-Agent: lastprofil-analyzer\r\n",
    ]]);
    $body = @file_get_contents($url, false, $context);
    $status = 0;
    if (isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m)) {
        $status = (int)$m[1];
    }
    return [$body === false ? 0 : $status, $body === false ? '' : $body];
}
