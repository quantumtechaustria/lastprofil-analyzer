<?php
declare(strict_types=1);

require __DIR__ . '/lib.php';

/**
 * Benutzerverwaltung für den Betreiber. Es gibt keine offene Registrierung:
 * Konten entstehen per Einladung, das Passwort setzt jeder selbst über den Link.
 * Zugriff nur mit dem admin_token aus der Server-Konfiguration.
 */

const INVITE_LIFETIME = 60 * 60 * 24 * 7;

$adminToken = (string)(config()['admin_token'] ?? '');
$given = (string)($_SERVER['HTTP_X_ADMIN_TOKEN'] ?? '');
if (strlen($adminToken) < 32 || !hash_equals($adminToken, $given)) {
    fail(403, 'Kein Zugriff');
}

$action = $_GET['action'] ?? '';

switch ($action) {
    case 'list':
        $rows = db()->query(
            'SELECT email, full_name, password_hash IS NOT NULL AS active, invite_expires_at, created_at
               FROM users ORDER BY email'
        )->fetchAll();
        send_json(['users' => array_map(fn($r) => [
            'email' => $r['email'],
            'full_name' => $r['full_name'],
            'active' => (bool)$r['active'],
            'invite_open_until' => $r['invite_expires_at'] ? date('c', (int)$r['invite_expires_at']) : null,
            'created_at' => date('c', (int)$r['created_at']),
        ], $rows)]);

    case 'invite':
        if (method() !== 'POST') fail(405, 'Methode nicht erlaubt');
        invite();

    case 'delete':
        if (method() !== 'POST') fail(405, 'Methode nicht erlaubt');
        $email = normalize_email(json_body()['email'] ?? '');
        $pdo = db();
        $stmt = $pdo->prepare('SELECT id FROM users WHERE email = ?');
        $stmt->execute([$email]);
        $id = $stmt->fetchColumn();
        if ($id === false) fail(404, 'Benutzer nicht gefunden');
        $pdo->prepare('DELETE FROM sessions WHERE user_id = ?')->execute([$id]);
        $pdo->prepare('DELETE FROM spot_prices WHERE user_id = ?')->execute([$id]);
        $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$id]);
        send_json(['ok' => true]);

    default:
        fail(404, 'Unbekannte Aktion');
}

/** Legt den Benutzer an (falls neu) und erzeugt einen Link zum Setzen des Passworts. */
function invite(): never
{
    $body = json_body();
    $email = normalize_email($body['email'] ?? '');
    $fullName = is_string($body['full_name'] ?? null) ? substr(trim($body['full_name']), 0, 190) : null;

    $pdo = db();
    $now = time();
    $token = bin2hex(random_bytes(32));
    $expires = $now + INVITE_LIFETIME;

    $stmt = $pdo->prepare('SELECT id FROM users WHERE email = ?');
    $stmt->execute([$email]);
    $id = $stmt->fetchColumn();

    if ($id === false) {
        $pdo->prepare('INSERT INTO users (email, full_name, invite_token_hash, invite_expires_at, created_at) VALUES (?, ?, ?, ?, ?)')
            ->execute([$email, $fullName ?: null, hash('sha256', $token), $expires, $now]);
    } else {
        $pdo->prepare('UPDATE users SET invite_token_hash = ?, invite_expires_at = ?, full_name = COALESCE(?, full_name) WHERE id = ?')
            ->execute([hash('sha256', $token), $expires, $fullName ?: null, $id]);
    }

    $origin = (is_https() ? 'https://' : 'http://') . ($_SERVER['HTTP_HOST'] ?? 'localhost');
    send_json([
        'email' => $email,
        'link' => $origin . '/#einladung=' . $token,
        'valid_until' => date('c', $expires),
    ]);
}
