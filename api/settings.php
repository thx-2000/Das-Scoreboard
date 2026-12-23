<?php

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/state.php';
require_once __DIR__ . '/../includes/settings.php';

$pdo = get_db();
$method = $_SERVER['REQUEST_METHOD'];

function settings_response(PDO $pdo): array
{
    $settings = get_settings($pdo);
    if ($settings['access_password_hash'] === '') {
        ensure_setup_code();
    }
    return [
        'settings' => public_settings($settings),
        'languages' => supported_languages(),
        'logged_in' => auth_is_logged_in($settings),
    ];
}

if ($method === 'GET') {
    send_json(settings_response($pdo));
}

if ($method === 'PATCH') {
    $body = read_json_body();
    $updates = is_array($body) ? $body : [];
    $newPassword = (string) ($updates['new_password'] ?? '');

    // Einzige Ausnahme von der Anmeldepflicht: das allererste Passwort. Dafuer
    // muss der Einrichtungscode vom Server mitgeschickt werden.
    $isFirstSetup = get_settings($pdo)['access_password_hash'] === '' && $newPassword !== '';
    if ($isFirstSetup) {
        if (!setup_code_matches((string) ($updates['setup_code'] ?? ''))) {
            ensure_setup_code();
            usleep(500000);
            send_json(['error' => 'Einrichtungscode stimmt nicht. Er steht auf dem Server in data/setup-code.txt.'], 403);
        }
    } else {
        require_login($pdo);
    }

    if (!empty($updates['reset'])) {
        reset_settings($pdo);
    } else {
        // Passwort separat behandeln statt ueber den generischen Weg: wird
        // gehasht statt wie andere Einstellungen als Klartext gespeichert.
        // Leeres/fehlendes Feld = Passwort unveraendert lassen (kein
        // versehentliches Loeschen beim Speichern anderer Einstellungen).
        if ($newPassword !== '') {
            if (mb_strlen($newPassword) < 8) {
                send_json(['error' => 'Passwort muss mindestens 8 Zeichen lang sein.'], 400);
            }
            set_access_password_hash($pdo, password_hash($newPassword, PASSWORD_DEFAULT));
            if ($isFirstSetup) {
                @unlink(setup_code_path());
                session_regenerate_id(true);
                $_SESSION['scoreboard_authenticated'] = true;
            }
        }
        unset($updates['new_password'], $updates['access_password_hash'], $updates['setup_code']);

        save_settings($pdo, $updates);
    }

    send_json(settings_response($pdo));
}

send_json(['error' => 'Methode nicht erlaubt.'], 405);
