<?php
/** @var ChorFile\View\Layout $layout */
/** @var ChorFile\Core\App $app */
/** @var callable $t */
/** @var callable $e */
/** @var ?string $error */
/** @var string $email */
/** @var bool $remember */

use ChorFile\Service\AuthService;

$layout->head($t('auth.login_title'));
$layout->authCardStart($t('auth.login_heading'));
$layout->alert($error);
?>
<form method="post" action="<?= $e($app->path('/login')) ?>" class="space-y-4">
    <?= $layout->csrfField() ?>
    <div>
        <label for="email" class="mb-1 block text-sm font-medium text-slate-700"><?= $e($t('auth.email')) ?></label>
        <input id="email" name="email" type="email" required autocomplete="username" value="<?= $e($email) ?>" <?= $email === '' ? 'autofocus' : '' ?>
               class="w-full rounded-lg px-3 py-2 ring-1 ring-slate-300 focus:outline-none focus:ring-2 focus:ring-indigo-500">
    </div>
    <div>
        <label for="password" class="mb-1 block text-sm font-medium text-slate-700"><?= $e($t('auth.password')) ?></label>
        <input id="password" name="password" type="password" required autocomplete="current-password" <?= $email !== '' ? 'autofocus' : '' ?>
               class="w-full rounded-lg px-3 py-2 ring-1 ring-slate-300 focus:outline-none focus:ring-2 focus:ring-indigo-500">
    </div>
    <label class="flex select-none items-center gap-2 text-sm text-slate-600">
        <input type="checkbox" name="remember" value="1" <?= $remember ? 'checked' : '' ?>
               class="h-4 w-4 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500">
        <span><?= $e($t('auth.remember_me')) ?> <span class="text-slate-400"><?= $e($t('auth.remember_days', ['days' => AuthService::REMEMBER_DAYS])) ?></span></span>
    </label>
    <button type="submit" class="w-full rounded-lg bg-indigo-600 px-4 py-2.5 font-medium text-white hover:bg-indigo-700"><?= $e($t('auth.login_button')) ?></button>
</form>
<a href="<?= $e($app->path('/reset')) ?>" class="mt-4 block text-center text-sm text-indigo-600 hover:underline"><?= $e($t('auth.forgot_password')) ?></a>
<?php
$layout->authCardEnd();
$layout->footer();
