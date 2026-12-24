/* Ad loader for Random Jingle: Monetag In-Page-Push.
 * In-Page-Push is a notification-style banner Monetag draws inside the page
 * itself (no browser permission, no service worker). The tag is only ever
 * injected after explicit ad-cookie consent (RJConsent 'granted'), never for
 * ad-free accounts, never on the admin pages, only while online and only
 * once per page - see updatePushAds() in app.js. Its position (top/bottom)
 * is set in the Monetag dashboard (zone settings).
 *
 * v73-v75 used Monetag's *push notifications* instead (a service worker
 * variant sw.js?…&p=…). cleanupLegacyPush() undoes that for anyone who
 * still has it: cancels the push subscription and goes back to plain sw.js.
 */
const RJAds = (() => {
  const INPAGE_ZONE = '12559785';
  const INPAGE_TAG_SRC = 'https://nap5k.com/tag.min.js';
  let tagInjected = false;

  function loadInPagePush() {
    if (tagInjected) return;
    tagInjected = true;
    const script = document.createElement('script');
    script.dataset.zone = INPAGE_ZONE;
    script.src = INPAGE_TAG_SRC;
    script.async = true;
    document.body.appendChild(script);
  }

  // Monetag's banner can't be "unloaded" again - after consent is withdrawn
  // (or ad-free was bought) mid-session the page is reloaded once, so no
  // further ad requests go out.
  function unloadIfActive() {
    if (!tagInjected) return;
    // Identifiers Monetag's tag keeps on this origin (seen in tests); its
    // own cookies live on Monetag's domains and can't be removed from here.
    try {
      ['generatedGid', 'syncId', 'syncOrigin'].forEach((key) => localStorage.removeItem(key));
      if (window.indexedDB) indexedDB.deleteDatabase('xtgb');
    } catch (err) { /* best effort */ }
    window.location.reload();
  }

  function isLegacyPushWorkerUrl(url) {
    try {
      return new URL(url, location.href).searchParams.has('p');
    } catch (err) {
      return false;
    }
  }

  async function cleanupLegacyPush() {
    if (!('serviceWorker' in navigator)) return false;
    try {
      const registration = await navigator.serviceWorker.getRegistration();
      if (!registration) return false;
      const worker = registration.active || registration.waiting || registration.installing;
      const subscription = registration.pushManager ? await registration.pushManager.getSubscription() : null;
      if (subscription) await subscription.unsubscribe();
      return !!(worker && isLegacyPushWorkerUrl(worker.scriptURL));
    } catch (err) {
      console.warn('Alte Push-Werbung konnte nicht entfernt werden', err);
      return false;
    }
  }

  return { loadInPagePush, unloadIfActive, cleanupLegacyPush, isActive: () => tagInjected };
})();
