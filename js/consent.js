/* Ad-cookie consent for Random Jingle (Phase 4).
 * A tiny, purely local module: the decision is stored in an actual browser
 * cookie (the thing being consented to), never touches the network, and
 * works fully offline. Three states: null (no decision yet), 'granted',
 * 'denied'. app.js/js/ads.js use this to decide whether to load A-Ads and
 * show the ad slot at all — 'denied' (or no decision yet) means no ads,
 * full stop, there's no non-consent-requiring fallback provider anymore.
 */
const RJConsent = (() => {
  const COOKIE_NAME = 'rj_ad_consent';
  const MAX_AGE_DAYS = 180;
  // A "yes" is stored as "granted-2": version 2 of the banner names Monetag
  // (incl. push) next to A-Ads. An older plain "granted" only covered A-Ads,
  // so it counts as "no decision yet" and the banner asks again. A "no"
  // stays valid as it is - declining never needs to be re-asked.
  const GRANTED_VALUE = 'granted-2';
  const listeners = new Set();

  function readCookie() {
    const match = document.cookie.match(new RegExp(`(?:^|; )${COOKIE_NAME}=([^;]*)`));
    const value = match ? decodeURIComponent(match[1]) : null;
    if (value === GRANTED_VALUE) return 'granted';
    return value === 'denied' ? 'denied' : null;
  }

  function writeCookie(value) {
    const maxAgeSeconds = MAX_AGE_DAYS * 24 * 60 * 60;
    document.cookie = `${COOKIE_NAME}=${value}; max-age=${maxAgeSeconds}; path=/; SameSite=Lax`;
  }

  let current = readCookie();

  function getStatus() {
    return current; // null | 'granted' | 'denied'
  }

  function setStatus(value) {
    if (value !== 'granted' && value !== 'denied') return;
    current = value;
    writeCookie(value === 'granted' ? GRANTED_VALUE : value);
    for (const cb of listeners) cb(current);
  }

  function onChange(cb) {
    listeners.add(cb);
    return () => listeners.delete(cb);
  }

  return { getStatus, setStatus, onChange };
})();
