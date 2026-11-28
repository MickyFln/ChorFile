<?php
/**
 * CLI-Skript zum Anlegen des ersten Benutzers mit allen Rechten.
 *
 * Aufruf:
 *   php seed_admin.php                                  (interaktiv)
 *   php seed_admin.php --email=chef@chor.de --name="Anna Muster"
 *   php seed_admin.php --email=chef@chor.de --invite    (Einladungs-Mail statt Passworteingabe)
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Nur über die Kommandozeile ausführbar.');
}

require __DIR__ . '/src/bootstrap.php';

function prompt(string $label): string
{
    echo $label;
    $line = fgets(STDIN);
    return $line === false ? '' : trim($line);
}

function prompt_hidden(string $label): string
{
    if (DIRECTORY_SEPARATOR === '/') {
        echo $label;
        shell_exec('stty -echo');
        $line = fgets(STDIN);
        shell_exec('stty echo');
        echo PHP_EOL;
        return $line === false ? '' : rtrim($line, "\r\n");
    }
    // Windows: Eingabe kann nicht ohne Weiteres verborgen werden
    return rtrim((string) prompt($label . '(Eingabe sichtbar) '), "\r\n");
}

function fail(string $message): never
{
    fwrite(STDERR, 'Fehler: ' . $message . PHP_EOL);
    exit(1);
}

$opts = getopt('', ['email:', 'name:', 'invite']);

$email = mb_strtolower(trim($opts['email'] ?? prompt('E-Mail-Adresse: ')));
if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 255) {
    fail('Ungültige E-Mail-Adresse.');
}
$name = trim($opts['name'] ?? prompt('Name (optional): '));
$name = $name === '' ? null : mb_substr($name, 0, 150);
$invite = isset($opts['invite']);

$passwordHash = null;
if (!$invite) {
    $password = prompt_hidden('Passwort (min. ' . PASSWORD_MIN_LENGTH . ' Zeichen): ');
    $confirm = prompt_hidden('Passwort wiederholen: ');
    if ($error = validate_new_password($password, $confirm)) {
        fail($error);
    }
    $passwordHash = password_hash($password, PASSWORD_DEFAULT);
}

$pdo = db();
$stmt = $pdo->prepare('SELECT id FROM users WHERE email = ?');
$stmt->execute([$email]);
$existingId = $stmt->fetchColumn();

if ($existingId) {
    $answer = strtolower(prompt('Benutzer existiert bereits. Aktivieren und alle Rechte vergeben? [j/N] '));
    if (!in_array($answer, ['j', 'ja', 'y', 'yes'], true)) {
        fail('Abgebrochen.');
    }
    $sql = 'UPDATE users SET is_active = 1, can_manage_files = 1, can_add_songs = 1, can_manage_users = 1,
                             name = COALESCE(?, name), session_version = session_version + 1'
         . ($passwordHash ? ', password_hash = ?' : '') . ' WHERE id = ?';
    $params = $passwordHash ? [$name, $passwordHash, $existingId] : [$name, $existingId];
    $pdo->prepare($sql)->execute($params);
    $userId = (int) $existingId;
    echo "Benutzer #$userId aktualisiert." . PHP_EOL;
} else {
    $pdo->prepare(
        'INSERT INTO users (email, name, password_hash, is_active, can_manage_files, can_add_songs, can_manage_users)
         VALUES (?, ?, ?, 1, 1, 1, 1)'
    )->execute([$email, $name, $passwordHash]);
    $userId = (int) $pdo->lastInsertId();
    echo "Benutzer #$userId mit allen Rechten angelegt." . PHP_EOL;
}

if ($invite) {
    $sent = send_password_link(['id' => $userId, 'email' => $email, 'name' => $name], 'invite');
    echo $sent ? 'Einladungs-Mail wurde versendet.' . PHP_EOL
        : 'Einladungs-Mail konnte NICHT versendet werden – SMTP-Einstellungen prüfen.' . PHP_EOL;
}
