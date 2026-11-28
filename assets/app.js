/**
 * Chor-Archiv – Frontend-Logik (Alpine.js-Komponenten).
 * Konfiguration kommt serverseitig über window.APP (siehe src/layout.php).
 */
(() => {
  'use strict';

  // ---------------------------------------------------------------------------
  // Helfer
  // ---------------------------------------------------------------------------

  /** JSON-API-Aufruf inkl. CSRF-Header. Wirft Error mit verständlicher Meldung. */
  async function api(action, data = null) {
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
      response = await fetch('api.php?action=' + encodeURIComponent(action), options);
    } catch {
      throw new Error('Keine Verbindung zum Server.');
    }
    let json = null;
    try {
      json = await response.json();
    } catch {
      /* keine JSON-Antwort */
    }
    if (response.status === 401) {
      window.location.reload(); // Session abgelaufen oder Benutzer deaktiviert
    }
    if (!response.ok || !json || !json.ok) {
      throw new Error((json && json.error) || `Unerwarteter Fehler (${response.status}).`);
    }
    return json;
  }

  /** Datei-Upload per XHR (für Fortschrittsanzeige). */
  function uploadRequest(songId, file, displayName, onProgress) {
    return new Promise((resolve, reject) => {
      const form = new FormData();
      form.append('song_id', String(songId));
      form.append('display_name', displayName || '');
      form.append('file', file, file.name);

      const xhr = new XMLHttpRequest();
      xhr.open('POST', 'api.php?action=file_upload');
      xhr.setRequestHeader('X-CSRF-Token', window.APP.csrf);
      xhr.setRequestHeader('Accept', 'application/json');
      xhr.upload.onprogress = (e) => e.lengthComputable && onProgress(e.loaded / e.total);
      xhr.onload = () => {
        let json = null;
        try { json = JSON.parse(xhr.responseText); } catch { /* ignorieren */ }
        if (xhr.status === 401) window.location.reload();
        if (xhr.status >= 200 && xhr.status < 300 && json && json.ok) resolve(json);
        else reject(new Error((json && json.error) || `Upload fehlgeschlagen (${xhr.status}).`));
      };
      xhr.onerror = () => reject(new Error('Netzwerkfehler beim Upload.'));
      xhr.send(form);
    });
  }

  /** Kleinbuchstaben ohne Akzente/Umlaut-Punkte für tolerante Suche. */
  function normalize(value) {
    return String(value || '')
      .toLowerCase()
      .normalize('NFD')
      .replace(/[\u0300-\u036f]/g, '')
      .replace(/ß/g, 'ss');
  }

  function formatSize(bytes) {
    if (bytes >= 1024 * 1024) return (bytes / 1024 / 1024).toLocaleString('de-DE', { maximumFractionDigits: 1 }) + ' MB';
    return Math.max(1, Math.round(bytes / 1024)).toLocaleString('de-DE') + ' KB';
  }

  const AUDIO_EXT = ['mp3', 'wav', 'm4a', 'ogg', 'mid', 'midi', 'flac', 'aac'];

  /** Gemeinsame Toast-Logik. */
  const toastMixin = () => ({
    toasts: [],
    toastSeq: 0,
    toast(message, type = 'success') {
      const id = ++this.toastSeq;
      this.toasts.push({ id, message, type });
      setTimeout(() => { this.toasts = this.toasts.filter((t) => t.id !== id); }, type === 'error' ? 6000 : 3500);
    },
  });

  // Ausgewählte Dateien außerhalb von Alpine halten (File-Objekte nicht in Proxies packen)
  const selectedFiles = new Map(); // songId -> File[]
  const fileInputs = new Map();    // songId -> HTMLInputElement

  document.addEventListener('alpine:init', () => {
    // -------------------------------------------------------------------------
    // Liederliste
    // -------------------------------------------------------------------------
    window.Alpine.data('songsApp', () => ({
      ...toastMixin(),
      songs: [],
      loading: true,
      loadError: '',
      query: '',
      activeTag: null,
      openIds: {},
      uploads: {},
      songModal: { open: false, busy: false, id: null, title: '', artist: '', arranger: '', tags: '' },
      renameModal: { open: false, busy: false, id: null, name: '', original: '' },

      init() {
        this.loadSongs();
        // "/" fokussiert die Suche
        document.addEventListener('keydown', (e) => {
          if (e.key === '/' && !['INPUT', 'TEXTAREA'].includes(document.activeElement.tagName)) {
            e.preventDefault();
            this.$refs.search.focus();
          }
        });
      },

      async loadSongs() {
        this.loadError = '';
        try {
          const { songs } = await api('songs');
          songs.forEach((song) => {
            song.haystack = normalize([song.title, song.artist, song.arranger, song.tags].join(' '));
            if (!this.uploads[song.id]) {
              this.uploads[song.id] = { busy: false, count: 0, displayName: '', progress: 0, status: '' };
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
        this.songs.forEach((s) => s.tagList.forEach((t) => { if (!map.has(t.toLowerCase())) map.set(t.toLowerCase(), t); }));
        return [...map.values()].sort((a, b) => a.localeCompare(b, 'de'));
      },

      get filteredSongs() {
        const terms = normalize(this.query).split(/\s+/).filter(Boolean);
        const tag = this.activeTag ? this.activeTag.toLowerCase() : null;
        return this.songs.filter((song) =>
          (!tag || song.tagList.some((t) => t.toLowerCase() === tag)) &&
          terms.every((term) => song.haystack.includes(term)));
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
          open: true, busy: false,
          id: song ? song.id : null,
          title: song ? song.title : '',
          artist: song ? song.artist || '' : '',
          arranger: song ? song.arranger || '' : '',
          tags: song ? song.tags || '' : '',
        });
        this.$nextTick(() => this.$refs.songTitle.focus());
      },

      async saveSong() {
        const m = this.songModal;
        m.busy = true;
        try {
          const payload = { title: m.title, artist: m.artist, arranger: m.arranger, tags: m.tags };
          if (m.id) {
            await api('song_update', { id: m.id, ...payload });
            this.toast('Lied gespeichert.');
          } else {
            const res = await api('song_create', payload);
            this.openIds[res.id] = true;
            this.toast('Lied angelegt.');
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
        const count = song.files.length;
        const msg = `Lied „${song.title}“ wirklich löschen?` +
          (count ? `\n\nDabei werden auch ${count} Datei(en) unwiderruflich gelöscht.` : '');
        if (!window.confirm(msg)) return;
        try {
          await api('song_delete', { id: song.id });
          this.toast('Lied gelöscht.');
          await this.loadSongs();
        } catch (err) {
          this.toast(err.message, 'error');
        }
      },

      // --- Dateien -----------------------------------------------------------
      selectFiles(songId, event) {
        const files = [...event.target.files];
        const allowed = window.APP.allowedExtensions;
        const max = window.APP.maxUploadBytes;
        const valid = [];
        for (const file of files) {
          const ext = file.name.includes('.') ? file.name.split('.').pop().toLowerCase() : '';
          if (!allowed.includes(ext)) {
            this.toast(`„${file.name}“: Dateityp nicht erlaubt.`, 'error');
          } else if (file.size > max) {
            this.toast(`„${file.name}“ ist zu groß (max. ${formatSize(max)}).`, 'error');
          } else {
            valid.push(file);
          }
        }
        selectedFiles.set(songId, valid);
        fileInputs.set(songId, event.target);
        this.uploads[songId].count = valid.length;
        if (!valid.length) event.target.value = '';
      },

      async uploadFiles(songId) {
        const state = this.uploads[songId];
        const files = selectedFiles.get(songId) || [];
        if (!files.length) return;
        state.busy = true;
        let ok = 0;
        for (let i = 0; i < files.length; i++) {
          const file = files[i];
          state.progress = 0;
          state.status = files.length > 1 ? `Datei ${i + 1} von ${files.length}: ${file.name}` : file.name;
          try {
            const displayName = files.length === 1 ? state.displayName.trim() : '';
            const res = await uploadRequest(songId, file, displayName, (p) => { state.progress = Math.round(p * 100); });
            ok++;
            if (res.original_filename !== file.name) {
              this.toast(`„${file.name}“ wurde als „${res.original_filename}“ gespeichert.`);
            }
          } catch (err) {
            this.toast(`„${file.name}“: ${err.message}`, 'error');
          }
        }
        if (ok) this.toast(ok === 1 ? 'Datei hochgeladen.' : `${ok} Dateien hochgeladen.`);
        selectedFiles.delete(songId);
        const input = fileInputs.get(songId);
        if (input) input.value = '';
        Object.assign(state, { busy: false, count: 0, displayName: '', progress: 0, status: '' });
        await this.loadSongs();
      },

      openRenameModal(file) {
        Object.assign(this.renameModal, { open: true, busy: false, id: file.id, name: file.display_name, original: file.original_filename });
        this.$nextTick(() => { this.$refs.renameInput.focus(); this.$refs.renameInput.select(); });
      },

      async saveRename() {
        const m = this.renameModal;
        m.busy = true;
        try {
          await api('file_rename', { id: m.id, display_name: m.name });
          m.open = false;
          this.toast('Datei umbenannt.');
          await this.loadSongs();
        } catch (err) {
          this.toast(err.message, 'error');
        } finally {
          m.busy = false;
        }
      },

      async deleteFile(file) {
        if (!window.confirm(`Datei „${file.display_name}“ wirklich löschen?`)) return;
        try {
          await api('file_delete', { id: file.id });
          this.toast('Datei gelöscht.');
          await this.loadSongs();
        } catch (err) {
          this.toast(err.message, 'error');
        }
      },
    }));

    // -------------------------------------------------------------------------
    // Benutzerverwaltung
    // -------------------------------------------------------------------------
    const emptyNewUser = () => ({ email: '', name: '', can_manage_files: false, can_add_songs: false, can_manage_users: false });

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
          if (e.key === '/' && !['INPUT', 'TEXTAREA'].includes(document.activeElement.tagName)) {
            e.preventDefault();
            this.$refs.userSearch.focus();
          }
        });
      },

      async loadUsers() {
        this.loadError = '';
        try {
          const { users } = await api('users');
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
        if (u.anonymized) return 'Anonymisiert';
        if (!u.is_active) return 'Inaktiv';
        if (!u.has_password) return u.invite_expires_at ? 'Einladung offen' : 'Einladung abgelaufen';
        return 'Aktiv';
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
          const res = await api('user_create', this.newUser);
          if (res.mail_sent) {
            this.toast('Benutzer angelegt, Einladung versendet.');
          } else {
            this.toast('Benutzer angelegt, aber die E-Mail konnte nicht versendet werden. Bitte „Einladung erneut senden“ verwenden.', 'error');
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
          await api('user_update', { id: u.id, ...changes });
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
        const ok = await this.update(u, { [perm]: value }, 'Rechte gespeichert.');
        if (!ok) event.target.checked = !value;
      },

      async toggleActive(u) {
        if (u.is_active && !window.confirm(`${u.name || u.email} deaktivieren? Der Benutzer wird sofort abgemeldet.`)) return;
        await this.update(u, { is_active: !u.is_active }, u.is_active ? 'Benutzer deaktiviert.' : 'Benutzer aktiviert.');
      },

      async sendLink(u) {
        u.busy = true;
        try {
          const res = await api('user_send_link', { id: u.id });
          this.toast(res.type === 'invite' ? 'Einladung erneut versendet (7 Tage gültig).' : 'Reset-Link versendet (60 Minuten gültig).');
          await this.loadUsers();
        } catch (err) {
          this.toast(err.message, 'error');
        } finally {
          u.busy = false;
        }
      },

      async anonymize(u) {
        const label = u.name || u.email;
        if (!window.confirm(`${label} unwiderruflich anonymisieren?\n\nE-Mail-Adresse und Name werden gelöscht. Hochgeladene Dateien bleiben erhalten.`)) return;
        u.busy = true;
        try {
          await api('user_anonymize', { id: u.id });
          this.toast('Benutzer anonymisiert.');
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
          await api('user_update', { id: m.id, email: m.email, name: m.name });
          m.open = false;
          this.toast('Benutzer gespeichert.');
          await this.loadUsers();
        } catch (err) {
          this.toast(err.message, 'error');
        } finally {
          m.busy = false;
        }
      },
    }));
  });
})();
