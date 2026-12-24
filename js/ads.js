/* A-Ads loader for Random Jingle.
 * A-Ads needs no SDK/loader script -- the ad is just an iframe that
 * fetches its own content from a-ads.com once it has a src. Exactly like
 * the previous AdSense integration, that src is only ever set after
 * explicit ad-cookie consent (RJConsent.getStatus() === 'granted') and
 * while online -- never speculatively, and the iframe has no src in the
 * static HTML at all. If consent is later revoked, app.js just hides the
 * slot again rather than clearing the src (clearing it would just cause a
 * fresh request on the next grant anyway, for a single banner slot it's
 * not worth the extra bookkeeping).
 */
const RJAds = (() => {
  const AD_UNIT = '2465943';
  const AD_SRC = `https://acceptable.a-ads.com/${AD_UNIT}/?size=Adaptive`;

  let requested = false;

  // Points the given iframe at the real ad src. Guarded so repeated calls
  // (e.g. from online/offline flapping) don't keep re-requesting the ad.
  function requestAd(iframeEl) {
    if (requested || !iframeEl) return;
    try {
      iframeEl.src = AD_SRC;
      requested = true;
    } catch (err) {
      console.warn('A-Ads: Anzeige konnte nicht geladen werden', err);
    }
  }

  // ---- Monetag push notifications ----
  // Same rule as the banner: the tag is only ever injected after explicit
  // ad-cookie consent, never for ad-free accounts, never inside the Android
  // app (TWA - Google Play does not allow ads delivered as notifications)
  // and only once per page. The tag itself then asks the browser for
  // notification permission; nobody gets push ads without saying yes there.
  const PUSH_ZONE = '12559494';
  const PUSH_TAG_SRC = `https://5gvci.com/act/files/tag.min.js?z=${PUSH_ZONE}`;
  const APP_SW_URL = new URL('sw.js', document.baseURI);

  // The Android app opens the site with an android-app:// referrer on its
  // first navigation; remembered for the rest of the tab's session.
  const IS_TWA = (() => {
    try {
      if (document.referrer.startsWith('android-app://')) sessionStorage.setItem('rj_twa', '1');
      return sessionStorage.getItem('rj_twa') === '1';
    } catch (err) {
      return document.referrer.startsWith('android-app://');
    }
  })();

  const pushSupported = 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window;
  let pushAllowed = false;
  let pushTagInjected = false;

  function isPushWorkerUrl(url) {
    try {
      return new URL(url, location.href).searchParams.has('p');
    } catch (err) {
      return false;
    }
  }

  // There can only be ONE service worker for the app's scope. Monetag would
  // normally register its own file there, which would replace the offline
  // cache worker. Every registration it asks for is redirected to the app's
  // own sw.js (with Monetag's parameters kept), which loads Monetag's push
  // handlers on top of the cache logic - see the top of sw.js.
  if (pushSupported) {
    const originalRegister = navigator.serviceWorker.register.bind(navigator.serviceWorker);
    navigator.serviceWorker.register = function register(scriptUrl, options) {
      let target;
      try {
        target = new URL(scriptUrl, location.href);
      } catch (err) {
        return originalRegister(scriptUrl, options);
      }
      if (target.origin !== location.origin || !target.searchParams.has('p')) {
        return originalRegister(scriptUrl, options);
      }
      if (!pushAllowed) {
        return Promise.reject(new Error('Push-Werbung ist nicht freigegeben'));
      }
      const rewritten = new URL(APP_SW_URL.href);
      rewritten.search = target.search;
      return originalRegister(rewritten.href, Object.assign({}, options, { scope: './' }));
    };
  }

  function loadPushTag() {
    if (!pushSupported || IS_TWA || pushTagInjected) return;
    pushAllowed = true;
    pushTagInjected = true;
    const script = document.createElement('script');
    script.src = PUSH_TAG_SRC;
    script.async = true;
    script.dataset.cfasync = 'false';
    document.head.appendChild(script);
  }

  // Consent withdrawn / ad-free: cancel the push subscription and go back to
  // the plain app worker (without any Monetag code).
  async function disablePush() {
    pushAllowed = false;
    if (!pushSupported) return;
    try {
      const registration = await navigator.serviceWorker.getRegistration();
      const worker = registration && (registration.active || registration.waiting || registration.installing);
      if (!worker || !isPushWorkerUrl(worker.scriptURL)) return;
      const subscription = await registration.pushManager.getSubscription();
      if (subscription) await subscription.unsubscribe();
      await navigator.serviceWorker.register(APP_SW_URL.href);
    } catch (err) {
      console.warn('Push-Werbung konnte nicht abgeschaltet werden', err);
    }
  }

  // Push may be offered at all on this device/consent state? (Used by the
  // service worker registration in app.js to keep an active push worker.)
  function pushWanted(consent, adFree) {
    return pushSupported && !IS_TWA && consent === 'granted' && !adFree;
  }

  return { requestAd, loadPushTag, disablePush, pushWanted, isPushWorkerUrl, isTwa: () => IS_TWA };
})();
