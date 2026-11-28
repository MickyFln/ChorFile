<?php
/**
 * JSON-API: Lieder, Dateien, Benutzer.
 *
 * GET  api.php?action=songs | users
 * POST api.php?action=...   (CSRF-Token im Header "X-CSRF-Token", Daten als JSON bzw. multipart beim Upload)
 *
 * Rechte werden bei jeder Anfrage frisch aus der Datenbank gelesen (current_user()).
 */

declare(strict_types=1);

require __DIR__ . '/src/bootstrap.php';

// JSON-Antworten dürfen niemals durch HTML-Fehler/Notices von PHP zerstört werden
ini_set('display_errors', '0');
ob_start();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

final class ApiError extends RuntimeException
{
    public function __construct(string $message, public readonly int $status = 422)
    {
        parent::__construct($message);
    }
}

function json_out(array $data, int $status = 200): never
{
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

// --- Eingabe-Helfer -----------------------------------------------------------------

function request_data(): array
{
    $type = (string) ($_SERVER['CONTENT_TYPE'] ?? '');
    if (str_contains($type, 'application/json')) {
        $data = json_decode((string) file_get_contents('php://input'), true);
        return is_array($data) ? $data : [];
    }
    return $_POST;
}

function input_int(array $data, string $key): int
{
    $value = filter_var($data[$key] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($value === false) {
        throw new ApiError('Ungültige Angabe: ' . $key);
    }
    return $value;
}

function input_str(array $data, string $key, string $label, int $maxLength, bool $required = false): ?string
{
    $value = $data[$key] ?? '';
    if (!is_string($value) && !is_numeric($value)) {
        throw new ApiError("Ungültige Angabe: $label");
    }
    $value = trim(preg_replace('/\s+/u', ' ', (string) $value) ?? '');
    if ($value === '') {
        if ($required) {
            throw new ApiError("$label darf nicht leer sein.");
        }
        return null;
    }
    if (mb_strlen($value) > $maxLength) {
        throw new ApiError("$label darf höchstens $maxLength Zeichen lang sein.");
    }
    return $value;
}

function input_bool(array $data, string $key): ?bool
{
    if (!array_key_exists($key, $data)) {
        return null;
    }
    return filter_var($data[$key], FILTER_VALIDATE_BOOLEAN);
}

function require_perm(array $user, string $perm): void
{
    if (($user[$perm] ?? false) !== true) {
        throw new ApiError('Dafür fehlt dir die Berechtigung.', 403);
    }
}

/** Tags normalisieren: trimmen, Duplikate (ohne Groß/Klein) entfernen, mit ", " verbinden. */
function normalize_tags(?string $raw): ?string
{
    $seen = [];
    $tags = [];
    foreach (explode(',', (string) $raw) as $tag) {
        $tag = trim($tag);
        $key = mb_strtolower($tag);
        if ($tag === '' || isset($seen[$key])) {
            continue;
        }
        $seen[$key] = true;
        $tags[] = $tag;
    }
    $result = implode(', ', $tags);
    if (mb_strlen($result) > 255) {
        throw new ApiError('Die Tags dürfen zusammen höchstens 255 Zeichen lang sein.');
    }
    return $result === '' ? null : $result;
}

function split_tags(?string $tags): array
{
    return array_values(array_filter(array_map('trim', explode(',', (string) $tags)), static fn($t) => $t !== ''));
}

// --- Datei-Helfer -------------------------------------------------------------------

function uuid_v4(): string
{
    $bytes = random_bytes(16);
    $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
    $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
}

/**
 * Zerlegt einen Client-Dateinamen sicher in [Basisname, Endung].
 * Entfernt Pfadanteile, Steuer- und in Dateisystemen/ZIPs problematische Zeichen.
 */
function split_safe_filename(string $name): array
{
    $name = mb_convert_encoding($name, 'UTF-8', 'UTF-8');
    if (class_exists(Normalizer::class)) {
        $name = Normalizer::normalize($name, Normalizer::FORM_C) ?: $name;
    }
    $name = basename(str_replace('\\', '/', $name));
    $name = preg_replace('/[\x00-\x1F\x7F<>:"\/\\\\|?*]+/u', '', $name) ?? '';

    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    $base = $ext === '' ? $name : mb_substr($name, 0, mb_strlen($name) - mb_strlen($ext) - 1);
    $base = trim(preg_replace('/\s+/u', ' ', $base) ?? '', " .\t");
    $base = mb_substr($base, 0, 150);

    if ($base === '' || preg_match('/^(con|prn|aux|nul|com\d|lpt\d)$/i', $base)) {
        $base = $base === '' ? 'Datei' : $base . '_';
    }
    return [$base, $ext];
}

/** Liefert einen pro Lied eindeutigen Dateinamen (Sopran.pdf → Sopran_2.pdf → Sopran_3.pdf …). */
function unique_filename(int $songId, string $base, string $ext): string
{
    $stmt = db()->prepare('SELECT original_filename FROM files WHERE song_id = ?');
    $stmt->execute([$songId]);
    $existing = [];
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $name) {
        $existing[mb_strtolower($name)] = true; // DB-Collation & ZIP-Entpacken unter Windows sind case-insensitiv
    }

    $candidate = "$base.$ext";
    for ($n = 2; isset($existing[mb_strtolower($candidate)]); $n++) {
        $candidate = "{$base}_{$n}.$ext";
    }
    return $candidate;
}

function detect_mime(string $path, string $ext): string
{
    if (function_exists('finfo_open')) {
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime = $finfo ? finfo_file($finfo, $path) : false;
        if (is_string($mime) && $mime !== '') {
            return $mime;
        }
    }
    return match ($ext) {
        'pdf' => 'application/pdf',
        'mp3' => 'audio/mpeg',
        'wav' => 'audio/wav',
        'm4a' => 'audio/mp4',
        'ogg' => 'audio/ogg',
        'mid', 'midi' => 'audio/midi',
        'xml', 'musicxml' => 'application/xml',
        default => 'application/octet-stream',
    };
}

function stored_path(string $storedFilename): string
{
    return FILES_DIR . DIRECTORY_SEPARATOR . basename($storedFilename);
}

function delete_stored_files(array $storedFilenames): void
{
    foreach ($storedFilenames as $stored) {
        $path = stored_path((string) $stored);
        if (is_file($path) && !@unlink($path)) {
            error_log('Datei konnte nicht gelöscht werden: ' . $path);
        }
    }
}

// --- Lieder -----------------------------------------------------------------------

function action_songs(array $user): never
{
    $songs = db()->query('SELECT id, title, artist, arranger, tags FROM songs ORDER BY title, id')->fetchAll();
    $files = db()->query(
        'SELECT id, song_id, display_name, original_filename, mime_type, file_size, created_at
           FROM files ORDER BY display_name, id'
    )->fetchAll();

    $bySong = [];
    foreach ($files as $file) {
        $bySong[(int) $file['song_id']][] = [
            'id'                => (int) $file['id'],
            'display_name'      => $file['display_name'],
            'original_filename' => $file['original_filename'],
            'ext'               => strtolower(pathinfo($file['original_filename'], PATHINFO_EXTENSION)),
            'mime_type'         => $file['mime_type'],
            'file_size'         => (int) $file['file_size'],
            'created_at'        => $file['created_at'],
        ];
    }

    $result = array_map(static fn(array $song): array => [
        'id'       => (int) $song['id'],
        'title'    => $song['title'],
        'artist'   => $song['artist'],
        'arranger' => $song['arranger'],
        'tags'     => $song['tags'],
        'tagList'  => split_tags($song['tags']),
        'files'    => $bySong[(int) $song['id']] ?? [],
    ], $songs);

    json_out(['ok' => true, 'songs' => $result]);
}

function song_fields(array $data): array
{
    return [
        input_str($data, 'title', 'Titel', 255, true),
        input_str($data, 'artist', 'Interpret/Komponist', 255),
        input_str($data, 'arranger', 'Arrangeur', 255),
        normalize_tags(input_str($data, 'tags', 'Tags', 1000)),
    ];
}

function action_song_create(array $user, array $data): never
{
    require_perm($user, 'can_add_songs');
    [$title, $artist, $arranger, $tags] = song_fields($data);
    db()->prepare('INSERT INTO songs (title, artist, arranger, tags, created_by) VALUES (?, ?, ?, ?, ?)')
        ->execute([$title, $artist, $arranger, $tags, $user['id']]);
    json_out(['ok' => true, 'id' => (int) db()->lastInsertId()], 201);
}

function action_song_update(array $user, array $data): never
{
    require_perm($user, 'can_add_songs');
    $id = input_int($data, 'id');
    [$title, $artist, $arranger, $tags] = song_fields($data);
    $stmt = db()->prepare('UPDATE songs SET title = ?, artist = ?, arranger = ?, tags = ? WHERE id = ?');
    $stmt->execute([$title, $artist, $arranger, $tags, $id]);
    ensure_song_exists($id);
    json_out(['ok' => true]);
}

function action_song_delete(array $user, array $data): never
{
    require_perm($user, 'can_add_songs');
    $id = input_int($data, 'id');
    ensure_song_exists($id);

    $pdo = db();
    $pdo->beginTransaction();
    $stmt = $pdo->prepare('SELECT stored_filename FROM files WHERE song_id = ?');
    $stmt->execute([$id]);
    $stored = $stmt->fetchAll(PDO::FETCH_COLUMN);
    $pdo->prepare('DELETE FROM songs WHERE id = ?')->execute([$id]); // files per ON DELETE CASCADE
    $pdo->commit();

    delete_stored_files($stored); // physische Dateien erst nach erfolgreichem Commit löschen
    json_out(['ok' => true]);
}

function ensure_song_exists(int $id): void
{
    $stmt = db()->prepare('SELECT 1 FROM songs WHERE id = ?');
    $stmt->execute([$id]);
    if (!$stmt->fetchColumn()) {
        throw new ApiError('Lied nicht gefunden.', 404);
    }
}

// --- Dateien ------------------------------------------------------------------------

function action_file_upload(array $user, array $data): never
{
    require_perm($user, 'can_manage_files');

    $contentLength = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
    if (empty($_FILES) && $contentLength > ini_bytes((string) ini_get('post_max_size'))) {
        throw new ApiError('Die Datei ist zu groß (max. ' . format_bytes(max_upload_bytes()) . ').', 413);
    }

    $songId = input_int($data, 'song_id');
    ensure_song_exists($songId);

    $upload = $_FILES['file'] ?? null;
    if (!is_array($upload) || is_array($upload['error'] ?? null)) {
        throw new ApiError('Keine Datei empfangen.');
    }
    switch ((int) $upload['error']) {
        case UPLOAD_ERR_OK:
            break;
        case UPLOAD_ERR_INI_SIZE:
        case UPLOAD_ERR_FORM_SIZE:
            throw new ApiError('Die Datei ist zu groß (max. ' . format_bytes(max_upload_bytes()) . ').', 413);
        case UPLOAD_ERR_PARTIAL:
            throw new ApiError('Die Datei wurde nur teilweise übertragen. Bitte erneut versuchen.');
        case UPLOAD_ERR_NO_FILE:
            throw new ApiError('Keine Datei ausgewählt.');
        default:
            throw new ApiError('Upload fehlgeschlagen (Serverfehler ' . (int) $upload['error'] . ').', 500);
    }
    if (!is_uploaded_file($upload['tmp_name'])) {
        throw new ApiError('Ungültiger Upload.');
    }

    [$base, $ext] = split_safe_filename((string) $upload['name']);
    if ($ext === '' || !in_array($ext, allowed_extensions(), true)) {
        throw new ApiError('Dateityp nicht erlaubt. Erlaubt sind: ' . implode(', ', allowed_extensions()));
    }
    $size = (int) $upload['size'];
    $maxBytes = (int) env('MAX_UPLOAD_MB', 50) * 1024 * 1024;
    if ($size <= 0) {
        throw new ApiError('Die Datei ist leer.');
    }
    if ($size > $maxBytes) {
        throw new ApiError('Die Datei ist zu groß (max. ' . env('MAX_UPLOAD_MB') . ' MB).', 413);
    }

    $displayName = input_str($data, 'display_name', 'Anzeigename', 255);
    $mime = detect_mime($upload['tmp_name'], $ext);
    $stored = uuid_v4() . '.' . $ext;
    $target = stored_path($stored);

    if (!is_dir(FILES_DIR) || !move_uploaded_file($upload['tmp_name'], $target)) {
        throw new ApiError('Die Datei konnte nicht gespeichert werden.', 500);
    }

    // Eindeutigen Namen vergeben; bei parallelen Uploads (UNIQUE-Konflikt) erneut versuchen
    try {
        for ($attempt = 1; ; $attempt++) {
            $filename = unique_filename($songId, $base, $ext);
            try {
                db()->prepare(
                    'INSERT INTO files (song_id, display_name, original_filename, stored_filename, mime_type, file_size, uploaded_by)
                     VALUES (?, ?, ?, ?, ?, ?, ?)'
                )->execute([
                    $songId,
                    $displayName ?? pathinfo($filename, PATHINFO_FILENAME),
                    $filename,
                    $stored,
                    mb_substr($mime, 0, 100),
                    $size,
                    $user['id'],
                ]);
                break;
            } catch (PDOException $e) {
                if (!is_duplicate_key($e) || $attempt >= 5) {
                    throw $e;
                }
            }
        }
    } catch (Throwable $e) {
        @unlink($target);
        throw $e;
    }

    json_out(['ok' => true, 'id' => (int) db()->lastInsertId(), 'original_filename' => $filename], 201);
}

function action_file_rename(array $user, array $data): never
{
    require_perm($user, 'can_manage_files');
    $id = input_int($data, 'id');
    $name = input_str($data, 'display_name', 'Anzeigename', 255, true);
    $exists = db()->prepare('SELECT 1 FROM files WHERE id = ?');
    $exists->execute([$id]);
    if (!$exists->fetchColumn()) {
        throw new ApiError('Datei nicht gefunden.', 404);
    }
    db()->prepare('UPDATE files SET display_name = ? WHERE id = ?')->execute([$name, $id]);
    json_out(['ok' => true]);
}

function action_file_delete(array $user, array $data): never
{
    require_perm($user, 'can_manage_files');
    $id = input_int($data, 'id');
    $stmt = db()->prepare('SELECT stored_filename FROM files WHERE id = ?');
    $stmt->execute([$id]);
    $stored = $stmt->fetchColumn();
    if ($stored === false) {
        throw new ApiError('Datei nicht gefunden.', 404);
    }
    db()->prepare('DELETE FROM files WHERE id = ?')->execute([$id]);
    delete_stored_files([$stored]);
    json_out(['ok' => true]);
}

// --- Benutzer -----------------------------------------------------------------------

function action_users(array $user): never
{
    require_perm($user, 'can_manage_users');
    $rows = db()->query(
        "SELECT u.id, u.email, u.name, u.is_active, u.can_manage_files, u.can_add_songs, u.can_manage_users,
                u.anonymized_at, u.created_at, (u.password_hash IS NOT NULL) AS has_password,
                (SELECT MAX(pr.expires_at) FROM password_resets pr
                  WHERE pr.user_id = u.id AND pr.type = 'invite' AND pr.used_at IS NULL AND pr.expires_at > NOW()
                ) AS invite_expires_at
           FROM users u
          ORDER BY (u.anonymized_at IS NOT NULL), u.is_active DESC, COALESCE(u.name, u.email), u.id"
    )->fetchAll();

    $users = array_map(static function (array $row): array {
        $out = [
            'id'                => (int) $row['id'],
            'email'             => $row['email'],
            'name'              => $row['name'],
            'is_active'         => (int) $row['is_active'] === 1,
            'anonymized'        => $row['anonymized_at'] !== null,
            'anonymized_at'     => $row['anonymized_at'],
            'has_password'      => (int) $row['has_password'] === 1,
            'invite_expires_at' => $row['invite_expires_at'],
            'created_at'        => $row['created_at'],
        ];
        foreach (PERMISSIONS as $perm) {
            $out[$perm] = (int) $row[$perm] === 1;
        }
        return $out;
    }, $rows);

    json_out(['ok' => true, 'users' => $users]);
}

function load_target_user(int $id): array
{
    $stmt = db()->prepare('SELECT id, email, name, is_active, password_hash, anonymized_at FROM users WHERE id = ?');
    $stmt->execute([$id]);
    $target = $stmt->fetch();
    if (!$target) {
        throw new ApiError('Benutzer nicht gefunden.', 404);
    }
    return $target;
}

function input_email(array $data): string
{
    $email = mb_strtolower((string) input_str($data, 'email', 'E-Mail-Adresse', 255, true));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        throw new ApiError('Bitte eine gültige E-Mail-Adresse angeben.');
    }
    return $email;
}

function action_user_create(array $user, array $data): never
{
    require_perm($user, 'can_manage_users');
    $email = input_email($data);
    $name = input_str($data, 'name', 'Name', 150);
    $perms = [];
    foreach (PERMISSIONS as $perm) {
        $perms[$perm] = input_bool($data, $perm) ? 1 : 0;
    }

    try {
        db()->prepare(
            'INSERT INTO users (email, name, password_hash, is_active, can_manage_files, can_add_songs, can_manage_users)
             VALUES (?, ?, NULL, 1, ?, ?, ?)'
        )->execute([$email, $name, $perms['can_manage_files'], $perms['can_add_songs'], $perms['can_manage_users']]);
    } catch (PDOException $e) {
        if (is_duplicate_key($e)) {
            throw new ApiError('Ein Benutzer mit dieser E-Mail-Adresse existiert bereits.', 409);
        }
        throw $e;
    }
    $id = (int) db()->lastInsertId();
    $sent = send_password_link(['id' => $id, 'email' => $email, 'name' => $name], 'invite');

    json_out(['ok' => true, 'id' => $id, 'mail_sent' => $sent], 201);
}

function action_user_update(array $user, array $data): never
{
    require_perm($user, 'can_manage_users');
    $id = input_int($data, 'id');
    $target = load_target_user($id);
    if ($target['anonymized_at'] !== null) {
        throw new ApiError('Anonymisierte Benutzer können nicht bearbeitet werden.');
    }
    $isSelf = $id === $user['id'];

    $sets = [];
    $params = [];

    if (array_key_exists('email', $data)) {
        $sets[] = 'email = ?';
        $params[] = input_email($data);
    }
    if (array_key_exists('name', $data)) {
        $sets[] = 'name = ?';
        $params[] = input_str($data, 'name', 'Name', 150);
    }
    foreach (PERMISSIONS as $perm) {
        $value = input_bool($data, $perm);
        if ($value === null) {
            continue;
        }
        if ($isSelf && $perm === 'can_manage_users' && !$value) {
            throw new ApiError('Du kannst dir das Recht zur Benutzerverwaltung nicht selbst entziehen.');
        }
        $sets[] = "$perm = ?";
        $params[] = $value ? 1 : 0;
    }

    $active = input_bool($data, 'is_active');
    $deactivating = false;
    if ($active !== null) {
        if ($isSelf && !$active) {
            throw new ApiError('Du kannst dich nicht selbst deaktivieren.');
        }
        $deactivating = !$active && (int) $target['is_active'] === 1;
        $sets[] = 'is_active = ?';
        $params[] = $active ? 1 : 0;
        if ($deactivating) {
            $sets[] = 'session_version = session_version + 1'; // laufende Sessions sofort beenden
        }
    }

    if ($sets === []) {
        throw new ApiError('Keine Änderungen übergeben.');
    }

    $params[] = $id;
    try {
        db()->prepare('UPDATE users SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute($params);
    } catch (PDOException $e) {
        if (is_duplicate_key($e)) {
            throw new ApiError('Ein Benutzer mit dieser E-Mail-Adresse existiert bereits.', 409);
        }
        throw $e;
    }
    if ($deactivating) {
        db()->prepare('UPDATE password_resets SET used_at = NOW() WHERE user_id = ? AND used_at IS NULL')->execute([$id]);
        revoke_all_remember_tokens($id);
    }
    json_out(['ok' => true]);
}

function action_user_send_link(array $user, array $data): never
{
    require_perm($user, 'can_manage_users');
    $target = load_target_user(input_int($data, 'id'));
    if ($target['anonymized_at'] !== null || (int) $target['is_active'] !== 1) {
        throw new ApiError('Links können nur an aktive Benutzer gesendet werden.');
    }
    // Ohne gesetztes Passwort: erneute Einladung (7 Tage), sonst Reset-Link (60 Min.)
    $type = $target['password_hash'] === null ? 'invite' : 'reset';
    if (!send_password_link($target, $type)) {
        throw new ApiError('Die E-Mail konnte nicht versendet werden. Bitte SMTP-Einstellungen prüfen.', 502);
    }
    json_out(['ok' => true, 'type' => $type]);
}

/**
 * Anonymisiert einen deaktivierten Benutzer: E-Mail, Name und Passwort werden geleert.
 * Der Datensatz bleibt erhalten, damit hochgeladene Dateien/Lieder weiter zugeordnet sind.
 */
function action_user_anonymize(array $user, array $data): never
{
    require_perm($user, 'can_manage_users');
    $id = input_int($data, 'id');
    if ($id === $user['id']) {
        throw new ApiError('Du kannst dich nicht selbst anonymisieren.');
    }
    $target = load_target_user($id);
    if ($target['anonymized_at'] !== null) {
        throw new ApiError('Der Benutzer ist bereits anonymisiert.');
    }
    if ((int) $target['is_active'] === 1) {
        throw new ApiError('Nur deaktivierte Benutzer können anonymisiert werden.');
    }

    $pdo = db();
    $pdo->beginTransaction();
    $pdo->prepare(
        'UPDATE users SET email = NULL, name = NULL, password_hash = NULL, is_active = 0,
                          can_manage_files = 0, can_add_songs = 0, can_manage_users = 0,
                          session_version = session_version + 1, anonymized_at = NOW()
          WHERE id = ?'
    )->execute([$id]);
    $pdo->prepare('DELETE FROM password_resets WHERE user_id = ?')->execute([$id]);
    revoke_all_remember_tokens($id);
    $pdo->commit();

    json_out(['ok' => true]);
}

// --- Routing ------------------------------------------------------------------------

try {
    $user = current_user();
    if ($user === null) {
        throw new ApiError('Nicht angemeldet. Bitte Seite neu laden.', 401);
    }

    $action = (string) ($_GET['action'] ?? '');
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

    $read = [
        'songs' => 'action_songs',
        'users' => 'action_users',
    ];
    $write = [
        'song_create'    => 'action_song_create',
        'song_update'    => 'action_song_update',
        'song_delete'    => 'action_song_delete',
        'file_upload'    => 'action_file_upload',
        'file_rename'    => 'action_file_rename',
        'file_delete'    => 'action_file_delete',
        'user_create'    => 'action_user_create',
        'user_update'    => 'action_user_update',
        'user_send_link' => 'action_user_send_link',
        'user_anonymize' => 'action_user_anonymize',
    ];

    if ($method === 'GET' && isset($read[$action])) {
        $read[$action]($user);
    }
    if ($method === 'POST' && isset($write[$action])) {
        if (!csrf_verify()) {
            throw new ApiError('Sicherheitstoken ungültig. Bitte Seite neu laden.', 403);
        }
        $write[$action]($user, request_data());
    }
    throw new ApiError('Unbekannte Aktion.', 404);
} catch (ApiError $e) {
    json_out(['ok' => false, 'error' => $e->getMessage()], $e->status);
} catch (Throwable $e) {
    if (db_in_transaction()) {
        db()->rollBack();
    }
    error_log((string) $e);
    json_out(['ok' => false, 'error' => APP_DEBUG ? $e->getMessage() : 'Interner Serverfehler.'], 500);
}

function db_in_transaction(): bool
{
    try {
        return db()->inTransaction();
    } catch (Throwable) {
        return false;
    }
}
