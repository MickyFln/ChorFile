/**
 * Chor-Archiv – Frontend-Logik (Alpine.js-Komponenten).
 * Konfiguration via JSON-Datenblöcke (#chorfile-app, #chorfile-i18n, #chorfile-settings).
 */
(() => {
  'use strict';

  function readJsonScript(id, fallback = {}) {
    const el = document.getElementById(id);
    if (!el) return fallback;
    try {
      return JSON.parse(el.textContent || '');
    } catch {
      return fallback;
    }
  }

  window.APP = readJsonScript('chorfile-app', window.APP || {});
  window.I18N = readJsonScript('chorfile-i18n', window.I18N || {});
  window.SETTINGS_INIT = readJsonScript('chorfile-settings', window.SETTINGS_INIT || {});

  // ---------------------------------------------------------------------------
  // Helfer
  // ---------------------------------------------------------------------------

  function t(key, params = {}) {
    let text = (window.I18N && Object.prototype.hasOwnProperty.call(window.I18N, key))
      ? window.I18N[key]
      : key;
    for (const [k, v] of Object.entries(params)) {
      text = text.replaceAll(':' + k, String(v));
    }
    return text;
  }

  function appPath(route) {
    const base = (window.APP && window.APP.basePath) || '';
    return base + (route.startsWith('/') ? route : '/' + route);
  }

  async function api(endpoint, data = null) {
    const options = {
      method: data === null ? 'GET' : 'POST',
      credentials: 'same-origin',
      headers: { Accept: 'application/json', 'X-CSRF-Token': window.APP.csrf },
    };
    if (data !== null) {
      options.headers['Content-Type'] = 'application/json';
      options.body = JSON.stringify(data);
    }
    let response;
    try {
      response = await fetch(appPath(endpoint), options);
    } catch {
      throw new Error(t('common.network_error'));
    }
    let json = null;
    try { json = await response.json(); } catch { /* keine JSON-Antwort */ }
    if (response.status === 401) {
      window.location.reload();
    }
    if (!response.ok || !json || !json.ok) {
      throw new Error((json && json.error) || t('common.unexpected_error', { status: response.status }));
    }
    return json;
  }

  function uploadRequest(variantId, file, displayName, onProgress) {
    return new Promise((resolve, reject) => {
      const form = new FormData();
      form.append('variant_id', String(variantId));
      form.append('display_name', displayName || '');
      form.append('file', file, file.name);

      const xhr = new XMLHttpRequest();
      xhr.open('POST', appPath('/api/files/upload'));
      xhr.setRequestHeader('X-CSRF-Token', window.APP.csrf);
      xhr.setRequestHeader('Accept', 'application/json');
      xhr.upload.onprogress = (e) => e.lengthComputable && onProgress(e.loaded / e.total);
      xhr.onload = () => {
        let json = null;
        try { json = JSON.parse(xhr.responseText); } catch { /* ignorieren */ }
        if (xhr.status === 401) window.location.reload();
        if (xhr.status >= 200 && xhr.status < 300 && json && json.ok) resolve(json);
        else reject(new Error((json && json.error) || t('files.upload_failed', { status: xhr.status })));
      };
      xhr.onerror = () => reject(new Error(t('files.upload_network_error')));
      xhr.send(form);
    });
  }

  function normalize(value) {
    return String(value || '')
      .toLowerCase()
      .normalize('NFD')
      .replace(/[\u0300-\u036f]/g, '')
      .replace(/ß/g, 'ss');
  }

  function formatSize(bytes) {
    const locale = (window.APP && window.APP.locale) || 'de-DE';
    if (bytes >= 1024 * 1024) {
      return (bytes / 1024 / 1024).toLocaleString(locale, { maximumFractionDigits: 1 }) + ' MB';
    }
    return Math.max(1, Math.round(bytes / 1024)).toLocaleString(locale) + ' KB';
  }

  const AUDIO_EXT = ['mp3', 'wav', 'm4a', 'ogg', 'mid', 'midi', 'flac', 'aac'];

  const toastMixin = () => ({
    t,
    appPath,
    toasts: [],
    toastSeq: 0,
    toast(message, type = 'success') {
      const id = ++this.toastSeq;
      this.toasts.push({ id, message, type });
      setTimeout(() => { this.toasts = this.toasts.filter((item) => item.id !== id); }, type === 'error' ? 6000 : 3500);
    },
  });

  // Ausgewählte Dateien außerhalb von Alpine halten (File-Objekte nicht in Proxies packen)
  const selectedFiles = new Map(); // variantId -> File[]
  const fileInputs = new Map();    // variantId -> HTMLInputElement

  document.addEventListener('alpine:init', () => {
    // -------------------------------------------------------------------------
    // Liederliste, Varianten & Web Share
    // -------------------------------------------------------------------------
    window.Alpine.data('songsApp', () => ({
      ...toastMixin(),
      songs: [],
      loading: true,
      loadError: '',
      query: '',
      activeTag: null,
      openIds: {},
      selectedVariants: {}, // songId -> variantId
      uploads: {},          // variantId -> uploadState
      sharingId: null,
      songModal: { open: false, busy: false, id: null, title: '', artist: '', tags: '', variant_name: '', arranger: '' },
      variantModal: { open: false, busy: false, id: null, songId: null, name: '', arranger: '', is_default: false, wasDefault: false },
      renameModal: { open: false, busy: false, id: null, name: '', original: '' },

      init() {
        this.loadSongs();
        document.addEventListener('keydown', (e) => {
          if (e.key === '/' && !['INPUT', 'TEXTAREA', 'SELECT'].includes(document.activeElement.tagName)) {
            e.preventDefault();
            if (this.$refs.search) this.$refs.search.focus();
          }
        });
      },

      get canUseWebShare() {
        return Boolean(
          window.APP && window.APP.enableWebShare
          && typeof navigator !== 'undefined'
          && typeof navigator.share === 'function'
          && typeof navigator.canShare === 'function'
        );
      },

      async loadSongs() {
        this.loadError = '';
        try {
          const { songs } = await api('/api/songs');
          songs.forEach((song) => {
            const variantParts = song.variants.flatMap((v) => [v.name, v.arranger]);
            song.haystack = normalize([song.title, song.artist, song.tags, ...variantParts].join(' '));
            song.variants.forEach((v) => {
              if (!this.uploads[v.id]) {
                this.uploads[v.id] = { busy: false, count: 0, displayName: '', progress: 0, status: '' };
              }
            });
            // Aktive Variante beibehalten oder auf Default setzen
            const cur = this.selectedVariants[song.id];
            if (!cur || !song.variants.some((v) => v.id === cur)) {
              const def = song.variants.find((v) => v.is_default) || song.variants[0];
              if (def) this.selectedVariants[song.id] = def.id;
            }
          });
          this.songs = songs;
        } catch (err) {
          this.loadError = err.message;
        } finally {
          this.loading = false;
        }
      },

      get allTags() {
        const map = new Map();
        const lang = (window.APP && window.APP.lang) || 'en';
        this.songs.forEach((s) => s.tagList.forEach((tag) => {
          if (!map.has(tag.toLowerCase())) map.set(tag.toLowerCase(), tag);
        }));
        return [...map.values()].sort((a, b) => a.localeCompare(b, lang));
      },

      get filteredSongs() {
        const terms = normalize(this.query).split(/\s+/).filter(Boolean);
        const tag = this.activeTag ? this.activeTag.toLowerCase() : null;
        return this.songs.filter((song) =>
          (!tag || song.tagList.some((item) => item.toLowerCase() === tag))
          && terms.every((term) => song.haystack.includes(term))
        );
      },

      countLabel(count, singularKey, pluralKey) {
        return t(count === 1 ? singularKey : pluralKey, { count });
      },

      songSummaryArranger(song) {
        const def = song.variants.find((v) => v.is_default) || song.variants[0];
        return def && def.arranger ? def.arranger : '';
      },

      activeVariant(song) {
        if (!song.variants || !song.variants.length) return null;
        const id = this.selectedVariants[song.id];
        return song.variants.find((v) => v.id === id) || song.variants.find((v) => v.is_default) || song.variants[0];
      },

      selectVariant(songId, variantId) {
        this.selectedVariants[songId] = variantId;
      },

      uploadState(variantId) {
        if (!this.uploads[variantId]) {
          this.uploads[variantId] = { busy: false, count: 0, displayName: '', progress: 0, status: '' };
        }
        return this.uploads[variantId];
      },

      toggleTag(tag) {
        this.activeTag = this.activeTag && this.activeTag.toLowerCase() === tag.toLowerCase() ? null : tag;
      },
      isOpen(id) { return !!this.openIds[id]; },
      toggleOpen(id) { this.openIds[id] = !this.openIds[id]; },

      fileKind(file) {
        if (file.ext === 'pdf') return 'pdf';
        if (AUDIO_EXT.includes(file.ext) || String(file.mime_type).startsWith('audio/')) return 'audio';
        return 'other';
      },
      formatSize,

      // --- Lieder ------------------------------------------------------------
      openSongModal(song = null) {
        Object.assign(this.songModal, {
          open: true,
          busy: false,
          id: song ? song.id : null,
          title: song ? song.title : '',
          artist: song ? song.artist || '' : '',
          tags: song ? song.tags || '' : '',
          variant_name: song ? '' : t('variants.default_name'),
          arranger: '',
        });
        this.$nextTick(() => this.$refs.songTitle.focus());
      },

      async saveSong() {
        const m = this.songModal;
        m.busy = true;
        try {
          if (m.id) {
            await api(`/api/songs/${m.id}`, { title: m.title, artist: m.artist, tags: m.tags });
            this.toast(t('songs.saved'));
          } else {
            const res = await api('/api/songs', {
              title: m.title,
              artist: m.artist,
              tags: m.tags,
              variant_name: m.variant_name,
              arranger: m.arranger,
            });
            this.openIds[res.id] = true;
            if (res.variant_id) this.selectedVariants[res.id] = res.variant_id;
            this.toast(t('songs.created'));
          }
          m.open = false;
          await this.loadSongs();
        } catch (err) {
          this.toast(err.message, 'error');
        } finally {
          m.busy = false;
        }
      },

      async deleteSong(song) {
        const msg = song.total_files
          ? t('songs.delete_confirm_files', { title: song.title, count: song.total_files })
          : t('songs.delete_confirm', { title: song.title });
        if (!window.confirm(msg)) return;
        try {
          await api(`/api/songs/${song.id}/delete`, {});
          this.toast(t('songs.deleted'));
          await this.loadSongs();
        } catch (err) {
          this.toast(err.message, 'error');
        }
      },

      // --- Varianten ---------------------------------------------------------
      openVariantModal(song, variant = null) {
        Object.assign(this.variantModal, {
          open: true,
          busy: false,
          id: variant ? variant.id : null,
          songId: song.id,
          name: variant ? variant.name : '',
          arranger: variant ? variant.arranger || '' : '',
          is_default: variant ? !!variant.is_default : false,
          wasDefault: variant ? !!variant.is_default : false,
        });
        this.$nextTick(() => this.$refs.variantName.focus());
      },

      async saveVariant() {
        const m = this.variantModal;
        m.busy = true;
        try {
          const payload = { name: m.name, arranger: m.arranger, is_default: m.is_default };
          if (m.id) {
            await api(`/api/variants/${m.id}`, payload);
            this.toast(t('variants.saved'));
          } else {
            const res = await api(`/api/songs/${m.songId}/variants`, payload);
            this.selectedVariants[m.songId] = res.id;
            this.toast(t('variants.created'));
          }
          m.open = false;
          await this.loadSongs();
        } catch (err) {
          this.toast(err.message, 'error');
        } finally {
          m.busy = false;
        }
      },

      async deleteVariant(song, variant) {
        if (song.variants.length <= 1) return;
        const count = variant.files.length;
        const msg = count
          ? t('variants.delete_confirm_files', { name: variant.name, count })
          : t('variants.delete_confirm', { name: variant.name });
        if (!window.confirm(msg)) return;
        try {
          await api(`/api/variants/${variant.id}/delete`, {});
          this.toast(t('variants.deleted'));
          await this.loadSongs();
        } catch (err) {
          this.toast(err.message, 'error');
        }
      },

      // --- Dateien & Web Share -----------------------------------------------
      selectFiles(variantId, event) {
        const files = [...event.target.files];
        const allowed = window.APP.allowedExtensions;
        const max = window.APP.maxUploadBytes;
        const valid = [];
        for (const file of files) {
          const ext = file.name.includes('.') ? file.name.split('.').pop().toLowerCase() : '';
          if (!allowed.includes(ext)) {
            this.toast(t('files.type_not_allowed', { name: file.name }), 'error');
          } else if (file.size > max) {
            this.toast(t('files.too_large_client', { name: file.name, max: formatSize(max) }), 'error');
          } else {
            valid.push(file);
          }
        }
        selectedFiles.set(variantId, valid);
        fileInputs.set(variantId, event.target);
        this.uploadState(variantId).count = valid.length;
        if (!valid.length) event.target.value = '';
      },

      async uploadFiles(variantId) {
        const state = this.uploadState(variantId);
        const files = selectedFiles.get(variantId) || [];
        if (!files.length) return;
        state.busy = true;
        let ok = 0;
        for (let i = 0; i < files.length; i++) {
          const file = files[i];
          state.progress = 0;
          state.status = files.length > 1
            ? t('files.upload_progress', { current: i + 1, total: files.length, name: file.name })
            : file.name;
          try {
            const displayName = files.length === 1 ? state.displayName.trim() : '';
            const res = await uploadRequest(variantId, file, displayName, (p) => { state.progress = Math.round(p * 100); });
            ok++;
            if (res.original_filename !== file.name) {
              this.toast(t('files.renamed_on_collision', { old: file.name, new: res.original_filename }));
            }
          } catch (err) {
            this.toast(`${file.name}: ${err.message}`, 'error');
          }
        }
        if (ok) {
          this.toast(ok === 1 ? t('files.uploaded_one') : t('files.uploaded_many', { count: ok }));
        }
        selectedFiles.delete(variantId);
        const input = fileInputs.get(variantId);
        if (input) input.value = '';
        Object.assign(state, { busy: false, count: 0, displayName: '', progress: 0, status: '' });
        await this.loadSongs();
      },

      async shareFile(file) {
        if (this.sharingId !== null) return;
        this.sharingId = file.id;
        try {
          const res = await fetch(appPath(`/download/file/${file.id}`), { credentials: 'same-origin' });
          if (!res.ok) throw new Error(t('files.share_failed'));
          const blob = await res.blob();
          const shareObj = new File([blob], file.original_filename, { type: blob.type || file.mime_type });
          if (!navigator.canShare({ files: [shareObj] })) {
            this.toast(t('files.share_unsupported'), 'error');
            return;
          }
          await navigator.share({ files: [shareObj], title: file.display_name });
        } catch (err) {
          if (err && err.name === 'AbortError') return;
          this.toast(t('files.share_failed'), 'error');
        } finally {
          this.sharingId = null;
        }
      },

      openRenameModal(file) {
        Object.assign(this.renameModal, { open: true, busy: false, id: file.id, name: file.display_name, original: file.original_filename });
        this.$nextTick(() => { this.$refs.renameInput.focus(); this.$refs.renameInput.select(); });
      },

      async saveRename() {
        const m = this.renameModal;
        m.busy = true;
        try {
          await api(`/api/files/${m.id}/rename`, { display_name: m.name });
          m.open = false;
          this.toast(t('files.renamed'));
          await this.loadSongs();
        } catch (err) {
          this.toast(err.message, 'error');
        } finally {
          m.busy = false;
        }
      },

      async deleteFile(file) {
        if (!window.confirm(t('files.delete_confirm', { name: file.display_name }))) return;
        try {
          await api(`/api/files/${file.id}/delete`, {});
          this.toast(t('files.deleted'));
          await this.loadSongs();
        } catch (err) {
          this.toast(err.message, 'error');
        }
      },
    }));

    // -------------------------------------------------------------------------
    // Benutzerverwaltung
    // -------------------------------------------------------------------------
    const emptyNewUser = () => ({
      email: '',
      name: '',
      can_manage_files: false,
      can_add_songs: false,
      can_manage_users: false,
      can_manage_settings: false,
    });

    window.Alpine.data('usersApp', () => ({
      ...toastMixin(),
      users: [],
      query: '',
      loading: true,
      loadError: '',
      creating: false,
      newUser: emptyNewUser(),
      editModal: { open: false, busy: false, id: null, email: '', name: '' },

      init() {
        this.loadUsers();
        document.addEventListener('keydown', (e) => {
          if (e.key === '/' && !['INPUT', 'TEXTAREA', 'SELECT'].includes(document.activeElement.tagName)) {
            e.preventDefault();
            if (this.$refs.userSearch) this.$refs.userSearch.focus();
          }
        });
      },

      async loadUsers() {
        this.loadError = '';
        try {
          const { users } = await api('/api/users');
          users.forEach((u) => {
            u.busy = false;
            u.haystack = normalize([u.name, u.email, this.statusLabel(u), u.anonymized ? '#' + u.id : ''].join(' '));
          });
          this.users = users;
        } catch (err) {
          this.loadError = err.message;
        } finally {
          this.loading = false;
        }
      },

      get filteredUsers() {
        const terms = normalize(this.query).split(/\s+/).filter(Boolean);
        if (!terms.length) return this.users;
        return this.users.filter((u) => terms.every((term) => u.haystack.includes(term)));
      },

      statusLabel(u) {
        if (u.anonymized) return t('users.status_anonymized');
        if (!u.is_active) return t('users.status_inactive');
        if (!u.has_password) return u.invite_expires_at ? t('users.status_invite_open') : t('users.status_invite_expired');
        return t('users.status_active');
      },
      statusClass(u) {
        if (u.anonymized) return 'bg-slate-200 text-slate-600';
        if (!u.is_active) return 'bg-amber-100 text-amber-800';
        if (!u.has_password) return u.invite_expires_at ? 'bg-sky-100 text-sky-800' : 'bg-red-100 text-red-800';
        return 'bg-emerald-100 text-emerald-800';
      },

      async createUser() {
        this.creating = true;
        try {
          const res = await api('/api/users', this.newUser);
          if (res.mail_sent) {
            this.toast(t('users.created_sent'));
          } else {
            this.toast(t('users.created_mail_failed'), 'error');
          }
          this.newUser = emptyNewUser();
          await this.loadUsers();
        } catch (err) {
          this.toast(err.message, 'error');
        } finally {
          this.creating = false;
        }
      },

      async update(u, changes, successMessage) {
        u.busy = true;
        try {
          await api(`/api/users/${u.id}`, changes);
          if (successMessage) this.toast(successMessage);
          await this.loadUsers();
          return true;
        } catch (err) {
          this.toast(err.message, 'error');
          return false;
        } finally {
          u.busy = false;
        }
      },

      async togglePerm(u, perm, event) {
        const value = event.target.checked;
        const ok = await this.update(u, { [perm]: value }, t('users.perms_saved'));
        if (!ok) event.target.checked = !value;
      },

      async toggleActive(u) {
        const label = u.name || u.email;
        if (u.is_active && !window.confirm(t('users.deactivate_confirm', { name: label }))) return;
        await this.update(u, { is_active: !u.is_active }, u.is_active ? t('users.deactivated') : t('users.activated'));
      },

      async sendLink(u) {
        u.busy = true;
        try {
          const res = await api(`/api/users/${u.id}/send-link`, {});
          this.toast(res.type === 'invite' ? t('users.invite_resent') : t('users.reset_sent'));
          await this.loadUsers();
        } catch (err) {
          this.toast(err.message, 'error');
        } finally {
          u.busy = false;
        }
      },

      async anonymize(u) {
        const label = u.name || u.email;
        if (!window.confirm(t('users.anonymize_confirm', { name: label }))) return;
        u.busy = true;
        try {
          await api(`/api/users/${u.id}/anonymize`, {});
          this.toast(t('users.anonymized'));
          await this.loadUsers();
        } catch (err) {
          this.toast(err.message, 'error');
        } finally {
          u.busy = false;
        }
      },

      openEdit(u) {
        Object.assign(this.editModal, { open: true, busy: false, id: u.id, email: u.email || '', name: u.name || '' });
      },

      async saveEdit() {
        const m = this.editModal;
        m.busy = true;
        try {
          await api(`/api/users/${m.id}`, { email: m.email, name: m.name });
          m.open = false;
          this.toast(t('users.saved'));
          await this.loadUsers();
        } catch (err) {
          this.toast(err.message, 'error');
        } finally {
          m.busy = false;
        }
      },
    }));

    // -------------------------------------------------------------------------
    // Admin-Einstellungen & Branding
    // -------------------------------------------------------------------------
    window.Alpine.data('settingsApp', () => {
      const initData = window.SETTINGS_INIT || {};
      return {
        ...toastMixin(),
        choirName: initData.choirName || '',
        enableWebShare: !!initData.enableWebShare,
        themeColor: initData.themeColor || '#4f46e5',
        defaultColor: initData.defaultColor || '#4f46e5',
        logoUrl: initData.logoUrl || null,
        faviconUrl: initData.faviconUrl || null,
        saving: false,
        busyLogo: false,
        busyFavicon: false,

        async saveGeneral() {
          this.saving = true;
          try {
            await api('/api/settings', {
              choir_name: this.choirName,
              enable_web_share: this.enableWebShare,
              theme_color: this.themeColor,
            });
            this.toast(t('settings.saved'));
            setTimeout(() => window.location.reload(), 600);
          } catch (err) {
            this.toast(err.message, 'error');
          } finally {
            this.saving = false;
          }
        },

        async uploadBranding(type, inputEl) {
          const file = inputEl && inputEl.files && inputEl.files[0];
          if (!file) {
            this.toast(t('files.err_no_file'), 'error');
            return;
          }
          const busyKey = type === 'logo' ? 'busyLogo' : 'busyFavicon';
          this[busyKey] = true;
          try {
            const form = new FormData();
            form.append('type', type);
            form.append('file', file, file.name);
            const res = await fetch(appPath('/api/settings/branding'), {
              method: 'POST',
              credentials: 'same-origin',
              headers: { Accept: 'application/json', 'X-CSRF-Token': window.APP.csrf },
              body: form,
            });
            let json = null;
            try { json = await res.json(); } catch { /* ignorieren */ }
            if (res.status === 401) window.location.reload();
            if (!res.ok || !json || !json.ok) {
              throw new Error((json && json.error) || t('common.unexpected_error', { status: res.status }));
            }
            if (type === 'logo') this.logoUrl = json.url;
            else this.faviconUrl = json.url;
            inputEl.value = '';
            this.toast(t('settings.branding_uploaded'));
            setTimeout(() => window.location.reload(), 600);
          } catch (err) {
            this.toast(err.message, 'error');
          } finally {
            this[busyKey] = false;
          }
        },

        async deleteBranding(type) {
          if (!window.confirm(t('settings.branding_delete_confirm'))) return;
          const busyKey = type === 'logo' ? 'busyLogo' : 'busyFavicon';
          this[busyKey] = true;
          try {
            await api('/api/settings/branding/delete', { type });
            if (type === 'logo') this.logoUrl = null;
            else this.faviconUrl = null;
            this.toast(t('settings.branding_deleted'));
            setTimeout(() => window.location.reload(), 600);
          } catch (err) {
            this.toast(err.message, 'error');
          } finally {
            this[busyKey] = false;
          }
        },
      };
    });
  });
})();
