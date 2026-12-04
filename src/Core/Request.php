<?php
declare(strict_types=1);

namespace ChorFile\Core;

use ChorFile\Service\I18nService;

final class Request
{
    private ?array $parsedBody = null;

    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly array $query,
        public readonly array $post,
        public readonly array $files,
        public readonly array $cookies,
        public readonly array $server,
    ) {}

    public static function fromGlobals(string $basePath = ''): self
    {
        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $rawUri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        $parsedPath = (string) (parse_url($rawUri, PHP_URL_PATH) ?: '/');
        $parsedPath = rawurldecode($parsedPath);

        $base = rtrim($basePath, '/');
        if ($base !== '' && str_starts_with($parsedPath, $base)) {
            $parsedPath = substr($parsedPath, strlen($base)) ?: '/';
        }
        $normalized = '/' . trim($parsedPath, '/');

        return new self($method, $normalized, $_GET, $_POST, $_FILES, $_COOKIE, $_SERVER);
    }

    public function isApi(): bool
    {
        return $this->path === '/api' || str_starts_with($this->path, '/api/');
    }

    public function ip(): string
    {
        return (string) ($this->server['REMOTE_ADDR'] ?? '0.0.0.0');
    }

    public function isHttps(): bool
    {
        return (!empty($this->server['HTTPS']) && strtolower((string) $this->server['HTTPS']) !== 'off')
            || (int) ($this->server['SERVER_PORT'] ?? 0) === 443
            || strtolower((string) ($this->server['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
    }

    public function contentLength(): int
    {
        return (int) ($this->server['CONTENT_LENGTH'] ?? 0);
    }

    public function acceptLanguage(): string
    {
        return (string) ($this->server['HTTP_ACCEPT_LANGUAGE'] ?? '');
    }

    public function body(): array
    {
        if ($this->parsedBody !== null) {
            return $this->parsedBody;
        }
        $type = (string) ($this->server['CONTENT_TYPE'] ?? '');
        if (str_contains($type, 'application/json')) {
            $decoded = json_decode((string) file_get_contents('php://input'), true);
            $this->parsedBody = is_array($decoded) ? $decoded : [];
        } else {
            $this->parsedBody = $this->post;
        }
        return $this->parsedBody;
    }

    public function queryString(string $key, string $default = ''): string
    {
        $val = $this->query[$key] ?? $default;
        return is_scalar($val) ? (string) $val : $default;
    }

    public function csrfTokenSent(): string
    {
        $sent = $this->post['_csrf'] ?? $this->server['HTTP_X_CSRF_TOKEN'] ?? '';
        return is_string($sent) ? $sent : '';
    }

    // --- Validierte Eingabe-Helfer -------------------------------------------

    public function inputInt(string $key, I18nService $i18n): int
    {
        $data = $this->body();
        $value = filter_var($data[$key] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($value === false) {
            throw new ApiException($i18n->t('validation.invalid_int', ['field' => $key]));
        }
        return $value;
    }

    public function inputStr(string $key, string $label, int $maxLength, bool $required, I18nService $i18n): ?string
    {
        $data = $this->body();
        $value = $data[$key] ?? '';
        if (!is_string($value) && !is_numeric($value)) {
            throw new ApiException($i18n->t('validation.invalid_str', ['label' => $label]));
        }
        $value = trim(preg_replace('/\s+/u', ' ', (string) $value) ?? '');
        if ($value === '') {
            if ($required) {
                throw new ApiException($i18n->t('validation.required', ['label' => $label]));
            }
            return null;
        }
        if (mb_strlen($value) > $maxLength) {
            throw new ApiException($i18n->t('validation.max_length', ['label' => $label, 'max' => $maxLength]));
        }
        return $value;
    }

    public function inputBool(string $key): ?bool
    {
        $data = $this->body();
        if (!array_key_exists($key, $data)) {
            return null;
        }
        return filter_var($data[$key], FILTER_VALIDATE_BOOLEAN);
    }

    public function inputEmail(I18nService $i18n): string
    {
        $email = mb_strtolower((string) $this->inputStr('email', $i18n->t('auth.email'), 255, true, $i18n));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new ApiException($i18n->t('validation.invalid_email'));
        }
        return $email;
    }
}
