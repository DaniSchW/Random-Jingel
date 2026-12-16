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

  return { requestAd };
})();
