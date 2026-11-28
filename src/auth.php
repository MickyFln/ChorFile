<?php
/**
 * Authentifizierung, Rechteprüfung, Rate-Limiting und Passwort-/Einladungs-Tokens.
 */

declare(strict_types=1);

const RESET_TOKEN_MINUTES  = 60;           // Passwort vergessen
const INVITE_TOKEN_MINUTES = 7 * 24 * 60;  // Einladung neuer Benutzer: 7 Tage
const REMEMBER_DAYS        = 30;           // „Angemeldet bleiben“: 30 Tage Inaktivität
const REMEMBER_TOUCH_SECS  = 3600;         // Ablaufzeit max. 1x pro Stunde verlängern
const REMEMBER_COOKIE      = 'CHORREM';
const PASSWORD_MIN_LENGTH  = 8;
const PASSWORD_MAX_LENGTH  = 200;
const PERMISSIONS = ['can_manage_files', 'can_add_songs', 'can_manage_users'];

const LOGIN_MAX_PER_ACCOUNT = 5;   // pro IP + E-Mail
const LOGIN_MAX_PER_IP      = 30;  // pro IP insgesamt
const RESET_MAX_PER_IP      = 5;
const RATE_WINDOW_MINUTES   = 15;

// --- Aktueller Benutzer ------------------------------------------------------------

/**
 * Liefert den eingeloggten Benutzer – bei jedem Request frisch aus der Datenbank.
 *
 * Genereller User-Check zu Beginn jedes Seitenaufrufs: Ist der Benutzer inzwischen
 * deaktiviert, anonymisiert oder wurde seine Session-Version erhöht (z. B. durch
 * Passwortänderung), wird die Session sofort beendet. Rechte stammen damit immer
 * aus der DB, nie aus der Session.
 */
function current_user(bool $reload = false): ?array
{
    static $loaded = false;
    static $user = null;

    if ($loaded && !$reload) {
        return $user;
    }
    $loaded = true;
    $user = null;

    if (IS_CLI) {
        return null;
    }

    if (empty($_SESSION['user_id'])) {
        if (!restore_session_from_remember_cookie()) {
            return null;
        }
    }

    $stmt = db()->prepare(
        'SELECT id, email, name, is_active, can_manage_files, can_add_songs, can_manage_users,
                session_version, anonymized_at
           FROM users WHERE id = ?'
    );
    $stmt->execute([(int) $_SESSION['user_id']]);
    $row = $stmt->fetch();

    if (
        !$row
        || (int) $row['is_active'] !== 1
        || $row['anonymized_at'] !== null
        || (int) $row['session_version'] !== (int) ($_SESSION['session_version'] ?? 0)
    ) {
        clear_remember_cookie();
        end_session();
        return null;
    }

    // Bei aktiver Session ggf. 30-Tage-Inaktivitätsfrist gleitend verlängern
    touch_remember_token();

    $row['id'] = (int) $row['id'];
    foreach (PERMISSIONS as $perm) {
        $row[$perm] = (int) $row[$perm] === 1;
    }
    $user = $row;
    return $user;
}

function can(string $permission): bool
{
    $user = current_user();
    return $user !== null && in_array($permission, PERMISSIONS, true) && $user[$permission] === true;
}

/** Für Seiten: ohne Login zurück zur Startseite (Login-Formular). */
function require_login(): array
{
    $user = current_user();
    if ($user === null) {
        redirect('index.php');
    }
    return $user;
}

/** Leert die Session und vergibt eine neue ID (Session bleibt für CSRF nutzbar). */
function end_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        $_SESSION = [];
        session_regenerate_id(true);
    }
}

function logout_user(): void
{
    revoke_current_remember_token();
    end_session();
}

// --- Login -------------------------------------------------------------------------

/**
 * Versucht den Login. Gibt null bei Erfolg zurück, sonst eine Fehlermeldung.
 */
function attempt_login(string $email, string $password, bool $remember = false): ?string
{
    $email = mb_strtolower(trim($email));
    $ipKey = hash('sha256', client_ip());
    $accountKey = hash('sha256', client_ip() . '|' . $email);

    if (
        too_many_attempts('login', $accountKey, LOGIN_MAX_PER_ACCOUNT)
        || too_many_attempts('login_ip', $ipKey, LOGIN_MAX_PER_IP)
    ) {
        return 'Zu viele fehlgeschlagene Anmeldeversuche. Bitte warte ' . RATE_WINDOW_MINUTES . ' Minuten.';
    }

    $stmt = db()->prepare(
        'SELECT id, password_hash, is_active, session_version
           FROM users WHERE email = ? AND anonymized_at IS NULL'
    );
    $stmt->execute([$email]);
    $user = $stmt->fetch();

    // Bei unbekannter E-Mail trotzdem einen Hash prüfen (gleiche Laufzeit, keine Enumeration).
    $hash = ($user && $user['password_hash']) ? $user['password_hash']
        : '$2y$12$nPxYl/KJQ0Vis92ZFXLph..bVDu2BCumR1Fz5q6AJYY353umlwn4e';
    $valid = password_verify($password, $hash) && $user && $user['password_hash'];

    if (!$valid) {
        record_attempt('login', $accountKey);
        record_attempt('login_ip', $ipKey);
        return 'E-Mail-Adresse oder Passwort ist falsch.';
    }
    if ((int) $user['is_active'] !== 1) {
        return 'Dein Konto ist deaktiviert. Bitte wende dich an die Chorleitung.';
    }

    clear_attempts('login', $accountKey);

    if (password_needs_rehash($user['password_hash'], PASSWORD_DEFAULT)) {
        db()->prepare('UPDATE users SET password_hash = ? WHERE id = ?')
            ->execute([password_hash($password, PASSWORD_DEFAULT), $user['id']]);
    }

    // Eventuelles altes Remember-Cookie dieses Browsers bereinigen
    revoke_current_remember_token();

    session_regenerate_id(true);
    $_SESSION = [
        'user_id'         => (int) $user['id'],
        'session_version' => (int) $user['session_version'],
        'csrf_token'      => bin2hex(random_bytes(32)),
    ];

    if ($remember) {
        issue_remember_token((int) $user['id']);
    }

    current_user(true);
    return null;
}

// --- Angemeldet bleiben (30 Tage Inaktivität, pro Gerät) ---------------------------

function set_remember_cookie(string $value): void
{
    if (IS_CLI || headers_sent()) {
        return;
    }
    setcookie(REMEMBER_COOKIE, $value, [
        'expires'  => time() + REMEMBER_DAYS * 86400,
        'path'     => '/',
        'secure'   => is_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    $_COOKIE[REMEMBER_COOKIE] = $value;
}

function clear_remember_cookie(): void
{
    unset($_COOKIE[REMEMBER_COOKIE]);
    if (IS_CLI || headers_sent()) {
        return;
    }
    setcookie(REMEMBER_COOKIE, '', [
        'expires'  => time() - 3600,
        'path'     => '/',
        'secure'   => is_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

/** @return array{0:string,1:string}|null [selector, validator] */
function parse_remember_cookie(): ?array
{
    $raw = $_COOKIE[REMEMBER_COOKIE] ?? '';
    if (!is_string($raw) || !str_contains($raw, ':')) {
        return null;
    }
    [$selector, $validator] = explode(':', $raw, 2);
    if (
        strlen($selector) !== 24 || !ctype_xdigit($selector)
        || strlen($validator) !== 64 || !ctype_xdigit($validator)
    ) {
        return null;
    }
    return [strtolower($selector), strtolower($validator)];
}

function issue_remember_token(int $userId): void
{
    $selector  = bin2hex(random_bytes(12));
    $validator = bin2hex(random_bytes(32));

    db()->prepare(
        'INSERT INTO remember_tokens (user_id, selector, validator_hash, expires_at)
         VALUES (?, ?, ?, TIMESTAMPADD(DAY, ?, NOW()))'
    )->execute([$userId, $selector, hash('sha256', $validator), REMEMBER_DAYS]);

    set_remember_cookie($selector . ':' . $validator);
    $_SESSION['remember_selector']   = $selector;
    $_SESSION['remember_touched_at'] = time();

    if (random_int(1, 50) === 1) {
        db()->exec('DELETE FROM remember_tokens WHERE expires_at < NOW()');
    }
}

/** Stellt die Session anhand des Remember-Cookies wieder her (inkl. Token-Rotation). */
function restore_session_from_remember_cookie(): bool
{
    $parsed = parse_remember_cookie();
    if ($parsed === null) {
        if (isset($_COOKIE[REMEMBER_COOKIE])) {
            clear_remember_cookie();
        }
        return false;
    }
    [$selector, $validator] = $parsed;

    $stmt = db()->prepare(
        'SELECT rt.id, rt.user_id, rt.validator_hash, u.is_active, u.session_version, u.anonymized_at
           FROM remember_tokens rt
           JOIN users u ON u.id = rt.user_id
          WHERE rt.selector = ? AND rt.expires_at > NOW()
          LIMIT 1'
    );
    $stmt->execute([$selector]);
    $row = $stmt->fetch();

    if (
        !$row
        || (int) $row['is_active'] !== 1
        || $row['anonymized_at'] !== null
        || !hash_equals($row['validator_hash'], hash('sha256', $validator))
    ) {
        // Bei vorhandenem, aber ungültigem/abgelaufenem Token sauber entfernen
        db()->prepare('DELETE FROM remember_tokens WHERE selector = ?')->execute([$selector]);
        clear_remember_cookie();
        return false;
    }

    // Validator rotieren und 30-Tage-Inaktivitätsfrist neu starten
    $newValidator = bin2hex(random_bytes(32));
    db()->prepare(
        'UPDATE remember_tokens
            SET validator_hash = ?, expires_at = TIMESTAMPADD(DAY, ?, NOW()), last_used_at = NOW()
          WHERE id = ?'
    )->execute([hash('sha256', $newValidator), REMEMBER_DAYS, $row['id']]);

    set_remember_cookie($selector . ':' . $newValidator);
    session_regenerate_id(true);
    $_SESSION = [
        'user_id'             => (int) $row['user_id'],
        'session_version'     => (int) $row['session_version'],
        'csrf_token'          => bin2hex(random_bytes(32)),
        'remember_selector'   => $selector,
        'remember_touched_at' => time(),
    ];
    return true;
}

/** Verlängert die 30-Tage-Inaktivitätsfrist gleitend bei Aktivität (max. 1x/Stunde). */
function touch_remember_token(): void
{
    $selector = $_SESSION['remember_selector'] ?? null;
    if (!is_string($selector) || $selector === '') {
        return;
    }
    $now = time();
    if ($now - (int) ($_SESSION['remember_touched_at'] ?? 0) < REMEMBER_TOUCH_SECS) {
        return;
    }

    db()->prepare(
        'UPDATE remember_tokens
            SET expires_at = TIMESTAMPADD(DAY, ?, NOW()), last_used_at = NOW()
          WHERE selector = ? AND expires_at > NOW()'
    )->execute([REMEMBER_DAYS, $selector]);
    $_SESSION['remember_touched_at'] = $now;

    $raw = $_COOKIE[REMEMBER_COOKIE] ?? '';
    if (is_string($raw) && str_starts_with($raw, $selector . ':')) {
        set_remember_cookie($raw);
    }
}

/** Widerruft nur das Remember-Token des aktuellen Geräts. */
function revoke_current_remember_token(): void
{
    $parsed = parse_remember_cookie();
    $selector = $parsed[0] ?? (is_string($_SESSION['remember_selector'] ?? null) ? $_SESSION['remember_selector'] : null);
    if ($selector !== null && $selector !== '') {
        db()->prepare('DELETE FROM remember_tokens WHERE selector = ?')->execute([$selector]);
    }
    clear_remember_cookie();
}

/** Widerruft alle Remember-Tokens eines Benutzers (Passwortänderung, Deaktivierung, Anonymisierung). */
function revoke_all_remember_tokens(int $userId): void
{
    db()->prepare('DELETE FROM remember_tokens WHERE user_id = ?')->execute([$userId]);
}

// --- Rate-Limiting -----------------------------------------------------------------

function too_many_attempts(string $action, string $keyHash, int $max): bool
{
    $stmt = db()->prepare(
        'SELECT COUNT(*) FROM login_attempts
          WHERE action = ? AND key_hash = ? AND attempted_at > TIMESTAMPADD(MINUTE, ?, NOW())'
    );
    $stmt->execute([$action, $keyHash, -RATE_WINDOW_MINUTES]);
    return (int) $stmt->fetchColumn() >= $max;
}

function record_attempt(string $action, string $keyHash): void
{
    db()->prepare('INSERT INTO login_attempts (action, key_hash) VALUES (?, ?)')
        ->execute([$action, $keyHash]);

    // Gelegentliches Aufräumen alter Einträge
    if (random_int(1, 50) === 1) {
        db()->exec('DELETE FROM login_attempts WHERE attempted_at < NOW() - INTERVAL 1 DAY');
    }
}

function clear_attempts(string $action, string $keyHash): void
{
    db()->prepare('DELETE FROM login_attempts WHERE action = ? AND key_hash = ?')
        ->execute([$action, $keyHash]);
}

// --- Passwörter & Tokens ------------------------------------------------------------

function validate_new_password(string $password, string $confirm): ?string
{
    $length = mb_strlen($password);
    if ($length < PASSWORD_MIN_LENGTH) {
        return 'Das Passwort muss mindestens ' . PASSWORD_MIN_LENGTH . ' Zeichen lang sein.';
    }
    if ($length > PASSWORD_MAX_LENGTH) {
        return 'Das Passwort darf höchstens ' . PASSWORD_MAX_LENGTH . ' Zeichen lang sein.';
    }
    if ($password !== $confirm) {
        return 'Die Passwörter stimmen nicht überein.';
    }
    return null;
}

/**
 * Erzeugt ein Token (Klartext wird nur per Mail verschickt, in der DB liegt der SHA-256-Hash).
 * Ältere, noch offene Tokens des Benutzers werden dabei entwertet.
 */
function create_password_token(int $userId, string $type): string
{
    $type = $type === 'invite' ? 'invite' : 'reset';
    $minutes = $type === 'invite' ? INVITE_TOKEN_MINUTES : RESET_TOKEN_MINUTES;
    $token = bin2hex(random_bytes(32));

    $pdo = db();
    $pdo->prepare('UPDATE password_resets SET used_at = NOW() WHERE user_id = ? AND used_at IS NULL')
        ->execute([$userId]);
    $pdo->prepare(
        'INSERT INTO password_resets (user_id, type, token_hash, expires_at)
         VALUES (?, ?, ?, TIMESTAMPADD(MINUTE, ?, NOW()))'
    )->execute([$userId, $type, hash('sha256', $token), $minutes]);

    return $token;
}

/** Liefert Token-/Benutzerdaten zu einem gültigen, unbenutzten Token – sonst null. */
function find_valid_token(string $token): ?array
{
    if (strlen($token) !== 64 || !ctype_xdigit($token)) {
        return null;
    }
    $stmt = db()->prepare(
        'SELECT pr.id AS token_id, pr.type, u.id AS user_id, u.email, u.name
           FROM password_resets pr
           JOIN users u ON u.id = pr.user_id
          WHERE pr.token_hash = ? AND pr.used_at IS NULL AND pr.expires_at > NOW()
            AND u.is_active = 1 AND u.anonymized_at IS NULL
          LIMIT 1'
    );
    $stmt->execute([hash('sha256', strtolower($token))]);
    return $stmt->fetch() ?: null;
}

/** Setzt das Passwort per Token (einmalig verwendbar). Gibt null bei Erfolg zurück. */
function reset_password_with_token(string $token, string $password): ?string
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $data = find_valid_token($token);
        if ($data === null) {
            $pdo->rollBack();
            return 'Der Link ist ungültig oder abgelaufen.';
        }
        // Token sperren (verhindert parallele Doppelverwendung)
        $lock = $pdo->prepare('SELECT id FROM password_resets WHERE id = ? AND used_at IS NULL FOR UPDATE');
        $lock->execute([$data['token_id']]);
        if (!$lock->fetch()) {
            $pdo->rollBack();
            return 'Der Link wurde bereits verwendet.';
        }

        // session_version erhöhen => alle bestehenden Sessions werden abgemeldet
        $pdo->prepare('UPDATE users SET password_hash = ?, session_version = session_version + 1 WHERE id = ?')
            ->execute([password_hash($password, PASSWORD_DEFAULT), $data['user_id']]);
        $pdo->prepare('UPDATE password_resets SET used_at = NOW() WHERE user_id = ? AND used_at IS NULL')
            ->execute([$data['user_id']]);
        revoke_all_remember_tokens((int) $data['user_id']);
        $pdo->commit();
        return null;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Erzeugt ein Token und verschickt die passende Mail (Einladung oder Reset).
 * @param array{id:int|string,email:string,name:?string} $user
 */
function send_password_link(array $user, string $type): bool
{
    $token = create_password_token((int) $user['id'], $type);
    $url = app_url('reset.php?token=' . $token);
    return send_password_link_mail($user['email'], $user['name'] ?? null, $url, $type);
}

/**
 * "Passwort vergessen": verschickt nur bei existierendem, aktivem Konto eine Mail.
 * Der Aufrufer zeigt immer dieselbe neutrale Meldung an.
 */
function request_password_reset(string $email): void
{
    $stmt = db()->prepare(
        'SELECT id, email, name FROM users WHERE email = ? AND is_active = 1 AND anonymized_at IS NULL'
    );
    $stmt->execute([mb_strtolower(trim($email))]);
    $user = $stmt->fetch();
    if ($user) {
        send_password_link($user, 'reset');
    }
}
