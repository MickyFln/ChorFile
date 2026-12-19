<?php
declare(strict_types=1);

namespace ChorFile\Core;

use ChorFile\Service\AuthService;
use ChorFile\Service\FileStorageService;
use ChorFile\Service\I18nService;
use ChorFile\Service\MailerService;
use ChorFile\Service\SettingsService;
use ChorFile\View\Layout;
use Dotenv\Dotenv;
use PDO;
use PDOException;
use Throwable;

/**
 * Zentraler Anwendungscontainer & Bootstrap.
 */
final class App
{
    public const CSP_HEADER = "default-src 'self'; script-src 'self' 'unsafe-eval'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; font-src 'self'; connect-src 'self'; object-src 'none'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'";

    public readonly string $rootDir;
    public readonly string $filesDir;
    public readonly string $brandingDir;
    public readonly string $langDir;
    public readonly string $templatesDir;
    public readonly bool $isCli;
    public readonly bool $debug;
    public readonly string $basePath;

    private ?PDO $pdo = null;
    private ?Request $request = null;
    private ?SettingsService $settings = null;
    private ?I18nService $i18n = null;
    private ?MailerService $mailer = null;
    private ?FileStorageService $storage = null;
    private ?AuthService $auth = null;
    private ?Layout $layout = null;

    public function __construct(string $rootDir)
    {
        $this->rootDir      = rtrim($rootDir, '/\\');
        $this->filesDir     = $this->rootDir . DIRECTORY_SEPARATOR . 'files';
        $this->brandingDir  = $this->rootDir . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'branding';
        $this->langDir      = $this->rootDir . DIRECTORY_SEPARATOR . 'lang';
        $this->templatesDir = $this->rootDir . DIRECTORY_SEPARATOR . 'templates';
        $this->isCli        = PHP_SAPI === 'cli';

        try {
            $dotenv = Dotenv::createImmutable($this->rootDir);
            $dotenv->load();
            $dotenv->required(['APP_URL', 'DB_HOST', 'DB_NAME', 'DB_USER', 'SMTP_HOST', 'SMTP_FROM_EMAIL'])->notEmpty();
            $dotenv->required(['MAX_UPLOAD_MB', 'SMTP_PORT'])->isInteger();
        } catch (Throwable $e) {
            http_response_code(500);
            error_log('Konfigurationsfehler: ' . $e->getMessage());
            exit($this->isCli ? 'Konfigurationsfehler: ' . $e->getMessage() . PHP_EOL
                : 'Konfigurationsfehler. Bitte .env prüfen (siehe .env.example).');
        }

        $this->debug = $this->envBool('APP_DEBUG');
        error_reporting(E_ALL);
        ini_set('display_errors', ($this->debug || $this->isCli) ? '1' : '0');
        ini_set('log_errors', '1');

        // BasePath für Unterordner-Installationen automatisch aus SCRIPT_NAME bestimmen
        $scriptDir = str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/index.php')));
        $this->basePath = ($this->isCli || $scriptDir === '/' || $scriptDir === '.') ? '' : rtrim($scriptDir, '/');

        if (!is_dir($this->filesDir)) {
            @mkdir($this->filesDir, 0750, true);
        }

        if (!$this->isCli) {
            $this->bootWeb();
        }
    }

    private function bootWeb(): void
    {
        $req = $this->request();
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        session_name('CHORSID');
        session_set_cookie_params([
            'lifetime' => 0,
            'path'     => $this->cookiePath(),
            'secure'   => $req->isHttps(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_start();

        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: DENY');
        header('Referrer-Policy: same-origin');
        header('Content-Security-Policy: ' . self::CSP_HEADER);

        set_exception_handler(function (Throwable $e): void {
            error_log((string) $e);
            if ($this->request()->isApi()) {
                Response::json([
                    'ok'    => false,
                    'error' => $this->debug ? $e->getMessage() : $this->i18n()->t('common.internal_error'),
                ], 500);
            }
            if (!headers_sent()) {
                http_response_code(500);
            }
            echo $this->debug
                ? '<pre>' . htmlspecialchars((string) $e, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</pre>'
                : htmlspecialchars($this->i18n()->t('common.internal_error'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        });
    }

    // --- Konfiguration & Helfer ----------------------------------------------

    public function env(string $key, mixed $default = null): mixed
    {
        $value = $_ENV[$key] ?? $_SERVER[$key] ?? null;
        return ($value === null || $value === '') ? $default : $value;
    }

    public function envBool(string $key, bool $default = false): bool
    {
        $value = $this->env($key);
        return $value === null ? $default : filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    /** Relative App-URL inkl. optionalem Unterordner-BasePath (z. B. "/users"). */
    public function path(string $route = ''): string
    {
        $clean = '/' . ltrim($route, '/');
        return $this->basePath . ($clean === '/' ? '/' : $clean);
    }

    /** Absolute URL anhand von APP_URL (z. B. für E-Mail-Links). */
    public function url(string $route = ''): string
    {
        return rtrim((string) $this->env('APP_URL'), '/') . '/' . ltrim($route, '/');
    }

    public function cookiePath(): string
    {
        return $this->basePath === '' ? '/' : $this->basePath . '/';
    }

    /** @return string[] */
    public function allowedExtensions(): array
    {
        $list = array_map(
            static fn(string $ext): string => strtolower(trim($ext, " .\t")),
            explode(',', (string) $this->env('ALLOWED_EXTENSIONS', 'pdf'))
        );
        return array_values(array_unique(array_filter($list, static fn(string $ext): bool => $ext !== '')));
    }

    public static function iniBytes(string $value): int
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

    public function maxUploadBytes(): int
    {
        return min(
            (int) $this->env('MAX_UPLOAD_MB', 50) * 1024 * 1024,
            self::iniBytes((string) ini_get('upload_max_filesize')),
            self::iniBytes((string) ini_get('post_max_size'))
        );
    }

    public static function formatBytes(int $bytes): string
    {
        if ($bytes >= 1024 ** 2) {
            return number_format($bytes / 1024 ** 2, 1, ',', '.') . ' MB';
        }
        return number_format(max(1, $bytes / 1024), 0, ',', '.') . ' KB';
    }

    public static function isDuplicateKey(PDOException $e): bool
    {
        return (int) ($e->errorInfo[1] ?? 0) === 1062;
    }

    public function csrfToken(): string
    {
        if (empty($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['csrf_token'];
    }

    public function verifyCsrf(?Request $request = null): bool
    {
        $sent = ($request ?? $this->request())->csrfTokenSent();
        return $sent !== '' && !empty($_SESSION['csrf_token']) && hash_equals($_SESSION['csrf_token'], $sent);
    }

    // --- Services (Lazy Singletons) ------------------------------------------

    public function request(): Request
    {
        return $this->request ??= Request::fromGlobals($this->basePath);
    }

    public function db(): PDO
    {
        if ($this->pdo instanceof PDO) {
            return $this->pdo;
        }
        $dsn = sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', $this->env('DB_HOST'), $this->env('DB_NAME'));
        $this->pdo = new PDO($dsn, (string) $this->env('DB_USER'), (string) $this->env('DB_PASS', ''), [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
            PDO::ATTR_STRINGIFY_FETCHES  => false,
        ]);
        return $this->pdo;
    }

    public function settings(): SettingsService
    {
        return $this->settings ??= new SettingsService($this->db());
    }

    public function i18n(): I18nService
    {
        return $this->i18n ??= new I18nService($this);
    }

    public function mailer(): MailerService
    {
        return $this->mailer ??= new MailerService($this, $this->settings(), $this->i18n());
    }

    public function storage(): FileStorageService
    {
        return $this->storage ??= new FileStorageService($this, $this->i18n());
    }

    public function auth(): AuthService
    {
        return $this->auth ??= new AuthService($this, $this->db(), $this->mailer(), $this->i18n());
    }

    public function layout(): Layout
    {
        return $this->layout ??= new Layout($this, $this->settings(), $this->i18n());
    }
}
