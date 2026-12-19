/* Hell/Dunkel-Modus. Wird synchron im <head> geladen (vor dem ersten
 * Zeichnen), damit beim Start nichts kurz in der falschen Farbe aufblitzt.
 *
 * 'system' (Standard): kein data-theme auf <html>, das CSS folgt per
 * prefers-color-scheme der Browser-/System-Einstellung - auch live, wenn
 * das System z.B. abends automatisch auf Dunkel umschaltet.
 * 'light' / 'dark': data-theme="light"/"dark" legt die Darstellung fest.
 *
 * Gespeichert nur lokal auf dem Gerät (localStorage), nicht synchronisiert:
 * Hell/Dunkel ist eine Frage des jeweiligen Bildschirms.
 */
(function () {
  const STORAGE_KEY = 'rj_theme';
  const CHOICES = ['system', 'light', 'dark'];
  const BAR_COLORS = { light: '#f4f4f6', dark: '#121212' };
  const media = window.matchMedia ? window.matchMedia('(prefers-color-scheme: light)') : null;

  function read() {
    try {
      const value = localStorage.getItem(STORAGE_KEY);
      return CHOICES.includes(value) ? value : 'system';
    } catch {
      return 'system';
    }
  }

  function effective(choice) {
    if (choice === 'light' || choice === 'dark') return choice;
    return media && media.matches ? 'light' : 'dark';
  }

  // Browser-Leiste (Android/PWA) passend einfärben.
  function updateThemeColor(choice) {
    const metas = document.querySelectorAll('meta[name="theme-color"]');
    metas.forEach((meta) => {
      if (choice === 'system') {
        const forLight = (meta.getAttribute('media') || '').includes('light');
        meta.setAttribute('content', forLight ? BAR_COLORS.light : BAR_COLORS.dark);
      } else {
        meta.setAttribute('content', BAR_COLORS[choice]);
      }
    });
  }

  function apply(choice) {
    const root = document.documentElement;
    if (choice === 'system') root.removeAttribute('data-theme');
    else root.setAttribute('data-theme', choice);
    if (document.readyState === 'loading') {
      document.addEventListener('DOMContentLoaded', () => updateThemeColor(choice), { once: true });
    } else {
      updateThemeColor(choice);
    }
  }

  function set(choice) {
    const next = CHOICES.includes(choice) ? choice : 'system';
    try {
      if (next === 'system') localStorage.removeItem(STORAGE_KEY);
      else localStorage.setItem(STORAGE_KEY, next);
    } catch {
      // Speichern nicht möglich (z.B. privater Modus): gilt dann nur bis zum Neuladen.
    }
    apply(next);
    window.dispatchEvent(new CustomEvent('rj-theme-change', { detail: { choice: next, effective: effective(next) } }));
  }

  // Wechsel in einem anderen Tab übernehmen.
  window.addEventListener('storage', (e) => {
    if (e.key === STORAGE_KEY) apply(read());
  });
  if (media && media.addEventListener) {
    media.addEventListener('change', () => {
      if (read() === 'system') window.dispatchEvent(new CustomEvent('rj-theme-change', { detail: { choice: 'system', effective: effective('system') } }));
    });
  }

  apply(read());

  window.RJTheme = {
    get: read,
    set,
    effective: () => effective(read()),
  };
})();
