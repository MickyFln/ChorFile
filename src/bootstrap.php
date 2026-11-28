<?php
/**
 * Zentrale Initialisierung: lädt .env, Hilfsfunktionen, Session & CSRF-Schutz.
 * Wird von allen Einstiegspunkten (Seiten, API, Download, CLI) als Erstes eingebunden.
 */

declare(strict_types=1);

define('APP_ROOT', dirname(__DIR__));
define('FILES_DIR', APP_ROOT . DIRECTORY_SEPARATOR . 'files');
define('IS_CLI', PHP_SAPI === 'cli');

if (!is_file(APP_ROOT . '/vendor/autoload.php')) {
    http_response_code(500);
    exit('Abhängigkeiten fehlen. Bitte "composer install" im Projektverzeichnis ausführen.');
}
require APP_ROOT . '/vendor/autoload.php';

// --- Konfiguration ---------------------------------------------------------
try {
    $dotenv = Dotenv\Dotenv::createImmutable(APP_ROOT);
    $dotenv->load();
    $dotenv->required(['APP_URL', 'DB_HOST', 'DB_NAME', 'DB_USER', 'SMTP_HOST', 'SMTP_FROM_EMAIL'])->notEmpty();
    $dotenv->required(['MAX_UPLOAD_MB', 'SMTP_PORT'])->isInteger();
} catch (Throwable $e) {
    http_response_code(500);
    error_log('Konfigurationsfehler: ' . $e->getMessage());
    exit(IS_CLI ? 'Konfigurationsfehler: ' . $e->getMessage() . PHP_EOL
        : 'Konfigurationsfehler. Bitte .env prüfen (siehe .env.example).');
}

/** Liest einen Konfigurationswert aus der .env. */
function env(string $key, mixed $default = null): mixed
{
    $value = $_ENV[$key] ?? $_SERVER[$key] ?? null;
    return ($value === null || $value === '') ? $default : $value;
}

function env_bool(string $key, bool $default = false): bool
{
    $value = env($key);
    return $value === null ? $default : filter_var($value, FILTER_VALIDATE_BOOLEAN);
}

define('APP_DEBUG', env_bool('APP_DEBUG'));
define('APP_NAME', (string) env('APP_NAME', 'Chor-Archiv'));

error_reporting(E_ALL);
ini_set('display_errors', (APP_DEBUG || IS_CLI) ? '1' : '0');
ini_set('log_errors', '1');

require __DIR__ . '/db.php';
require __DIR__ . '/auth.php';
require __DIR__ . '/mailer.php';

// --- Allgemeine Helfer -------------------------------------------------------

/** HTML-Escaping für Ausgaben in Templates. */
function e(?string $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function app_url(string $path = ''): string
{
    return rtrim((string) env('APP_URL'), '/') . '/' . ltrim($path, '/');
}

/** @return string[] Erlaubte Dateiendungen (klein, ohne Punkt). */
function allowed_extensions(): array
{
    $list = array_map(
        static fn(string $ext): string => strtolower(trim($ext, " .\t")),
        explode(',', (string) env('ALLOWED_EXTENSIONS', 'pdf'))
    );
    return array_values(array_unique(array_filter($list, static fn(string $ext): bool => $ext !== '')));
}

/** Wandelt php.ini-Kurzschreibweisen (z. B. "50M") in Bytes um. */
function ini_bytes(string $value): int
{
    $value = trim($value);
    if ($value === '' || $value === '-1') {
        return PHP_INT_MAX;
    }
    $number = (int) $value;
    return match (strtolower(substr($value, -1))) {
        'g' => $number * 1024 ** 3,
        'm' => $number * 1024 ** 2,
        'k' => $number * 1024,
        default => $number,
    };
}

/** Effektive maximale Uploadgröße: Minimum aus MAX_UPLOAD_MB und den PHP-Limits. */
function max_upload_bytes(): int
{
    return min(
        (int) env('MAX_UPLOAD_MB', 50) * 1024 * 1024,
        ini_bytes((string) ini_get('upload_max_filesize')),
        ini_bytes((string) ini_get('post_max_size'))
    );
}

function format_bytes(int $bytes): string
{
    if ($bytes >= 1024 ** 2) {
        return number_format($bytes / 1024 ** 2, 1, ',', '.') . ' MB';
    }
    return number_format(max(1, $bytes / 1024), 0, ',', '.') . ' KB';
}

function redirect(string $url): never
{
    header('Location: ' . $url);
    exit;
}

function client_ip(): string
{
    // Bewusst nur REMOTE_ADDR: X-Forwarded-For ist vom Client fälschbar.
    return (string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
}

function is_https(): bool
{
    return (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
        || (int) ($_SERVER['SERVER_PORT'] ?? 0) === 443
        || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
}

// --- CSRF ----------------------------------------------------------------------

function csrf_token(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="_csrf" value="' . e(csrf_token()) . '">';
}

/** Prüft das Token aus dem Formularfeld "_csrf" oder dem Header "X-CSRF-Token". */
function csrf_verify(): bool
{
    $sent = $_POST['_csrf'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    return is_string($sent) && !empty($_SESSION['csrf_token'])
        && hash_equals($_SESSION['csrf_token'], $sent);
}

// --- Web-Kontext: Session & Header ------------------------------------------------
if (!IS_CLI) {
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    session_name('CHORSID');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'secure'   => is_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();

    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: same-origin');

    set_exception_handler(static function (Throwable $e): void {
        error_log((string) $e);
        if (!headers_sent()) {
            http_response_code(500);
        }
        echo APP_DEBUG ? '<pre>' . e((string) $e) . '</pre>'
            : 'Es ist ein interner Fehler aufgetreten. Bitte später erneut versuchen.';
    });
}

if (!is_dir(FILES_DIR)) {
    @mkdir(FILES_DIR, 0750, true);
}
