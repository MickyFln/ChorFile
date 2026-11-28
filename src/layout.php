<?php
/**
 * Gemeinsames Seitenlayout (Kopf, Navigation, Fuß).
 */

declare(strict_types=1);

function render_head(string $title): void
{
    ?>
<!doctype html>
<html lang="de" class="h-full bg-slate-100">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="same-origin">
    <meta name="robots" content="noindex, nofollow">
    <title><?= e($title) ?> – <?= e(APP_NAME) ?></title>
    <script src="https://cdn.tailwindcss.com"></script>
    <style>[x-cloak]{display:none!important}</style>
</head>
<body class="flex min-h-full flex-col text-slate-800 antialiased">
<?php
}

function render_header(array $user, string $active): void
{
    $displayName = $user['name'] ?: $user['email'];
    ?>
<header class="sticky top-0 z-30 bg-indigo-700 text-white shadow">
    <div class="mx-auto flex max-w-5xl items-center gap-3 px-4 py-3">
        <a href="index.php" class="flex items-center gap-2 text-lg font-semibold tracking-tight">
            <svg class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M9 19V6l12-3v13M9 19c0 1.1-1.34 2-3 2s-3-.9-3-2 1.34-2 3-2 3 .9 3 2zm12-3c0 1.1-1.34 2-3 2s-3-.9-3-2 1.34-2 3-2 3 .9 3 2zM9 10l12-3"/></svg>
            <span class="hidden sm:inline"><?= e(APP_NAME) ?></span>
        </a>
        <nav class="ml-2 flex gap-1 text-sm">
            <a href="index.php" class="rounded px-3 py-1.5 <?= $active === 'songs' ? 'bg-indigo-900/60' : 'hover:bg-indigo-600' ?>">Lieder</a>
            <?php if ($user['can_manage_users']): ?>
                <a href="users.php" class="rounded px-3 py-1.5 <?= $active === 'users' ? 'bg-indigo-900/60' : 'hover:bg-indigo-600' ?>">Benutzer</a>
            <?php endif; ?>
        </nav>
        <div class="ml-auto flex items-center gap-3 text-sm">
            <span class="hidden max-w-[12rem] truncate text-indigo-100 md:inline" title="<?= e($user['email']) ?>"><?= e($displayName) ?></span>
            <form method="post" action="index.php">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="logout">
                <button type="submit" class="rounded border border-indigo-300/50 px-3 py-1.5 hover:bg-indigo-600">Abmelden</button>
            </form>
        </div>
    </div>
</header>
<?php
}

/** Konfiguration für das Frontend (app.js). */
function render_app_config(array $user): void
{
    $config = [
        'csrf'              => csrf_token(),
        'userId'            => $user['id'],
        'perms'             => [
            'manageFiles' => $user['can_manage_files'],
            'addSongs'    => $user['can_add_songs'],
            'manageUsers' => $user['can_manage_users'],
        ],
        'allowedExtensions' => allowed_extensions(),
        'maxUploadBytes'    => max_upload_bytes(),
    ];
    echo '<script>window.APP = ' . json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';</script>' . "\n";
}

function render_footer(bool $withApp = false): void
{
    ?>
<footer class="mt-auto border-t border-slate-200/80 py-4 text-center text-xs text-slate-400">
    <div class="mx-auto max-w-5xl px-4">
        &copy; 2026 by Flurin Noller
    </div>
</footer>
<?php
    if ($withApp) {
        $version = (string) @filemtime(APP_ROOT . '/assets/app.js');
        // app.js vor Alpine laden (beide defer => Reihenfolge bleibt erhalten)
        echo '<script defer src="assets/app.js?v=' . e($version) . '"></script>' . "\n";
        echo '<script defer src="https://cdn.jsdelivr.net/npm/alpinejs@3.14.1/dist/cdn.min.js"></script>' . "\n";
    }
    echo "</body>\n</html>\n";
}

/** Zentrierte Karte für Login-/Reset-Seiten. */
function render_auth_card_start(string $heading): void
{
    ?>
<main class="flex flex-1 items-center justify-center px-4 py-12">
    <div class="w-full max-w-sm">
        <div class="mb-6 text-center">
            <div class="mx-auto mb-3 flex h-14 w-14 items-center justify-center rounded-full bg-indigo-600 text-white shadow">
                <svg class="h-7 w-7" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M9 19V6l12-3v13M9 19c0 1.1-1.34 2-3 2s-3-.9-3-2 1.34-2 3-2 3 .9 3 2zm12-3c0 1.1-1.34 2-3 2s-3-.9-3-2 1.34-2 3-2 3 .9 3 2zM9 10l12-3"/></svg>
            </div>
            <h1 class="text-2xl font-bold tracking-tight"><?= e(APP_NAME) ?></h1>
            <p class="mt-1 text-sm text-slate-500"><?= e($heading) ?></p>
        </div>
        <div class="rounded-xl bg-white p-6 shadow-sm ring-1 ring-slate-200">
<?php
}

function render_auth_card_end(): void
{
    echo "        </div>\n    </div>\n</main>\n";
}

function render_alert(?string $message, string $type = 'error'): void
{
    if ($message === null || $message === '') {
        return;
    }
    $classes = $type === 'success'
        ? 'bg-emerald-50 text-emerald-800 ring-emerald-200'
        : 'bg-red-50 text-red-800 ring-red-200';
    echo '<div class="mb-4 rounded-lg px-3 py-2 text-sm ring-1 ' . $classes . '" role="alert">' . e($message) . '</div>';
}
