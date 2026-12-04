<?php
/** @var ChorFile\View\Layout $layout */
/** @var ChorFile\Core\App $app */
/** @var callable $t */
/** @var callable $e */
/** @var array $user */

use ChorFile\Core\App;

$layout->head($t('songs.title'), true);
$layout->header($user, 'songs');
$layout->appConfig($user);
$accept = implode(',', array_map(static fn(string $ext): string => '.' . $ext, $app->allowedExtensions()));
?>
<main x-data="songsApp" x-cloak class="mx-auto w-full max-w-5xl px-4 pb-16 pt-6">

    <!-- Suche & Aktionen -->
    <div class="flex flex-col gap-3 sm:flex-row sm:items-center">
        <div class="relative flex-1">
            <svg class="pointer-events-none absolute left-3 top-1/2 h-5 w-5 -translate-y-1/2 text-slate-400" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-4.35-4.35M17 11A6 6 0 1 1 5 11a6 6 0 0 1 12 0z"/></svg>
            <input type="search" x-model="query" x-ref="search" placeholder="<?= $e($t('songs.search_placeholder')) ?>" aria-label="<?= $e($t('songs.search_aria')) ?>"
                   @keydown.escape="query = ''"
                   class="w-full rounded-xl border-0 bg-white py-3 pl-10 pr-4 text-base shadow-sm ring-1 ring-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500">
        </div>
        <template x-if="APP.perms.addSongs">
            <button type="button" @click="openSongModal()" class="whitespace-nowrap rounded-xl bg-indigo-600 px-4 py-3 font-medium text-white shadow-sm hover:bg-indigo-700"><?= $e($t('songs.new_button')) ?></button>
        </template>
    </div>

    <!-- Tag-Filter -->
    <div class="mt-3 flex flex-wrap items-center gap-2 text-sm" x-show="allTags.length">
        <span class="text-slate-500"><?= $e($t('songs.tags_label')) ?></span>
        <template x-for="tag in allTags" :key="tag">
            <button type="button" @click="toggleTag(tag)"
                    :class="activeTag === tag ? 'bg-indigo-600 text-white ring-indigo-600' : 'bg-white text-slate-700 ring-slate-200 hover:bg-indigo-50'"
                    class="rounded-full px-3 py-1 ring-1" x-text="tag"></button>
        </template>
        <button type="button" x-show="activeTag || query" @click="activeTag = null; query = ''" class="ml-1 text-indigo-600 hover:underline"><?= $e($t('common.reset_filters')) ?></button>
    </div>

    <p class="mt-4 text-sm text-slate-500" x-show="!loading && songs.length" x-text="t('songs.count', { filtered: filteredSongs.length, total: songs.length })"></p>

    <!-- Zustände -->
    <div x-show="loading" class="mt-10 text-center text-slate-500"><?= $e($t('songs.loading')) ?></div>
    <div x-show="loadError" class="mt-6 rounded-lg bg-red-50 p-4 text-red-800 ring-1 ring-red-200">
        <span x-text="loadError"></span>
        <button type="button" class="ml-2 underline" @click="loadSongs()"><?= $e($t('common.retry')) ?></button>
    </div>
    <div x-show="!loading && !loadError && songs.length === 0" class="mt-10 text-center text-slate-500"><?= $e($t('songs.empty')) ?></div>
    <div x-show="!loading && songs.length > 0 && filteredSongs.length === 0" class="mt-10 text-center text-slate-500"><?= $e($t('songs.no_results')) ?></div>

    <!-- Liederliste -->
    <ul class="mt-2 space-y-3">
        <template x-for="song in filteredSongs" :key="song.id">
            <li class="overflow-hidden rounded-xl bg-white shadow-sm ring-1 ring-slate-200">
                <!-- Kopf -->
                <div class="flex cursor-pointer items-start gap-3 p-4 hover:bg-slate-50" @click="toggleOpen(song.id)">
                    <div class="min-w-0 flex-1">
                        <button type="button" class="text-left text-lg font-semibold leading-snug text-slate-900 focus:outline-none focus-visible:underline"
                                :aria-expanded="isOpen(song.id)" x-text="song.title"></button>
                        <p class="text-sm text-slate-500" x-show="song.artist || songSummaryArranger(song)">
                            <span x-text="song.artist"></span><span x-show="song.artist && songSummaryArranger(song)"> · </span><span x-show="songSummaryArranger(song)" x-text="t('songs.arranger_prefix', { name: songSummaryArranger(song) })"></span>
                        </p>
                        <div class="mt-2 flex flex-wrap gap-1.5" x-show="song.tagList.length">
                            <template x-for="tag in song.tagList" :key="tag">
                                <button type="button" @click.stop="toggleTag(tag)"
                                        :class="activeTag === tag ? 'bg-indigo-600 text-white' : 'bg-indigo-50 text-indigo-700 hover:bg-indigo-100'"
                                        class="rounded-full px-2.5 py-0.5 text-xs font-medium" x-text="tag"></button>
                            </template>
                        </div>
                    </div>
                    <div class="mt-1 flex flex-col items-end gap-1 sm:flex-row sm:items-center">
                        <span x-show="song.variants.length > 1" class="whitespace-nowrap rounded-full bg-indigo-50 px-2 py-0.5 text-xs font-medium text-indigo-700"
                              x-text="countLabel(song.variants.length, 'songs.variant_singular', 'songs.variant_plural')"></span>
                        <span class="whitespace-nowrap rounded-full bg-slate-100 px-2 py-0.5 text-xs text-slate-600"
                              x-text="countLabel(song.total_files, 'songs.file_singular', 'songs.file_plural')"></span>
                    </div>
                    <svg class="mt-1 h-5 w-5 flex-none text-slate-400 transition-transform" :class="isOpen(song.id) && 'rotate-180'" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7"/></svg>
                </div>

                <!-- Aufgeklappter Inhalt -->
                <div x-show="isOpen(song.id)" x-transition.opacity class="border-t border-slate-100 px-4 pb-4 pt-3">
                    <!-- Lied-Aktionen oben -->
                    <div class="flex flex-wrap items-center gap-2">
                        <a :href="appPath('/download/song/' + song.id + '/zip')" x-show="song.variants.length > 1 && song.total_files > 0"
                           class="inline-flex items-center gap-1.5 rounded-lg bg-slate-100 px-3 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-200">
                            <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4"/></svg>
                            <?= $e($t('songs.zip_all')) ?>
                        </a>
                        <template x-if="APP.perms.addSongs">
                            <div class="ml-auto flex flex-wrap gap-2">
                                <button type="button" x-show="song.variants.length === 1" @click="openVariantModal(song)"
                                        class="rounded-lg px-3 py-1.5 text-xs font-medium text-indigo-700 ring-1 ring-indigo-200 hover:bg-indigo-50"><?= $e($t('variants.add_button')) ?></button>
                                <button type="button" @click="openSongModal(song)"
                                        class="rounded-lg px-3 py-1.5 text-xs text-slate-700 ring-1 ring-slate-200 hover:bg-slate-50"><?= $e($t('common.edit')) ?></button>
                                <button type="button" @click="deleteSong(song)"
                                        class="rounded-lg px-3 py-1.5 text-xs text-red-700 ring-1 ring-red-200 hover:bg-red-50"><?= $e($t('common.delete')) ?></button>
                            </div>
                        </template>
                    </div>

                    <!-- Varianten-Tabs (ab 2 Varianten) -->
                    <div x-show="song.variants.length > 1" class="mt-3 flex flex-wrap items-center gap-1.5 border-b border-slate-200 pb-2">
                        <template x-for="v in song.variants" :key="v.id">
                            <button type="button" @click="selectVariant(song.id, v.id)"
                                    :class="activeVariant(song) && activeVariant(song).id === v.id
                                        ? 'bg-indigo-600 text-white shadow-sm'
                                        : 'bg-slate-100 text-slate-700 hover:bg-slate-200'"
                                    class="inline-flex items-center gap-1 rounded-lg px-3 py-1.5 text-sm font-medium transition-colors">
                                <span x-text="v.name"></span>
                                <span x-show="v.is_default" aria-label="Default">★</span>
                            </button>
                        </template>
                        <template x-if="APP.perms.addSongs">
                            <button type="button" @click="openVariantModal(song)"
                                    class="rounded-lg px-2.5 py-1.5 text-xs font-medium text-indigo-700 ring-1 ring-indigo-200 hover:bg-indigo-50"><?= $e($t('variants.add_button')) ?></button>
                        </template>
                    </div>

                    <!-- Aktive Variante -->
                    <template x-if="activeVariant(song)">
                        <div class="mt-3">
                            <div class="flex flex-wrap items-center gap-2 rounded-lg bg-slate-50 px-3 py-2">
                                <div class="min-w-0 flex-1 text-sm">
                                    <span x-show="song.variants.length > 1" class="font-semibold text-slate-800" x-text="activeVariant(song).name"></span>
                                    <span x-show="song.variants.length > 1 && activeVariant(song).arranger" class="text-slate-400"> · </span>
                                    <span x-show="activeVariant(song).arranger" class="text-slate-600" x-text="t('songs.arranger_prefix', { name: activeVariant(song).arranger })"></span>
                                </div>
                                <a :href="appPath('/download/variant/' + activeVariant(song).id + '/zip')" x-show="activeVariant(song).files.length"
                                   class="inline-flex items-center gap-1.5 rounded-lg bg-indigo-600 px-3 py-1.5 text-xs font-medium text-white hover:bg-indigo-700">
                                    <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4"/></svg>
                                    <?= $e($t('songs.zip_variant')) ?>
                                </a>
                                <template x-if="APP.perms.addSongs">
                                    <div class="flex gap-1.5">
                                        <button type="button" @click="openVariantModal(song, activeVariant(song))"
                                                class="rounded-lg bg-white px-2.5 py-1.5 text-xs text-slate-700 ring-1 ring-slate-200 hover:bg-slate-100"><?= $e($t('variants.edit_button')) ?></button>
                                        <button type="button" @click="deleteVariant(song, activeVariant(song))"
                                                :disabled="song.variants.length <= 1"
                                                :title="song.variants.length <= 1 ? t('variants.delete_disabled_hint') : ''"
                                                class="rounded-lg bg-white px-2.5 py-1.5 text-xs text-red-700 ring-1 ring-red-200 hover:bg-red-50 disabled:cursor-not-allowed disabled:opacity-40"><?= $e($t('variants.delete_button')) ?></button>
                                    </div>
                                </template>
                            </div>

                            <!-- Dateiliste der aktiven Variante -->
                            <p x-show="!activeVariant(song).files.length" class="mt-3 text-sm text-slate-500"><?= $e($t('files.empty')) ?></p>
                            <ul class="mt-2 divide-y divide-slate-100" x-show="activeVariant(song).files.length">
                                <template x-for="file in activeVariant(song).files" :key="file.id">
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
                                        <a :href="appPath('/download/file/' + file.id)" class="rounded-lg p-2 text-indigo-600 hover:bg-indigo-50" title="<?= $e($t('files.download')) ?>" aria-label="<?= $e($t('files.download')) ?>">
                                            <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4"/></svg>
                                        </a>
                                        <template x-if="canUseWebShare">
                                            <button type="button" @click="shareFile(file)" :disabled="sharingId === file.id"
                                                    class="rounded-lg p-2 text-slate-600 hover:bg-slate-100 disabled:opacity-50"
                                                    title="<?= $e($t('files.share')) ?>" aria-label="<?= $e($t('files.share')) ?>">
                                                <svg x-show="sharingId !== file.id" class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M8.684 13.342C8.886 12.938 9 12.482 9 12c0-.482-.114-.938-.316-1.342m0 2.684a3 3 0 110-2.684m0 2.684l6.632 3.316m-6.632-6l6.632-3.316m0 0a3 3 0 105.367-2.684 3 3 0 00-5.367 2.684zm0 9.316a3 3 0 105.368 2.684 3 3 0 00-5.368-2.684z"/></svg>
                                                <svg x-show="sharingId === file.id" class="h-5 w-5 animate-spin" fill="none" viewBox="0 0 24 24" aria-hidden="true"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v4a4 4 0 00-4 4H4z"></path></svg>
                                            </button>
                                        </template>
                                        <template x-if="APP.perms.manageFiles">
                                            <div class="flex">
                                                <button type="button" @click="openRenameModal(file)" class="rounded-lg p-2 text-slate-500 hover:bg-slate-100" title="<?= $e($t('files.rename')) ?>" aria-label="<?= $e($t('files.rename')) ?>">
                                                    <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M15.23 5.23l3.54 3.54M4 20h4l10.5-10.5a2.5 2.5 0 00-3.54-3.54L4 16.5V20z"/></svg>
                                                </button>
                                                <button type="button" @click="deleteFile(file)" class="rounded-lg p-2 text-red-500 hover:bg-red-50" title="<?= $e($t('common.delete')) ?>" aria-label="<?= $e($t('common.delete')) ?>">
                                                    <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M19 7l-.87 12.14A2 2 0 0116.14 21H7.86a2 2 0 01-2-1.86L5 7m5 4v6m4-6v6M15 7V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/></svg>
                                                </button>
                                            </div>
                                        </template>
                                    </li>
                                </template>
                            </ul>

                            <!-- Upload (bezogen auf aktive Variante) -->
                            <template x-if="APP.perms.manageFiles && uploadState(activeVariant(song).id)">
                                <form class="mt-4 rounded-lg bg-slate-50 p-3 ring-1 ring-slate-200" @submit.prevent="uploadFiles(activeVariant(song).id)">
                                    <p class="mb-2 text-sm font-medium text-slate-700" x-text="t('files.upload_heading', { variant: activeVariant(song).name })"></p>
                                    <div class="flex flex-col gap-2 sm:flex-row">
                                        <input type="file" multiple accept="<?= $e($accept) ?>" @change="selectFiles(activeVariant(song).id, $event)" :disabled="uploadState(activeVariant(song).id).busy"
                                               class="block w-full text-sm text-slate-600 file:mr-3 file:rounded-lg file:border-0 file:bg-white file:px-3 file:py-2 file:text-sm file:font-medium file:text-indigo-700 file:ring-1 file:ring-slate-200 hover:file:bg-indigo-50">
                                        <input type="text" x-model="uploadState(activeVariant(song).id).displayName" maxlength="255"
                                               :disabled="uploadState(activeVariant(song).id).busy || uploadState(activeVariant(song).id).count > 1"
                                               :placeholder="uploadState(activeVariant(song).id).count > 1 ? t('files.display_name_auto') : t('files.display_name_optional')"
                                               class="w-full rounded-lg px-3 py-2 text-sm ring-1 ring-slate-300 focus:outline-none focus:ring-2 focus:ring-indigo-500 disabled:bg-slate-100 sm:w-56">
                                        <button type="submit" :disabled="uploadState(activeVariant(song).id).busy || !uploadState(activeVariant(song).id).count"
                                                class="whitespace-nowrap rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700 disabled:cursor-not-allowed disabled:opacity-50"><?= $e($t('files.upload_button')) ?></button>
                                    </div>
                                    <div x-show="uploadState(activeVariant(song).id).busy" class="mt-3">
                                        <p class="mb-1 text-xs text-slate-600" x-text="uploadState(activeVariant(song).id).status"></p>
                                        <div class="h-2 overflow-hidden rounded-full bg-slate-200">
                                            <div class="h-full bg-indigo-600 transition-all" :style="'width:' + uploadState(activeVariant(song).id).progress + '%'"></div>
                                        </div>
                                    </div>
                                    <p class="mt-2 text-xs text-slate-500"><?= $e($t('files.upload_hint', ['exts' => implode(', ', $app->allowedExtensions()), 'max' => App::formatBytes($app->maxUploadBytes())])) ?></p>
                                </form>
                            </template>
                        </div>
                    </template>
                </div>
            </li>
        </template>
    </ul>

    <!-- Modal: Lied anlegen / bearbeiten -->
    <div x-show="songModal.open" x-transition.opacity class="fixed inset-0 z-40 flex items-end justify-center bg-slate-900/50 p-4 sm:items-center"
         @keydown.escape.window="songModal.open = false" @click.self="songModal.open = false">
        <form @submit.prevent="saveSong()" class="w-full max-w-lg rounded-xl bg-white p-6 shadow-xl">
            <h2 class="mb-4 text-lg font-semibold" x-text="songModal.id ? t('songs.modal_edit') : t('songs.modal_new')"></h2>
            <div class="space-y-3">
                <label class="block">
                    <span class="mb-1 block text-sm font-medium text-slate-700"><?= $e($t('songs.field_title')) ?> *</span>
                    <input type="text" x-model="songModal.title" x-ref="songTitle" required maxlength="255" class="w-full rounded-lg px-3 py-2 ring-1 ring-slate-300 focus:outline-none focus:ring-2 focus:ring-indigo-500">
                </label>
                <label class="block">
                    <span class="mb-1 block text-sm font-medium text-slate-700"><?= $e($t('songs.field_artist')) ?></span>
                    <input type="text" x-model="songModal.artist" maxlength="255" class="w-full rounded-lg px-3 py-2 ring-1 ring-slate-300 focus:outline-none focus:ring-2 focus:ring-indigo-500">
                </label>
                <label class="block">
                    <span class="mb-1 block text-sm font-medium text-slate-700"><?= $e($t('songs.field_tags')) ?></span>
                    <input type="text" x-model="songModal.tags" maxlength="255" placeholder="<?= $e($t('songs.field_tags_placeholder')) ?>" class="w-full rounded-lg px-3 py-2 ring-1 ring-slate-300 focus:outline-none focus:ring-2 focus:ring-indigo-500">
                    <span class="mt-1 block text-xs text-slate-500"><?= $e($t('songs.field_tags_hint')) ?></span>
                </label>
                <!-- Erste Variante direkt beim Anlegen -->
                <div x-show="!songModal.id" class="mt-2 space-y-3 border-t border-slate-200 pt-3">
                    <p class="text-xs font-semibold uppercase tracking-wide text-slate-500"><?= $e($t('songs.first_variant_heading')) ?></p>
                    <label class="block">
                        <span class="mb-1 block text-sm font-medium text-slate-700"><?= $e($t('variants.field_name')) ?></span>
                        <input type="text" x-model="songModal.variant_name" maxlength="150" placeholder="<?= $e($t('variants.field_name_placeholder')) ?>" class="w-full rounded-lg px-3 py-2 ring-1 ring-slate-300 focus:outline-none focus:ring-2 focus:ring-indigo-500">
                    </label>
                    <label class="block">
                        <span class="mb-1 block text-sm font-medium text-slate-700"><?= $e($t('variants.field_arranger')) ?></span>
                        <input type="text" x-model="songModal.arranger" maxlength="255" placeholder="<?= $e($t('variants.field_arranger_placeholder')) ?>" class="w-full rounded-lg px-3 py-2 ring-1 ring-slate-300 focus:outline-none focus:ring-2 focus:ring-indigo-500">
                    </label>
                </div>
            </div>
            <div class="mt-6 flex justify-end gap-2">
                <button type="button" @click="songModal.open = false" class="rounded-lg px-4 py-2 text-slate-700 ring-1 ring-slate-200 hover:bg-slate-50"><?= $e($t('common.cancel')) ?></button>
                <button type="submit" :disabled="songModal.busy" class="rounded-lg bg-indigo-600 px-4 py-2 font-medium text-white hover:bg-indigo-700 disabled:opacity-50"><?= $e($t('common.save')) ?></button>
            </div>
        </form>
    </div>

    <!-- Modal: Variante anlegen / bearbeiten -->
    <div x-show="variantModal.open" x-transition.opacity class="fixed inset-0 z-40 flex items-end justify-center bg-slate-900/50 p-4 sm:items-center"
         @keydown.escape.window="variantModal.open = false" @click.self="variantModal.open = false">
        <form @submit.prevent="saveVariant()" class="w-full max-w-md rounded-xl bg-white p-6 shadow-xl">
            <h2 class="mb-4 text-lg font-semibold" x-text="variantModal.id ? t('variants.modal_edit') : t('variants.modal_new')"></h2>
            <div class="space-y-3">
                <label class="block">
                    <span class="mb-1 block text-sm font-medium text-slate-700"><?= $e($t('variants.field_name')) ?> *</span>
                    <input type="text" x-model="variantModal.name" x-ref="variantName" required maxlength="150" placeholder="<?= $e($t('variants.field_name_placeholder')) ?>" class="w-full rounded-lg px-3 py-2 ring-1 ring-slate-300 focus:outline-none focus:ring-2 focus:ring-indigo-500">
                </label>
                <label class="block">
                    <span class="mb-1 block text-sm font-medium text-slate-700"><?= $e($t('variants.field_arranger')) ?></span>
                    <input type="text" x-model="variantModal.arranger" maxlength="255" placeholder="<?= $e($t('variants.field_arranger_placeholder')) ?>" class="w-full rounded-lg px-3 py-2 ring-1 ring-slate-300 focus:outline-none focus:ring-2 focus:ring-indigo-500">
                </label>
                <label class="flex select-none items-center gap-2 text-sm text-slate-700">
                    <input type="checkbox" x-model="variantModal.is_default" :disabled="variantModal.wasDefault"
                           class="h-4 w-4 rounded border-slate-300 text-indigo-600 disabled:opacity-50">
                    <span><?= $e($t('variants.field_default')) ?></span>
                </label>
            </div>
            <div class="mt-6 flex justify-end gap-2">
                <button type="button" @click="variantModal.open = false" class="rounded-lg px-4 py-2 text-slate-700 ring-1 ring-slate-200 hover:bg-slate-50"><?= $e($t('common.cancel')) ?></button>
                <button type="submit" :disabled="variantModal.busy" class="rounded-lg bg-indigo-600 px-4 py-2 font-medium text-white hover:bg-indigo-700 disabled:opacity-50"><?= $e($t('common.save')) ?></button>
            </div>
        </form>
    </div>

    <!-- Modal: Datei umbenennen -->
    <div x-show="renameModal.open" x-transition.opacity class="fixed inset-0 z-40 flex items-end justify-center bg-slate-900/50 p-4 sm:items-center"
         @keydown.escape.window="renameModal.open = false" @click.self="renameModal.open = false">
        <form @submit.prevent="saveRename()" class="w-full max-w-md rounded-xl bg-white p-6 shadow-xl">
            <h2 class="mb-1 text-lg font-semibold"><?= $e($t('files.rename_modal_title')) ?></h2>
            <p class="mb-4 truncate text-sm text-slate-500" x-text="t('files.rename_original', { name: renameModal.original })"></p>
            <label class="block">
                <span class="mb-1 block text-sm font-medium text-slate-700"><?= $e($t('files.display_name')) ?></span>
                <input type="text" x-model="renameModal.name" x-ref="renameInput" required maxlength="255" class="w-full rounded-lg px-3 py-2 ring-1 ring-slate-300 focus:outline-none focus:ring-2 focus:ring-indigo-500">
            </label>
            <div class="mt-6 flex justify-end gap-2">
                <button type="button" @click="renameModal.open = false" class="rounded-lg px-4 py-2 text-slate-700 ring-1 ring-slate-200 hover:bg-slate-50"><?= $e($t('common.cancel')) ?></button>
                <button type="submit" :disabled="renameModal.busy" class="rounded-lg bg-indigo-600 px-4 py-2 font-medium text-white hover:bg-indigo-700 disabled:opacity-50"><?= $e($t('common.save')) ?></button>
            </div>
        </form>
    </div>

    <?php require $app->templatesDir . '/partials/toasts.php'; ?>
</main>
<?php
$layout->footer(true);
