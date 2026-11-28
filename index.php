<?php
/**
 * Login-Screen bzw. Hauptansicht (Liederliste mit Live-Suche).
 */

declare(strict_types=1);

require __DIR__ . '/src/bootstrap.php';
require __DIR__ . '/src/layout.php';

$error = null;
$email = '';
$remember = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    if (!csrf_verify()) {
        $error = 'Die Sitzung ist abgelaufen. Bitte versuche es erneut.';
    } elseif ($action === 'logout') {
        logout_user();
        redirect('index.php');
    } elseif ($action === 'login') {
        $email = trim((string) ($_POST['email'] ?? ''));
        $remember = !empty($_POST['remember']);
        $error = attempt_login($email, (string) ($_POST['password'] ?? ''), $remember);
        if ($error === null) {
            redirect('index.php');
        }
    }
}

$user = current_user();

// --- Login ---------------------------------------------------------------------------
if ($user === null) {
    render_head('Anmelden');
    render_auth_card_start('Bitte melde dich an');
    render_alert($error);
    ?>
    <form method="post" action="index.php" class="space-y-4">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="login">
        <div>
            <label for="email" class="mb-1 block text-sm font-medium text-slate-700">E-Mail-Adresse</label>
            <input id="email" name="email" type="email" required autocomplete="username" value="<?= e($email) ?>" <?= $email === '' ? 'autofocus' : '' ?>
                   class="w-full rounded-lg px-3 py-2 ring-1 ring-slate-300 focus:outline-none focus:ring-2 focus:ring-indigo-500">
        </div>
        <div>
            <label for="password" class="mb-1 block text-sm font-medium text-slate-700">Passwort</label>
            <input id="password" name="password" type="password" required autocomplete="current-password" <?= $email !== '' ? 'autofocus' : '' ?>
                   class="w-full rounded-lg px-3 py-2 ring-1 ring-slate-300 focus:outline-none focus:ring-2 focus:ring-indigo-500">
        </div>
        <label class="flex items-center gap-2 text-sm text-slate-600 select-none">
            <input type="checkbox" name="remember" value="1" <?= $remember ? 'checked' : '' ?>
                   class="h-4 w-4 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500">
            <span>Angemeldet bleiben <span class="text-slate-400">(30 Tage)</span></span>
        </label>
        <button type="submit" class="w-full rounded-lg bg-indigo-600 px-4 py-2.5 font-medium text-white hover:bg-indigo-700">Anmelden</button>
    </form>
    <a href="reset.php" class="mt-4 block text-center text-sm text-indigo-600 hover:underline">Passwort vergessen?</a>
    <?php
    render_auth_card_end();
    render_footer();
    exit;
}

// --- Hauptansicht --------------------------------------------------------------------
render_head('Lieder');
render_header($user, 'songs');
render_app_config($user);
$accept = implode(',', array_map(static fn(string $ext): string => '.' . $ext, allowed_extensions()));
?>
<main x-data="songsApp" x-cloak class="mx-auto max-w-5xl px-4 pb-16 pt-6">

    <!-- Suche & Aktionen -->
    <div class="flex flex-col gap-3 sm:flex-row sm:items-center">
        <div class="relative flex-1">
            <svg class="pointer-events-none absolute left-3 top-1/2 h-5 w-5 -translate-y-1/2 text-slate-400" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-4.35-4.35M17 11A6 6 0 1 1 5 11a6 6 0 0 1 12 0z"/></svg>
            <input type="search" x-model="query" x-ref="search" placeholder="Suche nach Titel, Interpret, Arrangeur oder Tag …" aria-label="Lieder durchsuchen"
                   @keydown.escape="query = ''"
                   class="w-full rounded-xl border-0 bg-white py-3 pl-10 pr-4 text-base shadow-sm ring-1 ring-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500">
        </div>
        <template x-if="APP.perms.addSongs">
            <button type="button" @click="openSongModal()" class="whitespace-nowrap rounded-xl bg-indigo-600 px-4 py-3 font-medium text-white shadow-sm hover:bg-indigo-700">+ Neues Lied</button>
        </template>
    </div>

    <!-- Tag-Filter -->
    <div class="mt-3 flex flex-wrap items-center gap-2 text-sm" x-show="allTags.length">
        <span class="text-slate-500">Tags:</span>
        <template x-for="tag in allTags" :key="tag">
            <button type="button" @click="toggleTag(tag)"
                    :class="activeTag === tag ? 'bg-indigo-600 text-white ring-indigo-600' : 'bg-white text-slate-700 ring-slate-200 hover:bg-indigo-50'"
                    class="rounded-full px-3 py-1 ring-1" x-text="tag"></button>
        </template>
        <button type="button" x-show="activeTag || query" @click="activeTag = null; query = ''" class="ml-1 text-indigo-600 hover:underline">Filter zurücksetzen</button>
    </div>

    <p class="mt-4 text-sm text-slate-500" x-show="!loading && songs.length">
        <span x-text="filteredSongs.length"></span> von <span x-text="songs.length"></span> Liedern
    </p>

    <!-- Zustände -->
    <div x-show="loading" class="mt-10 text-center text-slate-500">Lieder werden geladen …</div>
    <div x-show="loadError" class="mt-6 rounded-lg bg-red-50 p-4 text-red-800 ring-1 ring-red-200">
        <span x-text="loadError"></span>
        <button type="button" class="ml-2 underline" @click="loadSongs()">Erneut versuchen</button>
    </div>
    <div x-show="!loading && !loadError && songs.length === 0" class="mt-10 text-center text-slate-500">Noch keine Lieder vorhanden.</div>
    <div x-show="!loading && songs.length > 0 && filteredSongs.length === 0" class="mt-10 text-center text-slate-500">Keine Lieder gefunden.</div>

    <!-- Liederliste -->
    <ul class="mt-2 space-y-3">
        <template x-for="song in filteredSongs" :key="song.id">
            <li class="overflow-hidden rounded-xl bg-white shadow-sm ring-1 ring-slate-200">
                <!-- Kopf -->
                <div class="flex cursor-pointer items-start gap-3 p-4 hover:bg-slate-50" @click="toggleOpen(song.id)">
                    <div class="min-w-0 flex-1">
                        <button type="button" class="text-left text-lg font-semibold leading-snug text-slate-900 focus:outline-none focus-visible:underline"
                                :aria-expanded="isOpen(song.id)" x-text="song.title"></button>
                        <p class="text-sm text-slate-500" x-show="song.artist || song.arranger">
                            <span x-text="song.artist"></span><span x-show="song.artist && song.arranger"> · </span><span x-show="song.arranger" x-text="'Arr.: ' + song.arranger"></span>
                        </p>
                        <div class="mt-2 flex flex-wrap gap-1.5" x-show="song.tagList.length">
                            <template x-for="tag in song.tagList" :key="tag">
                                <button type="button" @click.stop="toggleTag(tag)"
                                        :class="activeTag === tag ? 'bg-indigo-600 text-white' : 'bg-indigo-50 text-indigo-700 hover:bg-indigo-100'"
                                        class="rounded-full px-2.5 py-0.5 text-xs font-medium" x-text="tag"></button>
                            </template>
                        </div>
                    </div>
                    <span class="mt-1 whitespace-nowrap rounded-full bg-slate-100 px-2 py-0.5 text-xs text-slate-600"
                          x-text="song.files.length + (song.files.length === 1 ? ' Datei' : ' Dateien')"></span>
                    <svg class="mt-1 h-5 w-5 flex-none text-slate-400 transition-transform" :class="isOpen(song.id) && 'rotate-180'" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7"/></svg>
                </div>

                <!-- Inhalt -->
                <div x-show="isOpen(song.id)" x-transition.opacity class="border-t border-slate-100 px-4 pb-4 pt-3">
                    <div class="flex flex-wrap items-center gap-2">
                        <a :href="'download.php?song_id=' + song.id + '&zip=1'" x-show="song.files.length"
                           class="inline-flex items-center gap-1.5 rounded-lg bg-indigo-600 px-3 py-2 text-sm font-medium text-white hover:bg-indigo-700">
                            <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4"/></svg>
                            Alle als ZIP herunterladen
                        </a>
                        <template x-if="APP.perms.addSongs">
                            <div class="ml-auto flex gap-2">
                                <button type="button" @click="openSongModal(song)" class="rounded-lg px-3 py-2 text-sm text-slate-700 ring-1 ring-slate-200 hover:bg-slate-50">Bearbeiten</button>
                                <button type="button" @click="deleteSong(song)" class="rounded-lg px-3 py-2 text-sm text-red-700 ring-1 ring-red-200 hover:bg-red-50">Löschen</button>
                            </div>
                        </template>
                    </div>

                    <!-- Dateiliste -->
                    <p x-show="!song.files.length" class="mt-3 text-sm text-slate-500">Noch keine Dateien vorhanden.</p>
                    <ul class="mt-3 divide-y divide-slate-100" x-show="song.files.length">
                        <template x-for="file in song.files" :key="file.id">
                            <li class="flex items-center gap-3 py-2">
                                <span class="flex h-9 w-9 flex-none items-center justify-center rounded-lg"
                                      :class="{ 'bg-red-50 text-red-600': fileKind(file) === 'pdf', 'bg-emerald-50 text-emerald-600': fileKind(file) === 'audio', 'bg-slate-100 text-slate-500': fileKind(file) === 'other' }">
                                    <svg x-show="fileKind(file) === 'pdf'" class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.59a1 1 0 01.7.3l5.42 5.4a1 1 0 01.29.71V19a2 2 0 01-2 2z"/></svg>
                                    <svg x-show="fileKind(file) === 'audio'" class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M9 19V6l12-3v13M9 19c0 1.1-1.34 2-3 2s-3-.9-3-2 1.34-2 3-2 3 .9 3 2zm12-3c0 1.1-1.34 2-3 2s-3-.9-3-2 1.34-2 3-2 3 .9 3 2z"/></svg>
                                    <svg x-show="fileKind(file) === 'other'" class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M7 21h10a2 2 0 002-2V9.41a1 1 0 00-.29-.7l-5.42-5.42A1 1 0 0012.59 3H7a2 2 0 00-2 2v14a2 2 0 002 2z"/></svg>
                                </span>
                                <div class="min-w-0 flex-1">
                                    <p class="truncate font-medium text-slate-800" x-text="file.display_name" :title="file.original_filename"></p>
                                    <p class="text-xs text-slate-500"><span class="uppercase" x-text="file.ext"></span> · <span x-text="formatSize(file.file_size)"></span></p>
                                </div>
                                <a :href="'download.php?file_id=' + file.id" class="rounded-lg p-2 text-indigo-600 hover:bg-indigo-50" title="Herunterladen" aria-label="Herunterladen">
                                    <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4"/></svg>
                                </a>
                                <template x-if="APP.perms.manageFiles">
                                    <div class="flex">
                                        <button type="button" @click="openRenameModal(file)" class="rounded-lg p-2 text-slate-500 hover:bg-slate-100" title="Umbenennen" aria-label="Umbenennen">
                                            <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M15.23 5.23l3.54 3.54M4 20h4l10.5-10.5a2.5 2.5 0 00-3.54-3.54L4 16.5V20z"/></svg>
                                        </button>
                                        <button type="button" @click="deleteFile(file)" class="rounded-lg p-2 text-red-500 hover:bg-red-50" title="Löschen" aria-label="Löschen">
                                            <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M19 7l-.87 12.14A2 2 0 0116.14 21H7.86a2 2 0 01-2-1.86L5 7m5 4v6m4-6v6M15 7V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/></svg>
                                        </button>
                                    </div>
                                </template>
                            </li>
                        </template>
                    </ul>

                    <!-- Upload -->
                    <template x-if="APP.perms.manageFiles && uploads[song.id]">
                        <form class="mt-4 rounded-lg bg-slate-50 p-3 ring-1 ring-slate-200" @submit.prevent="uploadFiles(song.id)">
                            <p class="mb-2 text-sm font-medium text-slate-700">Dateien hinzufügen</p>
                            <div class="flex flex-col gap-2 sm:flex-row">
                                <input type="file" multiple accept="<?= e($accept) ?>" @change="selectFiles(song.id, $event)" :disabled="uploads[song.id].busy"
                                       class="block w-full text-sm text-slate-600 file:mr-3 file:rounded-lg file:border-0 file:bg-white file:px-3 file:py-2 file:text-sm file:font-medium file:text-indigo-700 file:ring-1 file:ring-slate-200 hover:file:bg-indigo-50">
                                <input type="text" x-model="uploads[song.id].displayName" maxlength="255" :disabled="uploads[song.id].busy || uploads[song.id].count > 1"
                                       :placeholder="uploads[song.id].count > 1 ? 'Anzeigename = Dateiname' : 'Anzeigename (optional)'"
                                       class="w-full rounded-lg px-3 py-2 text-sm ring-1 ring-slate-300 focus:outline-none focus:ring-2 focus:ring-indigo-500 disabled:bg-slate-100 sm:w-56">
                                <button type="submit" :disabled="uploads[song.id].busy || !uploads[song.id].count"
                                        class="whitespace-nowrap rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700 disabled:cursor-not-allowed disabled:opacity-50">Hochladen</button>
                            </div>
                            <div x-show="uploads[song.id].busy" class="mt-3">
                                <p class="mb-1 text-xs text-slate-600" x-text="uploads[song.id].status"></p>
                                <div class="h-2 overflow-hidden rounded-full bg-slate-200">
                                    <div class="h-full bg-indigo-600 transition-all" :style="'width:' + uploads[song.id].progress + '%'"></div>
                                </div>
                            </div>
                            <p class="mt-2 text-xs text-slate-500">Erlaubt: <?= e(implode(', ', allowed_extensions())) ?> · max. <?= e(format_bytes(max_upload_bytes())) ?> pro Datei</p>
                        </form>
                    </template>
                </div>
            </li>
        </template>
    </ul>

    <!-- Modal: Lied anlegen/bearbeiten -->
    <div x-show="songModal.open" x-transition.opacity class="fixed inset-0 z-40 flex items-end justify-center bg-slate-900/50 p-4 sm:items-center" @keydown.escape.window="songModal.open = false" @click.self="songModal.open = false">
        <form @submit.prevent="saveSong()" class="w-full max-w-lg rounded-xl bg-white p-6 shadow-xl">
            <h2 class="mb-4 text-lg font-semibold" x-text="songModal.id ? 'Lied bearbeiten' : 'Neues Lied'"></h2>
            <div class="space-y-3">
                <label class="block">
                    <span class="mb-1 block text-sm font-medium text-slate-700">Titel *</span>
                    <input type="text" x-model="songModal.title" x-ref="songTitle" required maxlength="255" class="w-full rounded-lg px-3 py-2 ring-1 ring-slate-300 focus:outline-none focus:ring-2 focus:ring-indigo-500">
                </label>
                <label class="block">
                    <span class="mb-1 block text-sm font-medium text-slate-700">Interpret / Komponist</span>
                    <input type="text" x-model="songModal.artist" maxlength="255" class="w-full rounded-lg px-3 py-2 ring-1 ring-slate-300 focus:outline-none focus:ring-2 focus:ring-indigo-500">
                </label>
                <label class="block">
                    <span class="mb-1 block text-sm font-medium text-slate-700">Arrangeur</span>
                    <input type="text" x-model="songModal.arranger" maxlength="255" class="w-full rounded-lg px-3 py-2 ring-1 ring-slate-300 focus:outline-none focus:ring-2 focus:ring-indigo-500">
                </label>
                <label class="block">
                    <span class="mb-1 block text-sm font-medium text-slate-700">Tags</span>
                    <input type="text" x-model="songModal.tags" maxlength="255" placeholder="z. B. Konzert 2024, Weihnachten" class="w-full rounded-lg px-3 py-2 ring-1 ring-slate-300 focus:outline-none focus:ring-2 focus:ring-indigo-500">
                    <span class="mt-1 block text-xs text-slate-500">Mehrere Tags durch Komma trennen.</span>
                </label>
            </div>
            <div class="mt-6 flex justify-end gap-2">
                <button type="button" @click="songModal.open = false" class="rounded-lg px-4 py-2 text-slate-700 ring-1 ring-slate-200 hover:bg-slate-50">Abbrechen</button>
                <button type="submit" :disabled="songModal.busy" class="rounded-lg bg-indigo-600 px-4 py-2 font-medium text-white hover:bg-indigo-700 disabled:opacity-50">Speichern</button>
            </div>
        </form>
    </div>

    <!-- Modal: Datei umbenennen -->
    <div x-show="renameModal.open" x-transition.opacity class="fixed inset-0 z-40 flex items-end justify-center bg-slate-900/50 p-4 sm:items-center" @keydown.escape.window="renameModal.open = false" @click.self="renameModal.open = false">
        <form @submit.prevent="saveRename()" class="w-full max-w-md rounded-xl bg-white p-6 shadow-xl">
            <h2 class="mb-1 text-lg font-semibold">Datei umbenennen</h2>
            <p class="mb-4 truncate text-sm text-slate-500" x-text="'Datei: ' + renameModal.original"></p>
            <label class="block">
                <span class="mb-1 block text-sm font-medium text-slate-700">Anzeigename</span>
                <input type="text" x-model="renameModal.name" x-ref="renameInput" required maxlength="255" class="w-full rounded-lg px-3 py-2 ring-1 ring-slate-300 focus:outline-none focus:ring-2 focus:ring-indigo-500">
            </label>
            <div class="mt-6 flex justify-end gap-2">
                <button type="button" @click="renameModal.open = false" class="rounded-lg px-4 py-2 text-slate-700 ring-1 ring-slate-200 hover:bg-slate-50">Abbrechen</button>
                <button type="submit" :disabled="renameModal.busy" class="rounded-lg bg-indigo-600 px-4 py-2 font-medium text-white hover:bg-indigo-700 disabled:opacity-50">Speichern</button>
            </div>
        </form>
    </div>

    <?php require __DIR__ . '/src/toasts.php'; ?>
</main>
<?php
render_footer(true);
