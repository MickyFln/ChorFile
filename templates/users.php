<?php
/** @var ChorFile\View\Layout $layout */
/** @var ChorFile\Core\App $app */
/** @var callable $t */
/** @var callable $e */
/** @var array $user */

$layout->head($t('users.title'), true);
$layout->header($user, 'users');
$layout->appConfig($user);

$permLabels = [
    'can_manage_files'    => [$t('users.perm_files_short'), $t('users.perm_files_long')],
    'can_add_songs'       => [$t('users.perm_songs_short'), $t('users.perm_songs_long')],
    'can_manage_users'    => [$t('users.perm_users_short'), $t('users.perm_users_long')],
    'can_manage_settings' => [$t('users.perm_settings_short'), $t('users.perm_settings_long')],
];
?>
<main x-data="usersApp" x-cloak class="mx-auto w-full max-w-5xl px-4 pb-16 pt-6">
    <h1 class="text-2xl font-bold tracking-tight"><?= $e($t('users.title')) ?></h1>

    <!-- Neuer Benutzer -->
    <form @submit.prevent="createUser()" class="mt-6 rounded-xl bg-white p-5 shadow-sm ring-1 ring-slate-200">
        <h2 class="mb-3 font-semibold"><?= $e($t('users.new_heading')) ?></h2>
        <div class="grid gap-3 sm:grid-cols-2">
            <label class="block">
                <span class="mb-1 block text-sm font-medium text-slate-700"><?= $e($t('users.field_email')) ?> *</span>
                <input type="email" x-model="newUser.email" required maxlength="255" class="w-full rounded-lg px-3 py-2 ring-1 ring-slate-300 focus:outline-none focus:ring-2 focus:ring-indigo-500">
            </label>
            <label class="block">
                <span class="mb-1 block text-sm font-medium text-slate-700"><?= $e($t('users.field_name')) ?></span>
                <input type="text" x-model="newUser.name" maxlength="150" class="w-full rounded-lg px-3 py-2 ring-1 ring-slate-300 focus:outline-none focus:ring-2 focus:ring-indigo-500">
            </label>
        </div>
        <fieldset class="mt-3 flex flex-wrap gap-x-6 gap-y-2 text-sm">
            <legend class="mb-1 text-sm font-medium text-slate-700"><?= $e($t('users.extra_perms')) ?></legend>
            <?php foreach ($permLabels as $perm => [$label, $hint]): ?>
                <label class="inline-flex items-center gap-2" title="<?= $e($hint) ?>">
                    <input type="checkbox" x-model="newUser.<?= $perm ?>" class="h-4 w-4 rounded border-slate-300 text-indigo-600">
                    <?= $e($hint) ?>
                </label>
            <?php endforeach; ?>
        </fieldset>
        <div class="mt-4 flex flex-wrap items-center gap-3">
            <button type="submit" :disabled="creating" class="rounded-lg bg-indigo-600 px-4 py-2 font-medium text-white hover:bg-indigo-700 disabled:opacity-50"><?= $e($t('users.create_button')) ?></button>
            <span class="text-xs text-slate-500"><?= $e($t('users.create_hint')) ?></span>
        </div>
    </form>

    <!-- Benutzersuche -->
    <div class="mt-6 flex flex-col gap-2 sm:flex-row sm:items-center" x-show="!loading && !loadError && users.length">
        <div class="relative flex-1">
            <svg class="pointer-events-none absolute left-3 top-1/2 h-5 w-5 -translate-y-1/2 text-slate-400" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-4.35-4.35M17 11A6 6 0 1 1 5 11a6 6 0 0 1 12 0z"/></svg>
            <input type="search" x-model="query" x-ref="userSearch" placeholder="<?= $e($t('users.search_placeholder')) ?>" aria-label="<?= $e($t('users.search_aria')) ?>"
                   @keydown.escape="query = ''"
                   class="w-full rounded-xl border-0 bg-white py-2.5 pl-10 pr-4 text-sm shadow-sm ring-1 ring-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500">
        </div>
        <div class="flex items-center gap-3 text-sm text-slate-500">
            <span x-text="t('users.count', { filtered: filteredUsers.length, total: users.length })"></span>
            <button type="button" x-show="query" @click="query = ''" class="text-indigo-600 hover:underline"><?= $e($t('common.reset_filters')) ?></button>
        </div>
    </div>

    <!-- Benutzerliste -->
    <div class="mt-3 overflow-hidden rounded-xl bg-white shadow-sm ring-1 ring-slate-200">
        <div x-show="loading" class="p-6 text-center text-slate-500"><?= $e($t('users.loading')) ?></div>
        <div x-show="loadError" class="p-6 text-red-700" x-text="loadError"></div>
        <div class="overflow-x-auto" x-show="!loading && !loadError">
            <table class="min-w-full text-sm">
                <thead class="bg-slate-50 text-left text-xs uppercase tracking-wide text-slate-500">
                    <tr>
                        <th class="px-4 py-3"><?= $e($t('users.col_user')) ?></th>
                        <th class="px-4 py-3"><?= $e($t('users.col_status')) ?></th>
                        <?php foreach ($permLabels as $perm => [$label, $hint]): ?>
                            <th class="px-3 py-3 text-center" title="<?= $e($hint) ?>"><?= $e($label) ?></th>
                        <?php endforeach; ?>
                        <th class="px-4 py-3 text-right"><?= $e($t('users.col_actions')) ?></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    <template x-for="u in filteredUsers" :key="u.id">
                        <tr :class="(u.anonymized || !u.is_active) && 'bg-slate-50 text-slate-500'">
                            <td class="px-4 py-3">
                                <template x-if="!u.anonymized">
                                    <div>
                                        <p class="font-medium text-slate-800" x-text="u.name || '—'"></p>
                                        <p class="text-xs text-slate-500" x-text="u.email"></p>
                                    </div>
                                </template>
                                <template x-if="u.anonymized">
                                    <p class="italic" x-text="t('users.anonymized_label', { id: u.id })"></p>
                                </template>
                            </td>
                            <td class="whitespace-nowrap px-4 py-3">
                                <span class="rounded-full px-2 py-0.5 text-xs font-medium" :class="statusClass(u)" x-text="statusLabel(u)"></span>
                            </td>
                            <?php foreach (array_keys($permLabels) as $perm): ?>
                                <td class="px-3 py-3 text-center">
                                    <input type="checkbox" class="h-4 w-4 rounded border-slate-300 text-indigo-600 disabled:opacity-40"
                                           :checked="u.<?= $perm ?>"
                                           :disabled="u.anonymized || u.busy<?= $perm === 'can_manage_users' ? ' || u.id === APP.userId' : '' ?>"
                                           @change="togglePerm(u, '<?= $perm ?>', $event)"
                                           aria-label="<?= $e($permLabels[$perm][1]) ?>">
                                </td>
                            <?php endforeach; ?>
                            <td class="px-4 py-3">
                                <div class="flex flex-wrap justify-end gap-1.5" x-show="!u.anonymized">
                                    <button type="button" @click="openEdit(u)" :disabled="u.busy" class="rounded-lg px-2.5 py-1.5 text-xs ring-1 ring-slate-200 hover:bg-slate-100"><?= $e($t('common.edit')) ?></button>
                                    <button type="button" x-show="u.is_active" @click="sendLink(u)" :disabled="u.busy" class="rounded-lg px-2.5 py-1.5 text-xs ring-1 ring-slate-200 hover:bg-slate-100"
                                            x-text="u.has_password ? t('users.send_reset') : t('users.resend_invite')"></button>
                                    <button type="button" x-show="u.id !== APP.userId" @click="toggleActive(u)" :disabled="u.busy"
                                            class="rounded-lg px-2.5 py-1.5 text-xs ring-1"
                                            :class="u.is_active ? 'text-amber-700 ring-amber-200 hover:bg-amber-50' : 'text-emerald-700 ring-emerald-200 hover:bg-emerald-50'"
                                            x-text="u.is_active ? t('users.deactivate') : t('users.activate')"></button>
                                    <button type="button" x-show="!u.is_active" @click="anonymize(u)" :disabled="u.busy"
                                            class="rounded-lg px-2.5 py-1.5 text-xs text-red-700 ring-1 ring-red-200 hover:bg-red-50"><?= $e($t('users.anonymize')) ?></button>
                                </div>
                            </td>
                        </tr>
                    </template>
                    <tr x-show="users.length > 0 && filteredUsers.length === 0">
                        <td colspan="<?= 3 + count($permLabels) ?>" class="px-4 py-8 text-center text-slate-500"><?= $e($t('users.no_results')) ?></td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>
    <p class="mt-3 text-xs text-slate-500"><?= $e($t('users.anonymize_hint')) ?></p>

    <!-- Modal: Benutzer bearbeiten -->
    <div x-show="editModal.open" x-transition.opacity class="fixed inset-0 z-40 flex items-end justify-center bg-slate-900/50 p-4 sm:items-center"
         @keydown.escape.window="editModal.open = false" @click.self="editModal.open = false">
        <form @submit.prevent="saveEdit()" class="w-full max-w-md rounded-xl bg-white p-6 shadow-xl">
            <h2 class="mb-4 text-lg font-semibold"><?= $e($t('users.edit_modal_title')) ?></h2>
            <div class="space-y-3">
                <label class="block">
                    <span class="mb-1 block text-sm font-medium text-slate-700"><?= $e($t('users.field_email')) ?> *</span>
                    <input type="email" x-model="editModal.email" required maxlength="255" class="w-full rounded-lg px-3 py-2 ring-1 ring-slate-300 focus:outline-none focus:ring-2 focus:ring-indigo-500">
                </label>
                <label class="block">
                    <span class="mb-1 block text-sm font-medium text-slate-700"><?= $e($t('users.field_name')) ?></span>
                    <input type="text" x-model="editModal.name" maxlength="150" class="w-full rounded-lg px-3 py-2 ring-1 ring-slate-300 focus:outline-none focus:ring-2 focus:ring-indigo-500">
                </label>
            </div>
            <div class="mt-6 flex justify-end gap-2">
                <button type="button" @click="editModal.open = false" class="rounded-lg px-4 py-2 text-slate-700 ring-1 ring-slate-200 hover:bg-slate-50"><?= $e($t('common.cancel')) ?></button>
                <button type="submit" :disabled="editModal.busy" class="rounded-lg bg-indigo-600 px-4 py-2 font-medium text-white hover:bg-indigo-700 disabled:opacity-50"><?= $e($t('common.save')) ?></button>
            </div>
        </form>
    </div>

    <?php require $app->templatesDir . '/partials/toasts.php'; ?>
</main>
<?php
$layout->footer(true);
