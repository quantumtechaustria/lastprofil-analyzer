<?php
declare(strict_types=1);

require __DIR__ . '/lib.php';

const MIN_PASSWORD_LENGTH = 10;
const MAX_FAILED_LOGINS = 8;
const LOGIN_WINDOW_SECONDS = 900;

$action = $_GET['action'] ?? '';

switch ($action) {
    case 'me':
        send_json(['user' => current_user()]);

    case 'login':
        require_post();
        login();

    case 'logout':
        require_post();
        end_session();
        send_json(['ok' => true]);

    case 'invite':
        // Zeigt im Formular "Passwort festlegen", für wen der Link gilt
        $user = find_invited_user($_GET['token'] ?? '');
        send_json(['email' => $user['email']]);

    case 'set-password':
        require_post();
        set_password();

    default:
        fail(404, 'Unbekannte Aktion');
}

function login(): never
{
    $body = json_body();
    $email = normalize_email($body['email'] ?? '');
    $password = is_string($body['password'] ?? null) ? $body['password'] : '';

    $pdo = db();
    $now = time();
    $ip = client_ip();

    $pdo->prepare('DELETE FROM login_attempts WHERE ts < ?')->execute([$now - LOGIN_WINDOW_SECONDS]);
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM login_attempts WHERE ip = ? OR email = ?');
    $stmt->execute([$ip, $email]);
    if ((int)$stmt->fetchColumn() >= MAX_FAILED_LOGINS) {
        fail(429, 'Zu viele Fehlversuche. Bitte in 15 Minuten erneut versuchen.');
    }

    $stmt = $pdo->prepare('SELECT * FROM users WHERE email = ?');
    $stmt->execute([$email]);
    $user = $stmt->fetch();

    if (!$user || !$user['password_hash'] || !password_verify($password, $user['password_hash'])) {
        $pdo->prepare('INSERT INTO login_attempts (ip, email, ts) VALUES (?, ?, ?)')->execute([$ip, $email, $now]);
        fail(401, 'E-Mail oder Passwort ist falsch');
    }

    if (password_needs_rehash($user['password_hash'], PASSWORD_DEFAULT)) {
        $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?')
            ->execute([password_hash($password, PASSWORD_DEFAULT), $user['id']]);
    }

    $pdo->prepare('DELETE FROM login_attempts WHERE email = ?')->execute([$email]);
    start_session((int)$user['id']);
    send_json(['user' => public_user($user)]);
}

function find_invited_user($token): array
{
    if (!is_string($token) || !preg_match('/^[0-9a-f]{64}$/', $token)) {
        fail(404, 'Der Link ist ungültig oder abgelaufen');
    }
    $stmt = db()->prepare('SELECT * FROM users WHERE invite_token_hash = ? AND invite_expires_at > ?');
    $stmt->execute([hash('sha256', $token), time()]);
    $user = $stmt->fetch();
    if (!$user) fail(404, 'Der Link ist ungültig oder abgelaufen');
    return $user;
}

function set_password(): never
{
    $body = json_body();
    $user = find_invited_user($body['token'] ?? '');
    $password = is_string($body['password'] ?? null) ? $body['password'] : '';

    if (strlen($password) < MIN_PASSWORD_LENGTH) {
        fail(400, 'Das Passwort muss mindestens ' . MIN_PASSWORD_LENGTH . ' Zeichen lang sein');
    }
    if (strlen($password) > 200) {
        fail(400, 'Das Passwort ist zu lang');
    }

    $pdo = db();
    $pdo->prepare('UPDATE users SET password_hash = ?, invite_token_hash = NULL, invite_expires_at = NULL WHERE id = ?')
        ->execute([password_hash($password, PASSWORD_DEFAULT), $user['id']]);
    // Ein neues Passwort beendet alle bisherigen Sitzungen
    $pdo->prepare('DELETE FROM sessions WHERE user_id = ?')->execute([$user['id']]);

    start_session((int)$user['id']);
    send_json(['user' => public_user($user)]);
}
