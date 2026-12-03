<?php
declare(strict_types=1);

/**
 * Gemeinsame Helfer für die API: Konfiguration, Datenbank, Sitzungen, JSON.
 * Wird nur per require eingebunden; der direkte Aufruf ist per .htaccess gesperrt.
 */

const SESSION_COOKIE = 'lp_session';
const SESSION_LIFETIME = 60 * 60 * 24 * 30; // 30 Tage, verlängert sich bei Nutzung
const CSRF_HEADER_VALUE = 'lastprofil';

function config(): array
{
    static $config = null;
    if ($config !== null) return $config;

    // Produktion: config.php neben dieser Datei (liegt nur auf dem Server).
    // Entwicklung: server/config.local.php im Repository (nicht eingecheckt).
    $candidates = [
        __DIR__ . '/config.php',
        __DIR__ . '/../../server/config.local.php',
    ];
    foreach ($candidates as $file) {
        if (is_file($file)) {
            $config = require $file;
            return $config;
        }
    }
    fail(500, 'Server ist nicht konfiguriert');
}

function send_json($data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function fail(int $status, string $message): never
{
    send_json(['error' => $message], $status);
}

function method(): string
{
    return $_SERVER['REQUEST_METHOD'] ?? 'GET';
}

/** Schreibende Aufrufe müssen aus der App kommen (Schutz vor fremden Formularen). */
function require_post(): void
{
    if (method() !== 'POST') fail(405, 'Methode nicht erlaubt');
    if (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== CSRF_HEADER_VALUE) {
        fail(403, 'Aufruf nicht erlaubt');
    }
}

function json_body(): array
{
    $raw = file_get_contents('php://input');
    $data = json_decode($raw === false ? '' : $raw, true);
    if (!is_array($data)) fail(400, 'Ungültige Anfrage');
    return $data;
}

function is_mysql(PDO $pdo): bool
{
    return $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo !== null) return $pdo;

    $db = config()['db'];
    try {
        $pdo = new PDO($db['dsn'], $db['user'] ?? null, $db['password'] ?? null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
    } catch (PDOException $e) {
        error_log('Lastprofil DB-Verbindung: ' . $e->getMessage());
        fail(500, 'Datenbank nicht erreichbar');
    }

    ensure_schema($pdo);
    return $pdo;
}

function ensure_schema(PDO $pdo): void
{
    try {
        // Zuletzt angelegte Tabelle: existiert sie, ist das Schema vollständig
        $pdo->query('SELECT 1 FROM spot_cache_days LIMIT 1');
        return;
    } catch (PDOException $e) {
        // Schema fehlt noch: anlegen
    }

    $mysql = is_mysql($pdo);
    $id = $mysql ? 'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
    $suffix = $mysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : '';

    $tables = [
        "CREATE TABLE IF NOT EXISTS users (
            id $id,
            email VARCHAR(190) NOT NULL UNIQUE,
            full_name VARCHAR(190) NULL,
            password_hash VARCHAR(255) NULL,
            invite_token_hash CHAR(64) NULL,
            invite_expires_at BIGINT NULL,
            created_at BIGINT NOT NULL
        )$suffix",
        "CREATE TABLE IF NOT EXISTS sessions (
            token_hash CHAR(64) NOT NULL PRIMARY KEY,
            user_id BIGINT NOT NULL,
            expires_at BIGINT NOT NULL
        )$suffix",
        "CREATE TABLE IF NOT EXISTS login_attempts (
            id $id,
            ip VARCHAR(64) NOT NULL,
            email VARCHAR(190) NOT NULL,
            ts BIGINT NOT NULL
        )$suffix",
        // Spotpreise je Benutzer (API-Abruf oder eigener CSV-Upload)
        "CREATE TABLE IF NOT EXISTS spot_prices (
            user_id BIGINT NOT NULL,
            ts BIGINT NOT NULL,
            price_eur_mwh DOUBLE NOT NULL,
            PRIMARY KEY (user_id, ts)
        )$suffix",
        // Gemeinsamer Zwischenspeicher der Energy-Charts-Preise
        "CREATE TABLE IF NOT EXISTS spot_cache (
            ts BIGINT NOT NULL PRIMARY KEY,
            price_eur_mwh DOUBLE NOT NULL
        )$suffix",
        "CREATE TABLE IF NOT EXISTS spot_cache_days (
            day CHAR(10) NOT NULL PRIMARY KEY,
            fetched_at BIGINT NOT NULL,
            is_final TINYINT NOT NULL
        )$suffix",
    ];

    foreach ($tables as $sql) {
        $pdo->exec($sql);
    }
}

function client_ip(): string
{
    return substr((string)($_SERVER['REMOTE_ADDR'] ?? 'unknown'), 0, 64);
}

function is_https(): bool
{
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
}

function set_session_cookie(string $token, int $expires): void
{
    setcookie(SESSION_COOKIE, $token, [
        'expires' => $expires,
        'path' => '/',
        'secure' => is_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

function start_session(int $userId): void
{
    $pdo = db();
    $now = time();
    $pdo->prepare('DELETE FROM sessions WHERE expires_at < ?')->execute([$now]);

    $token = bin2hex(random_bytes(32));
    $expires = $now + SESSION_LIFETIME;
    $pdo->prepare('INSERT INTO sessions (token_hash, user_id, expires_at) VALUES (?, ?, ?)')
        ->execute([hash('sha256', $token), $userId, $expires]);
    set_session_cookie($token, $expires);
}

function end_session(): void
{
    $token = $_COOKIE[SESSION_COOKIE] ?? '';
    if (is_string($token) && $token !== '') {
        db()->prepare('DELETE FROM sessions WHERE token_hash = ?')->execute([hash('sha256', $token)]);
    }
    set_session_cookie('', time() - 3600);
}

/** Angemeldeter Benutzer oder null. */
function current_user(): ?array
{
    static $resolved = false;
    static $user = null;
    if ($resolved) return $user;
    $resolved = true;

    $token = $_COOKIE[SESSION_COOKIE] ?? '';
    if (!is_string($token) || !preg_match('/^[0-9a-f]{64}$/', $token)) return null;

    $pdo = db();
    $now = time();
    $hash = hash('sha256', $token);
    $stmt = $pdo->prepare(
        'SELECT u.id, u.email, u.full_name, s.expires_at
           FROM sessions s JOIN users u ON u.id = s.user_id
          WHERE s.token_hash = ? AND s.expires_at > ?'
    );
    $stmt->execute([$hash, $now]);
    $row = $stmt->fetch();
    if (!$row) return null;

    // Sitzung höchstens einmal täglich verlängern
    if ((int)$row['expires_at'] - $now < SESSION_LIFETIME - 86400) {
        $expires = $now + SESSION_LIFETIME;
        $pdo->prepare('UPDATE sessions SET expires_at = ? WHERE token_hash = ?')->execute([$expires, $hash]);
        set_session_cookie($token, $expires);
    }

    $user = public_user($row);
    return $user;
}

function require_user(): array
{
    $user = current_user();
    if ($user === null) fail(401, 'Nicht angemeldet');
    return $user;
}

function public_user(array $row): array
{
    return [
        'id' => (int)$row['id'],
        'email' => $row['email'],
        'full_name' => $row['full_name'],
    ];
}

function normalize_email($value): string
{
    $email = strtolower(trim(is_string($value) ? $value : ''));
    if ($email === '' || strlen($email) > 190 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        fail(400, 'Ungültige E-Mail-Adresse');
    }
    return $email;
}
