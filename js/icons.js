/* Shared inline-SVG icon set - small line icons (stroke-based, rounded caps
 * and joins) used in place of OS emoji wherever app.js builds markup
 * dynamically. Static icons that live directly in index.html don't need
 * this (they're just inline <svg> there), but these few are re-used
 * across multiple dynamically-rendered elements, so one definition here
 * beats hand-duplicating the same path data at each call site.
 *
 * Sized via CSS (svg.icon { width/height: 1em }), colored via currentColor
 * - see css/style.css - so each one automatically matches its surrounding
 * button/text color.
 */
window.RJIcons = (function () {
  const ICONS = {
    pencil: '<path d="M4 20l1-4.2L15.6 5.2a2 2 0 0 1 2.8 0l.4.4a2 2 0 0 1 0 2.8L8.2 19 4 20Z"/><path d="M14 7l3 3"/>',
    grip: '<circle cx="9" cy="6" r="1.4"/><circle cx="9" cy="12" r="1.4"/><circle cx="9" cy="18" r="1.4"/><circle cx="15" cy="6" r="1.4"/><circle cx="15" cy="12" r="1.4"/><circle cx="15" cy="18" r="1.4"/>',
    skipForward: '<path d="M5 5v14l9-7-9-7Z"/><rect x="16" y="5" width="2.2" height="14" rx="1"/>',
    shuffle: '<path d="M3 7h3.5L15 17h3.5M3 17h3.5L10 13M15 7h3.5"/><path d="M16 5l3 2-3 2M16 15l3 2-3 2"/>',
    // Kategorie eine Stelle verschieben: ein Block (die Kategorie) mit
    // Pfeil in Schieberichtung - eigenes Motiv, damit es nicht wie ein
    // Scroll- oder "ganz nach oben"-Pfeil wirkt.
    moveUp: '<rect x="6" y="14" width="12" height="6.5" rx="2"/><path d="M12 11V3.5"/><path d="M8.5 7L12 3.5 15.5 7"/>',
    moveDown: '<rect x="6" y="3.5" width="12" height="6.5" rx="2"/><path d="M12 13v7.5"/><path d="M8.5 17l3.5 3.5 3.5-3.5"/>',
    moveLeft: '<rect x="14" y="6" width="6.5" height="12" rx="2"/><path d="M11 12H3.5"/><path d="M7 8.5L3.5 12 7 15.5"/>',
    moveRight: '<rect x="3.5" y="6" width="6.5" height="12" rx="2"/><path d="M13 12h7.5"/><path d="M17 8.5l3.5 3.5-3.5 3.5"/>',
  };
  // grip's dots read as a drag handle only when filled, not outlined.
  const FILLED = new Set(['grip']);

  function svg(name, extraClass) {
    const body = ICONS[name];
    if (!body) {
      console.warn('RJIcons: unknown icon', name);
      return '';
    }
    const cls = 'icon' + (FILLED.has(name) ? ' icon-filled' : '') + (extraClass ? ' ' + extraClass : '');
    return `<svg class="${cls}" viewBox="0 0 24 24" aria-hidden="true">${body}</svg>`;
  }

  return { svg };
})();
