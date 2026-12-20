/* Kopfzeile beim Runterscrollen ausblenden, beim Hochscrollen sofort
 * wieder zeigen. Spart auf dem Handy Platz, ohne dass Plus, Einstellungen
 * und Cloud schwer erreichbar werden. Nur auf Handy-Größen (schmal oder
 * Querformat mit wenig Höhe) – am Desktop bleibt der Kopf fest oben.
 * Wird auf allen Seiten mit .app-header geladen (defer). */
(() => {
  const header = document.querySelector('.app-header');
  if (!header) return;

  // Muss zur Media-Query um .header-hidden in css/style.css passen.
  const mobile = window.matchMedia('(max-width: 719px), (max-height: 500px)');
  const THRESHOLD = 6; // px – kleine Zitterbewegungen ignorieren
  let lastY = Math.max(0, window.scrollY);
  let ticking = false;

  function addMenuOpen() {
    const menu = document.getElementById('addMenu');
    return !!menu && !menu.classList.contains('hidden');
  }

  function keyboardFocusInside() {
    try { return !!header.querySelector(':focus-visible'); } catch (e) { return false; }
  }

  function update() {
    ticking = false;
    const y = Math.max(0, window.scrollY);
    const dy = y - lastY;
    if (!mobile.matches || y <= header.offsetHeight) {
      header.classList.remove('header-hidden');
      lastY = y;
      return;
    }
    if (Math.abs(dy) < THRESHOLD) return;
    const hide = dy > 0 && !addMenuOpen() && !keyboardFocusInside();
    header.classList.toggle('header-hidden', hide);
    lastY = y;
  }

  window.addEventListener('scroll', () => {
    if (!ticking) {
      ticking = true;
      requestAnimationFrame(update);
    }
  }, { passive: true });

  // Wechsel auf Desktop-Größe (z. B. Fenster vergrößert): Kopf zeigen.
  const onMediaChange = () => { if (!mobile.matches) header.classList.remove('header-hidden'); };
  if (mobile.addEventListener) mobile.addEventListener('change', onMediaChange);
  else if (mobile.addListener) mobile.addListener(onMediaChange);

  // Tastatur-Navigation in den Kopf hinein holt ihn sofort zurück.
  header.addEventListener('focusin', () => header.classList.remove('header-hidden'));
})();
