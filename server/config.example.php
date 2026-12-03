<?php
/**
 * Vorlage für die Server-Konfiguration der API.
 *
 * Entwicklung: als server/config.local.php kopieren (wird nicht eingecheckt).
 * Produktion:  als api/config.php auf dem Server ablegen (nie ins Repository).
 */
return [
    'db' => [
        // Hostinger (MySQL läuft auf demselben Server):
        //   'dsn' => 'mysql:host=127.0.0.1;port=3306;dbname=DATENBANK;charset=utf8mb4',
        // Lokal ohne MySQL:
        'dsn' => 'sqlite:' . __DIR__ . '/dev.sqlite',
        'user' => null,
        'password' => null,
    ],
    // Mindestens 32 Zeichen; schützt die Benutzerverwaltung (api/admin.php)
    'admin_token' => '',
    // Gebotszone der Spotpreise
    'bidding_zone' => 'AT',
];
