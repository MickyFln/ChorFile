<?php
/** @var ChorFile\View\Layout $layout */
/** @var ChorFile\Core\App $app */
/** @var callable $t */
/** @var callable $e */
/** @var string $token */
/** @var ?array $tokenData */
/** @var ?string $error */
/** @var ?string $success */
/** @var bool $requestDone */
/** @var bool $passwordSet */

use ChorFile\Service\AuthService;

$isInvite = $tokenData && $tokenData['type'] === 'invite';
$layout->head($isInvite ? $t('reset.invite_title') : $t('reset.title'));

if ($passwordSet) {
    $layout->authCardStart($t('reset.saved_heading'));
    $layout->alert($t('reset.saved_message'), 'success');
    echo '<a href="' . $e($app->path('/')) . '" class="block w-full rounded-lg bg-indigo-600 px-4 py-2.5 text-center font-medium text-white hover:bg-indigo-700">' . $e($t('common.go_to_login')) . '</a>';
    $layout->authCardEnd();
} elseif ($token !== '' && !$tokenData) {
    $layout->authCardStart($t('reset.invalid_heading'));
    $layout->alert($error ?? $t('reset.invalid_message'));
    echo '<a href="' . $e($app->path('/reset')) . '" class="block w-full rounded-lg bg-indigo-600 px-4 py-2.5 text-center font-medium text-white hover:bg-indigo-700">' . $e($t('reset.request_new')) . '</a>';
    echo '<a href="' . $e($app->path('/')) . '" class="mt-3 block text-center text-sm text-indigo-600 hover:underline">' . $e($t('common.go_to_login')) . '</a>';
    $layout->authCardEnd();
} elseif ($tokenData) {
    $layout->authCardStart($isInvite ? $t('reset.invite_heading') : $t('reset.set_heading'));
    $layout->alert($error);
    ?>
    <form method="post" action="<?= $e($app->path('/reset')) ?>" class="space-y-4">
        <?= $layout->csrfField() ?>
        <input type="hidden" name="action" value="set">
        <input type="hidden" name="token" value="<?= $e($token) ?>">
        <div>
            <label class="mb-1 block text-sm font-medium text-slate-700"><?= $e($t('auth.email')) ?></label>
            <input type="email" value="<?= $e($tokenData['email']) ?>" autocomplete="username" readonly
                   class="w-full rounded-lg border-slate-300 bg-slate-50 px-3 py-2 text-slate-500 ring-1 ring-slate-200">
        </div>
        <div>
            <label for="password" class="mb-1 block text-sm font-medium text-slate-700"><?= $e($t('reset.new_password')) ?></label>
            <input id="password" name="password" type="password" required minlength="<?= AuthService::PASSWORD_MIN_LENGTH ?>"
                   maxlength="<?= AuthService::PASSWORD_MAX_LENGTH ?>" autocomplete="new-password" autofocus
                   class="w-full rounded-lg px-3 py-2 ring-1 ring-slate-300 focus:outline-none focus:ring-2 focus:ring-indigo-500">
            <p class="mt-1 text-xs text-slate-500"><?= $e($t('reset.password_hint', ['min' => AuthService::PASSWORD_MIN_LENGTH])) ?></p>
        </div>
        <div>
            <label for="password_confirm" class="mb-1 block text-sm font-medium text-slate-700"><?= $e($t('reset.password_confirm')) ?></label>
            <input id="password_confirm" name="password_confirm" type="password" required minlength="<?= AuthService::PASSWORD_MIN_LENGTH ?>"
                   maxlength="<?= AuthService::PASSWORD_MAX_LENGTH ?>" autocomplete="new-password"
                   class="w-full rounded-lg px-3 py-2 ring-1 ring-slate-300 focus:outline-none focus:ring-2 focus:ring-indigo-500">
        </div>
        <button type="submit" class="w-full rounded-lg bg-indigo-600 px-4 py-2.5 font-medium text-white hover:bg-indigo-700"><?= $e($t('reset.save_button')) ?></button>
    </form>
    <?php
    $layout->authCardEnd();
} else {
    $layout->authCardStart($t('reset.request_heading'));
    $layout->alert($error);
    $layout->alert($success, 'success');
    if (!$requestDone) {
        ?>
        <p class="mb-4 text-sm text-slate-600"><?= $e($t('reset.request_intro')) ?></p>
        <form method="post" action="<?= $e($app->path('/reset')) ?>" class="space-y-4">
            <?= $layout->csrfField() ?>
            <input type="hidden" name="action" value="request">
            <div>
                <label for="email" class="mb-1 block text-sm font-medium text-slate-700"><?= $e($t('auth.email')) ?></label>
                <input id="email" name="email" type="email" required autocomplete="email" autofocus
                       class="w-full rounded-lg px-3 py-2 ring-1 ring-slate-300 focus:outline-none focus:ring-2 focus:ring-indigo-500">
            </div>
            <button type="submit" class="w-full rounded-lg bg-indigo-600 px-4 py-2.5 font-medium text-white hover:bg-indigo-700"><?= $e($t('reset.request_button')) ?></button>
        </form>
        <?php
    }
    echo '<a href="' . $e($app->path('/')) . '" class="mt-4 block text-center text-sm text-indigo-600 hover:underline">' . $e($t('common.back_to_login')) . '</a>';
    $layout->authCardEnd();
}

$layout->footer();
