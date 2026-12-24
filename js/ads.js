/* Ad loader for Random Jingle: Monetag push notifications (the former
 * A-Ads banner was removed in v75).
 */
const RJAds = (() => {
  // ---- Monetag push notifications ----
  // The tag is only ever injected after explicit ad-cookie consent, never for ad-free accounts and only once per page
  // (also inside the Android app / TWA - a deliberate decision by the
  // operator). The tag itself then asks the browser for
  // notification permission; nobody gets push ads without saying yes there.
  const PUSH_ZONE = '12559494';
  const PUSH_TAG_SRC = `https://5gvci.com/act/files/tag.min.js?z=${PUSH_ZONE}`;
  const APP_SW_URL = new URL('sw.js', document.baseURI);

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
    if (!pushSupported || pushTagInjected) return;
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
    return pushSupported && consent === 'granted' && !adFree;
  }

  return { loadPushTag, disablePush, pushWanted, isPushWorkerUrl };
})();
