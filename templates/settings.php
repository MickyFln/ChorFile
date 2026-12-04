<?php
/** @var ChorFile\View\Layout $layout */
/** @var ChorFile\Core\App $app */
/** @var callable $t */
/** @var callable $e */
/** @var array $user */
/** @var string $choirName */
/** @var bool $enableWebShare */
/** @var ?string $logoUrl */
/** @var ?string $faviconUrl */

$layout->head($t('settings.title'), true);
$layout->header($user, 'settings');
$layout->appConfig($user);

$initial = [
    'choirName'      => $choirName,
    'enableWebShare' => $enableWebShare,
    'logoUrl'        => $logoUrl ? $app->path($logoUrl) : null,
    'faviconUrl'     => $faviconUrl ? $app->path($faviconUrl) : null,
];
echo '<script>window.SETTINGS_INIT = ' . json_encode($initial, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) . ';</script>' . "\n";
?>
<main x-data="settingsApp" x-cloak class="mx-auto w-full max-w-3xl px-4 pb-16 pt-6">
    <h1 class="text-2xl font-bold tracking-tight"><?= $e($t('settings.title')) ?></h1>

    <!-- Allgemein -->
    <form @submit.prevent="saveGeneral()" class="mt-6 rounded-xl bg-white p-5 shadow-sm ring-1 ring-slate-200">
        <h2 class="mb-4 font-semibold"><?= $e($t('settings.general_heading')) ?></h2>
        <div class="space-y-4">
            <label class="block">
                <span class="mb-1 block text-sm font-medium text-slate-700"><?= $e($t('settings.choir_name')) ?> *</span>
                <input type="text" x-model="choirName" required maxlength="150"
                       class="w-full rounded-lg px-3 py-2 ring-1 ring-slate-300 focus:outline-none focus:ring-2 focus:ring-indigo-500">
                <span class="mt-1 block text-xs text-slate-500"><?= $e($t('settings.choir_name_hint')) ?></span>
            </label>
            <label class="flex items-start gap-3">
                <input type="checkbox" x-model="enableWebShare" class="mt-0.5 h-4 w-4 rounded border-slate-300 text-indigo-600">
                <span>
                    <span class="block text-sm font-medium text-slate-700"><?= $e($t('settings.enable_web_share')) ?></span>
                    <span class="block text-xs text-slate-500"><?= $e($t('settings.enable_web_share_hint')) ?></span>
                </span>
            </label>
        </div>
        <div class="mt-5">
            <button type="submit" :disabled="saving" class="rounded-lg bg-indigo-600 px-4 py-2 font-medium text-white hover:bg-indigo-700 disabled:opacity-50"><?= $e($t('common.save')) ?></button>
        </div>
    </form>

    <!-- Logo -->
    <section class="mt-6 rounded-xl bg-white p-5 shadow-sm ring-1 ring-slate-200">
        <h2 class="font-semibold"><?= $e($t('settings.logo_heading')) ?></h2>
        <p class="mt-1 text-xs text-slate-500"><?= $e($t('settings.logo_hint')) ?></p>
        <div class="mt-4 flex flex-wrap items-center gap-4">
            <template x-if="logoUrl">
                <img :src="logoUrl" alt="Logo" class="h-14 max-w-[14rem] rounded-lg border border-slate-200 bg-slate-50 object-contain p-1.5">
            </template>
            <p x-show="!logoUrl" class="text-sm text-slate-500"><?= $e($t('settings.logo_empty')) ?></p>
        </div>
        <form @submit.prevent="uploadBranding('logo', $refs.logoInput)" class="mt-4 flex flex-wrap items-center gap-2">
            <input type="file" x-ref="logoInput" accept=".png,.jpg,.jpeg,.webp" :disabled="busyLogo"
                   class="text-sm text-slate-600 file:mr-3 file:rounded-lg file:border-0 file:bg-slate-100 file:px-3 file:py-2 file:text-sm file:font-medium file:text-indigo-700 hover:file:bg-indigo-50">
            <button type="submit" :disabled="busyLogo" class="rounded-lg bg-indigo-600 px-3.5 py-2 text-sm font-medium text-white hover:bg-indigo-700 disabled:opacity-50"><?= $e($t('settings.upload_button')) ?></button>
            <button type="button" x-show="logoUrl" @click="deleteBranding('logo')" :disabled="busyLogo"
                    class="rounded-lg px-3.5 py-2 text-sm text-red-700 ring-1 ring-red-200 hover:bg-red-50 disabled:opacity-50"><?= $e($t('settings.delete_button')) ?></button>
        </form>
    </section>

    <!-- Favicon -->
    <section class="mt-6 rounded-xl bg-white p-5 shadow-sm ring-1 ring-slate-200">
        <h2 class="font-semibold"><?= $e($t('settings.favicon_heading')) ?></h2>
        <p class="mt-1 text-xs text-slate-500"><?= $e($t('settings.favicon_hint')) ?></p>
        <div class="mt-4 flex flex-wrap items-center gap-4">
            <template x-if="faviconUrl">
                <img :src="faviconUrl" alt="Favicon" class="h-12 w-12 rounded-lg border border-slate-200 bg-slate-50 object-contain p-1.5">
            </template>
            <p x-show="!faviconUrl && logoUrl" class="text-sm text-slate-500"><?= $e($t('settings.favicon_fallback')) ?></p>
            <p x-show="!faviconUrl && !logoUrl" class="text-sm text-slate-500"><?= $e($t('settings.favicon_empty')) ?></p>
        </div>
        <form @submit.prevent="uploadBranding('favicon', $refs.faviconInput)" class="mt-4 flex flex-wrap items-center gap-2">
            <input type="file" x-ref="faviconInput" accept=".png,.jpg,.jpeg,.webp,.ico" :disabled="busyFavicon"
                   class="text-sm text-slate-600 file:mr-3 file:rounded-lg file:border-0 file:bg-slate-100 file:px-3 file:py-2 file:text-sm file:font-medium file:text-indigo-700 hover:file:bg-indigo-50">
            <button type="submit" :disabled="busyFavicon" class="rounded-lg bg-indigo-600 px-3.5 py-2 text-sm font-medium text-white hover:bg-indigo-700 disabled:opacity-50"><?= $e($t('settings.upload_button')) ?></button>
            <button type="button" x-show="faviconUrl" @click="deleteBranding('favicon')" :disabled="busyFavicon"
                    class="rounded-lg px-3.5 py-2 text-sm text-red-700 ring-1 ring-red-200 hover:bg-red-50 disabled:opacity-50"><?= $e($t('settings.delete_button')) ?></button>
        </form>
    </section>

    <?php require $app->templatesDir . '/partials/toasts.php'; ?>
</main>
<?php
$layout->footer(true);
