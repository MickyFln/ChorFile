/**
 * Chor-Archiv – Sprachschalter (auf allen Seiten inkl. Login/Reset aktiv).
 */
(() => {
  'use strict';

  document.addEventListener('change', async (e) => {
    const sel = e.target.closest('[data-lang-switch]');
    if (!sel) return;
    sel.disabled = true;
    try {
      const res = await fetch(sel.dataset.endpoint, {
        method: 'POST',
        credentials: 'same-origin',
        headers: {
          'Content-Type': 'application/json',
          Accept: 'application/json',
          'X-CSRF-Token': sel.dataset.csrf,
        },
        body: JSON.stringify({ language: sel.value }),
      });
      if (res.ok) window.location.reload();
      else sel.disabled = false;
    } catch {
      sel.disabled = false;
    }
  });
})();
