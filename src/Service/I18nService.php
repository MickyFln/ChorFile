<?php
declare(strict_types=1);

namespace ChorFile\Service;

use ChorFile\Core\App;

/**
 * Mehrsprachigkeit (i18n) mit dynamischer Spracherkennung aus /lang/*.php.
 * Priorität: users.language -> Cookie `lang` -> Browser-Locale -> 'en'.
 */
final class I18nService
{
    public const FALLBACK_LANG = 'en';
    public const COOKIE_NAME   = 'lang';

    /** @var array<string, string>|null code => Anzeigename */
    private ?array $available = null;

    /** @var array<string, array<string, string>> */
    private array $catalogs = [];

    private ?string $activeLang = null;

    public function __construct(private readonly App $app) {}

    /** @return array<string, string> z. B. ['de' => 'Deutsch', 'en' => 'English'] */
    public function availableLanguages(): array
    {
        if ($this->available !== null) {
            return $this->available;
        }
        $this->available = [];
        $files = glob($this->app->langDir . DIRECTORY_SEPARATOR . '*.php') ?: [];
        foreach ($files as $file) {
            $code = strtolower(pathinfo($file, PATHINFO_FILENAME));
            if (!preg_match('/^[a-z]{2,5}(?:-[a-z]{2,4})?$/', $code)) {
                continue;
            }
            $data = $this->loadCatalog($code);
            $this->available[$code] = $data['meta.name'] ?? strtoupper($code);
        }
        asort($this->available, SORT_NATURAL | SORT_FLAG_CASE);
        return $this->available;
    }

    public function isValidLanguage(?string $code): bool
    {
        if ($code === null || $code === '') {
            return false;
        }
        return array_key_exists(strtolower($code), $this->availableLanguages());
    }

    public function currentLang(): string
    {
        if ($this->activeLang !== null) {
            return $this->activeLang;
        }
        $this->activeLang = $this->resolveWithoutUser();
        return $this->activeLang;
    }

    /** Überschreibt die aktive Sprache, falls der eingeloggte Benutzer eine gültige Sprache gespeichert hat. */
    public function applyUserLanguage(?string $userLang): void
    {
        if ($this->isValidLanguage($userLang)) {
            $this->activeLang = strtolower((string) $userLang);
        }
    }

    public function setLanguageCookie(string $lang): void
    {
        $lang = strtolower($lang);
        $this->activeLang = $lang;
        $_COOKIE[self::COOKIE_NAME] = $lang;

        if ($this->app->isCli || headers_sent()) {
            return;
        }
        setcookie(self::COOKIE_NAME, $lang, [
            'expires'  => time() + 365 * 86400,
            'path'     => $this->app->cookiePath(),
            'secure'   => $this->app->request()->isHttps(),
            'httponly' => false,
            'samesite' => 'Lax',
        ]);
    }

    /**
     * Übersetzt einen Key mit optionalen Platzhaltern (`:param`).
     * Fällt automatisch auf `en.php` (und notfalls auf den Key selbst) zurück.
     */
    public function t(string $key, array $params = [], ?string $lang = null): string
    {
        $code = ($lang !== null && $this->isValidLanguage($lang)) ? strtolower($lang) : $this->currentLang();
        $catalog = $this->loadCatalog($code);
        $text = $catalog[$key] ?? null;

        if ($text === null && $code !== self::FALLBACK_LANG) {
            $fallback = $this->loadCatalog(self::FALLBACK_LANG);
            $text = $fallback[$key] ?? null;
        }
        if ($text === null) {
            $text = $key;
        }

        if ($params !== []) {
            $replace = [];
            foreach ($params as $k => $v) {
                $replace[':' . $k] = (string) $v;
            }
            $text = strtr($text, $replace);
        }
        return $text;
    }

    /** Alle Keys der aktiven Sprache (gemerged mit Fallback `en`) für window.I18N. */
    public function allForJs(): array
    {
        $fallback = $this->loadCatalog(self::FALLBACK_LANG);
        $current = $this->currentLang() === self::FALLBACK_LANG ? [] : $this->loadCatalog($this->currentLang());
        return array_merge($fallback, $current);
    }

    private function resolveWithoutUser(): string
    {
        if (!$this->app->isCli) {
            $cookie = $this->app->request()->cookies[self::COOKIE_NAME] ?? null;
            if (is_string($cookie) && $this->isValidLanguage($cookie)) {
                return strtolower($cookie);
            }

            $browser = $this->parseAcceptLanguage($this->app->request()->acceptLanguage());
            if ($browser !== null) {
                return $browser;
            }
        }
        return self::FALLBACK_LANG;
    }

    private function parseAcceptLanguage(string $header): ?string
    {
        if ($header === '') {
            return null;
        }
        foreach (explode(',', $header) as $part) {
            $tag = strtolower(trim(explode(';', $part, 2)[0]));
            if ($tag === '') {
                continue;
            }
            $short = substr($tag, 0, 2);
            if ($this->isValidLanguage($short)) {
                return $short;
            }
        }
        return null;
    }

    /** @return array<string, string> */
    private function loadCatalog(string $code): array
    {
        $code = strtolower($code);
        if (isset($this->catalogs[$code])) {
            return $this->catalogs[$code];
        }
        $file = $this->app->langDir . DIRECTORY_SEPARATOR . $code . '.php';
        if (!is_file($file)) {
            return $this->catalogs[$code] = [];
        }
        $data = require $file;
        return $this->catalogs[$code] = is_array($data) ? $data : [];
    }
}
