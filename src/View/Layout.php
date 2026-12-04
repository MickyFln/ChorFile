<?php
declare(strict_types=1);

namespace ChorFile\View;

use ChorFile\Core\App;
use ChorFile\Service\I18nService;
use ChorFile\Service\SettingsService;

/**
 * Gemeinsames Seitenlayout mit globalem Branding (Chorname, Logo, Favicon-Fallback),
 * Sprachschalter-Dropdown, Navigation und Footer.
 */
final class Layout
{
    public function __construct(
        private readonly App $app,
        private readonly SettingsService $settings,
        private readonly I18nService $i18n,
    ) {}

    public function e(?string $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public function csrfField(): string
    {
        return '<input type="hidden" name="_csrf" value="' . $this->e($this->app->csrfToken()) . '">';
    }

    public function render(string $template, array $vars = []): void
    {
        $file = $this->app->templatesDir . DIRECTORY_SEPARATOR . $template . '.php';
        $layout = $this;
        $app = $this->app;
        $i18n = $this->i18n;
        $settings = $this->settings;
        $t = fn(string $key, array $params = []): string => $this->i18n->t($key, $params);
        $e = fn(?string $v): string => $this->e($v);
        extract($vars, EXTR_SKIP);
        require $file;
    }

    public function head(string $title, bool $withI18nJs = false): void
    {
        $lang = $this->i18n->currentLang();
        $choir = $this->settings->choirName();
        $favicon = $this->settings->effectiveFaviconPath();
        ?>
<!doctype html>
<html lang="<?= $this->e($lang) ?>" class="h-full bg-slate-100">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="same-origin">
    <meta name="robots" content="noindex, nofollow">
    <title><?= $this->e($title) ?> – <?= $this->e($choir) ?></title>
    <?php if ($favicon !== null): ?>
        <link rel="icon" href="<?= $this->e($this->app->path($favicon)) ?>">
    <?php endif; ?>
    <script src="https://cdn.tailwindcss.com"></script>
    <script>tailwind.config = { theme: { extend: { colors: { indigo: <?= json_encode($this->settings->themePalette(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?> } } } };</script>
    <style>[x-cloak]{display:none!important}</style>
    <?php if ($withI18nJs): ?>
        <script>window.I18N = <?= json_encode($this->i18n->allForJs(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>;</script>
    <?php endif; ?>
</head>
<body class="flex min-h-full flex-col text-slate-800 antialiased">
<?php
    }

    public function header(array $user, string $active): void
    {
        $displayName = $user['name'] ?: $user['email'];
        $choir = $this->settings->choirName();
        $logo = $this->settings->versionedPath('logo_path');
        ?>
<header class="sticky top-0 z-30 bg-indigo-700 text-white shadow">
    <div class="mx-auto flex max-w-5xl flex-wrap items-center gap-2 px-4 py-3 sm:gap-3">
        <a href="<?= $this->e($this->app->path('/')) ?>" class="flex items-center gap-2 text-lg font-semibold tracking-tight">
            <?php if ($logo !== null): ?>
                <img src="<?= $this->e($this->app->path($logo)) ?>" alt="<?= $this->e($choir) ?>" class="h-8 w-auto max-w-[10rem] rounded object-contain">
            <?php else: ?>
                <svg class="h-6 w-6 flex-none" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M9 19V6l12-3v13M9 19c0 1.1-1.34 2-3 2s-3-.9-3-2 1.34-2 3-2 3 .9 3 2zm12-3c0 1.1-1.34 2-3 2s-3-.9-3-2 1.34-2 3-2 3 .9 3 2zM9 10l12-3"/></svg>
            <?php endif; ?>
            <span class="hidden sm:inline"><?= $this->e($choir) ?></span>
        </a>
        <nav class="ml-1 flex gap-1 text-sm sm:ml-2">
            <a href="<?= $this->e($this->app->path('/')) ?>" class="rounded px-2.5 py-1.5 sm:px-3 <?= $active === 'songs' ? 'bg-indigo-900/60' : 'hover:bg-indigo-600' ?>"><?= $this->e($this->i18n->t('nav.songs')) ?></a>
            <?php if ($user['can_manage_users']): ?>
                <a href="<?= $this->e($this->app->path('/users')) ?>" class="rounded px-2.5 py-1.5 sm:px-3 <?= $active === 'users' ? 'bg-indigo-900/60' : 'hover:bg-indigo-600' ?>"><?= $this->e($this->i18n->t('nav.users')) ?></a>
            <?php endif; ?>
            <?php if ($user['can_manage_settings']): ?>
                <a href="<?= $this->e($this->app->path('/settings')) ?>" class="rounded px-2.5 py-1.5 sm:px-3 <?= $active === 'settings' ? 'bg-indigo-900/60' : 'hover:bg-indigo-600' ?>"><?= $this->e($this->i18n->t('nav.settings')) ?></a>
            <?php endif; ?>
        </nav>
        <div class="ml-auto flex items-center gap-2 text-sm sm:gap-3">
            <?php $this->languageSwitcher('header'); ?>
            <span class="hidden max-w-[10rem] truncate text-indigo-100 lg:inline" title="<?= $this->e($user['email']) ?>"><?= $this->e($displayName) ?></span>
            <form method="post" action="<?= $this->e($this->app->path('/logout')) ?>">
                <?= $this->csrfField() ?>
                <button type="submit" class="rounded border border-indigo-300/50 px-2.5 py-1.5 hover:bg-indigo-600 sm:px-3"><?= $this->e($this->i18n->t('nav.logout')) ?></button>
            </form>
        </div>
    </div>
</header>
<?php
    }

    public function languageSwitcher(string $variant = 'header'): void
    {
        $langs = $this->i18n->availableLanguages();
        if (count($langs) < 2) {
            return;
        }
        $current = $this->i18n->currentLang();
        $classes = $variant === 'header'
            ? 'rounded border border-indigo-300/50 bg-indigo-800/60 px-2 py-1.5 text-xs text-white focus:outline-none focus:ring-2 focus:ring-white/60'
            : 'rounded-lg border border-slate-200 bg-white px-2.5 py-1.5 text-xs text-slate-700 shadow-sm focus:outline-none focus:ring-2 focus:ring-indigo-500';
        ?>
        <select data-lang-switch
                data-endpoint="<?= $this->e($this->app->path('/api/language')) ?>"
                data-csrf="<?= $this->e($this->app->csrfToken()) ?>"
                aria-label="<?= $this->e($this->i18n->t('nav.language')) ?>"
                class="<?= $classes ?>">
            <?php foreach ($langs as $code => $label): ?>
                <option value="<?= $this->e($code) ?>" <?= $code === $current ? 'selected' : '' ?> class="text-slate-900"><?= $this->e($label) ?></option>
            <?php endforeach; ?>
        </select>
        <?php
    }

    public function appConfig(array $user): void
    {
        $config = [
            'basePath'          => $this->app->basePath,
            'csrf'              => $this->app->csrfToken(),
            'userId'            => $user['id'],
            'lang'              => $this->i18n->currentLang(),
            'locale'            => $this->i18n->t('meta.locale'),
            'enableWebShare'    => $this->settings->webShareEnabled(),
            'perms'             => [
                'manageFiles'    => $user['can_manage_files'],
                'addSongs'       => $user['can_add_songs'],
                'manageUsers'    => $user['can_manage_users'],
                'manageSettings' => $user['can_manage_settings'],
            ],
            'allowedExtensions' => $this->app->allowedExtensions(),
            'maxUploadBytes'    => $this->app->maxUploadBytes(),
        ];
        echo '<script>window.APP = ' . json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';</script>' . "\n";
    }

    public function footer(bool $withApp = false): void
    {
        ?>
<footer class="mt-auto border-t border-slate-200/80 py-4 text-center text-xs text-slate-400">
    <div class="mx-auto max-w-5xl px-4">
        &copy; 2026 by Flurin Noller
    </div>
</footer>
<script>
document.addEventListener('change', async function (e) {
    var sel = e.target.closest('[data-lang-switch]');
    if (!sel) return;
    sel.disabled = true;
    try {
        var res = await fetch(sel.dataset.endpoint, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-Token': sel.dataset.csrf },
            body: JSON.stringify({ language: sel.value })
        });
        if (res.ok) window.location.reload();
        else sel.disabled = false;
    } catch (_) {
        sel.disabled = false;
    }
});
</script>
<?php
        if ($withApp) {
            $version = (string) @filemtime($this->app->rootDir . '/assets/app.js');
            echo '<script defer src="' . $this->e($this->app->path('/assets/app.js')) . '?v=' . $this->e($version) . '"></script>' . "\n";
            echo '<script defer src="https://cdn.jsdelivr.net/npm/alpinejs@3.14.1/dist/cdn.min.js"></script>' . "\n";
        }
        echo "</body>\n</html>\n";
    }

    public function authCardStart(string $heading): void
    {
        $choir = $this->settings->choirName();
        $logo = $this->settings->versionedPath('logo_path');
        ?>
<div class="mx-auto flex w-full max-w-5xl justify-end px-4 pt-4">
    <?php $this->languageSwitcher('light'); ?>
</div>
<main class="flex flex-1 items-center justify-center px-4 pb-12 pt-4">
    <div class="w-full max-w-sm">
        <div class="mb-6 text-center">
            <?php if ($logo !== null): ?>
                <img src="<?= $this->e($this->app->path($logo)) ?>" alt="<?= $this->e($choir) ?>" class="mx-auto mb-3 max-h-16 w-auto rounded object-contain">
            <?php else: ?>
                <div class="mx-auto mb-3 flex h-14 w-14 items-center justify-center rounded-full bg-indigo-600 text-white shadow">
                    <svg class="h-7 w-7" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M9 19V6l12-3v13M9 19c0 1.1-1.34 2-3 2s-3-.9-3-2 1.34-2 3-2 3 .9 3 2zm12-3c0 1.1-1.34 2-3 2s-3-.9-3-2 1.34-2 3-2 3 .9 3 2zM9 10l12-3"/></svg>
                </div>
            <?php endif; ?>
            <h1 class="text-2xl font-bold tracking-tight"><?= $this->e($choir) ?></h1>
            <p class="mt-1 text-sm text-slate-500"><?= $this->e($heading) ?></p>
        </div>
        <div class="rounded-xl bg-white p-6 shadow-sm ring-1 ring-slate-200">
<?php
    }

    public function authCardEnd(): void
    {
        echo "        </div>\n    </div>\n</main>\n";
    }

    public function alert(?string $message, string $type = 'error'): void
    {
        if ($message === null || $message === '') {
            return;
        }
        $classes = $type === 'success'
            ? 'bg-emerald-50 text-emerald-800 ring-emerald-200'
            : 'bg-red-50 text-red-800 ring-red-200';
        echo '<div class="mb-4 rounded-lg px-3 py-2 text-sm ring-1 ' . $classes . '" role="alert">' . $this->e($message) . '</div>';
    }
}
