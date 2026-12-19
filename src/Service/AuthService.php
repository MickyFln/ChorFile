<?php
declare(strict_types=1);

namespace ChorFile\Service;

use ChorFile\Core\ApiException;
use ChorFile\Core\App;
use ChorFile\Core\Response;
use PDO;
use Throwable;

/**
 * Authentifizierung, DB-Rechteprüfung pro Request, Rate-Limiting, Remember-Me (30 Tage) & Reset-/Einladungs-Tokens.
 */
final class AuthService
{
    public const RESET_TOKEN_MINUTES  = 60;           // Passwort vergessen
    public const INVITE_TOKEN_MINUTES = 7 * 24 * 60;  // Einladung: 7 Tage
    public const REMEMBER_DAYS        = 30;           // Angemeldet bleiben: 30 Tage Inaktivität
    public const REMEMBER_TOUCH_SECS  = 3600;         // Max. 1x pro Stunde in DB verlängern
    public const REMEMBER_COOKIE      = 'CHORREM';
    public const PASSWORD_MIN_LENGTH  = 8;
    public const PASSWORD_MAX_LENGTH  = 200;

    public const PERMISSIONS = [
        'can_manage_files',
        'can_add_songs',
        'can_manage_users',
        'can_manage_settings',
    ];

    public const LOGIN_MAX_PER_ACCOUNT = 5;
    public const LOGIN_MAX_PER_EMAIL   = 20;
    public const LOGIN_MAX_PER_IP      = 30;
    public const RESET_MAX_PER_IP      = 5;
    public const RATE_WINDOW_MINUTES   = 15;

    private bool $loaded = false;
    private ?array $user = null;

    public function __construct(
        private readonly App $app,
        private readonly PDO $pdo,
        private readonly MailerService $mailer,
        private readonly I18nService $i18n,
    ) {}

    /**
     * Liefert den eingeloggten Benutzer – bei jedem Request frisch aus der DB.
     * Aktiviert automatisch die gespeicherte Sprache des Benutzers.
     */
    public function currentUser(bool $reload = false): ?array
    {
        if ($this->loaded && !$reload) {
            return $this->user;
        }
        $this->loaded = true;
        $this->user = null;

        if ($this->app->isCli) {
            return null;
        }

        if (empty($_SESSION['user_id'])) {
            if (!$this->restoreSessionFromRememberCookie()) {
                return null;
            }
        }

        $stmt = $this->pdo->prepare(
            'SELECT id, email, name, language, is_active,
                    can_manage_files, can_add_songs, can_manage_users, can_manage_settings,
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
            $this->clearRememberCookie();
            $this->endSession();
            return null;
        }

        $this->touchRememberToken();

        $row['id'] = (int) $row['id'];
        foreach (self::PERMISSIONS as $perm) {
            $row[$perm] = (int) $row[$perm] === 1;
        }
        $this->user = $row;
        $this->i18n->applyUserLanguage($row['language'] ?? null);
        return $this->user;
    }

    public function requireLogin(): array
    {
        $user = $this->currentUser();
        if ($user === null) {
            Response::redirect($this->app->path('/'));
        }
        return $user;
    }

    public function requireApiUser(): array
    {
        $user = $this->currentUser();
        if ($user === null) {
            throw new ApiException($this->i18n->t('auth.not_logged_in'), 401);
        }
        return $user;
    }

    public function requirePermission(array $user, string $permission): void
    {
        if (($user[$permission] ?? false) !== true) {
            throw new ApiException($this->i18n->t('auth.forbidden'), 403);
        }
    }

    public function endSession(): void
    {
        $this->loaded = true;
        $this->user = null;
        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION = [];
            session_regenerate_id(true);
        }
    }

    public function logout(): void
    {
        $this->revokeCurrentRememberToken();
        $this->endSession();
    }

    // --- Login ---------------------------------------------------------------

    public function attemptLogin(string $email, string $password, bool $remember = false): ?string
    {
        $email = mb_strtolower(trim($email));
        $ip = $this->app->request()->ip();
        $ipKey = hash('sha256', $ip);
        $accountKey = hash('sha256', $ip . '|' . $email);
        $emailKey = hash('sha256', $email);

        if (
            $this->tooManyAttempts('login', $accountKey, self::LOGIN_MAX_PER_ACCOUNT)
            || $this->tooManyAttempts('login_email', $emailKey, self::LOGIN_MAX_PER_EMAIL)
            || $this->tooManyAttempts('login_ip', $ipKey, self::LOGIN_MAX_PER_IP)
        ) {
            return $this->i18n->t('auth.too_many_attempts', ['minutes' => self::RATE_WINDOW_MINUTES]);
        }

        $stmt = $this->pdo->prepare(
            'SELECT id, password_hash, is_active, session_version
               FROM users WHERE email = ? AND anonymized_at IS NULL'
        );
        $stmt->execute([$email]);
        $user = $stmt->fetch();

        if ($user && $user['password_hash']) {
            $valid = password_verify($password, $user['password_hash']);
        } else {
            // Gleicher Rechenaufwand wie password_verify() mit aktuellem PASSWORD_DEFAULT (verhindert Timing-Leak)
            password_hash($password, PASSWORD_DEFAULT);
            $valid = false;
        }

        if (!$valid) {
            $this->recordAttempt('login', $accountKey);
            $this->recordAttempt('login_email', $emailKey);
            $this->recordAttempt('login_ip', $ipKey);
            return $this->i18n->t('auth.invalid_credentials');
        }
        if ((int) $user['is_active'] !== 1) {
            return $this->i18n->t('auth.account_disabled');
        }

        $this->clearAttempts('login', $accountKey);
        $this->clearAttempts('login_email', $emailKey);

        if (password_needs_rehash($user['password_hash'], PASSWORD_DEFAULT)) {
            $this->pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?')
                ->execute([password_hash($password, PASSWORD_DEFAULT), $user['id']]);
        }

        $this->revokeCurrentRememberToken();

        session_regenerate_id(true);
        $_SESSION = [
            'user_id'         => (int) $user['id'],
            'session_version' => (int) $user['session_version'],
            'csrf_token'      => bin2hex(random_bytes(32)),
        ];

        if ($remember) {
            $this->issueRememberToken((int) $user['id']);
        }

        $this->currentUser(true);
        return null;
    }

    // --- Remember-Me (30 Tage Inaktivität, pro Gerät) ------------------------

    private function setRememberCookie(string $value): void
    {
        $_COOKIE[self::REMEMBER_COOKIE] = $value;
        if ($this->app->isCli || headers_sent()) {
            return;
        }
        setcookie(self::REMEMBER_COOKIE, $value, [
            'expires'  => time() + self::REMEMBER_DAYS * 86400,
            'path'     => $this->app->cookiePath(),
            'secure'   => $this->app->request()->isHttps(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    private function clearRememberCookie(): void
    {
        unset($_COOKIE[self::REMEMBER_COOKIE]);
        if ($this->app->isCli || headers_sent()) {
            return;
        }
        setcookie(self::REMEMBER_COOKIE, '', [
            'expires'  => time() - 3600,
            'path'     => $this->app->cookiePath(),
            'secure'   => $this->app->request()->isHttps(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    /** @return array{0:string,1:string}|null */
    private function parseRememberCookie(): ?array
    {
        $raw = $_COOKIE[self::REMEMBER_COOKIE] ?? '';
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

    private function issueRememberToken(int $userId): void
    {
        $selector  = bin2hex(random_bytes(12));
        $validator = bin2hex(random_bytes(32));

        $this->pdo->prepare(
            'INSERT INTO remember_tokens (user_id, selector, validator_hash, expires_at)
             VALUES (?, ?, ?, TIMESTAMPADD(DAY, ?, NOW()))'
        )->execute([$userId, $selector, hash('sha256', $validator), self::REMEMBER_DAYS]);

        $this->setRememberCookie($selector . ':' . $validator);
        $_SESSION['remember_selector']   = $selector;
        $_SESSION['remember_touched_at'] = time();

        if (random_int(1, 50) === 1) {
            $this->pdo->exec('DELETE FROM remember_tokens WHERE expires_at < NOW()');
        }
    }

    private function restoreSessionFromRememberCookie(): bool
    {
        $parsed = $this->parseRememberCookie();
        if ($parsed === null) {
            if (isset($_COOKIE[self::REMEMBER_COOKIE])) {
                $this->clearRememberCookie();
            }
            return false;
        }
        [$selector, $validator] = $parsed;

        $stmt = $this->pdo->prepare(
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
            $this->pdo->prepare('DELETE FROM remember_tokens WHERE selector = ?')->execute([$selector]);
            $this->clearRememberCookie();
            return false;
        }

        $newValidator = bin2hex(random_bytes(32));
        $this->pdo->prepare(
            'UPDATE remember_tokens
                SET validator_hash = ?, expires_at = TIMESTAMPADD(DAY, ?, NOW()), last_used_at = NOW()
              WHERE id = ?'
        )->execute([hash('sha256', $newValidator), self::REMEMBER_DAYS, $row['id']]);

        $this->setRememberCookie($selector . ':' . $newValidator);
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

    private function touchRememberToken(): void
    {
        $selector = $_SESSION['remember_selector'] ?? null;
        if (!is_string($selector) || $selector === '') {
            return;
        }
        $now = time();
        if ($now - (int) ($_SESSION['remember_touched_at'] ?? 0) < self::REMEMBER_TOUCH_SECS) {
            return;
        }

        $this->pdo->prepare(
            'UPDATE remember_tokens
                SET expires_at = TIMESTAMPADD(DAY, ?, NOW()), last_used_at = NOW()
              WHERE selector = ? AND expires_at > NOW()'
        )->execute([self::REMEMBER_DAYS, $selector]);
        $_SESSION['remember_touched_at'] = $now;

        $raw = $_COOKIE[self::REMEMBER_COOKIE] ?? '';
        if (is_string($raw) && str_starts_with($raw, $selector . ':')) {
            $this->setRememberCookie($raw);
        }
    }

    public function revokeCurrentRememberToken(): void
    {
        $parsed = $this->parseRememberCookie();
        $selector = $parsed[0] ?? (is_string($_SESSION['remember_selector'] ?? null) ? $_SESSION['remember_selector'] : null);
        if ($selector !== null && $selector !== '') {
            $this->pdo->prepare('DELETE FROM remember_tokens WHERE selector = ?')->execute([$selector]);
        }
        $this->clearRememberCookie();
    }

    public function revokeAllRememberTokens(int $userId): void
    {
        $this->pdo->prepare('DELETE FROM remember_tokens WHERE user_id = ?')->execute([$userId]);
    }

    // --- Rate-Limiting -------------------------------------------------------

    public function tooManyAttempts(string $action, string $keyHash, int $max): bool
    {
        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM login_attempts
              WHERE action = ? AND key_hash = ? AND attempted_at > TIMESTAMPADD(MINUTE, ?, NOW())'
        );
        $stmt->execute([$action, $keyHash, -self::RATE_WINDOW_MINUTES]);
        return (int) $stmt->fetchColumn() >= $max;
    }

    public function recordAttempt(string $action, string $keyHash): void
    {
        $this->pdo->prepare('INSERT INTO login_attempts (action, key_hash) VALUES (?, ?)')
            ->execute([$action, $keyHash]);
        if (random_int(1, 50) === 1) {
            $this->pdo->exec('DELETE FROM login_attempts WHERE attempted_at < NOW() - INTERVAL 1 DAY');
        }
    }

    public function clearAttempts(string $action, string $keyHash): void
    {
        $this->pdo->prepare('DELETE FROM login_attempts WHERE action = ? AND key_hash = ?')
            ->execute([$action, $keyHash]);
    }

    // --- Passwörter & Tokens -------------------------------------------------

    public function validateNewPassword(string $password, string $confirm): ?string
    {
        $length = mb_strlen($password);
        if ($length < self::PASSWORD_MIN_LENGTH) {
            return $this->i18n->t('reset.password_too_short', ['min' => self::PASSWORD_MIN_LENGTH]);
        }
        if ($length > self::PASSWORD_MAX_LENGTH) {
            return $this->i18n->t('reset.password_too_long', ['max' => self::PASSWORD_MAX_LENGTH]);
        }
        if ($password !== $confirm) {
            return $this->i18n->t('reset.password_mismatch');
        }
        return null;
    }

    public function createPasswordToken(int $userId, string $type): string
    {
        $type = $type === 'invite' ? 'invite' : 'reset';
        $minutes = $type === 'invite' ? self::INVITE_TOKEN_MINUTES : self::RESET_TOKEN_MINUTES;
        $token = bin2hex(random_bytes(32));

        $this->pdo->prepare('UPDATE password_resets SET used_at = NOW() WHERE user_id = ? AND used_at IS NULL')
            ->execute([$userId]);
        $this->pdo->prepare(
            'INSERT INTO password_resets (user_id, type, token_hash, expires_at)
             VALUES (?, ?, ?, TIMESTAMPADD(MINUTE, ?, NOW()))'
        )->execute([$userId, $type, hash('sha256', $token), $minutes]);

        return $token;
    }

    public function findValidToken(string $token): ?array
    {
        if (strlen($token) !== 64 || !ctype_xdigit($token)) {
            return null;
        }
        $stmt = $this->pdo->prepare(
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

    public function resetPasswordWithToken(string $token, string $password): ?string
    {
        $this->pdo->beginTransaction();
        try {
            $data = $this->findValidToken($token);
            if ($data === null) {
                $this->pdo->rollBack();
                return $this->i18n->t('reset.invalid_message');
            }
            $lock = $this->pdo->prepare('SELECT id FROM password_resets WHERE id = ? AND used_at IS NULL FOR UPDATE');
            $lock->execute([$data['token_id']]);
            if (!$lock->fetch()) {
                $this->pdo->rollBack();
                return $this->i18n->t('reset.already_used');
            }

            $this->pdo->prepare('UPDATE users SET password_hash = ?, session_version = session_version + 1 WHERE id = ?')
                ->execute([password_hash($password, PASSWORD_DEFAULT), $data['user_id']]);
            $this->pdo->prepare('UPDATE password_resets SET used_at = NOW() WHERE user_id = ? AND used_at IS NULL')
                ->execute([$data['user_id']]);
            $this->revokeAllRememberTokens((int) $data['user_id']);
            $this->pdo->commit();
            return null;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /** @param array{id:int|string,email:string,name:?string,language?:?string} $user */
    public function sendPasswordLink(array $user, string $type, ?string $lang = null): bool
    {
        $token = $this->createPasswordToken((int) $user['id'], $type);
        $url = $this->app->url('reset?token=' . $token);
        return $this->mailer->sendPasswordLink($user['email'], $user['name'] ?? null, $url, $type, $lang);
    }

    public function requestPasswordReset(string $email): void
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, email, name, language FROM users WHERE email = ? AND is_active = 1 AND anonymized_at IS NULL'
        );
        $stmt->execute([mb_strtolower(trim($email))]);
        $user = $stmt->fetch();
        if ($user) {
            // Gespeicherte Sprache des Benutzers bevorzugen, sonst aktuelle Sitzungssprache
            $lang = ($user['language'] && $this->i18n->isValidLanguage($user['language']))
                ? $user['language']
                : $this->i18n->currentLang();
            $this->sendPasswordLink($user, 'reset', $lang);
        }
    }
}
