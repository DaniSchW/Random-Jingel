/* Minimal, cookieless usage-stats beacon. Collects nothing beyond "a visit
 * happened and lasted N seconds" -- no IP, no identifiers, no device info
 * -- and nothing is ever stored on this device, not even sessionStorage:
 * the start time lives only in this one in-memory variable for the page's
 * lifetime. That's what keeps this consent-free under GDPR/ePrivacy --
 * there's no storage/access of information on the user's device and no
 * persistent identifier that could link two visits together. See
 * server/api/stats/track.php for the receiving end.
 */
(function () {
  const apiBase = (window.RJ_CONFIG && window.RJ_CONFIG.API_BASE_URL) || '';
  if (!apiBase) return; // no backend configured -- nothing to send to

  const startedAt = Date.now();
  let sent = false;

  function send() {
    if (sent) return;
    sent = true;
    const duration = Math.max(0, Math.round((Date.now() - startedAt) / 1000));
    const payload = JSON.stringify({ duration });
    try {
      const url = `${apiBase}/stats/track.php`;
      const blob = new Blob([payload], { type: 'application/json' });
      if (!navigator.sendBeacon || !navigator.sendBeacon(url, blob)) {
        fetch(url, { method: 'POST', body: payload, keepalive: true }).catch(() => {});
      }
    } catch (err) {
      // Stats are never allowed to break the app.
    }
  }

  document.addEventListener('visibilitychange', () => {
    if (document.visibilityState === 'hidden') send();
  });
  window.addEventListener('pagehide', send);
})();
