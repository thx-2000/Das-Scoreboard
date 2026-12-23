<?php

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/state.php';

/**
 * Vollstaendiges Backup (SQLite-Datenbank + Avatare + Logo) als ZIP-Download
 * bzw. Wiederherstellung aus einer solchen ZIP-Datei - gedacht fuer einen
 * Server-Umzug oder als reines Sicherheitsnetz. Ein Import ERSETZT die
 * gesamte aktuelle Datenbank samt Bildern, deshalb serverseitige
 * Textbestaetigung zusaetzlich zur Bestaetigung im Frontend.
 *
 * Beides nur mit Anmeldung (require_login), auch wenn der Zugangsschutz fuer
 * die uebrige Seite abgeschaltet ist.
 */

const BACKUP_MAX_BYTES = 50 * 1024 * 1024;
const BACKUP_CONFIRM_PHRASE = 'ERSETZEN';
// Obergrenze fuer den entpackten Inhalt, damit eine kleine, stark
// komprimierte ZIP-Datei nicht den Speicherplatz des Servers fuellt.
const BACKUP_MAX_UNPACKED_BYTES = 250 * 1024 * 1024;
// Der Zugangsschutz gehoert zur Installation, nicht zu den Spieldaten: er
// wandert nicht mit ins Backup (der Passwort-Hash laege sonst in jeder
// heruntergeladenen Datei) und wird von einem Import nicht veraendert.
const BACKUP_ACCESS_KEYS = ['access_enabled', 'access_password_hash'];
const BACKUP_IMAGE_MIME_BY_EXT = [
    'png' => 'image/png',
    'jpg' => 'image/jpeg',
    'svg' => 'image/svg+xml',
];

function backup_data_dir(): string
{
    return __DIR__ . '/../data';
}

function backup_avatars_dir(): string
{
    return backup_data_dir() . '/avatars';
}

function backup_rrmdir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $path = $dir . '/' . $item;
        is_dir($path) ? backup_rrmdir($path) : unlink($path);
    }
    rmdir($dir);
}

function backup_copy_dir(string $from, string $to): void
{
    if (!is_dir($from)) {
        return;
    }
    mkdir($to, 0755, true);
    foreach (scandir($from) as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        copy($from . '/' . $item, $to . '/' . $item);
    }
}

/**
 * Einzige Dateien, die ein Import annimmt - alles andere in der ZIP wird nie
 * auf die Platte geschrieben (insbesondere keine .htaccess- oder PHP-Dateien).
 */
function backup_is_allowed_entry(string $name): bool
{
    return $name === 'scoreboard.sqlite'
        || preg_match('#^avatars/[0-9]+\.(png|jpg)$#D', $name) === 1
        || preg_match('#^logo-(square|banner)\.(png|jpg|svg)$#D', $name) === 1;
}

/** Endung und tatsaechlicher Inhalt muessen zusammenpassen. */
function backup_is_valid_image(string $path): bool
{
    $ext = pathinfo($path, PATHINFO_EXTENSION);
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($path);
    if ($mime !== (BACKUP_IMAGE_MIME_BY_EXT[$ext] ?? null)) {
        return false;
    }
    return $ext === 'svg' || @getimagesize($path) !== false;
}

/**
 * Schreibt die erlaubten Eintraege einzeln ins Staging-Verzeichnis. Bewusst
 * nicht extractTo(): das wuerde alles entpacken, was in der ZIP steht.
 */
function backup_extract(ZipArchive $zip, string $stagingDir): bool
{
    $remaining = BACKUP_MAX_UNPACKED_BYTES;
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $name = $zip->getNameIndex($i);
        if ($name === false || !backup_is_allowed_entry($name)) {
            continue;
        }
        $target = $stagingDir . '/' . $name;
        if (!is_dir(dirname($target))) {
            mkdir(dirname($target), 0755, true);
        }
        $in = $zip->getStream($name);
        $out = fopen($target, 'wb');
        if ($in === false || $out === false) {
            return false;
        }
        // Mitzaehlen statt der Groessenangabe in der ZIP zu vertrauen.
        $copied = stream_copy_to_stream($in, $out, $remaining + 1);
        fclose($in);
        fclose($out);
        if ($copied === false || $copied > $remaining) {
            return false;
        }
        $remaining -= $copied;
        if ($name !== 'scoreboard.sqlite' && !backup_is_valid_image($target)) {
            unlink($target);
        }
    }
    return true;
}

$pdo = get_db();
require_login($pdo);

$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'GET') {

    // VACUUM INTO respektiert den WAL-Mode und liefert eine sauber
    // geschlossene, konsistente Momentaufnahme - statt evtl. noch
    // ungeflushte -wal/-shm-Dateien manuell mitkopieren zu muessen.
    $snapshotPath = tempnam(sys_get_temp_dir(), 'scoreboard_export_');
    unlink($snapshotPath);
    $pdo->exec('VACUUM INTO ' . $pdo->quote($snapshotPath));

    // VACUUM danach, sonst stuende der geloeschte Hash noch in freien Seiten.
    $snapshot = new PDO('sqlite:' . $snapshotPath);
    $snapshot->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $snapshot->prepare('DELETE FROM settings WHERE key IN (?, ?)')->execute(BACKUP_ACCESS_KEYS);
    $snapshot->exec('VACUUM');
    $snapshot = null;

    $zipPath = tempnam(sys_get_temp_dir(), 'scoreboard_zip_');
    $zip = new ZipArchive();
    $zip->open($zipPath, ZipArchive::OVERWRITE);
    $zip->addFile($snapshotPath, 'scoreboard.sqlite');

    $avatarsDir = backup_avatars_dir();
    if (is_dir($avatarsDir)) {
        foreach (scandir($avatarsDir) as $file) {
            if ($file === '.' || $file === '..') {
                continue;
            }
            $zip->addFile($avatarsDir . '/' . $file, 'avatars/' . $file);
        }
    }

    foreach (['logo-square', 'logo-banner'] as $prefix) {
        foreach (glob(backup_data_dir() . '/' . $prefix . '.*') as $logoFile) {
            $zip->addFile($logoFile, basename($logoFile));
        }
    }

    $zip->close();
    unlink($snapshotPath);

    $filename = 'scoreboard-backup-' . date('Y-m-d-Hi') . '.zip';
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . filesize($zipPath));
    readfile($zipPath);
    unlink($zipPath);
    exit;
}

if ($method === 'POST') {
    $confirm = trim((string) ($_POST['confirm'] ?? ''));
    if ($confirm !== BACKUP_CONFIRM_PHRASE) {
        send_json(['error' => 'Bestätigungstext stimmt nicht überein.'], 400);
    }

    if (!isset($_FILES['backup']) || $_FILES['backup']['error'] !== UPLOAD_ERR_OK) {
        send_json(['error' => 'Kein gültiger Datei-Upload.'], 400);
    }

    $file = $_FILES['backup'];
    if ($file['size'] > BACKUP_MAX_BYTES) {
        send_json(['error' => 'Datei ist zu groß (max. 50 MB).'], 400);
    }

    $zip = new ZipArchive();
    if ($zip->open($file['tmp_name']) !== true) {
        send_json(['error' => 'Datei ist keine gültige ZIP-Datei.'], 400);
    }

    $stagingDir = backup_data_dir() . '/import-staging-' . bin2hex(random_bytes(6));
    mkdir($stagingDir, 0755, true);
    $extracted = backup_extract($zip, $stagingDir);
    $zip->close();
    if (!$extracted) {
        backup_rrmdir($stagingDir);
        send_json(['error' => 'Backup-Datei ist beschädigt oder zu groß.'], 400);
    }

    $sqlitePath = $stagingDir . '/scoreboard.sqlite';
    if (!is_file($sqlitePath)) {
        backup_rrmdir($stagingDir);
        send_json(['error' => 'ZIP enthält keine scoreboard.sqlite.'], 400);
    }

    // Grundlegende Gueltigkeitspruefung, bevor die aktuelle DB ueberschrieben
    // wird: oeffnen, Integritaet pruefen, erwartete Kern-Tabellen da?
    try {
        $check = new PDO('sqlite:' . $sqlitePath);
        $check->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        if ($check->query('PRAGMA integrity_check')->fetchColumn() !== 'ok') {
            throw new RuntimeException('Integritätsprüfung fehlgeschlagen.');
        }
        $tables = $check->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(PDO::FETCH_COLUMN);
        foreach (['players', 'games', 'rounds', 'round_scores'] as $required) {
            if (!in_array($required, $tables, true)) {
                throw new RuntimeException('Erwartete Tabelle fehlt: ' . $required);
            }
        }
        // Die App legt selbst weder Trigger noch Views an - stehen welche in
        // der Datei, ist sie nicht (nur) von hier.
        if ((int) $check->query("SELECT COUNT(*) FROM sqlite_master WHERE type IN ('trigger', 'view')")->fetchColumn() > 0) {
            throw new RuntimeException('Unerwartete Datenbank-Objekte.');
        }

        // Noch an der Kopie, nicht an der Live-Datenbank: Migrationen
        // nachfahren (Backup evtl. aus aelterer Version), dann alle
        // Einstellungen durch dieselbe Pruefung schicken wie im Formular.
        run_migrations($check);
        $importedSettings = $check->query('SELECT key, value FROM settings')->fetchAll(PDO::FETCH_KEY_PAIR);
        $check->exec('DELETE FROM settings');
        save_settings($check, array_diff_key($importedSettings, array_flip(BACKUP_ACCESS_KEYS)));

        $setRaw = $check->prepare('INSERT OR REPLACE INTO settings (key, value) VALUES (?, ?)');
        foreach (['square', 'banner'] as $type) {
            foreach (array_keys(BACKUP_IMAGE_MIME_BY_EXT) as $ext) {
                if (is_file($stagingDir . '/logo-' . $type . '.' . $ext)) {
                    $setRaw->execute(['logo_' . $type . '_ext', $ext]);
                }
            }
        }
        $currentSettings = get_settings($pdo);
        foreach (BACKUP_ACCESS_KEYS as $key) {
            $setRaw->execute([$key, $currentSettings[$key]]);
        }
        $setRaw = null;

        $gameCount = (int) $check->query('SELECT COUNT(*) FROM games')->fetchColumn();
        $playerCount = (int) $check->query('SELECT COUNT(*) FROM players')->fetchColumn();
        // Alles in die eine Datei schreiben, bevor sie verschoben wird.
        $check->exec('PRAGMA journal_mode = DELETE');
        $check = null;
    } catch (Throwable $e) {
        backup_rrmdir($stagingDir);
        send_json(['error' => 'Backup-Datei ist beschädigt oder ungültig.'], 400);
    }

    // Sicherheitsnetz: aktuellen Stand vor dem Ersetzen automatisch lokal
    // wegsichern (nicht ueber die UI erreichbar, aber falls etwas schief
    // geht liegt der vorherige Stand noch auf dem Server).
    $safetyDir = backup_data_dir() . '/pre-import-backup-' . date('Y-m-d-His') . '-' . bin2hex(random_bytes(3));
    mkdir($safetyDir, 0755, true);
    // VACUUM INTO statt copy(), damit auch Daten aus der WAL-Datei dabei sind.
    $pdo->exec('VACUUM INTO ' . $pdo->quote($safetyDir . '/scoreboard.sqlite'));
    backup_copy_dir(backup_avatars_dir(), $safetyDir . '/avatars');
    foreach (['logo-square', 'logo-banner'] as $prefix) {
        foreach (glob(backup_data_dir() . '/' . $prefix . '.*') as $logoFile) {
            copy($logoFile, $safetyDir . '/' . basename($logoFile));
        }
    }

    // Alte WAL/SHM-Reste entfernen, dann die neue DB einsetzen.
    foreach (['-wal', '-shm'] as $suffix) {
        $stale = backup_data_dir() . '/scoreboard.sqlite' . $suffix;
        if (is_file($stale)) {
            unlink($stale);
        }
    }
    rename($sqlitePath, backup_data_dir() . '/scoreboard.sqlite');

    // Avatare komplett ersetzen (nicht zusammenfuehren).
    if (is_dir(backup_avatars_dir())) {
        backup_rrmdir(backup_avatars_dir());
    }
    if (is_dir($stagingDir . '/avatars')) {
        rename($stagingDir . '/avatars', backup_avatars_dir());
    }

    // Logo-Dateien ersetzen.
    foreach (['logo-square', 'logo-banner'] as $prefix) {
        foreach (glob(backup_data_dir() . '/' . $prefix . '.*') as $old) {
            unlink($old);
        }
        foreach (glob($stagingDir . '/' . $prefix . '.*') as $new) {
            rename($new, backup_data_dir() . '/' . basename($new));
        }
    }

    backup_rrmdir($stagingDir);

    send_json(['ok' => true, 'games' => $gameCount, 'players' => $playerCount]);
}

send_json(['error' => 'Methode nicht erlaubt.'], 405);
