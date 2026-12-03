<?php
declare(strict_types=1);

require __DIR__ . '/lib.php';

/**
 * Spotpreise des angemeldeten Benutzers: Status, Laden, Speichern, Löschen.
 * Zeitpunkte sind Unix-Sekunden (UTC), Preise in EUR/MWh.
 */

const MAX_ROWS_PER_REQUEST = 10000;
const MAX_ROWS_PER_USER = 1500000;
const INSERT_CHUNK = 300;

$user = require_user();
$userId = $user['id'];
$action = $_GET['action'] ?? 'list';
$pdo = db();

switch ($action) {
    case 'status':
        $stmt = $pdo->prepare('SELECT COUNT(*) AS n, MIN(ts) AS first_ts, MAX(ts) AS last_ts FROM spot_prices WHERE user_id = ?');
        $stmt->execute([$userId]);
        $row = $stmt->fetch();
        send_json([
            'count' => (int)$row['n'],
            'first' => $row['first_ts'] !== null ? (int)$row['first_ts'] : null,
            'last' => $row['last_ts'] !== null ? (int)$row['last_ts'] : null,
        ]);

    case 'list':
        $stmt = $pdo->prepare('SELECT ts, price_eur_mwh FROM spot_prices WHERE user_id = ? ORDER BY ts');
        $stmt->execute([$userId]);
        $ts = [];
        $eur = [];
        while ($row = $stmt->fetch(PDO::FETCH_NUM)) {
            $ts[] = (int)$row[0];
            $eur[] = (float)$row[1];
        }
        send_json(['ts' => $ts, 'eur' => $eur]);

    case 'save':
        require_post();
        save_prices($pdo, $userId);

    case 'delete':
        require_post();
        $pdo->prepare('DELETE FROM spot_prices WHERE user_id = ?')->execute([$userId]);
        send_json(['ok' => true]);

    default:
        fail(404, 'Unbekannte Aktion');
}

function save_prices(PDO $pdo, int $userId): never
{
    $body = json_body();
    $ts = $body['ts'] ?? null;
    $eur = $body['eur'] ?? null;

    if (!is_array($ts) || !is_array($eur) || count($ts) !== count($eur)) {
        fail(400, 'Ungültige Preisdaten');
    }
    $count = count($ts);
    if ($count === 0) send_json(['saved' => 0]);
    if ($count > MAX_ROWS_PER_REQUEST) fail(413, 'Zu viele Preise in einem Aufruf');

    $stmt = $pdo->prepare('SELECT COUNT(*) FROM spot_prices WHERE user_id = ?');
    $stmt->execute([$userId]);
    if ((int)$stmt->fetchColumn() + $count > MAX_ROWS_PER_USER) {
        fail(413, 'Speichergrenze für Spotpreise erreicht');
    }

    $rows = [];
    for ($i = 0; $i < $count; $i++) {
        $t = $ts[$i];
        $p = $eur[$i];
        if (!is_int($t) || $t < 946684800 || $t > 4102444800 || !(is_int($p) || is_float($p)) || !is_finite((float)$p)) {
            fail(400, 'Ungültige Preisdaten');
        }
        $rows[] = [$t, (float)$p];
    }

    $pdo->beginTransaction();
    try {
        foreach (array_chunk($rows, INSERT_CHUNK) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '(?, ?, ?)'));
            $params = [];
            foreach ($chunk as [$t, $p]) {
                $params[] = $userId;
                $params[] = $t;
                $params[] = $p;
            }
            // REPLACE überschreibt vorhandene Zeitpunkte (MySQL und SQLite)
            $pdo->prepare("REPLACE INTO spot_prices (user_id, ts, price_eur_mwh) VALUES $placeholders")->execute($params);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        error_log('Lastprofil Spotpreise speichern: ' . $e->getMessage());
        fail(500, 'Speichern fehlgeschlagen');
    }

    send_json(['saved' => $count]);
}
