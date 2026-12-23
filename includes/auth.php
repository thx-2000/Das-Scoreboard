<?php

/**
 * Einfacher, geteilter Passwort-Schutz fuer die ganze App (kein User-System,
 * ein Passwort fuer alle). Wird als aller-erste Zeile in includes/header.php
 * (normale Seiten) UND in jeder api/*.php-Datei eingebunden, da API-Endpunkte
 * header.php nicht einbinden und sonst ungeschuetzt blieben.
 *
 * Reset ohne Passwort/E-Mail: existiert data/reset-password.txt (z.B. per
 * FTP hochgeladen), wird der Schutz deaktiviert und die Datei automatisch
 * geloescht - data/ ist per .htaccess vollstaendig vom Web aus gesperrt,
 * so eine Datei kann also nur anlegen, wer ohnehin Datei-Zugriff auf den
 * Server hat (FTP/SFTP/SSH), nie ein normaler Website-Besucher.
 *
 * Unabhaengig vom Schalter "Zugangsschutz" verlangen Backup, Einstellungen
 * und Logo-Upload immer eine Anmeldung, siehe require_login().
 */

require_once __DIR__ . '/settings.php';
require_once __DIR__ . '/session.php';

scoreboard_session_start();

function auth_check(): void
{
    $pdo = get_db();

    $resetFile = __DIR__ . '/../data/reset-password.txt';
    if (is_file($resetFile)) {
        save_settings($pdo, ['access_enabled' => '0']);
        $pdo->prepare('DELETE FROM settings WHERE key = ?')->execute(['access_password_hash']);
        @unlink($resetFile);
        $_SESSION = [];
    }

    $settings = get_settings($pdo);
    $required = ($settings['access_enabled'] ?? '0') === '1' && $settings['access_password_hash'] !== '';

    if (!$required || !empty($_SESSION['scoreboard_authenticated'])) {
        return;
    }

    $isApi = str_starts_with($_SERVER['SCRIPT_NAME'] ?? '', '/api/');
    if ($isApi) {
        http_response_code(401);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error' => 'Nicht angemeldet.']);
        exit;
    }

    $redirect = urlencode($_SERVER['REQUEST_URI'] ?? '/index.php');
    header('Location: /login.php?redirect=' . $redirect);
    exit;
}

/**
 * Angemeldet = es gibt ein Passwort UND diese Session hat es eingegeben.
 * Bewusst unabhaengig von access_enabled: auch auf einer offen nutzbaren
 * Seite bleiben Einstellungen und Backup damit an die Anmeldung gebunden.
 */
function auth_is_logged_in(array $settings): bool
{
    return $settings['access_password_hash'] !== '' && !empty($_SESSION['scoreboard_authenticated']);
}

/**
 * Fuer alles, was die ganze Installation betrifft (Backup, Einstellungen,
 * Logo). auth_check() allein reicht dort nicht, weil es bei abgeschaltetem
 * Zugangsschutz jeden durchlaesst.
 */
function require_login(PDO $pdo): void
{
    $settings = get_settings($pdo);
    if (auth_is_logged_in($settings)) {
        return;
    }

    $passwordSet = $settings['access_password_hash'] !== '';
    http_response_code($passwordSet ? 401 : 403);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => $passwordSet
        ? 'Nicht angemeldet.'
        : 'Gesperrt, bis unter Einstellungen → Zugangsschutz ein Passwort gesetzt ist.'], JSON_UNESCAPED_UNICODE);
    exit;
}

/**
 * Einrichtungscode fuer das allererste Passwort: ohne ihn koennte auf einer
 * frischen Installation jeder Besucher das Passwort setzen und haette danach
 * Zugriff auf Backup und Import. Der Code liegt in data/ (vom Web gesperrt),
 * lesen kann ihn also nur, wer Datei-Zugriff auf den Server hat - dasselbe
 * Prinzip wie bei data/reset-password.txt.
 */
function setup_code_path(): string
{
    return __DIR__ . '/../data/setup-code.txt';
}

function ensure_setup_code(): void
{
    if (is_file(setup_code_path())) {
        return;
    }
    // Modus 'x' legt nur an, falls es die Datei noch nicht gibt - bei zwei
    // gleichzeitigen Aufrufen gewinnt der erste, der Code bleibt eindeutig.
    $handle = @fopen(setup_code_path(), 'x');
    if ($handle === false) {
        return;
    }
    @chmod(setup_code_path(), 0600);
    fwrite($handle, bin2hex(random_bytes(8)) . "\n");
    fclose($handle);
}

function setup_code_matches(string $input): bool
{
    $code = trim((string) @file_get_contents(setup_code_path()));
    return $code !== '' && hash_equals($code, strtolower(trim($input)));
}

auth_check();
