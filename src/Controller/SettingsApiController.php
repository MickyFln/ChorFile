<?php
declare(strict_types=1);

namespace ChorFile\Controller;

use ChorFile\Core\ApiException;
use ChorFile\Core\App;
use ChorFile\Core\Request;
use ChorFile\Core\Response;

final class SettingsApiController
{
    public function __construct(private readonly App $app) {}

    public function save(Request $request): void
    {
        $user = $this->app->auth()->requireApiUser();
        $this->app->auth()->requirePermission($user, 'can_manage_settings');
        $i18n = $this->app->i18n();

        $choirName  = $request->inputStr('choir_name', $i18n->t('settings.choir_name'), 150, true, $i18n);
        $webShare   = $request->inputBool('enable_web_share') ? '1' : '0';
        $themeColor = strtolower((string) ($request->inputStr('theme_color', $i18n->t('settings.theme_color'), 7, false, $i18n)
            ?? $this->app->settings()->themeColor()));

        if (!preg_match('/^#[0-9a-f]{6}$/', $themeColor)) {
            throw new ApiException($i18n->t('settings.theme_color_invalid'));
        }

        $this->app->settings()->setMany([
            'choir_name'       => $choirName,
            'enable_web_share' => $webShare,
            'theme_color'      => $themeColor,
        ]);

        Response::json(['ok' => true]);
    }

    public function uploadBranding(Request $request): void
    {
        $user = $this->app->auth()->requireApiUser();
        $this->app->auth()->requirePermission($user, 'can_manage_settings');
        $i18n = $this->app->i18n();

        $type = strtolower(trim((string) ($request->post['type'] ?? '')));
        if (!in_array($type, ['logo', 'favicon'], true)) {
            throw new ApiException($i18n->t('settings.branding_invalid_type'));
        }

        $key = $type . '_path';
        $settings = $this->app->settings();
        $previous = $settings->get($key);
        $relativePath = $this->app->storage()->storeBrandingImage($type, $request->files['file'] ?? null, $previous);
        $settings->set($key, $relativePath);

        Response::json([
            'ok'   => true,
            'type' => $type,
            'url'  => $this->app->path($settings->versionedPath($key) ?? $relativePath),
        ]);
    }

    public function deleteBranding(Request $request): void
    {
        $user = $this->app->auth()->requireApiUser();
        $this->app->auth()->requirePermission($user, 'can_manage_settings');
        $i18n = $this->app->i18n();

        $body = $request->body();
        $type = strtolower(trim((string) ($body['type'] ?? '')));
        if (!in_array($type, ['logo', 'favicon'], true)) {
            throw new ApiException($i18n->t('settings.branding_invalid_type'));
        }

        $key = $type . '_path';
        $settings = $this->app->settings();
        $this->app->storage()->deleteBrandingImage($settings->get($key));
        $settings->set($key, null);

        Response::json(['ok' => true, 'type' => $type]);
    }

    /** Auch ohne Login aufrufbar (mit CSRF-Prüfung), setzt lang-Cookie und ggf. users.language. */
    public function setLanguage(Request $request): void
    {
        $i18n = $this->app->i18n();
        $body = $request->body();
        $lang = strtolower(trim((string) ($body['language'] ?? '')));

        if (!$i18n->isValidLanguage($lang)) {
            throw new ApiException($i18n->t('settings.language_invalid'));
        }

        $i18n->setLanguageCookie($lang);

        $user = $this->app->auth()->currentUser();
        if ($user !== null) {
            $this->app->db()->prepare('UPDATE users SET language = ? WHERE id = ?')
                ->execute([$lang, $user['id']]);
        }

        Response::json(['ok' => true, 'language' => $lang]);
    }
}
