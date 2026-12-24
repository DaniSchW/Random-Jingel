/* Random Jingle - app logic. IndexedDB is always the source of truth for
 * the UI (offline-first); RJSync (Phase 2) is a best-effort layer that
 * mirrors changes to Supabase when configured, online and authenticated. */
(() => {
  'use strict';

  const state = {
    categories: [],
    jinglesByCategory: new Map(), // categoryId -> jingle[]
    hotkeyMap: new Map(), // hotkey string -> jingle
  };

  const jingleButtonEls = new Map(); // jingleId -> { btn, timeSpan, progressEl, hintEl? }
  const randomButtonEls = new Map(); // categoryId -> button element
  const sequenceProgressEls = new Map(); // categoryId -> "Jingle x von y" span (sequential mode only)

  // ---- View mode (Settings -> Ansicht) ----
  // Pure display preference, not synced across devices (unlike language):
  // stored client-side only, same as the admin session token.
  const VIEW_MODE_STORAGE_KEY = 'rj_view_mode';
  const GRID_CATEGORY_STORAGE_KEY = 'rj_grid_category';

  // Same "pay or ads" lever as Cloud-Sync (see RJSync.onSignedIn() /
  // RJConsent.onChange() below): someone who neither allows ads nor has the
  // ad-free subscription is capped at a small number of categories, as a
  // conversion incentive. Admins/superadmins are exempt (same reason as the
  // sync gate - nobody should get locked out of Verwaltung by this), as is
  // anyone who already accepted ads or bought ad-free.
  const FREE_CATEGORY_LIMIT = 2;

  function canCreateMoreCategories() {
    const sync = RJSync.getStatus();
    if (sync.isAdmin || sync.adFree) return true;
    if (RJConsent.getStatus() === 'granted') return true;
    return state.categories.length < FREE_CATEGORY_LIMIT;
  }

  function getViewMode() {
    try {
      return localStorage.getItem(VIEW_MODE_STORAGE_KEY) === 'grid' ? 'grid' : 'scroll';
    } catch (err) {
      return 'scroll';
    }
  }

  function setViewMode(mode) {
    try {
      localStorage.setItem(VIEW_MODE_STORAGE_KEY, mode === 'grid' ? 'grid' : 'scroll');
    } catch (err) { /* private browsing etc. - just won't persist across reloads */ }
    render();
  }

  // ---- DOM refs ----
  const categoryListEl = document.getElementById('categoryList');
  const emptyStateEl = document.getElementById('emptyState');

  const addMenuBtn = document.getElementById('addMenuBtn');
  const addMenu = document.getElementById('addMenu');
  const addCategoryMenuItem = document.getElementById('addCategoryMenuItem');
  const addJingleMenuItem = document.getElementById('addJingleMenuItem');

  const categoryDialog = document.getElementById('categoryDialog');
  const categoryForm = document.getElementById('categoryForm');
  const categoryDialogTitle = document.getElementById('categoryDialogTitle');
  const categoryIdInput = document.getElementById('categoryId');
  const categoryNameInput = document.getElementById('categoryName');
  const categoryColorInput = document.getElementById('categoryColor');
  const categoryColorSwatches = document.getElementById('categoryColorSwatches');
  const categoryPlaybackModeSelect = document.getElementById('categoryPlaybackMode');
  const deleteCategoryBtn = document.getElementById('deleteCategoryBtn');

  const jingleDialog = document.getElementById('jingleDialog');
  const jingleForm = document.getElementById('jingleForm');
  const jingleDialogTitle = document.getElementById('jingleDialogTitle');
  const jingleIdInput = document.getElementById('jingleId');
  const jingleFileInput = document.getElementById('jingleFile');
  const jingleFileHint = document.getElementById('jingleFileHint');
  const jingleSourceNoteHint = document.getElementById('jingleSourceNoteHint');
  const jingleNameInput = document.getElementById('jingleName');
  const jingleCategorySelect = document.getElementById('jingleCategory');
  const jingleColorOverrideEnabled = document.getElementById('jingleColorOverrideEnabled');
  const jingleColorField = document.getElementById('jingleColorField');
  const jingleColorInput = document.getElementById('jingleColor');
  const jingleColorSwatches = document.getElementById('jingleColorSwatches');
  const jingleTrimBtn = document.getElementById('jingleTrimBtn');
  const deleteJingleBtn = document.getElementById('deleteJingleBtn');
  const jingleHotkeyDisplay = document.getElementById('jingleHotkeyDisplay');
  const jingleHotkeyAssignBtn = document.getElementById('jingleHotkeyAssignBtn');
  const jingleHotkeyClearBtn = document.getElementById('jingleHotkeyClearBtn');
  const jingleHotkeyInput = document.getElementById('jingleHotkeyInput');
  const jingleSearchSection = document.getElementById('jingleSearchSection');
  const jingleSearchTabSfx = document.getElementById('jingleSearchTabSfx');
  const jingleSearchTabMusic = document.getElementById('jingleSearchTabMusic');
  const jingleSearchInput = document.getElementById('jingleSearchInput');
  const jingleSearchBtn = document.getElementById('jingleSearchBtn');
  const jingleSearchStatus = document.getElementById('jingleSearchStatus');
  const jingleSearchResults = document.getElementById('jingleSearchResults');

  const accountBtn = document.getElementById('accountBtn');
  const accountDialog = document.getElementById('accountDialog');
  const authForm = document.getElementById('authForm');
  const authLoggedOutView = document.getElementById('authLoggedOutView');
  const authSyncGateHint = document.getElementById('authSyncGateHint');
  const authSyncGateActions = document.getElementById('authSyncGateActions');
  const authUseWithAdsBtn = document.getElementById('authUseWithAdsBtn');
  const authLoggedInView = document.getElementById('authLoggedInView');
  const authEmailInput = document.getElementById('authEmail');
  const authMessage = document.getElementById('authMessage');
  const authSendBtn = document.getElementById('authSendBtn');
  const authUserEmail = document.getElementById('authUserEmail');
  const syncStatusText = document.getElementById('syncStatusText');
  const signOutBtn = document.getElementById('signOutBtn');
  const syncNowBtn = document.getElementById('syncNowBtn');
  const billingSection = document.getElementById('billingSection');
  const billingBlockedHint = document.getElementById('billingBlockedHint');
  const billingActiveStatus = document.getElementById('billingActiveStatus');
  const billingInactiveHint = document.getElementById('billingInactiveHint');
  const billingBuyBtn = document.getElementById('billingBuyBtn');
  const billingUseWithAdsBtn = document.getElementById('billingUseWithAdsBtn');
  const billingManageBtn = document.getElementById('billingManageBtn');
  const billingTerms = document.getElementById('billingTerms');
  const billingTermsCheck = document.getElementById('billingTermsCheck');
  const billingTermsAgbLink = document.getElementById('billingTermsAgbLink');
  const billingTermsWithdrawalLink = document.getElementById('billingTermsWithdrawalLink');
  const accountCancelLink = document.getElementById('accountCancelLink');
  const accountWithdrawLink = document.getElementById('accountWithdrawLink');
  const billingMessage = document.getElementById('billingMessage');
  const billingNoInvoices = document.getElementById('billingNoInvoices');
  const billingInvoiceList = document.getElementById('billingInvoiceList');

  const settingsBtn = document.getElementById('settingsBtn');
  const settingsDialog = document.getElementById('settingsDialog');
  const languageSelect = document.getElementById('languageSelect');
  const themeSwitch = document.getElementById('themeSwitch');
  const viewModeSelect = document.getElementById('viewModeSelect');
  const adConsentSelect = document.getElementById('adConsentSelect');
  const openTrashBtn = document.getElementById('openTrashBtn');
  const footerSupportBtn = document.getElementById('footerSupportBtn');

  const trashDialog = document.getElementById('trashDialog');
  const trashList = document.getElementById('trashList');
  const trashEmptyHint = document.getElementById('trashEmptyHint');

  const consentBanner = document.getElementById('consentBanner');
  const consentAcceptBtn = document.getElementById('consentAcceptBtn');
  const consentDeclineBtn = document.getElementById('consentDeclineBtn');
  const consentBuyBtn = document.getElementById('consentBuyBtn');

  // The legal pages only exist in German and English (see impressum.html /
  // impressum.en.html etc.) — every other supported language falls back to
  // the English version rather than showing an empty/broken page.
  const footerImprintLink = document.getElementById('footerImprintLink');
  const footerPrivacyLink = document.getElementById('footerPrivacyLink');
  const footerTermsLink = document.getElementById('footerTermsLink');
  const footerCancelLink = document.getElementById('footerCancelLink');
  const footerWithdrawalLink = document.getElementById('footerWithdrawalLink');
  function updateLegalLinks() {
    const suffix = RJI18n.getLanguage() === 'de' ? '' : '.en';
    footerImprintLink.href = `impressum${suffix}.html`;
    footerPrivacyLink.href = `datenschutz${suffix}.html`;
    footerTermsLink.href = `agb${suffix}.html`;
    footerCancelLink.href = `kuendigen${suffix}.html`;
    footerWithdrawalLink.href = `widerruf${suffix}.html`;
    accountCancelLink.href = `kuendigen${suffix}.html`;
    accountWithdrawLink.href = `widerruf${suffix}.html`;
    billingTermsAgbLink.href = `agb${suffix}.html`;
    billingTermsWithdrawalLink.href = `widerruf${suffix}.html`;
  }

  const helpToggle = document.getElementById('helpToggle');
  const helpPanel = document.getElementById('helpPanel');

  const appViewEl = document.getElementById('appView');
  const adminBtn = document.getElementById('adminBtn');
  const adminView = document.getElementById('adminView');
  const adminBackBtn = document.getElementById('adminBackBtn');
  const adminLoading = document.getElementById('adminLoading');
  const adminLoginForm = document.getElementById('adminLoginForm');
  const adminLoginEmail = document.getElementById('adminLoginEmail');
  const adminLoginMessage = document.getElementById('adminLoginMessage');
  const adminLoginSendBtn = document.getElementById('adminLoginSendBtn');
  const adminNoAccess = document.getElementById('adminNoAccess');
  const adminNoAccessMessage = document.getElementById('adminNoAccessMessage');
  const adminSwitchAccountBtn = document.getElementById('adminSwitchAccountBtn');
  const adminDenied = document.getElementById('adminDenied');
  const adminContent = document.getElementById('adminContent');
  const adminStatTotal = document.getElementById('adminStatTotal');
  const adminStat7 = document.getElementById('adminStat7');
  const adminStat30 = document.getElementById('adminStat30');
  const adminUserRows = document.getElementById('adminUserRows');
  const adminTabs = document.getElementById('adminTabs');
  const adminPanelUsers = document.getElementById('adminPanelUsers');
  const adminPanelUsage = document.getElementById('adminPanelUsage');
  const adminPanelStatus = document.getElementById('adminPanelStatus');
  const adminPanelVat = document.getElementById('adminPanelVat');
  const adminPanelStripe = document.getElementById('adminPanelStripe');
  const adminPanelInvoices = document.getElementById('adminPanelInvoices');
  const adminInvoicesRows = document.getElementById('adminInvoicesRows');
  const adminInvoicesEmpty = document.getElementById('adminInvoicesEmpty');
  const adminUsageTotalVisits = document.getElementById('adminUsageTotalVisits');
  const adminUsageAvgDuration = document.getElementById('adminUsageAvgDuration');
  const adminUsageRows = document.getElementById('adminUsageRows');
  const adminStatusUsers = document.getElementById('adminStatusUsers');
  const adminStatusJingles = document.getElementById('adminStatusJingles');
  const adminStatusStorage = document.getElementById('adminStatusStorage');
  const adminStatusPhp = document.getElementById('adminStatusPhp');
  const adminStatusChecks = document.getElementById('adminStatusChecks');
  const adminVatCurrentRegime = document.getElementById('adminVatCurrentRegime');
  const adminVatRows = document.getElementById('adminVatRows');
  const adminVatForm = document.getElementById('adminVatForm');
  const adminVatEffectiveFrom = document.getElementById('adminVatEffectiveFrom');
  const adminVatRegime = document.getElementById('adminVatRegime');
  const adminVatRateField = document.getElementById('adminVatRateField');
  const adminVatRate = document.getElementById('adminVatRate');
  const adminVatFormMessage = document.getElementById('adminVatFormMessage');
  const adminStripeStatusList = document.getElementById('adminStripeStatusList');
  const adminStripeForm = document.getElementById('adminStripeForm');
  const adminStripeSecretKey = document.getElementById('adminStripeSecretKey');
  const adminStripeSecretKeyClear = document.getElementById('adminStripeSecretKeyClear');
  const adminStripeWebhookSecret = document.getElementById('adminStripeWebhookSecret');
  const adminStripeWebhookSecretClear = document.getElementById('adminStripeWebhookSecretClear');
  const adminStripePrice = document.getElementById('adminStripePrice');
  const adminStripeWebhookUrl = document.getElementById('adminStripeWebhookUrl');
  const adminStripeFormMessage = document.getElementById('adminStripeFormMessage');
  const adminInvoicesSumTotal = document.getElementById('adminInvoicesSumTotal');
  const adminInvoicesSumPaid = document.getElementById('adminInvoicesSumPaid');
  const adminInvoicesSumOpen = document.getElementById('adminInvoicesSumOpen');
  const adminInvoicesFilterStatus = document.getElementById('adminInvoicesFilterStatus');
  const adminInvoicesFilterSearch = document.getElementById('adminInvoicesFilterSearch');
  const adminInvoicesExportBtn = document.getElementById('adminInvoicesExportBtn');
  const adminInvoicePreviewBtn = document.getElementById('adminInvoicePreviewBtn');
  const adminMailPreviewBtn = document.getElementById('adminMailPreviewBtn');
  const adminMailPreview = document.getElementById('adminMailPreview');
  const adminInvoiceCreateBtn = document.getElementById('adminInvoiceCreateBtn');
  const unlockDialog = document.getElementById('unlockDialog');
  const unlockForm = document.getElementById('unlockForm');
  const unlockUserId = document.getElementById('unlockUserId');
  const unlockUserEmail = document.getElementById('unlockUserEmail');
  const unlockCurrentStatus = document.getElementById('unlockCurrentStatus');
  const unlockDuration = document.getElementById('unlockDuration');
  const unlockCustomDaysField = document.getElementById('unlockCustomDaysField');
  const unlockCustomDays = document.getElementById('unlockCustomDays');
  const unlockRevokeBtn = document.getElementById('unlockRevokeBtn');
  const invoiceCreateDialog = document.getElementById('invoiceCreateDialog');
  const invoiceCreateForm = document.getElementById('invoiceCreateForm');
  const invoiceCreateUser = document.getElementById('invoiceCreateUser');
  const invoiceCreateAmount = document.getElementById('invoiceCreateAmount');
  const invoiceCreateDescription = document.getElementById('invoiceCreateDescription');
  const invoiceCreatePaymentMode = document.getElementById('invoiceCreatePaymentMode');
  const invoiceCreateDueDaysField = document.getElementById('invoiceCreateDueDaysField');
  const invoiceCreateDueDays = document.getElementById('invoiceCreateDueDays');
  const invoiceCreateGrantsAdFree = document.getElementById('invoiceCreateGrantsAdFree');
  const invoiceCreateAdFreeDaysField = document.getElementById('invoiceCreateAdFreeDaysField');
  const invoiceCreateAdFreeDays = document.getElementById('invoiceCreateAdFreeDays');
  const invoiceCreateAddressName = document.getElementById('invoiceCreateAddressName');
  const invoiceCreateAddressLine1 = document.getElementById('invoiceCreateAddressLine1');
  const invoiceCreateAddressZip = document.getElementById('invoiceCreateAddressZip');
  const invoiceCreateAddressCity = document.getElementById('invoiceCreateAddressCity');
  const invoiceCreateAddressCountry = document.getElementById('invoiceCreateAddressCountry');
  const invoiceCreateMessage = document.getElementById('invoiceCreateMessage');

  const exportDataBtn = document.getElementById('exportDataBtn');
  const importDataBtn = document.getElementById('importDataBtn');
  const storageNote = document.getElementById('storageNote');
  const storageStatus = document.getElementById('storageStatus');
  const importFileInput = document.getElementById('importFileInput');
  const importChoiceDialog = document.getElementById('importChoiceDialog');
  const importMergeBtn = document.getElementById('importMergeBtn');
  const importOverwriteBtn = document.getElementById('importOverwriteBtn');
  const importCancelBtn = document.getElementById('importCancelBtn');

  const masterVolumeInput = document.getElementById('masterVolume');
  const stopAllBtn = document.getElementById('stopAllBtn');
  const toastEl = document.getElementById('toast');

  // ---- Utilities ----
  let toastTimer = null;
  let lastAdminAuthKey = null;
  let lastAccountAuthKey = null;
  let lastHandledSyncError = null;
  // The /platform route path. Declared this early (rather than down by
  // isAdminRouteActive()) because RJSync.onStatusChange's callback below
  // fires synchronously on registration and already calls
  // isAdminRouteActive() - a const declared later would still be in its
  // temporal dead zone at that point and throw. Same reason
  // ADS_CONSENT_GATE_ENABLED lives here instead of next to
  // updateAdArea()/updateConsentBanner() further down - that same callback
  // also calls both of those now (to react to e.g. adFree changing).
  const ADMIN_PATH = '/platform';
  const ADS_CONSENT_GATE_ENABLED = true;
  // Set once RJSync.init() has finished - see updatePushAds() further down.
  let pushAdsReady = false;
  function showToast(message) {
    toastEl.textContent = message;
    toastEl.classList.remove('hidden');
    clearTimeout(toastTimer);
    toastTimer = setTimeout(() => toastEl.classList.add('hidden'), 2600);
  }

  function contrastTextColor(hex) {
    const c = (hex || '#7c3aed').replace('#', '');
    const full = c.length === 3 ? c.split('').map((ch) => ch + ch).join('') : c;
    const r = parseInt(full.substring(0, 2), 16) || 0;
    const g = parseInt(full.substring(2, 4), 16) || 0;
    const b = parseInt(full.substring(4, 6), 16) || 0;
    const luminance = (0.299 * r + 0.587 * g + 0.114 * b) / 255;
    return luminance > 0.62 ? '#1a1a1a' : '#ffffff';
  }

  function applyColorVars(el, color) {
    el.style.setProperty('--btn-bg', color);
    el.style.setProperty('--btn-text', contrastTextColor(color));
  }

  function closeDialog(dialog) {
    if (dialog.open) dialog.close();
  }

  // ---- Hotkeys (Phase 9) ----
  // Stored/synced as "5" or "ctrl+5" (digits 1-9 only, optional Ctrl/Cmd).
  function normalizeHotkeyEvent(e) {
    const m = /^Digit([1-9])$/.exec(e.code);
    if (!m) return null;
    return (e.ctrlKey || e.metaKey) ? `ctrl+${m[1]}` : m[1];
  }

  function formatHotkeyBadge(hotkey) {
    return hotkey.startsWith('ctrl+') ? `⌃${hotkey.slice(5)}` : hotkey;
  }

  function formatHotkeyFull(hotkey) {
    if (!hotkey) return RJI18n.t('jingleDialog.hotkeyNone');
    return hotkey.startsWith('ctrl+')
      ? `${RJI18n.t('jingleDialog.hotkeyCtrlPrefix')}${hotkey.slice(5)}`
      : hotkey;
  }

  // ---- Data loading ----
  async function loadState() {
    const [categories, jingles] = await Promise.all([
      RJDB.getAllCategories(),
      RJDB.getAllJingles(),
    ]);
    state.categories = categories;
    state.jinglesByCategory = new Map();
    for (const cat of categories) state.jinglesByCategory.set(cat.id, []);
    for (const jingle of jingles) {
      if (!state.jinglesByCategory.has(jingle.categoryId)) {
        state.jinglesByCategory.set(jingle.categoryId, []);
      }
      state.jinglesByCategory.get(jingle.categoryId).push(jingle);
    }
    state.hotkeyMap = new Map();
    for (const jingle of jingles) {
      if (jingle.hotkey) state.hotkeyMap.set(jingle.hotkey, jingle);
    }
    render();
    syncAddJingleAvailability();
    // Erster Jingle da (angelegt, importiert oder per Sync geladen): um
    // dauerhaften Speicher bitten. Läuft pro Seitenaufruf höchstens einmal.
    ensurePersistentStorage();
  }

  function syncAddJingleAvailability() {
    addJingleMenuItem.disabled = state.categories.length === 0;
  }

  // ---- Rendering ----
  function render() {
    categoryListEl.innerHTML = '';
    jingleButtonEls.clear();
    randomButtonEls.clear();
    sequenceProgressEls.clear();

    if (state.categories.length === 0) {
      emptyStateEl.classList.remove('hidden');
      return;
    }
    emptyStateEl.classList.add('hidden');

    if (getViewMode() === 'grid') {
      renderGridView();
    } else {
      for (const cat of state.categories) {
        categoryListEl.appendChild(renderCategoryRow(cat));
      }
    }
  }

  // Shared between the scroll and grid views: category name/edit button,
  // jingle count and (while in sequential mode) the "Jingle x von y" readout.
  function buildCategoryHeading(cat, jingles) {
    const heading = document.createElement('div');
    heading.className = 'category-heading';

    const dot = document.createElement('span');
    dot.className = 'category-color-dot';
    dot.style.background = cat.color;

    const nameBtn = document.createElement('button');
    nameBtn.type = 'button';
    nameBtn.className = 'category-name-btn';
    nameBtn.title = RJI18n.t('category.editTitle');
    nameBtn.innerHTML = `<span>${escapeHtml(cat.name)}</span><span class="edit-hint" aria-hidden="true">${RJIcons.svg('pencil')}</span>`;
    nameBtn.addEventListener('click', () => openCategoryDialog(cat));

    const count = document.createElement('span');
    count.className = 'category-count';
    count.textContent = RJI18n.tCount('category.jingleCount', jingles.length);

    const isSequential = cat.playbackMode === 'sequential';
    const sequenceProgress = document.createElement('span');
    sequenceProgress.className = 'category-sequence-progress';
    if (!isSequential) sequenceProgress.classList.add('hidden');
    sequenceProgressEls.set(cat.id, sequenceProgress);
    updateSequenceProgressDisplay(cat.id, cat.sequentialIndex ?? 0, jingles.length);

    heading.append(dot, nameBtn, count, sequenceProgress);
    const moveControls = buildCategoryMoveControls(cat);
    if (moveControls) heading.append(moveControls);
    return heading;
  }

  // Pfeile zum Verschieben der Kategorie. In der Listenansicht hoch/runter,
  // in der Kachelansicht (Tabs nebeneinander) links/rechts.
  function buildCategoryMoveControls(cat) {
    if (state.categories.length < 2) return null;
    const index = state.categories.findIndex((c) => c.id === cat.id);
    if (index < 0) return null;
    const horizontal = getViewMode() === 'grid';
    const group = document.createElement('div');
    group.className = 'category-move';
    const make = (dir, delta, icon, labelKey, disabled) => {
      const btn = document.createElement('button');
      btn.type = 'button';
      btn.className = 'category-move-btn';
      btn.dataset.dir = dir;
      btn.title = RJI18n.t(labelKey);
      btn.setAttribute('aria-label', `${RJI18n.t(labelKey)}: ${cat.name}`);
      btn.innerHTML = RJIcons.svg(icon);
      btn.disabled = disabled;
      btn.addEventListener('click', () => moveCategory(cat.id, delta, dir));
      return btn;
    };
    const last = state.categories.length - 1;
    group.append(
      make('prev', -1, horizontal ? 'moveLeft' : 'moveUp', horizontal ? 'category.moveLeft' : 'category.moveUp', index === 0),
      make('next', 1, horizontal ? 'moveRight' : 'moveDown', horizontal ? 'category.moveRight' : 'category.moveDown', index === last),
    );
    return group;
  }

  let categoryMoveBusy = false;
  async function moveCategory(categoryId, delta, dir) {
    if (categoryMoveBusy) return;
    const from = state.categories.findIndex((c) => c.id === categoryId);
    const to = from + delta;
    if (from < 0 || to < 0 || to >= state.categories.length) return;
    categoryMoveBusy = true;
    try {
      const cats = state.categories.slice();
      const [moved] = cats.splice(from, 1);
      cats.splice(to, 0, moved);
      await RJDB.reorderCategories(cats.map((c) => c.id));
      cats.forEach((c, i) => { c.order = i; });
      state.categories = cats;
      render();
      RJSync.pushSoon();
      // Verschobene Kategorie im Blick behalten und den Fokus auf denselben
      // Pfeil legen, damit mehrfaches Tippen/Enter weiter verschiebt.
      const sel = `[data-category-id="${CSS.escape(String(categoryId))}"]`;
      const row = categoryListEl.querySelector(sel);
      if (row) {
        row.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
        let btn = row.querySelector(`.category-move-btn[data-dir="${dir}"]`);
        if (btn && btn.disabled) btn = row.querySelector('.category-move-btn:not(:disabled)');
        if (btn) btn.focus({ preventScroll: true });
      }
    } catch (err) {
      console.error('Kategorie verschieben fehlgeschlagen', err);
    } finally {
      categoryMoveBusy = false;
    }
  }

  // Shared between the scroll and grid views: the Random/Next button.
  function buildRandomButton(cat, jingles) {
    const isSequential = cat.playbackMode === 'sequential';
    const randomBtn = document.createElement('button');
    randomBtn.type = 'button';
    randomBtn.className = 'random-btn';
    if (isSequential) {
      randomBtn.innerHTML = `<span class="random-icon" aria-hidden="true">${RJIcons.svg('skipForward')}</span><span>${escapeHtml(RJI18n.t('random.nextLabel'))}</span>`;
      randomBtn.addEventListener('click', () => playSequential(cat));
    } else {
      randomBtn.innerHTML = `<span class="random-icon" aria-hidden="true">${RJIcons.svg('shuffle')}</span><span>${escapeHtml(RJI18n.t('random.label'))}</span>`;
      randomBtn.addEventListener('click', () => playRandom(cat));
    }
    applyColorVars(randomBtn, cat.color);
    // Nothing to play yet - dim it up front instead of only explaining via
    // a toast after the tap (see .random-btn:disabled in css/style.css).
    randomBtn.disabled = jingles.length === 0;
    randomButtonEls.set(cat.id, randomBtn);
    return randomBtn;
  }

  function renderCategoryRow(cat) {
    const jingles = state.jinglesByCategory.get(cat.id) || [];

    const row = document.createElement('section');
    row.className = 'category-row';
    row.dataset.categoryId = String(cat.id);

    const heading = buildCategoryHeading(cat, jingles);

    const body = document.createElement('div');
    body.className = 'category-body';

    const randomBtn = buildRandomButton(cat, jingles);

    const scroll = document.createElement('div');
    scroll.className = 'jingle-scroll';
    scroll.dataset.i18nEmpty = RJI18n.t('empty.noJingles');

    for (const jingle of jingles) {
      scroll.appendChild(renderJingleItem(jingle));
    }
    scroll.dataset.categoryId = String(cat.id);
    wireScrollFade(scroll);

    const addQuickBtn = document.createElement('button');
    addQuickBtn.type = 'button';
    addQuickBtn.className = 'add-jingle-quick';
    addQuickBtn.title = RJI18n.t('jingle.addToCategoryTitle');
    addQuickBtn.textContent = '+';
    addQuickBtn.addEventListener('click', () => openJingleDialog(null, cat.id));
    scroll.appendChild(addQuickBtn);

    body.append(randomBtn, scroll);
    row.append(heading, body);
    return row;
  }

  // ---- Grid / cart-wall view (alternative to the default horizontal
  // scroll): one category visible at a time, picked via tabs, its jingles
  // laid out as a numbered grid instead of a scroll strip -- closer to a
  // classic radio cart wall, handy on a PC with a mouse. ----
  function renderGridView() {
    let activeId = null;
    try { activeId = localStorage.getItem(GRID_CATEGORY_STORAGE_KEY); } catch (err) { /* ignore */ }
    if (!state.categories.some((c) => String(c.id) === activeId)) {
      activeId = String(state.categories[0].id);
    }
    const activeCat = state.categories.find((c) => String(c.id) === activeId);

    const tabs = document.createElement('nav');
    tabs.className = 'grid-tabs';
    tabs.setAttribute('role', 'tablist');
    for (const cat of state.categories) {
      const tab = document.createElement('button');
      tab.type = 'button';
      tab.className = 'grid-tab';
      tab.setAttribute('role', 'tab');
      tab.setAttribute('aria-selected', String(cat.id) === activeId);
      if (String(cat.id) === activeId) tab.classList.add('is-active');

      const dot = document.createElement('span');
      dot.className = 'grid-tab-dot';
      dot.style.background = cat.color;

      const label = document.createElement('span');
      label.textContent = cat.name;

      tab.append(dot, label);
      tab.addEventListener('click', () => {
        try { localStorage.setItem(GRID_CATEGORY_STORAGE_KEY, String(cat.id)); } catch (err) { /* ignore */ }
        render();
      });
      tabs.appendChild(tab);
    }
    categoryListEl.appendChild(tabs);

    if (activeCat) {
      categoryListEl.appendChild(renderGridPanel(activeCat));
    }
  }

  function renderGridPanel(cat) {
    const jingles = state.jinglesByCategory.get(cat.id) || [];

    const panel = document.createElement('section');
    panel.className = 'grid-panel';
    panel.dataset.categoryId = String(cat.id);

    const headRow = document.createElement('div');
    headRow.className = 'grid-panel-head';
    headRow.append(buildCategoryHeading(cat, jingles), buildRandomButton(cat, jingles));

    const grid = document.createElement('div');
    grid.className = 'jingle-grid';
    grid.dataset.i18nEmpty = RJI18n.t('empty.noJingles');

    jingles.forEach((jingle, index) => {
      grid.appendChild(renderGridJingleItem(jingle, index));
    });

    const addTile = document.createElement('button');
    addTile.type = 'button';
    addTile.className = 'grid-add-tile';
    addTile.title = RJI18n.t('jingle.addToCategoryTitle');
    addTile.textContent = '+';
    addTile.addEventListener('click', () => openJingleDialog(null, cat.id));
    grid.appendChild(addTile);

    panel.append(headRow, grid);
    return panel;
  }

  function renderGridJingleItem(jingle, index) {
    const item = document.createElement('div');
    item.className = 'grid-jingle-item';
    item.dataset.jingleId = String(jingle.id);

    const btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'grid-jingle-btn';

    const topRow = document.createElement('span');
    topRow.className = 'grid-jingle-top-row';

    const numberSpan = document.createElement('span');
    numberSpan.className = 'grid-jingle-number';
    numberSpan.textContent = String(index + 1).padStart(2, '0');
    topRow.appendChild(numberSpan);

    const nameSpan = document.createElement('span');
    nameSpan.className = 'grid-jingle-name';
    nameSpan.textContent = jingle.name;

    const hintSpan = document.createElement('span');
    hintSpan.className = 'grid-jingle-hint';
    hintSpan.textContent = RJI18n.t('grid.readyHint');

    const timeSpan = document.createElement('span');
    timeSpan.className = 'grid-jingle-time hidden';

    const progressEl = document.createElement('span');
    progressEl.className = 'grid-jingle-progress';
    progressEl.setAttribute('aria-hidden', 'true');

    if (jingle.hotkey) {
      const hotkeyBadge = document.createElement('span');
      hotkeyBadge.className = 'grid-jingle-hotkey';
      hotkeyBadge.textContent = formatHotkeyBadge(jingle.hotkey);
      topRow.appendChild(hotkeyBadge);
    }
    btn.append(topRow, nameSpan, hintSpan, timeSpan, progressEl);
    applyColorVars(btn, jingle.color || categoryColorOf(jingle.categoryId));
    btn.addEventListener('click', () => playJingle(jingle, [btn]));

    const editBtn = document.createElement('button');
    editBtn.type = 'button';
    editBtn.className = 'grid-jingle-edit-btn';
    editBtn.title = RJI18n.t('jingle.editTitle');
    editBtn.innerHTML = RJIcons.svg('pencil');
    editBtn.addEventListener('click', (e) => {
      e.stopPropagation();
      openJingleDialog(jingle);
    });

    item.append(btn, editBtn);
    jingleButtonEls.set(jingle.id, { btn, timeSpan, progressEl, hintEl: hintSpan });
    return item;
  }

  // Toggles can-scroll-left/-right (see css/style.css) so the edge fade
  // only ever shows on a side that actually has more jingles scrolled out
  // of view, instead of a static fade that would also dim the first/last
  // button when there's nothing more in that direction.
  function wireScrollFade(scroll) {
    const update = () => {
      scroll.classList.toggle('can-scroll-left', scroll.scrollLeft > 2);
      scroll.classList.toggle('can-scroll-right', scroll.scrollLeft < scroll.scrollWidth - scroll.clientWidth - 2);
    };
    scroll.addEventListener('scroll', update, { passive: true });
    // ResizeObserver (rather than a plain window 'resize' listener) also
    // catches an orientation change or the row's own content changing
    // width without the viewport itself resizing - and fires once with
    // the initial size right after observe(), so no separate first call
    // is needed here.
    new ResizeObserver(update).observe(scroll);
  }

  function renderJingleItem(jingle) {
    const item = document.createElement('div');
    item.className = 'jingle-item';
    item.dataset.jingleId = String(jingle.id);

    const btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'jingle-btn';

    const nameSpan = document.createElement('span');
    nameSpan.className = 'jingle-btn-name';
    nameSpan.textContent = jingle.name;

    const timeSpan = document.createElement('span');
    timeSpan.className = 'jingle-btn-time hidden';

    const progressEl = document.createElement('span');
    progressEl.className = 'jingle-btn-progress';
    progressEl.setAttribute('aria-hidden', 'true');

    btn.append(nameSpan, timeSpan, progressEl);
    if (jingle.hotkey) {
      const hotkeyBadge = document.createElement('span');
      hotkeyBadge.className = 'jingle-btn-hotkey';
      hotkeyBadge.textContent = formatHotkeyBadge(jingle.hotkey);
      btn.appendChild(hotkeyBadge);
    }
    applyColorVars(btn, jingle.color || categoryColorOf(jingle.categoryId));
    btn.addEventListener('click', () => playJingle(jingle, [btn]));

    const editBtn = document.createElement('button');
    editBtn.type = 'button';
    editBtn.className = 'jingle-edit-btn';
    editBtn.title = RJI18n.t('jingle.editTitle');
    editBtn.innerHTML = RJIcons.svg('pencil');
    editBtn.addEventListener('click', (e) => {
      e.stopPropagation();
      openJingleDialog(jingle);
    });

    const dragHandle = document.createElement('button');
    dragHandle.type = 'button';
    dragHandle.className = 'jingle-drag-handle';
    dragHandle.title = RJI18n.t('jingle.dragHandleTitle');
    dragHandle.setAttribute('aria-label', RJI18n.t('jingle.dragHandleTitle'));
    dragHandle.innerHTML = RJIcons.svg('grip');

    item.append(btn, editBtn, dragHandle);
    jingleButtonEls.set(jingle.id, { btn, timeSpan, progressEl });
    return item;
  }

  // ---- Drag & Drop für Jingles: innerhalb einer Kategorie und in andere ----
  // Pointer Events statt nativem HTML5-DnD (auf Touch unzuverlässig), so
  // dass Maus und Finger denselben Weg nehmen. Die Kachel selbst wandert
  // gedimmt an die Zielposition, ein schwebender Ghost folgt dem Zeiger.
  //
  // move/up/cancel hängen während des Ziehens am window, nicht am Griff:
  // Die Kachel wird beim Umsortieren im DOM verschoben, und dabei hebt der
  // Browser ein setPointerCapture auf. Vorher kam das pointerup deshalb oft
  // nie an, und die Ghost-Grafik blieb mitten auf der Seite hängen.
  const JINGLE_DRAG_EDGE = 64; // px vom Rand, ab dem die Seite mitscrollt
  let jingleDrag = null;

  function categoryByKey(key) {
    return state.categories.find((c) => String(c.id) === String(key)) || null;
  }

  function jingleIdsIn(scrollEl) {
    return Array.from(scrollEl.querySelectorAll('.jingle-item')).map((el) => el.dataset.jingleId).filter(Boolean);
  }

  function placeDraggedJingle(scrollEl, clientX) {
    const item = jingleDrag.item;
    const siblings = Array.from(scrollEl.querySelectorAll('.jingle-item')).filter((el) => el !== item);
    for (const sib of siblings) {
      const r = sib.getBoundingClientRect();
      if (clientX < r.left + r.width / 2) {
        if (sib.previousElementSibling !== item) scrollEl.insertBefore(item, sib);
        return;
      }
    }
    // Hinter allen anderen -> letzter Platz vor dem "+"-Knopf der Zeile.
    const addBtn = scrollEl.querySelector('.add-jingle-quick');
    if (addBtn) {
      if (item.nextElementSibling !== addBtn) scrollEl.insertBefore(item, addBtn);
    } else if (scrollEl.lastElementChild !== item) {
      scrollEl.appendChild(item);
    }
  }

  function updateJingleDragTarget(x, y) {
    const hit = document.elementFromPoint(x, y);
    const row = hit ? hit.closest('.category-row') : null;
    const target = row && categoryListEl.contains(row) ? row : null;
    if (target !== jingleDrag.targetRow) {
      if (jingleDrag.targetRow) jingleDrag.targetRow.classList.remove('jingle-drop-target');
      jingleDrag.targetRow = target;
      if (target && target.dataset.categoryId !== jingleDrag.fromCategoryId) target.classList.add('jingle-drop-target');
    }
    if (!target) return;
    const scrollEl = target.querySelector('.jingle-scroll');
    if (!scrollEl) return;
    jingleDrag.targetScroll = scrollEl;
    placeDraggedJingle(scrollEl, x);
  }

  // Seite (hoch/runter) und Zielzeile (links/rechts) scrollen mit, wenn
  // der Zeiger nahe am Rand steht - sonst kämen weit entfernte Kategorien
  // oder Plätze am Ende einer langen Zeile nie in Reichweite.
  function jingleDragAutoScroll() {
    if (!jingleDrag) return;
    const { lastX: x, lastY: y } = jingleDrag;
    const bar = document.querySelector('.bottom-bar');
    const barVisible = bar && getComputedStyle(bar).display !== 'none';
    const bottom = barVisible ? bar.getBoundingClientRect().top : window.innerHeight;
    let dy = 0;
    if (y < JINGLE_DRAG_EDGE) dy = -Math.min(24, Math.ceil((JINGLE_DRAG_EDGE - y) / 3));
    else if (y > bottom - JINGLE_DRAG_EDGE) dy = Math.min(24, Math.ceil((y - (bottom - JINGLE_DRAG_EDGE)) / 3));
    let moved = false;
    if (dy) {
      const before = window.scrollY;
      window.scrollBy(0, dy);
      moved = window.scrollY !== before;
    }
    const scrollEl = jingleDrag.targetScroll;
    if (scrollEl) {
      const r = scrollEl.getBoundingClientRect();
      if (y >= r.top - 20 && y <= r.bottom + 20) {
        const before = scrollEl.scrollLeft;
        if (x < r.left + 36) scrollEl.scrollLeft -= 10;
        else if (x > r.right - 36) scrollEl.scrollLeft += 10;
        moved = moved || scrollEl.scrollLeft !== before;
      }
    }
    if (moved) updateJingleDragTarget(x, y);
    jingleDrag.raf = requestAnimationFrame(jingleDragAutoScroll);
  }

  function onJingleDragMove(e) {
    if (!jingleDrag || e.pointerId !== jingleDrag.pointerId) return;
    e.preventDefault();
    jingleDrag.lastX = e.clientX;
    jingleDrag.lastY = e.clientY;
    jingleDrag.ghost.style.left = `${e.clientX - jingleDrag.offsetX}px`;
    jingleDrag.ghost.style.top = `${e.clientY - jingleDrag.offsetY}px`;
    updateJingleDragTarget(e.clientX, e.clientY);
  }

  function onJingleDragKey(e) {
    if (e.key === 'Escape') onJingleDragEnd(null, true);
  }

  async function onJingleDragEnd(e, cancelled = false) {
    if (!jingleDrag) return;
    if (e && e.pointerId != null && e.pointerId !== jingleDrag.pointerId) return;
    const drag = jingleDrag;
    jingleDrag = null;
    cancelAnimationFrame(drag.raf);
    window.removeEventListener('pointermove', onJingleDragMove);
    window.removeEventListener('pointerup', onJingleDragEnd);
    window.removeEventListener('pointercancel', onJingleDragEnd);
    window.removeEventListener('blur', onJingleDragEnd);
    document.removeEventListener('keydown', onJingleDragKey);
    document.body.classList.remove('is-dragging-jingle');
    drag.item.classList.remove('jingle-item-dragging');
    if (drag.targetRow) drag.targetRow.classList.remove('jingle-drop-target');
    // Sicherheitsnetz: nie einen verwaisten Ghost stehen lassen.
    document.querySelectorAll('.jingle-drag-ghost').forEach((g) => g.remove());

    // Abgebrochen (Esc, Fenster verlassen, Browser-Abbruch): alles zurück.
    const toScroll = drag.item.closest('.jingle-scroll');
    if (cancelled || (e && e.type !== 'pointerup') || !toScroll) {
      render();
      return;
    }

    const fromCat = categoryByKey(drag.fromCategoryId);
    const toCat = categoryByKey(toScroll.dataset.categoryId);
    if (!fromCat || !toCat) { render(); return; }
    const toIds = jingleIdsIn(toScroll);
    try {
      if (fromCat === toCat) {
        await RJDB.reorderJingles(toIds);
        const byId = new Map((state.jinglesByCategory.get(fromCat.id) || []).map((j) => [String(j.id), j]));
        const list = toIds.map((id) => byId.get(id)).filter(Boolean);
        list.forEach((j, i) => { j.order = i; });
        state.jinglesByCategory.set(fromCat.id, list);
      } else {
        const fromScroll = categoryListEl.querySelector(`.jingle-scroll[data-category-id="${CSS.escape(String(fromCat.id))}"]`);
        const fromIds = fromScroll ? jingleIdsIn(fromScroll) : [];
        const all = new Map();
        for (const j of [...(state.jinglesByCategory.get(fromCat.id) || []), ...(state.jinglesByCategory.get(toCat.id) || [])]) {
          all.set(String(j.id), j);
        }
        const jingle = all.get(drag.jingleId);
        if (!jingle) { render(); return; }
        await RJDB.updateJingle(jingle.id, { categoryId: toCat.id });
        jingle.categoryId = toCat.id;
        await RJDB.reorderJingles(toIds);
        await RJDB.reorderJingles(fromIds);
        const toList = toIds.map((id) => all.get(id)).filter(Boolean);
        const fromList = fromIds.map((id) => all.get(id)).filter(Boolean);
        toList.forEach((j, i) => { j.order = i; });
        fromList.forEach((j, i) => { j.order = i; });
        state.jinglesByCategory.set(toCat.id, toList);
        state.jinglesByCategory.set(fromCat.id, fromList);
        // Neu zeichnen: Farbe, Jingle-Anzahl und Random-Knopf beider
        // Kategorien hängen an der Zuordnung.
        render();
        showToast(RJI18n.t('jingle.movedToCategory', { name: toCat.name }));
      }
      RJSync.pushSoon();
    } catch (err) {
      console.error('Jingle verschieben fehlgeschlagen', err);
      render();
    }
  }

  categoryListEl.addEventListener('pointerdown', (e) => {
    const handle = e.target.closest('.jingle-drag-handle');
    if (!handle || jingleDrag) return;
    if (e.pointerType === 'mouse' && e.button !== 0) return;
    const item = handle.closest('.jingle-item');
    const scrollEl = item ? item.closest('.jingle-scroll') : null;
    if (!scrollEl) return;
    e.preventDefault();

    const rect = item.getBoundingClientRect();
    const ghost = item.querySelector('.jingle-btn').cloneNode(true);
    ghost.classList.add('jingle-drag-ghost');
    ghost.style.width = `${rect.width}px`;
    ghost.style.left = `${rect.left}px`;
    ghost.style.top = `${rect.top}px`;
    document.body.appendChild(ghost);
    item.classList.add('jingle-item-dragging');
    document.body.classList.add('is-dragging-jingle');

    jingleDrag = {
      item,
      ghost,
      jingleId: item.dataset.jingleId,
      pointerId: e.pointerId,
      offsetX: e.clientX - rect.left,
      offsetY: e.clientY - rect.top,
      fromCategoryId: scrollEl.dataset.categoryId,
      targetRow: null,
      targetScroll: scrollEl,
      lastX: e.clientX,
      lastY: e.clientY,
      raf: 0,
    };
    window.addEventListener('pointermove', onJingleDragMove, { passive: false });
    window.addEventListener('pointerup', onJingleDragEnd);
    window.addEventListener('pointercancel', onJingleDragEnd);
    window.addEventListener('blur', onJingleDragEnd);
    document.addEventListener('keydown', onJingleDragKey);
    jingleDrag.raf = requestAnimationFrame(jingleDragAutoScroll);
  });

  function categoryColorOf(categoryId) {
    const cat = state.categories.find((c) => c.id === categoryId);
    return cat ? cat.color : '#7c3aed';
  }

  function escapeHtml(str) {
    const div = document.createElement('div');
    div.textContent = str;
    return div.innerHTML;
  }

  // ---- Playback ----
  // Cut points (Phase 6) are metadata only — the stored file is untouched.
  // trimStart null means "from the start"; trimEnd null means "to the end".
  function trimRangeFor(jingle) {
    const start = jingle.trimStart != null ? jingle.trimStart : 0;
    const duration = jingle.trimEnd != null && jingle.trimEnd > start ? jingle.trimEnd - start : undefined;
    return { start, duration };
  }

  // Progress bar + "0:03 / 0:08" readout (Phase 7) on the jingle's own
  // button — driven by RJAudio's requestAnimationFrame loop, so this just
  // paints whatever elapsed/total it's handed.
  function formatTime(seconds) {
    const s = Math.max(0, Math.floor(seconds));
    return `${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')}`;
  }

  function updateJingleProgress(refs, elapsed, total) {
    if (!refs) return;
    const pct = total > 0 ? Math.min(100, (elapsed / total) * 100) : 0;
    refs.progressEl.style.width = `${pct}%`;
    refs.timeSpan.textContent = `${formatTime(elapsed)} / ${formatTime(total)}`;
    refs.timeSpan.classList.remove('hidden');
    if (refs.hintEl) refs.hintEl.classList.add('hidden');
  }

  function resetJingleProgress(refs) {
    if (!refs) return;
    refs.progressEl.style.width = '0%';
    refs.timeSpan.textContent = '';
    refs.timeSpan.classList.add('hidden');
    if (refs.hintEl) refs.hintEl.classList.remove('hidden');
  }

  // Shuffle state per category: which jingles have already been played in
  // the current round (by tap, Random or Next) and which one played last.
  // The Random button only draws from the jingles not played yet in this
  // round; once all have had their turn a new round starts - without the
  // one that just played, so the round boundary can't repeat it either.
  // Kept in sessionStorage so an automatic update reload mid-show doesn't
  // reset the round.
  const SHUFFLE_STORAGE_KEY = 'rj_shuffle_state';
  const playedInRound = new Map(); // categoryId -> Set(jingleId)
  const lastPlayedByCategory = new Map(); // categoryId -> jingleId
  try {
    const saved = JSON.parse(sessionStorage.getItem(SHUFFLE_STORAGE_KEY) || 'null');
    if (saved && Array.isArray(saved.played) && Array.isArray(saved.last)) {
      for (const [catId, ids] of saved.played) playedInRound.set(catId, new Set(ids));
      for (const [catId, id] of saved.last) lastPlayedByCategory.set(catId, id);
    }
  } catch (err) { /* no saved round - start fresh */ }

  function saveShuffleState() {
    try {
      sessionStorage.setItem(SHUFFLE_STORAGE_KEY, JSON.stringify({
        played: Array.from(playedInRound, ([catId, ids]) => [catId, Array.from(ids)]),
        last: Array.from(lastPlayedByCategory),
      }));
    } catch (err) { /* storage full/blocked - in-memory state still works */ }
  }

  function markJinglePlayed(jingle) {
    let played = playedInRound.get(jingle.categoryId);
    if (!played) {
      played = new Set();
      playedInRound.set(jingle.categoryId, played);
    }
    played.add(jingle.id);
    lastPlayedByCategory.set(jingle.categoryId, jingle.id);
    saveShuffleState();
  }

  function pickShuffled(cat, jingles) {
    if (jingles.length === 1) return jingles[0];
    const played = playedInRound.get(cat.id) || new Set();
    let candidates = jingles.filter((j) => !played.has(j.id));
    if (candidates.length === 0) {
      // Everyone had their turn: new round, minus the one that just played.
      playedInRound.set(cat.id, new Set());
      const lastId = lastPlayedByCategory.get(cat.id);
      candidates = jingles.filter((j) => j.id !== lastId);
    }
    return candidates[Math.floor(Math.random() * candidates.length)];
  }

  async function playJingle(jingle, extraButtons = []) {
    markJinglePlayed(jingle);
    const refs = jingleButtonEls.get(jingle.id);
    const btn = refs && refs.btn;
    const buttons = [btn, ...extraButtons].filter(Boolean);

    let blob = jingle.blob;
    if (!blob) {
      // Synced from another device but the audio hasn't been cached here yet.
      showToast(RJI18n.t('toast.downloadingAudio'));
      blob = await RJSync.ensureBlob(jingle);
      if (!blob) {
        showToast(RJI18n.t('toast.audioUnavailable'));
        return;
      }
    }

    try {
      RJAudio.ensureContext();
      const { start, duration } = trimRangeFor(jingle);
      await RJAudio.play(jingle.id, blob, {
        start,
        duration,
        onStart: () => buttons.forEach((b) => b.classList.add('playing')),
        onProgress: (elapsed, total) => updateJingleProgress(refs, elapsed, total),
        onEnd: () => {
          buttons.forEach((b) => b.classList.remove('playing'));
          resetJingleProgress(refs);
        },
      });
    } catch (err) {
      console.error(err);
      showToast(RJI18n.t('toast.playbackFailed'));
    }
  }

  function playRandom(cat) {
    const jingles = state.jinglesByCategory.get(cat.id) || [];
    if (jingles.length === 0) {
      showToast(RJI18n.t('category.noJinglesToast', { name: cat.name }));
      return;
    }
    const jingle = pickShuffled(cat, jingles);
    const randomBtn = randomButtonEls.get(cat.id);
    playJingle(jingle, [randomBtn]);
  }

  // "Jingle {current} von {total}" — current is 1-based. Shown/updated
  // whenever a category is in sequential mode; hidden entirely otherwise.
  function updateSequenceProgressDisplay(categoryId, zeroBasedIndex, total) {
    const el = sequenceProgressEls.get(categoryId);
    if (!el) return;
    if (total <= 0) {
      el.classList.add('hidden');
      return;
    }
    el.textContent = RJI18n.t('category.sequenceProgress', { current: zeroBasedIndex + 1, total });
  }

  // Sequential playback (Phase 11): plays the jingle at the category's
  // stored sequentialIndex (following Part 1's drag-and-drop `order`),
  // then advances that index for next time, wrapping back to the start
  // after the last jingle. RJDB.advanceSequentialIndex() does the read/
  // clamp/increment/persist in one go and hands back the index that
  // should play *now*, so this can't race itself on a fast double-click.
  async function playSequential(cat) {
    const jingles = state.jinglesByCategory.get(cat.id) || [];
    if (jingles.length === 0) {
      showToast(RJI18n.t('category.noJinglesToast', { name: cat.name }));
      return;
    }
    const index = await RJDB.advanceSequentialIndex(cat.id, jingles.length);
    cat.sequentialIndex = (index + 1) % jingles.length;
    updateSequenceProgressDisplay(cat.id, index, jingles.length);
    RJSync.pushSoon();

    const jingle = jingles[index];
    const randomBtn = randomButtonEls.get(cat.id);
    playJingle(jingle, [randomBtn]);
  }

  function stopAll() {
    RJAudio.stopAll();
    for (const refs of jingleButtonEls.values()) {
      refs.btn.classList.remove('playing');
      resetJingleProgress(refs);
    }
    for (const btn of randomButtonEls.values()) btn.classList.remove('playing');
  }

  // ---- Add menu (header +) ----
  function toggleAddMenu(forceOpen) {
    const shouldOpen = forceOpen ?? addMenu.classList.contains('hidden');
    addMenu.classList.toggle('hidden', !shouldOpen);
    addMenuBtn.setAttribute('aria-expanded', String(shouldOpen));
  }

  addMenuBtn.addEventListener('click', (e) => {
    e.stopPropagation();
    toggleAddMenu();
  });

  document.addEventListener('click', (e) => {
    if (!addMenu.classList.contains('hidden') && !addMenu.contains(e.target) && e.target !== addMenuBtn) {
      toggleAddMenu(false);
    }
  });

  addCategoryMenuItem.addEventListener('click', () => {
    toggleAddMenu(false);
    if (!canCreateMoreCategories()) {
      showToast(RJI18n.t('category.limitReachedToast', { limit: FREE_CATEGORY_LIMIT }));
      return;
    }
    openCategoryDialog(null);
  });

  addJingleMenuItem.addEventListener('click', () => {
    if (addJingleMenuItem.disabled) return;
    toggleAddMenu(false);
    openJingleDialog(null);
  });

  // ---- Category dialog ----
  function openCategoryDialog(cat) {
    categoryForm.reset();
    if (cat) {
      categoryDialogTitle.textContent = RJI18n.t('categoryDialog.editTitle');
      categoryIdInput.value = String(cat.id);
      categoryNameInput.value = cat.name;
      categoryColorInput.value = cat.color;
      categoryPlaybackModeSelect.value = cat.playbackMode === 'sequential' ? 'sequential' : 'random';
      deleteCategoryBtn.classList.remove('hidden');
    } else {
      categoryDialogTitle.textContent = RJI18n.t('categoryDialog.newTitle');
      categoryIdInput.value = '';
      categoryColorInput.value = randomNiceColor();
      categoryPlaybackModeSelect.value = 'random';
      deleteCategoryBtn.classList.add('hidden');
    }
    syncColorSwatchSelection(categoryColorInput, categoryColorSwatches);
    categoryDialog.showModal();
    categoryNameInput.focus();
  }

  // Same colors randomNiceColor() below auto-assigns a brand-new category,
  // so a swatch is never offering a hue the app wouldn't also pick itself.
  const COLOR_PALETTE = ['#7c3aed', '#2563eb', '#059669', '#d97706', '#dc2626', '#db2777', '#0891b2', '#65a30d'];

  function randomNiceColor() {
    return COLOR_PALETTE[Math.floor(Math.random() * COLOR_PALETTE.length)];
  }

  // Renders the preset swatch row once per picker and wires clicks to set
  // the paired native <input type="color"> (still the only way to reach a
  // color outside the preset list) - see .color-picker in css/style.css.
  function buildColorSwatches(container, colorInput) {
    COLOR_PALETTE.forEach((hex) => {
      const swatch = document.createElement('button');
      swatch.type = 'button';
      swatch.className = 'color-swatch';
      swatch.style.setProperty('--swatch-color', hex);
      swatch.dataset.color = hex;
      swatch.setAttribute('aria-label', hex);
      swatch.addEventListener('click', () => {
        colorInput.value = hex;
        syncColorSwatchSelection(colorInput, container);
      });
      container.appendChild(swatch);
    });
    colorInput.addEventListener('input', () => syncColorSwatchSelection(colorInput, container));
  }

  function syncColorSwatchSelection(colorInput, container) {
    const current = colorInput.value.toLowerCase();
    container.querySelectorAll('.color-swatch').forEach((swatch) => {
      swatch.classList.toggle('is-selected', swatch.dataset.color.toLowerCase() === current);
    });
  }

  buildColorSwatches(categoryColorSwatches, categoryColorInput);
  buildColorSwatches(jingleColorSwatches, jingleColorInput);

  categoryForm.addEventListener('submit', async (e) => {
    e.preventDefault();
    const name = categoryNameInput.value.trim();
    const color = categoryColorInput.value;
    const playbackMode = categoryPlaybackModeSelect.value === 'sequential' ? 'sequential' : 'random';
    if (!name) return;

    const id = categoryIdInput.value || null;
    if (!id && !canCreateMoreCategories()) {
      closeDialog(categoryDialog);
      showToast(RJI18n.t('category.limitReachedToast', { limit: FREE_CATEGORY_LIMIT }));
      return;
    }
    try {
      if (id) {
        await RJDB.updateCategory(id, { name, color, playbackMode });
        showToast(RJI18n.t('toast.categoryUpdated'));
      } else {
        await RJDB.addCategory({ name, color, playbackMode });
        showToast(RJI18n.t('toast.categoryCreated'));
      }
      closeDialog(categoryDialog);
      await loadState();
      RJSync.pushSoon();
    } catch (err) {
      console.error(err);
      showToast(RJI18n.t('toast.saveFailed'));
    }
  });

  deleteCategoryBtn.addEventListener('click', async () => {
    const id = categoryIdInput.value;
    if (!id) return;
    const jingleCount = (state.jinglesByCategory.get(id) || []).length;
    const msg = jingleCount > 0
      ? RJI18n.t('categoryDialog.deleteConfirmWithJingles', { count: jingleCount })
      : RJI18n.t('categoryDialog.deleteConfirm');
    if (!confirm(msg)) return;
    await RJDB.deleteCategory(id);
    closeDialog(categoryDialog);
    showToast(RJI18n.t('toast.categoryDeleted'));
    await loadState();
    RJSync.pushSoon();
  });

  // ---- Jingle dialog ----
  let editingJingle = null;

  function openJingleDialog(jingle, presetCategoryId) {
    jingleForm.reset();
    populateCategorySelect();
    editingJingle = jingle || null;

    if (jingle) {
      jingleDialogTitle.textContent = RJI18n.t('jingleDialog.editTitle');
      jingleIdInput.value = String(jingle.id);
      jingleFileInput.required = false;
      jingleFileHint.textContent = jingle.fileName
        ? RJI18n.t('jingleDialog.fileHintKeepNamed', { fileName: jingle.fileName })
        : RJI18n.t('jingleDialog.fileHintKeepGeneric');
      jingleFileHint.classList.remove('hidden');
      if (jingle.sourceNote) {
        jingleSourceNoteHint.textContent = jingle.sourceNote;
        jingleSourceNoteHint.classList.remove('hidden');
      } else {
        jingleSourceNoteHint.classList.add('hidden');
      }
      jingleNameInput.value = jingle.name;
      jingleCategorySelect.value = String(jingle.categoryId);
      const hasOverride = Boolean(jingle.color);
      jingleColorOverrideEnabled.checked = hasOverride;
      jingleColorInput.value = jingle.color || categoryColorOf(jingle.categoryId);
      jingleColorField.classList.toggle('hidden', !hasOverride);
      jingleTrimBtn.classList.remove('hidden');
      deleteJingleBtn.classList.remove('hidden');
    } else {
      jingleDialogTitle.textContent = RJI18n.t('jingleDialog.newTitle');
      jingleIdInput.value = '';
      jingleFileInput.required = true;
      jingleFileHint.classList.add('hidden');
      jingleSourceNoteHint.classList.add('hidden');
      pendingImportMeta = null;
      if (presetCategoryId != null) jingleCategorySelect.value = String(presetCategoryId);
      jingleColorOverrideEnabled.checked = false;
      jingleColorInput.value = categoryColorOf(presetCategoryId ?? jingleCategorySelect.value);
      jingleColorField.classList.add('hidden');
      jingleTrimBtn.classList.add('hidden');
      deleteJingleBtn.classList.add('hidden');
    }
    syncColorSwatchSelection(jingleColorInput, jingleColorSwatches);
    jingleHotkeyInput.value = (jingle && jingle.hotkey) || '';
    updateHotkeyDisplay();
    resetJingleSearchSection(!jingle);
    jingleDialog.showModal();
    jingleNameInput.focus();
  }

  // ---- Royalty-free search (Sound Effects via Freesound) ----
  // Only shown when creating a brand-new jingle (not editing an existing
  // one), and only when RJMediaSearch itself considers the section usable
  // (API key configured in js/config.js AND currently online). Re-checked
  // every time the dialog opens, since connectivity can change between
  // visits without a page reload.
  let searchPreviewAudio = null;
  let searchPreviewBtnEl = null;

  function stopSearchPreview() {
    if (searchPreviewAudio) {
      searchPreviewAudio.pause();
      searchPreviewAudio = null;
    }
    if (searchPreviewBtnEl) {
      searchPreviewBtnEl.textContent = RJI18n.t('jingleSearch.previewPlay');
      searchPreviewBtnEl = null;
    }
  }

  // Set by selectSearchResult() right before it opens the trim editor;
  // picked up and merged into the new jingle's fields by jingleForm's
  // submit handler, then cleared. Only ever relevant for a brand-new
  // jingle (the search section never shows while editing one).
  let pendingImportMeta = null;

  function buildSourceNote(result) {
    const licenseLabel = RJMediaSearch.shortLicenseLabel(result.license);
    // Jamendo tracks that make it through the NC filter almost always still
    // need attribution (some form of "BY") -- the rare CC0 Jamendo track
    // doesn't, so it deliberately falls through to the generic note below
    // instead of claiming "attribution required" when none is needed.
    if (result.sourceLabel === 'Jamendo' && result.artist && licenseLabel !== 'CC0') {
      return RJI18n.t('jingleSearch.sourceNoteJamendoWithArtist', {
        title: result.trackTitle || result.title,
        artist: result.artist,
        license: licenseLabel || '?',
      });
    }
    return licenseLabel
      ? RJI18n.t('jingleSearch.sourceNoteWithLicense', { source: result.sourceLabel, license: licenseLabel })
      : RJI18n.t('jingleSearch.sourceNoteNoLicense', { source: result.sourceLabel });
  }

  // Downloads the result's actual audio, then opens the existing trim
  // editor (js/trim.js) against that not-yet-saved audio -- same waveform/
  // start-end-marker UI a normal upload gets, just before the jingle
  // exists rather than after. A random id (not a real jingle id yet) keeps
  // RJAudio's per-jingle buffer cache from confusing this import with any
  // other still-unsaved one from the same session.
  async function selectSearchResult(result, selectBtn) {
    stopSearchPreview();
    selectBtn.disabled = true;
    jingleSearchStatus.textContent = RJI18n.t('jingleSearch.importing');
    jingleSearchStatus.classList.remove('hidden');
    try {
      const res = await fetch(result.previewUrl);
      if (!res.ok) throw new Error(`HTTP ${res.status}`);
      const blob = await res.blob();
      const mimeType = blob.type || 'audio/mpeg';
      const fileName = `${result.title || 'import'}.${mimeType.includes('wav') ? 'wav' : 'mp3'}`;
      const file = new File([blob], fileName, { type: mimeType });
      const sourceNote = buildSourceNote(result);
      const tempId = crypto.randomUUID();

      jingleSearchStatus.classList.add('hidden');

      RJTrimUI.open({ id: tempId, name: result.title, trimStart: null, trimEnd: null }, file, {
        onSave: (trimStart, trimEnd) => {
          pendingImportMeta = { trimStart, trimEnd, sourceNote };
          jingleNameInput.value = result.title;
          const dt = new DataTransfer();
          dt.items.add(file);
          jingleFileInput.files = dt.files;
          jingleFileHint.classList.add('hidden');
        },
      });
    } catch (err) {
      console.warn('Import fehlgeschlagen', err);
      jingleSearchStatus.textContent = RJI18n.t('jingleSearch.importFailed');
      jingleSearchStatus.classList.remove('hidden');
    } finally {
      selectBtn.disabled = false;
    }
  }

  function renderSearchResults(results) {
    jingleSearchResults.innerHTML = '';
    for (const result of results) {
      const li = document.createElement('li');
      li.className = 'jingle-search-result';

      const title = document.createElement('span');
      title.className = 'jingle-search-result-title';
      title.textContent = result.title;
      title.title = result.title;

      const duration = document.createElement('span');
      duration.className = 'jingle-search-result-duration';
      duration.textContent = formatTime(result.durationSeconds);

      const previewBtn = document.createElement('button');
      previewBtn.type = 'button';
      previewBtn.className = 'btn btn-ghost jingle-search-result-preview-btn';
      previewBtn.textContent = RJI18n.t('jingleSearch.previewPlay');
      previewBtn.setAttribute('aria-label', RJI18n.t('jingleSearch.previewAriaLabel', { title: result.title }));
      previewBtn.addEventListener('click', () => {
        if (searchPreviewBtnEl === previewBtn) {
          stopSearchPreview();
          return;
        }
        stopSearchPreview();
        try {
          const audio = new Audio(result.previewUrl);
          audio.addEventListener('ended', stopSearchPreview);
          audio.addEventListener('error', stopSearchPreview);
          audio.play().catch(() => stopSearchPreview());
          searchPreviewAudio = audio;
          searchPreviewBtnEl = previewBtn;
          previewBtn.textContent = RJI18n.t('jingleSearch.previewStop');
        } catch (err) {
          console.warn('Vorhören fehlgeschlagen', err);
          stopSearchPreview();
        }
      });

      const selectBtn = document.createElement('button');
      selectBtn.type = 'button';
      selectBtn.className = 'btn btn-primary jingle-search-result-select-btn';
      selectBtn.textContent = RJI18n.t('jingleSearch.selectButton');
      selectBtn.addEventListener('click', () => selectSearchResult(result, selectBtn));

      li.append(title, duration, previewBtn, selectBtn);
      jingleSearchResults.appendChild(li);
    }
  }

  // 'sfx' or 'music' -- which of the two sources the search bar currently
  // queries. Sound Effects is the default/most relevant tab for jingles.
  let activeSearchTab = 'sfx';

  async function runJingleSearch() {
    const query = jingleSearchInput.value;
    const searchFn = activeSearchTab === 'music' ? RJMediaSearch.searchMusic : RJMediaSearch.searchSoundEffects;
    stopSearchPreview();
    jingleSearchResults.innerHTML = '';
    jingleSearchStatus.textContent = RJI18n.t('jingleSearch.searching');
    jingleSearchStatus.classList.remove('hidden');
    const outcome = await searchFn(query);
    if (outcome.error) {
      jingleSearchStatus.textContent = RJI18n.t('jingleSearch.error');
      jingleSearchStatus.classList.remove('hidden');
      return;
    }
    if (outcome.results.length === 0) {
      jingleSearchStatus.textContent = RJI18n.t('jingleSearch.noResults');
      jingleSearchStatus.classList.remove('hidden');
      return;
    }
    jingleSearchStatus.classList.add('hidden');
    renderSearchResults(outcome.results);
  }

  jingleSearchBtn.addEventListener('click', runJingleSearch);
  jingleSearchInput.addEventListener('keydown', (e) => {
    if (e.key === 'Enter') {
      e.preventDefault();
      runJingleSearch();
    }
  });

  function setActiveSearchTab(tab) {
    activeSearchTab = tab;
    jingleSearchTabSfx.classList.toggle('active', tab === 'sfx');
    jingleSearchTabMusic.classList.toggle('active', tab === 'music');
    stopSearchPreview();
    jingleSearchInput.value = '';
    jingleSearchResults.innerHTML = '';
    jingleSearchStatus.classList.add('hidden');
  }

  jingleSearchTabSfx.addEventListener('click', () => setActiveSearchTab('sfx'));
  jingleSearchTabMusic.addEventListener('click', () => setActiveSearchTab('music'));

  function resetJingleSearchSection(isNewJingle) {
    stopSearchPreview();
    jingleSearchInput.value = '';
    jingleSearchResults.innerHTML = '';
    jingleSearchStatus.classList.add('hidden');

    const sfxAvailable = isNewJingle && typeof RJMediaSearch !== 'undefined' && RJMediaSearch.soundEffectsAvailable();
    const musicAvailable = isNewJingle && typeof RJMediaSearch !== 'undefined' && RJMediaSearch.musicAvailable();
    jingleSearchSection.classList.toggle('hidden', !sfxAvailable && !musicAvailable);
    // Only offer a tab for a source that's actually configured -- e.g. if
    // just FREESOUND_API_KEY is set, the Music tab never even appears
    // rather than showing a permanently-broken option.
    jingleSearchTabSfx.classList.toggle('hidden', !sfxAvailable);
    jingleSearchTabMusic.classList.toggle('hidden', !musicAvailable);
    setActiveSearchTab(sfxAvailable ? 'sfx' : 'music');
  }

  jingleDialog.addEventListener('close', stopSearchPreview);

  function updateHotkeyDisplay() {
    jingleHotkeyDisplay.textContent = formatHotkeyFull(jingleHotkeyInput.value);
    jingleHotkeyClearBtn.classList.toggle('hidden', !jingleHotkeyInput.value);
  }

  let hotkeyListening = false;
  let hotkeyListenCleanup = null;

  function cancelHotkeyListening() {
    if (!hotkeyListening) return;
    hotkeyListening = false;
    if (hotkeyListenCleanup) hotkeyListenCleanup();
    hotkeyListenCleanup = null;
    updateHotkeyDisplay();
  }

  jingleHotkeyAssignBtn.addEventListener('click', () => {
    if (hotkeyListening) return;
    hotkeyListening = true;
    const prevLabel = jingleHotkeyAssignBtn.textContent;
    jingleHotkeyAssignBtn.textContent = RJI18n.t('jingleDialog.hotkeyListening');
    jingleHotkeyDisplay.textContent = RJI18n.t('jingleDialog.hotkeyListening');

    const onKey = (e) => {
      // A Ctrl/Cmd+digit combo fires a keydown for the modifier itself
      // first — ignore that one and keep listening for the actual key.
      if (e.key === 'Control' || e.key === 'Meta' || e.key === 'Shift' || e.key === 'Alt' || e.key === 'AltGraph') {
        return;
      }
      e.preventDefault();
      e.stopPropagation();
      hotkeyListening = false;
      document.removeEventListener('keydown', onKey, true);
      hotkeyListenCleanup = null;
      jingleHotkeyAssignBtn.textContent = prevLabel;

      if (e.key === 'Escape') {
        updateHotkeyDisplay();
        return;
      }
      const normalized = normalizeHotkeyEvent(e);
      if (!normalized) {
        updateHotkeyDisplay();
        showToast(RJI18n.t('jingleDialog.hotkeyInvalid'));
        return;
      }
      const excludeId = jingleIdInput.value || null;
      const conflict = state.hotkeyMap.get(normalized);
      if (conflict && conflict.id !== excludeId) {
        updateHotkeyDisplay();
        showToast(RJI18n.t('jingleDialog.hotkeyConflict', { name: conflict.name }));
        return;
      }
      jingleHotkeyInput.value = normalized;
      updateHotkeyDisplay();
    };
    hotkeyListenCleanup = () => {
      document.removeEventListener('keydown', onKey, true);
      jingleHotkeyAssignBtn.textContent = prevLabel;
    };
    document.addEventListener('keydown', onKey, true);
  });

  jingleHotkeyClearBtn.addEventListener('click', () => {
    jingleHotkeyInput.value = '';
    updateHotkeyDisplay();
  });

  jingleDialog.addEventListener('close', cancelHotkeyListening);

  jingleTrimBtn.addEventListener('click', async () => {
    if (!editingJingle) return;
    let blob = editingJingle.blob;
    if (!blob) {
      showToast(RJI18n.t('toast.downloadingAudio'));
      blob = await RJSync.ensureBlob(editingJingle);
      if (!blob) {
        showToast(RJI18n.t('toast.audioUnavailable'));
        return;
      }
    }
    RJTrimUI.open(editingJingle, blob, {
      onSave: async (trimStart, trimEnd) => {
        try {
          await RJDB.updateJingle(editingJingle.id, { trimStart, trimEnd });
          showToast(RJI18n.t('trim.saved'));
          await loadState();
          RJSync.pushSoon();
        } catch (err) {
          console.error(err);
          showToast(RJI18n.t('toast.saveFailed'));
        }
      },
    });
  });

  function populateCategorySelect() {
    jingleCategorySelect.innerHTML = '';
    for (const cat of state.categories) {
      const opt = document.createElement('option');
      opt.value = String(cat.id);
      opt.textContent = cat.name;
      jingleCategorySelect.appendChild(opt);
    }
  }

  jingleColorOverrideEnabled.addEventListener('change', () => {
    jingleColorField.classList.toggle('hidden', !jingleColorOverrideEnabled.checked);
  });

  jingleCategorySelect.addEventListener('change', () => {
    if (!jingleColorOverrideEnabled.checked) {
      jingleColorInput.value = categoryColorOf(jingleCategorySelect.value);
      syncColorSwatchSelection(jingleColorInput, jingleColorSwatches);
    }
  });

  jingleForm.addEventListener('submit', async (e) => {
    e.preventDefault();
    const name = jingleNameInput.value.trim();
    const categoryId = jingleCategorySelect.value;
    const color = jingleColorOverrideEnabled.checked ? jingleColorInput.value : null;
    const id = jingleIdInput.value || null;
    const file = jingleFileInput.files[0];

    if (!name || !categoryId) return;
    if (!id && !file) {
      showToast(RJI18n.t('toast.fileRequired'));
      return;
    }

    try {
      const changes = { name, categoryId, color, hotkey: jingleHotkeyInput.value || null };
      if (file) {
        changes.blob = file;
        changes.mimeType = file.type;
        changes.fileName = file.name;
      }
      // Trim range + source hint picked up from the royalty-free search
      // (see selectSearchResult()) -- only ever set for a brand-new jingle.
      if (pendingImportMeta) {
        changes.trimStart = pendingImportMeta.trimStart;
        changes.trimEnd = pendingImportMeta.trimEnd;
        changes.sourceNote = pendingImportMeta.sourceNote;
      }

      if (id) {
        await RJDB.updateJingle(id, changes);
        RJAudio.invalidate(id);
        showToast(RJI18n.t('toast.jingleUpdated'));
      } else {
        await RJDB.addJingle(changes);
        showToast(RJI18n.t('toast.jingleCreated'));
      }
      pendingImportMeta = null;
      closeDialog(jingleDialog);
      await loadState();
      RJSync.pushSoon();
    } catch (err) {
      console.error(err);
      showToast(RJI18n.t('toast.saveFailed'));
    }
  });

  deleteJingleBtn.addEventListener('click', async () => {
    const id = jingleIdInput.value;
    if (!id) return;
    if (!confirm(RJI18n.t('jingleDialog.deleteConfirm'))) return;
    RJAudio.stop(id);
    RJAudio.invalidate(id);
    await RJDB.deleteJingle(id);
    closeDialog(jingleDialog);
    showToast(RJI18n.t('toast.jingleDeleted'));
    await loadState();
    RJSync.pushSoon();
  });

  // ---- Generic dialog close buttons ----
  document.querySelectorAll('[data-close-dialog]').forEach((btn) => {
    btn.addEventListener('click', () => {
      const dialog = btn.closest('dialog');
      closeDialog(dialog);
    });
  });

  // ---- Bottom bar ----
  masterVolumeInput.addEventListener('input', () => {
    RJAudio.setMasterVolume(Number(masterVolumeInput.value) / 100);
  });

  stopAllBtn.addEventListener('click', stopAll);

  // Global hotkey playback (Phase 9): active whenever the app has focus,
  // except while typing in a field or while a dialog is open (both to avoid
  // hijacking normal typing, and because the hotkey-assign flow above uses
  // its own capture-phase listener that already stopPropagation()s).
  document.addEventListener('keydown', (e) => {
    if (hotkeyListening) return;
    const tag = e.target && e.target.tagName;
    if (tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT' || (e.target && e.target.isContentEditable)) return;
    if (document.querySelector('dialog[open]')) return;
    const normalized = normalizeHotkeyEvent(e);
    if (!normalized) return;
    const jingle = state.hotkeyMap.get(normalized);
    if (!jingle) return;
    e.preventDefault();
    playJingle(jingle);
  });

  // Footer links (Impressum/Datenschutz/AGB) are real pages now — plain
  // <a href> navigation, no JS needed.

  // ---- Service worker registration ----
  // A browser only re-checks sw.js for changes on its own schedule (per
  // spec, at most once every 24h) — far too slow for a visitor to notice a
  // shipped fix. .update() forces an immediate, unconditional re-fetch of
  // sw.js on every load, so a bumped CACHE_VERSION (and the fix that came
  // with it) takes effect on this visitor's very next visit instead of
  // however much later the browser would have gotten around to it.
  if ('serviceWorker' in navigator) {
    // sw.js calls skipWaiting()+clients.claim(), but this page already runs
    // the old cached JS - without a reload a new release only shows up on
    // the visit after next. Skipped on the very first install (no previous
    // controller), where nothing is stale.
    const hadController = !!navigator.serviceWorker.controller;
    let reloadingForUpdate = false;
    // Switching the Monetag push variant on/off (sw.js vs. sw.js?…&p=…)
    // also swaps the controller, but with the very same release - that must
    // not reload the page (it would interrupt playback, or loop). So only
    // reload when the worker reports a different CACHE_VERSION. Workers
    // from before v73 don't answer (null) and keep the old behavior.
    const askWorkerVersion = (worker) => new Promise((resolve) => {
      if (!worker) { resolve(null); return; }
      const channel = new MessageChannel();
      const timer = setTimeout(() => resolve(null), 1500);
      channel.port1.onmessage = (event) => { clearTimeout(timer); resolve(event.data || null); };
      try {
        worker.postMessage('rj-version', [channel.port2]);
      } catch (err) {
        clearTimeout(timer);
        resolve(null);
      }
    });
    const initialWorkerVersion = askWorkerVersion(navigator.serviceWorker.controller);
    navigator.serviceWorker.addEventListener('controllerchange', async () => {
      if (!hadController || reloadingForUpdate) return;
      const [before, after] = await Promise.all([
        initialWorkerVersion,
        askWorkerVersion(navigator.serviceWorker.controller),
      ]);
      if (before && after && before === after) return;
      if (reloadingForUpdate) return;
      reloadingForUpdate = true;
      window.location.reload();
    });
    window.addEventListener('load', async () => {
      try {
        // Leftover Monetag push subscription from v73-v75: cancel it.
        // Registering plain sw.js below then also replaces a leftover
        // sw.js?…&p=… worker.
        await RJAds.cleanupLegacyPush();
        const registration = await navigator.serviceWorker.register('sw.js');
        await registration.update();
      } catch (err) {
        console.warn('Service Worker Registrierung fehlgeschlagen', err);
      }
    });
  }

  // ---- Account / Cloud-Sync ----
  function formatSyncStatus(status) {
    if (status.syncing) return RJI18n.t('account.syncStatus.syncing');
    if (status.lastError === 'consent_required') return RJI18n.t('consent.syncBlockedToast');
    if (status.lastError) return RJI18n.t('account.syncStatus.failed', { error: status.lastError });
    if (!status.online) return RJI18n.t('account.syncStatus.offline');
    if (status.lastSyncAt) {
      const locale = RJI18n.getLocale();
      return RJI18n.t('account.syncStatus.lastSync', { time: new Date(status.lastSyncAt).toLocaleTimeString(locale) });
    }
    return RJI18n.t('account.syncStatus.never');
  }

  function formatBillingAmount(cents, currency) {
    return new Intl.NumberFormat(RJI18n.getLocale(), { style: 'currency', currency: currency.toUpperCase() }).format(cents / 100);
  }

  function renderBillingInvoices(invoices) {
    billingInvoiceList.innerHTML = '';
    billingNoInvoices.classList.toggle('hidden', invoices.length > 0);
    for (const invoice of invoices) {
      const li = document.createElement('li');
      li.className = 'billing-invoice-row';

      const info = document.createElement('div');
      info.className = 'billing-invoice-info';
      const number = document.createElement('div');
      number.textContent = invoice.invoice_number;
      const amount = document.createElement('div');
      amount.className = 'billing-invoice-amount';
      amount.textContent = `${new Date(invoice.issued_at).toLocaleDateString(RJI18n.getLocale())} · ${formatBillingAmount(invoice.amount_gross_cents, invoice.currency)}`;
      info.append(number, amount);

      const downloads = document.createElement('div');
      downloads.className = 'billing-invoice-downloads';
      const formats = [
        ['pdf', 'account.billing.downloadPdf', 'pdf', ''],
        ['zugferd', 'account.billing.downloadZugferd', 'pdf', '-zugferd'],
        ['xrechnung', 'account.billing.downloadXrechnung', 'xml', '-xrechnung'],
      ];
      for (const [format, i18nKey, ext, suffix] of formats) {
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'btn btn-ghost admin-row-action';
        btn.textContent = RJI18n.t(i18nKey);
        btn.addEventListener('click', async () => {
          btn.disabled = true;
          try {
            await RJSync.downloadInvoice(invoice.id, format, `${invoice.invoice_number}${suffix}.${ext}`);
          } catch (err) {
            console.error('Rechnungs-Download fehlgeschlagen', err);
            showToast(RJI18n.t('account.billing.downloadFailed'));
          } finally {
            btn.disabled = false;
          }
        });
        downloads.appendChild(btn);
      }

      li.append(info, downloads);
      billingInvoiceList.appendChild(li);
    }
  }

  function formatBillingDate(iso) {
    return new Date(iso).toLocaleDateString(RJI18n.getLocale());
  }

  // Current "Werbefrei" price for new customers, from the backend
  // (Verwaltung > Stripe) - never hard-coded in the texts any more.
  let billingOffer = null;
  function offerPriceText() {
    const cents = billingOffer?.price_cents ?? 149;
    return formatBillingAmount(cents, billingOffer?.currency || 'eur');
  }
  function renderPriceTexts() {
    authSyncGateHint.textContent = RJI18n.t('account.syncGateHint', { price: offerPriceText() });
    if (lastBillingData) renderBillingSection(lastBillingData);
  }
  async function loadBillingOffer() {
    const offer = await RJSync.fetchBillingOffer();
    if (offer) billingOffer = offer;
    renderPriceTexts();
  }

  // Own yearly billing (server/lib/adfree.php): no subscription, every
  // year ends by itself. States: not bought, payment processing, active
  // (with "extend by a year" in the last RJ_ADFREE_EXTEND_WINDOW_DAYS),
  // plus legacy Stripe subscriptions and manual unlocks from Verwaltung.
  let lastBillingData = null;
  function renderBillingSection(data) {
    if (!data) return;
    lastBillingData = data;
    if (data.offer) billingOffer = data.offer;

    const own = data.adfree || {};
    const isActive = !!data.ad_free;
    const purchasable = !!(data.offer ? data.offer.purchasable : true);

    let statusText = '';
    if (own.processing) {
      statusText = RJI18n.t('account.billing.processingStatus');
    } else if (own.active) {
      statusText = RJI18n.t('account.billing.activeUntil', { date: formatBillingDate(own.paid_until) });
    } else if (isActive && data.has_subscription && data.current_period_end) {
      statusText = RJI18n.t('account.billing.activeStatus', { date: formatBillingDate(data.current_period_end) });
    } else if (isActive) {
      statusText = RJI18n.t('account.billing.activeStatusNoDate');
    }
    billingActiveStatus.textContent = statusText;
    billingActiveStatus.classList.toggle('hidden', !statusText);

    // Buy when nothing runs; extend (same Checkout, current price) in the
    // last weeks of an own-billing year. Not next to a legacy subscription
    // or a manual unlock, which already cover the user.
    const extending = !!own.active;
    const canBuy = purchasable && !own.processing && !data.has_subscription
      && (extending ? !!own.can_extend : !isActive);
    billingInactiveHint.textContent = extending
      ? RJI18n.t('account.billing.extendHint', { date: formatBillingDate(own.paid_until), price: offerPriceText() })
      : RJI18n.t('account.billing.inactiveHint', { price: offerPriceText() });
    billingInactiveHint.classList.toggle('hidden', !canBuy);
    billingTerms.classList.toggle('hidden', !canBuy);
    billingBuyBtn.textContent = RJI18n.t(extending ? 'account.billing.extendButton' : 'account.billing.buyButton');
    billingBuyBtn.classList.toggle('hidden', !canBuy);
    billingBuyBtn.disabled = !billingTermsCheck.checked;
    billingManageBtn.classList.toggle('hidden', !data.has_subscription);
    renderBillingInvoices(data.invoices || []);
  }

  async function refreshAccountDialog() {
    const status = RJSync.getStatus();
    authLoggedOutView.classList.toggle('hidden', status.authenticated);
    authLoggedInView.classList.toggle('hidden', !status.authenticated);
    billingSection.classList.toggle('hidden', !RJSync.isConfigured() || !status.authenticated);
    billingMessage.classList.add('hidden');
    if (status.authenticated) {
      authUserEmail.textContent = status.email || '';
      syncStatusText.textContent = formatSyncStatus(status);
      const syncBlockedByConsent = status.lastError === 'consent_required';
      billingBlockedHint.classList.toggle('hidden', !syncBlockedByConsent);
      billingUseWithAdsBtn.classList.toggle('hidden', !syncBlockedByConsent);
      if (RJSync.isConfigured()) {
        const data = await RJSync.refreshBillingStatus();
        renderBillingSection(data);
        updateAdArea();
      }
    } else {
      authMessage.classList.add('hidden');
      authSendBtn.disabled = false;
      // Inform *before* the magic-link round trip, not only after signing
      // in (see billingBlockedHint above) - nobody should type their email,
      // wait for the mail, click the link, and only then discover sync
      // needs either accepted ads or a paid "Werbefrei". Shown whenever no
      // ad consent was granted yet (undecided or declined); irrelevant once
      // billing isn't even configured.
      const syncGateInfoRelevant = ADS_CONSENT_GATE_ENABLED && RJSync.isConfigured() && RJConsent.getStatus() !== 'granted';
      if (syncGateInfoRelevant) loadBillingOffer();
      authSyncGateHint.classList.toggle('hidden', !syncGateInfoRelevant);
      authSyncGateActions.classList.toggle('hidden', !syncGateInfoRelevant);
    }
  }

  accountBtn.addEventListener('click', () => {
    refreshAccountDialog();
    accountDialog.showModal();
  });

  // Customers only ever see the generic "unavailable" text; a superadmin
  // additionally gets the real reason (missing key
  // permission, "No such price", ...) since they're the one who has to fix
  // it in Verwaltung > Stripe or the Stripe Dashboard.
  function billingErrorText(err, failedKey) {
    if (err.message !== 'billing_unavailable') {
      return RJI18n.t(failedKey, { error: err.message || err });
    }
    let text = RJI18n.t('account.billing.unavailable');
    if (err.detail && RJSync.getStatus().isSuperAdmin) {
      const knownKey = {
        stripe_not_configured: 'account.billing.adminKeyMissing',
      }[err.detail];
      const detail = knownKey ? RJI18n.t(knownKey) : err.detail;
      text += '\n\n' + RJI18n.t('account.billing.adminDetail', { detail });
    }
    return text;
  }

  billingTermsCheck.addEventListener('change', () => {
    billingBuyBtn.disabled = !billingTermsCheck.checked;
  });

  billingBuyBtn.addEventListener('click', async () => {
    if (!billingTermsCheck.checked) return;
    billingMessage.classList.add('hidden');
    billingBuyBtn.disabled = true;
    try {
      const url = await RJSync.createCheckoutSession(true);
      window.location.href = url;
    } catch (err) {
      console.error('Checkout-Start fehlgeschlagen', err);
      billingMessage.textContent = billingErrorText(err, 'account.billing.checkoutFailed');
      billingMessage.classList.remove('hidden');
      billingBuyBtn.disabled = false;
    }
  });

  // Alternative to buying ad-free when sync is paused for declining ad
  // cookies (see js/sync.js onSignedIn()): re-grants consent, which the
  // RJConsent.onChange() listener below turns into a
  // RJSync.reevaluateSyncGate() call that resumes sync immediately, no
  // re-login needed.
  billingUseWithAdsBtn.addEventListener('click', () => {
    RJConsent.setStatus('granted');
  });

  // Same decision, offered before signing in (see authSyncGateHint above) -
  // RJConsent.onChange() below re-runs refreshAccountDialog() so the hint
  // and this button disappear immediately once granted.
  authUseWithAdsBtn.addEventListener('click', () => {
    RJConsent.setStatus('granted');
  });

  billingManageBtn.addEventListener('click', async () => {
    billingMessage.classList.add('hidden');
    billingManageBtn.disabled = true;
    try {
      const url = await RJSync.createPortalSession();
      window.location.href = url;
    } catch (err) {
      console.error('Billing-Portal-Start fehlgeschlagen', err);
      billingMessage.textContent = billingErrorText(err, 'account.billing.portalFailed');
      billingMessage.classList.remove('hidden');
      billingManageBtn.disabled = false;
    }
  });

  authForm.addEventListener('submit', async (e) => {
    e.preventDefault();
    const email = authEmailInput.value.trim();
    if (!email) return;
    authSendBtn.disabled = true;
    authMessage.textContent = RJI18n.t('account.sendingLink');
    authMessage.classList.remove('hidden');
    try {
      await RJSync.signInWithEmail(email);
      authMessage.textContent = RJI18n.t('account.linkSent', { email });
    } catch (err) {
      console.error(err);
      authMessage.textContent = RJI18n.t('account.sendFailed', { error: err.message || err });
    } finally {
      authSendBtn.disabled = false;
    }
  });

  signOutBtn.addEventListener('click', async () => {
    await RJSync.signOut();
    closeDialog(accountDialog);
    showToast(RJI18n.t('account.signedOutToast'));
  });

  syncNowBtn.addEventListener('click', () => {
    RJSync.syncNow();
  });

  RJSync.onStatusChange((status) => {
    accountBtn.classList.toggle('hidden', !status.configured);
    accountBtn.classList.toggle('is-authed', status.authenticated);
    accountBtn.classList.toggle('is-syncing', status.syncing);
    accountBtn.classList.toggle('is-error', Boolean(status.lastError) && status.lastError !== 'consent_required' && !status.syncing);
    accountBtn.title = status.authenticated
      ? RJI18n.t('header.accountTitleLoggedIn', { email: status.email })
      : RJI18n.t('header.accountTitleLoggedOut');
    // Re-run refreshAccountDialog() only when who's signed in actually
    // changes (or the consent-gate's blocked/unblocked state flips), not on
    // every status tick - refreshAccountDialog() itself calls
    // refreshBillingStatus(), which calls setStatus({adFree}) and would
    // otherwise re-trigger this very callback, hammering
    // /billing/status.php in a tight loop for as long as the dialog stays
    // open (same hazard the lastAdminAuthKey check below guards against).
    const syncBlockedByConsent = status.lastError === 'consent_required';
    const accountAuthKey = `${status.authenticated}|${status.email}|${syncBlockedByConsent}`;
    if (accountDialog.open && accountAuthKey !== lastAccountAuthKey) refreshAccountDialog();
    lastAccountAuthKey = accountAuthKey;
    updateAdArea();
    updateConsentBanner();

    // RJSync.onSignedIn()'s consent-gate (see js/sync.js) pauses sync and
    // sets this sentinel instead of a real error message - open the account
    // dialog right away so the price and the "use with ads instead" button
    // are immediately visible, not just a toast easy to miss. Checked by
    // reference to the previous tick so it fires (and opens the dialog)
    // exactly once per occurrence, not on every subsequent status tick -
    // and never re-opens a dialog the person already closed on their own.
    if (syncBlockedByConsent && lastHandledSyncError !== 'consent_required') {
      refreshAccountDialog();
      if (!accountDialog.open) accountDialog.showModal();
    }
    lastHandledSyncError = status.lastError;

    const adminGate = status.authenticated && status.isAdmin;
    adminBtn.classList.toggle('hidden', !adminGate);
    // Re-render the /platform view whenever who's signed in actually
    // changes (not on every status tick, e.g. a sync poll) - covers
    // signing in via the login form right there, losing access, and
    // switching accounts, all without a manual reload.
    const authKey = `${status.authenticated}|${status.isAdmin}|${status.email}`;
    if (isAdminRouteActive() && authKey !== lastAdminAuthKey) applyRoute();
    lastAdminAuthKey = authKey;
  });

  RJSync.onRemoteChange(() => {
    loadState().catch((err) => console.error(err));
  });

  // ---- Admin dashboard / Verwaltung ----
  // Reachable at the real, bookmarkable path /platform (not just the
  // hidden header icon) - the legacy #/admin hash route still works too,
  // normalized to /platform on arrival so old links/bookmarks keep
  // working. Either way, the button/route being hidden or shown
  // client-side is only a UX nicety. The actual gate is server-side:
  // every server/api/admin/*.php endpoint re-checks the caller's role
  // itself (rj_require_admin()/rj_require_superadmin()), so a non-admin who
  // navigates here directly always just gets the "no access" message,
  // never real data, and a plain admin can never reach superadmin-only
  // actions even by calling the endpoints directly.
  function isAdminRouteActive() {
    return window.location.pathname.replace(/\/+$/, '') === ADMIN_PATH || window.location.hash === '#/admin';
  }

  function navigateToAdmin() {
    window.history.pushState(null, '', ADMIN_PATH);
    applyRoute();
  }

  function navigateFromAdmin() {
    window.history.pushState(null, '', '/');
    applyRoute();
  }

  function formatAdminDate(iso) {
    return new Date(iso).toLocaleDateString(RJI18n.getLocale());
  }

  function formatAdminBytes(bytes) {
    if (bytes == null) return '–';
    if (bytes < 1024) return `${bytes} B`;
    const units = ['KB', 'MB', 'GB'];
    let value = bytes / 1024;
    let unit = 0;
    while (value >= 1024 && unit < units.length - 1) {
      value /= 1024;
      unit += 1;
    }
    return `${value.toFixed(1)} ${units[unit]}`;
  }

  let adminStatusLoaded = false;
  let adminUsageLoaded = false;
  let adminVatLoaded = false;
  let adminInvoicesLoaded = false;
  let adminStripeLoaded = false;

  function setAdminTab(tab) {
    for (const btn of adminTabs.querySelectorAll('.admin-tab')) {
      btn.classList.toggle('is-active', btn.dataset.adminTab === tab);
      btn.setAttribute('aria-selected', String(btn.dataset.adminTab === tab));
    }
    adminPanelUsers.classList.toggle('hidden', tab !== 'users');
    adminPanelUsage.classList.toggle('hidden', tab !== 'usage');
    adminPanelStatus.classList.toggle('hidden', tab !== 'status');
    adminPanelVat.classList.toggle('hidden', tab !== 'vat');
    adminPanelStripe.classList.toggle('hidden', tab !== 'stripe');
    adminPanelInvoices.classList.toggle('hidden', tab !== 'invoices');
    if (tab === 'usage' && !adminUsageLoaded) loadAdminUsage();
    if (tab === 'status' && !adminStatusLoaded) loadAdminStatus();
    if (tab === 'vat' && !adminVatLoaded) loadAdminVat();
    if (tab === 'stripe' && !adminStripeLoaded) loadAdminStripe();
    if (tab === 'invoices' && !adminInvoicesLoaded) loadAdminInvoices();
  }

  adminTabs.addEventListener('click', (e) => {
    const btn = e.target.closest('.admin-tab');
    if (btn) setAdminTab(btn.dataset.adminTab);
  });

  let adminUsersCache = [];

  // Werbefrei-Status für die Nutzer-Tab-Spalte: Stripe-Abo hat Vorrang in der
  // Anzeige vor der manuellen Freischaltung, auch wenn rj_user_ad_free() auf
  // dem Server beides gleichwertig ODER-verknüpft (server/lib/billing.php).
  // RJ_PERMANENT_UNLOCK_YEARS (100 Jahre, selbe Konstante wie dort) wird als
  // "Dauerhaft" statt als konkretes Datum angezeigt.
  function adFreeLabel(row) {
    if (row.adfree_paid_until && Date.parse(row.adfree_paid_until) > Date.now()) {
      return RJI18n.t(row.adfree_cancelled ? 'admin.adFreeViaOwnCancelled' : 'admin.adFreeViaOwn', { date: formatAdminDate(row.adfree_paid_until) });
    }
    if (row.subscription_status === 'active' || row.subscription_status === 'trialing') {
      return RJI18n.t('admin.adFreeViaSubscription');
    }
    if (row.manual_ad_free_until && Date.parse(row.manual_ad_free_until) > Date.now()) {
      const yearsLeft = (Date.parse(row.manual_ad_free_until) - Date.now()) / (365 * 24 * 60 * 60 * 1000);
      return yearsLeft > 50
        ? RJI18n.t('admin.adFreeViaManualPermanent')
        : RJI18n.t('admin.adFreeViaManualUntil', { date: formatAdminDate(row.manual_ad_free_until) });
    }
    return RJI18n.t('admin.adFreeNo');
  }

  function openUnlockDialog(row) {
    unlockUserId.value = row.user_id;
    unlockUserEmail.textContent = row.email;
    unlockCurrentStatus.textContent = RJI18n.t('admin.unlockCurrentStatus', { status: adFreeLabel(row) });
    const hasManualGrant = row.manual_ad_free_until && Date.parse(row.manual_ad_free_until) > Date.now();
    unlockRevokeBtn.classList.toggle('hidden', !hasManualGrant);
    unlockDuration.value = '365';
    updateUnlockCustomDaysVisibility();
    unlockDialog.showModal();
  }

  function updateUnlockCustomDaysVisibility() {
    unlockCustomDaysField.classList.toggle('hidden', unlockDuration.value !== 'custom');
  }
  unlockDuration.addEventListener('change', updateUnlockCustomDaysVisibility);
  updateUnlockCustomDaysVisibility();

  unlockRevokeBtn.addEventListener('click', async () => {
    const userId = unlockUserId.value;
    unlockRevokeBtn.disabled = true;
    try {
      await RJSync.adminUnlockUser(userId, null);
      showToast(RJI18n.t('admin.unlockRevokedToast'));
      closeDialog(unlockDialog);
      await loadAdminUsers();
    } catch (err) {
      console.error('Admin: Freischaltung widerrufen fehlgeschlagen', err);
      showToast(RJI18n.t('admin.actionFailedToast'));
    } finally {
      unlockRevokeBtn.disabled = false;
    }
  });

  unlockForm.addEventListener('submit', async (e) => {
    e.preventDefault();
    const userId = unlockUserId.value;
    const duration = unlockDuration.value;
    const days = duration === 'custom' ? parseInt(unlockCustomDays.value, 10) : parseInt(duration, 10);
    if (!Number.isFinite(days)) return;

    const submitBtn = unlockForm.querySelector('button[type="submit"]');
    submitBtn.disabled = true;
    try {
      await RJSync.adminUnlockUser(userId, days);
      showToast(RJI18n.t('admin.unlockedToast'));
      closeDialog(unlockDialog);
      await loadAdminUsers();
    } catch (err) {
      console.error('Admin: Freischalten fehlgeschlagen', err);
      showToast(RJI18n.t('admin.actionFailedToast'));
    } finally {
      submitBtn.disabled = false;
    }
  });

  // ---- Verwaltung > Nutzer: Details aufklappen ----
  const ADMIN_USER_COLS = 9;
  const adminExpandedUsers = new Set();

  function adminCountryName(code) {
    if (!code) return null;
    try {
      const names = new Intl.DisplayNames([RJI18n.getLocale()], { type: 'region' });
      return `${names.of(code) || code} (${code})`;
    } catch {
      return code;
    }
  }

  function formatAdminDateTime(iso) {
    return new Date(iso).toLocaleString(RJI18n.getLocale(), { dateStyle: 'medium', timeStyle: 'short' });
  }

  function lastLoginLabel(row) {
    if (!row.last_login_at) return '–';
    const date = formatAdminDate(row.last_login_at);
    return row.last_login_country ? `${date} · ${row.last_login_country}` : date;
  }

  function stripeDashboardUrl(detail, path) {
    return `https://dashboard.stripe.com/${detail.stripe_test_mode ? 'test/' : ''}${path}`;
  }

  function adminDetailSection(titleKey) {
    const section = document.createElement('section');
    section.className = 'admin-user-detail-section';
    const h = document.createElement('h4');
    h.textContent = RJI18n.t(titleKey);
    section.appendChild(h);
    return section;
  }

  // Zeilen mit Wert null/'' werden weggelassen; value darf ein Node sein.
  function adminDetailList(section, entries) {
    const dl = document.createElement('dl');
    dl.className = 'admin-user-detail-list';
    for (const [labelKey, value] of entries) {
      if (value === null || value === undefined || value === '') continue;
      const dt = document.createElement('dt');
      dt.textContent = RJI18n.t(labelKey);
      const dd = document.createElement('dd');
      if (value instanceof Node) dd.appendChild(value); else dd.textContent = String(value);
      dl.append(dt, dd);
    }
    section.appendChild(dl);
    return dl;
  }

  function adminDetailNote(section, text) {
    const p = document.createElement('p');
    p.className = 'admin-status-detail';
    p.textContent = text;
    section.appendChild(p);
    return p;
  }

  function adminExternalLink(href, text) {
    const a = document.createElement('a');
    a.href = href;
    a.target = '_blank';
    a.rel = 'noopener noreferrer';
    a.textContent = text;
    return a;
  }

  function adminDetailTable(section, headKeys, rows) {
    const wrap = document.createElement('div');
    wrap.className = 'admin-user-detail-table-wrap';
    const table = document.createElement('table');
    table.className = 'admin-user-detail-table';
    const thead = document.createElement('thead');
    const htr = document.createElement('tr');
    for (const key of headKeys) {
      const th = document.createElement('th');
      th.textContent = key ? RJI18n.t(key) : '';
      htr.appendChild(th);
    }
    thead.appendChild(htr);
    const tbody = document.createElement('tbody');
    for (const cells of rows) {
      const tr = document.createElement('tr');
      for (const cell of cells) {
        const td = document.createElement('td');
        if (cell instanceof Node) td.appendChild(cell); else td.textContent = cell ?? '–';
        tr.appendChild(td);
      }
      tbody.appendChild(tr);
    }
    table.append(thead, tbody);
    wrap.appendChild(table);
    section.appendChild(wrap);
  }

  function renderAdminUserDetail(container, d) {
    container.innerHTML = '';
    const t = RJI18n.t;
    const fmtDate = (iso) => (iso ? formatAdminDate(iso) : null);
    const period = (a, b) => (a && b ? `${formatAdminDate(a)} – ${formatAdminDate(b)}` : '–');

    // Konto
    const account = adminDetailSection('admin.detail.account');
    let loginCountry;
    if (!d.last_login_at) {
      loginCountry = t('admin.detail.lastLoginUnknown');
    } else {
      loginCountry = document.createElement('span');
      loginCountry.textContent = adminCountryName(d.last_login_country) || t('admin.detail.countryUnknown');
    }
    adminDetailList(account, [
      ['admin.colEmail', d.email],
      ['admin.detail.userId', d.user_id],
      ['admin.colRole', t(`admin.role.${d.role}`)],
      ['admin.colRegistered', formatAdminDateTime(d.created_at)],
      ['admin.detail.lastLogin', d.last_login_at ? formatAdminDateTime(d.last_login_at) : null],
      ['admin.detail.lastLoginCountry', loginCountry],
      ['admin.detail.activeSessions', String(d.active_sessions)],
    ]);
    const geoNote = adminDetailNote(account, `${t('admin.detail.geoipNote')} `);
    geoNote.appendChild(adminExternalLink('https://db-ip.com', 'IP Geolocation by DB-IP'));

    // Nutzung
    const usage = adminDetailSection('admin.detail.usage');
    adminDetailList(usage, [
      ['admin.colCategories', String(d.category_count)],
      ['admin.colJingles', String(d.jingle_count)],
      ['admin.colStorage', formatAdminBytes(d.storage_bytes)],
    ]);

    // Rechnungsanschrift
    const addr = adminDetailSection('admin.detail.address');
    const a = d.billing_address;
    if (a) {
      const block = document.createElement('address');
      block.className = 'admin-user-detail-address';
      const lines = [a.name, a.line1, a.line2, [a.zip, a.city].filter(Boolean).join(' '), adminCountryName(a.country)];
      block.textContent = lines.filter(Boolean).join('\n');
      addr.appendChild(block);
      adminDetailNote(addr, t(a.source === 'stripe' ? 'admin.detail.addressFromStripe' : 'admin.detail.addressFromInvoice'));
    } else {
      adminDetailNote(addr, t('admin.detail.addressNone'));
    }

    // Werbefrei
    const af = d.adfree;
    const adfree = adminDetailSection('admin.detail.adfree');
    let customer = null;
    if (af.stripe_customer_id) {
      customer = adminExternalLink(stripeDashboardUrl(d, `customers/${encodeURIComponent(af.stripe_customer_id)}`), af.stripe_customer_id);
    }
    const legacy = af.subscription_status
      ? `${af.subscription_status}${af.subscription_current_period_end ? ` (${formatAdminDate(af.subscription_current_period_end)})` : ''}`
      : null;
    adminDetailList(adfree, [
      ['admin.detail.status', adFreeLabel({
        adfree_paid_until: af.paid_until,
        adfree_cancelled: !!af.cancelled_at,
        subscription_status: af.subscription_status,
        manual_ad_free_until: af.manual_until,
      })],
      ['admin.detail.paidUntil', fmtDate(af.paid_until)],
      ['admin.detail.price', af.price_cents != null ? formatBillingAmount(af.price_cents, 'eur') : null],
      ['admin.detail.cancelledAt', fmtDate(af.cancelled_at)],
      ['admin.detail.termsAcceptedAt', af.terms_accepted_at ? formatAdminDateTime(af.terms_accepted_at) : null],
      ['admin.detail.reminderSentFor', fmtDate(af.reminder_sent_for)],
      ['admin.detail.manualUntil', fmtDate(af.manual_until)],
      ['admin.detail.legacySubscription', legacy],
      ['admin.detail.stripeCustomer', customer],
    ]);

    // Zahlungen
    const payments = adminDetailSection('admin.detail.payments');
    if (d.payments.length === 0) {
      adminDetailNote(payments, t('admin.detail.none'));
    } else {
      adminDetailTable(payments,
        ['admin.detail.colDate', 'admin.detail.colKind', 'admin.detail.colAmount', 'admin.detail.colPeriod', 'admin.detail.colStatus', ''],
        d.payments.map((p) => {
          let status = t(`admin.detail.paymentStatus.${p.status}`);
          if (p.withdrawn_at) {
            status += ` · ${t('admin.detail.withdrawn', {
              date: formatAdminDate(p.withdrawn_at),
              amount: formatBillingAmount(p.refund_due_cents || 0, 'eur'),
            })}`;
          } else if (p.status === 'failed' && p.failure_message) {
            status += ` · ${p.failure_message}`;
          }
          const link = p.stripe_payment_intent_id
            ? adminExternalLink(stripeDashboardUrl(d, `payments/${encodeURIComponent(p.stripe_payment_intent_id)}`), t('admin.detail.openInStripe'))
            : '';
          return [
            formatAdminDate(p.created_at),
            t(`admin.detail.kind.${p.kind}`),
            formatBillingAmount(p.amount_cents, 'eur'),
            period(p.period_start, p.period_end),
            status,
            link,
          ];
        }));
    }

    // Rechnungen
    const invoices = adminDetailSection('admin.detail.invoices');
    if (d.invoices.length === 0) {
      adminDetailNote(invoices, t('admin.detail.none'));
    } else {
      adminDetailTable(invoices,
        ['admin.detail.colNumber', 'admin.detail.colDate', 'admin.detail.colAmount', 'admin.detail.colPeriod', 'admin.detail.colStatus', ''],
        d.invoices.map((inv) => {
          const btn = document.createElement('button');
          btn.type = 'button';
          btn.className = 'btn btn-ghost admin-row-action';
          btn.textContent = t('account.billing.downloadPdf');
          btn.addEventListener('click', async () => {
            btn.disabled = true;
            try {
              await RJSync.adminDownloadInvoice(inv.id, 'pdf', `${inv.invoice_number}.pdf`);
            } catch (err) {
              console.error('Admin: Rechnungs-Download fehlgeschlagen', err);
              showToast(t('account.billing.downloadFailed'));
            } finally {
              btn.disabled = false;
            }
          });
          return [
            inv.invoice_number,
            formatAdminDate(inv.issued_at),
            formatBillingAmount(inv.amount_gross_cents, inv.currency || 'eur'),
            period(inv.period_start, inv.period_end),
            t(inv.status === 'open' ? 'admin.invoicesFilterStatusOpen' : 'admin.invoicesFilterStatusPaid'),
            btn,
          ];
        }));
    }

    // Kündigungen & Widerrufe
    const cancels = adminDetailSection('admin.detail.cancellations');
    if (d.cancellations.length === 0) {
      adminDetailNote(cancels, t('admin.detail.none'));
    } else {
      adminDetailTable(cancels,
        ['admin.detail.colDate', 'admin.detail.colKind', 'admin.detail.colEffective'],
        d.cancellations.map((c) => [
          formatAdminDateTime(c.created_at),
          t(`admin.detail.channel.${c.channel}`),
          c.effective_at ? formatAdminDate(c.effective_at) : '–',
        ]));
    }

    const grid = document.createElement('div');
    grid.className = 'admin-user-detail-grid';
    grid.append(account, usage, addr, adfree);
    container.append(grid, payments, invoices, cancels);
  }

  async function loadAdminUserDetail(userId, container) {
    container.textContent = RJI18n.t('admin.detail.loading');
    try {
      const detail = await RJSync.adminUserDetail(userId);
      renderAdminUserDetail(container, detail);
    } catch (err) {
      console.error('Admin: Nutzerdetails laden fehlgeschlagen', err);
      container.textContent = RJI18n.t('admin.detail.failed');
    }
  }

  function setAdminUserExpanded(row, tr, toggle, expanded) {
    toggle.setAttribute('aria-expanded', String(expanded));
    tr.classList.toggle('is-expanded', expanded);
    const existing = tr.nextElementSibling;
    if (existing && existing.classList.contains('admin-user-detail-row')) existing.remove();
    if (!expanded) {
      adminExpandedUsers.delete(row.user_id);
      return;
    }
    adminExpandedUsers.add(row.user_id);
    const detailTr = document.createElement('tr');
    detailTr.className = 'admin-user-detail-row';
    const td = document.createElement('td');
    td.colSpan = ADMIN_USER_COLS;
    const container = document.createElement('div');
    container.className = 'admin-user-detail';
    td.appendChild(container);
    detailTr.appendChild(td);
    tr.after(detailTr);
    loadAdminUserDetail(row.user_id, container);
  }

  function renderAdminUsers(rows) {
    adminUsersCache = rows;
    const now = Date.now();
    const DAY_MS = 24 * 60 * 60 * 1000;
    adminStatTotal.textContent = String(rows.length);
    adminStat7.textContent = String(rows.filter((r) => now - Date.parse(r.created_at) <= 7 * DAY_MS).length);
    adminStat30.textContent = String(rows.filter((r) => now - Date.parse(r.created_at) <= 30 * DAY_MS).length);

    const status = RJSync.getStatus();
    const canManageRoles = status.isSuperAdmin;

    adminUserRows.innerHTML = '';
    for (const row of rows) {
      const isSelf = row.email === status.email;
      const tr = document.createElement('tr');

      const emailTd = document.createElement('td');
      const toggle = document.createElement('button');
      toggle.type = 'button';
      toggle.className = 'admin-user-toggle';
      toggle.setAttribute('aria-expanded', 'false');
      toggle.title = RJI18n.t('admin.detail.toggle');
      const chevron = document.createElement('span');
      chevron.className = 'admin-user-toggle-icon';
      chevron.setAttribute('aria-hidden', 'true');
      chevron.textContent = '▸';
      const emailText = document.createElement('span');
      emailText.textContent = row.email;
      toggle.append(chevron, emailText);
      toggle.addEventListener('click', () => {
        setAdminUserExpanded(row, tr, toggle, toggle.getAttribute('aria-expanded') !== 'true');
      });
      emailTd.appendChild(toggle);
      const dateTd = document.createElement('td');
      dateTd.textContent = formatAdminDate(row.created_at);
      const lastLoginTd = document.createElement('td');
      lastLoginTd.textContent = lastLoginLabel(row);
      if (row.last_login_country) lastLoginTd.title = adminCountryName(row.last_login_country);
      const catTd = document.createElement('td');
      catTd.textContent = String(row.category_count);
      const jingleTd = document.createElement('td');
      jingleTd.textContent = String(row.jingle_count);
      const storageTd = document.createElement('td');
      storageTd.textContent = formatAdminBytes(row.storage_bytes);

      const roleTd = document.createElement('td');
      if (canManageRoles && !isSelf) {
        const select = document.createElement('select');
        select.className = 'admin-role-select';
        for (const role of ['user', 'admin', 'superadmin']) {
          const option = document.createElement('option');
          option.value = role;
          option.textContent = RJI18n.t(`admin.role.${role}`);
          if (role === row.role) option.selected = true;
          select.appendChild(option);
        }
        select.addEventListener('change', async () => {
          const newRole = select.value;
          if (!window.confirm(RJI18n.t('admin.roleConfirm', { email: row.email, role: RJI18n.t(`admin.role.${newRole}`) }))) {
            select.value = row.role;
            return;
          }
          select.disabled = true;
          try {
            await RJSync.adminSetRole(row.user_id, newRole);
            showToast(RJI18n.t('admin.roleChangedToast', { email: row.email }));
            await loadAdminUsers();
          } catch (err) {
            console.error('Admin: Rolle ändern fehlgeschlagen', err);
            showToast(RJI18n.t('admin.actionFailedToast'));
            select.value = row.role;
          } finally {
            select.disabled = false;
          }
        });
        roleTd.appendChild(select);
      } else {
        const badge = document.createElement('span');
        badge.className = 'admin-role-badge';
        badge.textContent = RJI18n.t(`admin.role.${row.role}`);
        roleTd.appendChild(badge);
      }

      const adFreeTd = document.createElement('td');
      const adFreeBadge = document.createElement('span');
      adFreeBadge.className = 'admin-adfree-badge' + (row.ad_free ? ' is-active' : '');
      adFreeBadge.textContent = adFreeLabel(row);
      adFreeTd.appendChild(adFreeBadge);

      const actionsTd = document.createElement('td');
      if (canManageRoles) {
        const unlockBtn = document.createElement('button');
        unlockBtn.type = 'button';
        unlockBtn.className = 'btn btn-ghost admin-row-action';
        unlockBtn.textContent = RJI18n.t('admin.unlockOpenBtn');
        unlockBtn.addEventListener('click', () => openUnlockDialog(row));
        actionsTd.appendChild(unlockBtn);
      }
      if (canManageRoles && !isSelf) {
        const deleteBtn = document.createElement('button');
        deleteBtn.type = 'button';
        deleteBtn.className = 'btn btn-danger admin-row-action';
        deleteBtn.textContent = RJI18n.t('admin.deleteUser');
        deleteBtn.addEventListener('click', async () => {
          const confirm = window.prompt(RJI18n.t('admin.deleteUserConfirm', { email: row.email }));
          if (confirm === null) return;
          try {
            await RJSync.adminDeleteUser(row.user_id, confirm.trim());
            showToast(RJI18n.t('admin.userDeletedToast', { email: row.email }));
            await loadAdminUsers();
          } catch (err) {
            console.error('Admin: Nutzer löschen fehlgeschlagen', err);
            // 400/409 carry a specific reason (wrong confirm email, invoices
            // that must be retained) - show it instead of the generic toast.
            showToast(err.status === 400 || err.status === 409 ? err.message : RJI18n.t('admin.actionFailedToast'));
          }
        });
        actionsTd.appendChild(deleteBtn);
      }

      tr.append(emailTd, dateTd, lastLoginTd, catTd, jingleTd, storageTd, roleTd, adFreeTd, actionsTd);
      adminUserRows.appendChild(tr);
      if (adminExpandedUsers.has(row.user_id)) setAdminUserExpanded(row, tr, toggle, true);
    }
  }

  async function loadAdminUsers() {
    const rows = await RJSync.adminUserStats();
    renderAdminUsers(rows);
  }

  function renderAdminStatus(data) {
    adminStatusUsers.textContent = String(data.totals.user_count);
    adminStatusJingles.textContent = String(data.totals.jingle_count);
    adminStatusStorage.textContent = formatAdminBytes(data.totals.storage_bytes);
    adminStatusPhp.textContent = data.totals.php_version;

    adminStatusChecks.innerHTML = '';
    for (const [key, check] of Object.entries(data.checks)) {
      const li = document.createElement('li');
      li.className = 'admin-status-row';
      const dot = document.createElement('span');
      dot.className = `admin-status-dot ${check.ok === null ? 'is-neutral' : check.ok ? 'is-ok' : 'is-fail'}`;
      const text = document.createElement('span');
      const labelSpan = document.createElement('span');
      labelSpan.className = 'admin-status-label';
      labelSpan.textContent = RJI18n.t(`admin.checks.${key}`);
      text.appendChild(labelSpan);
      if (check.detail !== null && check.detail !== undefined) {
        const detailSpan = document.createElement('span');
        detailSpan.className = 'admin-status-detail';
        detailSpan.textContent = key === 'disk_free' ? formatAdminBytes(check.detail)
          : key === 'ssl' && typeof check.detail === 'number' ? RJI18n.t('admin.sslDaysLeft', { days: check.detail })
          : key === 'billing_cron' ? new Date(check.detail).toLocaleString(RJI18n.getLocale())
          : String(check.detail);
        text.appendChild(detailSpan);
      }
      li.append(dot, text);
      adminStatusChecks.appendChild(li);
    }
  }

  async function loadAdminStatus() {
    try {
      const data = await RJSync.adminStatus();
      renderAdminStatus(data);
      adminStatusLoaded = true;
    } catch (err) {
      console.error('Admin: Status laden fehlgeschlagen', err);
      showToast(RJI18n.t('admin.actionFailedToast'));
    }
  }

  function renderAdminUsage(data) {
    adminUsageTotalVisits.textContent = String(data.totals.visits);
    adminUsageAvgDuration.textContent = data.totals.visits > 0 ? formatTime(data.totals.avg_duration_seconds) : '–';

    adminUsageRows.innerHTML = '';
    for (const row of data.days) {
      const tr = document.createElement('tr');
      const dateTd = document.createElement('td');
      dateTd.textContent = formatAdminDate(row.date);
      const visitsTd = document.createElement('td');
      visitsTd.textContent = String(row.visits);
      const durationTd = document.createElement('td');
      durationTd.textContent = formatTime(row.avg_duration_seconds);
      tr.append(dateTd, visitsTd, durationTd);
      adminUsageRows.appendChild(tr);
    }
  }

  async function loadAdminUsage() {
    try {
      const data = await RJSync.adminStatsOverview();
      renderAdminUsage(data);
      adminUsageLoaded = true;
    } catch (err) {
      console.error('Admin: Nutzungsstatistik laden fehlgeschlagen', err);
      showToast(RJI18n.t('admin.actionFailedToast'));
    }
  }

  function vatRegimeLabel(entry) {
    return entry.kleinunternehmer
      ? RJI18n.t('admin.vatRegimeKleinunternehmer')
      : `${RJI18n.t('admin.vatRegimeRegular')} (${entry.vat_rate_percent}%)`;
  }

  function renderAdminVat(data) {
    adminVatCurrentRegime.textContent = vatRegimeLabel(data.current);

    const now = Date.now();
    let activeFound = false;

    adminVatRows.innerHTML = '';
    for (const entry of data.entries) {
      const isUpcoming = Date.parse(entry.effective_from) > now;
      const isActive = !isUpcoming && !activeFound;
      if (isActive) activeFound = true;
      const statusKey = isUpcoming ? 'upcoming' : isActive ? 'active' : 'past';

      const tr = document.createElement('tr');

      const dateTd = document.createElement('td');
      dateTd.textContent = new Date(entry.effective_from).toLocaleString(RJI18n.getLocale());

      const regimeTd = document.createElement('td');
      const regimeBadge = document.createElement('span');
      regimeBadge.className = 'admin-vat-regime-badge';
      regimeBadge.textContent = entry.kleinunternehmer
        ? RJI18n.t('admin.vatRegimeKleinunternehmer')
        : RJI18n.t('admin.vatRegimeRegular');
      regimeTd.appendChild(regimeBadge);

      const rateTd = document.createElement('td');
      rateTd.textContent = entry.kleinunternehmer ? '–' : `${entry.vat_rate_percent}%`;

      const statusTd = document.createElement('td');
      const statusBadge = document.createElement('span');
      statusBadge.className = `admin-vat-status-badge is-${statusKey}`;
      statusBadge.textContent = RJI18n.t(`admin.vatStatus${statusKey[0].toUpperCase()}${statusKey.slice(1)}`);
      statusTd.appendChild(statusBadge);

      const actionsTd = document.createElement('td');
      if (isUpcoming) {
        const deleteBtn = document.createElement('button');
        deleteBtn.type = 'button';
        deleteBtn.className = 'btn btn-danger admin-row-action';
        deleteBtn.textContent = RJI18n.t('dialogCommon.delete');
        deleteBtn.addEventListener('click', async () => {
          if (!window.confirm(RJI18n.t('admin.vatDeleteConfirm', { date: dateTd.textContent }))) return;
          try {
            await RJSync.adminDeleteVatSetting(entry.id);
            showToast(RJI18n.t('admin.vatDeletedToast'));
            await loadAdminVat();
          } catch (err) {
            console.error('Admin: VAT-Regelung löschen fehlgeschlagen', err);
            showToast(RJI18n.t('admin.actionFailedToast'));
          }
        });
        actionsTd.appendChild(deleteBtn);
      }

      tr.append(dateTd, regimeTd, rateTd, statusTd, actionsTd);
      adminVatRows.appendChild(tr);
    }
  }

  async function loadAdminVat() {
    try {
      const data = await RJSync.adminVatSettings();
      renderAdminVat(data);
      adminVatLoaded = true;
    } catch (err) {
      console.error('Admin: VAT-Regelungen laden fehlgeschlagen', err);
      showToast(RJI18n.t('admin.actionFailedToast'));
    }
  }

  // Same green/red-dot row styling as the Status tab's generic checks list
  // (admin-status-list/-row/-dot) - secrets only arrive masked (see
  // server/api/admin/stripe-settings.php).
  let adminStripeStoredPriceCents = null;

  function renderAdminStripe(data) {
    // Show what's stored right in the form - empty fields after a save
    // looked exactly like "nothing was saved".
    adminStripeStoredPriceCents = data.adfree_price_cents;
    adminStripePrice.value = (data.adfree_price_cents / 100).toFixed(2);
    adminStripeWebhookUrl.textContent = data.webhook_url || '';
    const placeholder = RJI18n.t('admin.stripeFieldPlaceholder');
    adminStripeSecretKey.placeholder = data.secret_key_hint ? `${data.secret_key_hint} – ${placeholder}` : placeholder;
    adminStripeWebhookSecret.placeholder = data.webhook_secret_hint ? `${data.webhook_secret_hint} – ${placeholder}` : placeholder;

    adminStripeStatusList.innerHTML = '';
    const lastRun = data.billing_last_run_at ? new Date(data.billing_last_run_at) : null;
    const runOk = lastRun && Date.now() - lastRun.getTime() < 3 * 60 * 60 * 1000;
    const rows = [
      { ok: data.secret_key_set, label: RJI18n.t('admin.stripeSecretKeyLabel'), detail: data.secret_key_set ? (data.secret_key_hint || RJI18n.t('admin.stripeSet')) : RJI18n.t('admin.stripeNotSet') },
      { ok: data.webhook_secret_set, label: RJI18n.t('admin.stripeWebhookSecretLabel'), detail: data.webhook_secret_set ? (data.webhook_secret_hint || RJI18n.t('admin.stripeSet')) : RJI18n.t('admin.stripeNotSet') },
      { ok: true, label: RJI18n.t('admin.stripePriceLabel'), detail: formatBillingAmount(data.adfree_price_cents, 'eur') },
      { ok: lastRun ? runOk : null, label: RJI18n.t('admin.checks.billing_cron'), detail: lastRun ? lastRun.toLocaleString(RJI18n.getLocale()) : RJI18n.t('admin.billingNeverRun') },
      { ok: null, label: RJI18n.t('admin.stripeActiveCustomers'), detail: String(data.active_customers ?? 0) },
    ];
    for (const row of rows) {
      const li = document.createElement('li');
      li.className = 'admin-status-row';
      const dot = document.createElement('span');
      dot.className = `admin-status-dot ${row.ok === null ? 'is-neutral' : row.ok ? 'is-ok' : 'is-fail'}`;
      const text = document.createElement('span');
      const labelSpan = document.createElement('span');
      labelSpan.className = 'admin-status-label';
      labelSpan.textContent = row.label;
      const detailSpan = document.createElement('span');
      detailSpan.className = 'admin-status-detail';
      detailSpan.textContent = row.detail;
      text.append(labelSpan, detailSpan);
      li.append(dot, text);
      adminStripeStatusList.appendChild(li);
    }
  }

  async function loadAdminStripe() {
    try {
      const data = await RJSync.adminStripeSettings();
      renderAdminStripe(data);
      adminStripeLoaded = true;
    } catch (err) {
      console.error('Admin: Stripe-Einstellungen laden fehlgeschlagen', err);
      showToast(RJI18n.t('admin.actionFailedToast'));
    }
  }

  let adminInvoicesCache = [];

  function filteredAdminInvoices() {
    const statusFilter = adminInvoicesFilterStatus.value;
    const search = adminInvoicesFilterSearch.value.trim().toLowerCase();
    return adminInvoicesCache.filter((invoice) => {
      if (statusFilter && invoice.status !== statusFilter) return false;
      if (search
        && !invoice.user_email.toLowerCase().includes(search)
        && !invoice.invoice_number.toLowerCase().includes(search)) return false;
      return true;
    });
  }

  function renderAdminInvoices() {
    const rows = filteredAdminInvoices();
    const status = RJSync.getStatus();
    const canManage = status.isSuperAdmin;

    const sumAll = rows.reduce((s, r) => s + r.amount_gross_cents, 0);
    const sumPaid = rows.filter((r) => r.status === 'paid').reduce((s, r) => s + r.amount_gross_cents, 0);
    const sumOpen = rows.filter((r) => r.status === 'open').reduce((s, r) => s + r.amount_gross_cents, 0);
    adminInvoicesSumTotal.textContent = formatBillingAmount(sumAll, 'eur');
    adminInvoicesSumPaid.textContent = formatBillingAmount(sumPaid, 'eur');
    adminInvoicesSumOpen.textContent = formatBillingAmount(sumOpen, 'eur');

    adminInvoicesRows.innerHTML = '';
    adminInvoicesEmpty.classList.toggle('hidden', rows.length > 0);
    for (const invoice of rows) {
      const tr = document.createElement('tr');

      const dateTd = document.createElement('td');
      dateTd.textContent = new Date(invoice.issued_at).toLocaleDateString(RJI18n.getLocale());

      const numberTd = document.createElement('td');
      numberTd.textContent = invoice.invoice_number;

      const customerTd = document.createElement('td');
      customerTd.textContent = invoice.customer_name
        ? `${invoice.customer_name} (${invoice.user_email})`
        : invoice.user_email;

      const amountTd = document.createElement('td');
      amountTd.textContent = formatBillingAmount(invoice.amount_gross_cents, invoice.currency);

      const statusTd = document.createElement('td');
      const statusBadge = document.createElement('span');
      statusBadge.className = `admin-invoice-status-badge is-${invoice.status}`;
      statusBadge.textContent = RJI18n.t(invoice.status === 'open' ? 'admin.invoicesFilterStatusOpen' : 'admin.invoicesFilterStatusPaid');
      statusTd.appendChild(statusBadge);
      if (invoice.status === 'open' && invoice.due_at) {
        const dueSpan = document.createElement('span');
        dueSpan.className = 'admin-status-detail';
        dueSpan.style.display = 'block';
        dueSpan.textContent = RJI18n.t('admin.invoicesDueAt', { date: new Date(invoice.due_at).toLocaleDateString(RJI18n.getLocale()) });
        statusTd.appendChild(dueSpan);
      }

      const downloadsTd = document.createElement('td');
      const formats = [
        ['pdf', 'account.billing.downloadPdf', 'pdf', ''],
        ['zugferd', 'account.billing.downloadZugferd', 'pdf', '-zugferd'],
        ['xrechnung', 'account.billing.downloadXrechnung', 'xml', '-xrechnung'],
      ];
      for (const [format, i18nKey, ext, suffix] of formats) {
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'btn btn-ghost admin-row-action';
        btn.textContent = RJI18n.t(i18nKey);
        btn.addEventListener('click', async () => {
          btn.disabled = true;
          try {
            await RJSync.adminDownloadInvoice(invoice.id, format, `${invoice.invoice_number}${suffix}.${ext}`);
          } catch (err) {
            console.error('Admin: Rechnungs-Download fehlgeschlagen', err);
            showToast(RJI18n.t('account.billing.downloadFailed'));
          } finally {
            btn.disabled = false;
          }
        });
        downloadsTd.appendChild(btn);
      }

      const actionsTd = document.createElement('td');
      if (canManage && invoice.status === 'open') {
        const markPaidBtn = document.createElement('button');
        markPaidBtn.type = 'button';
        markPaidBtn.className = 'btn btn-primary admin-row-action';
        markPaidBtn.textContent = RJI18n.t('admin.invoicesMarkPaidBtn');
        markPaidBtn.addEventListener('click', async () => {
          if (!window.confirm(RJI18n.t('admin.invoicesMarkPaidConfirm', { number: invoice.invoice_number }))) return;
          markPaidBtn.disabled = true;
          try {
            await RJSync.adminMarkInvoicePaid(invoice.id);
            showToast(RJI18n.t('admin.invoicesMarkPaidToast'));
            await loadAdminInvoices();
          } catch (err) {
            console.error('Admin: Rechnung als bezahlt markieren fehlgeschlagen', err);
            showToast(RJI18n.t('admin.actionFailedToast'));
            markPaidBtn.disabled = false;
          }
        });
        actionsTd.appendChild(markPaidBtn);
      }

      tr.append(dateTd, numberTd, customerTd, amountTd, statusTd, downloadsTd, actionsTd);
      adminInvoicesRows.appendChild(tr);
    }
  }

  adminInvoicesFilterStatus.addEventListener('change', renderAdminInvoices);
  adminInvoicesFilterSearch.addEventListener('input', renderAdminInvoices);

  function csvField(value) {
    const s = String(value ?? '');
    return /[";\n]/.test(s) ? `"${s.replace(/"/g, '""')}"` : s;
  }

  // Vorschau: Rechnung (PDF in neuem Tab) und alle Kunden-Mails.
  adminInvoicePreviewBtn.addEventListener('click', async () => {
    // Open the tab synchronously (inside the click) so popup blockers let
    // it through; fill it once the PDF is there.
    const win = window.open('', '_blank');
    adminInvoicePreviewBtn.disabled = true;
    try {
      const blob = await RJSync.adminFetchInvoicePreviewPdf();
      const url = URL.createObjectURL(blob);
      if (win) {
        win.location.href = url;
      } else {
        const a = document.createElement('a');
        a.href = url;
        a.download = 'Rechnungsvorschau.pdf';
        document.body.appendChild(a);
        a.click();
        a.remove();
      }
      setTimeout(() => URL.revokeObjectURL(url), 60000);
    } catch (err) {
      if (win) win.close();
      console.error('Rechnungsvorschau fehlgeschlagen', err);
      showToast(RJI18n.t('admin.previewFailed', { error: err.message || err }));
    } finally {
      adminInvoicePreviewBtn.disabled = false;
    }
  });

  adminMailPreviewBtn.addEventListener('click', async () => {
    if (!adminMailPreview.classList.contains('hidden')) {
      adminMailPreview.classList.add('hidden');
      return;
    }
    adminMailPreviewBtn.disabled = true;
    try {
      const data = await RJSync.adminFetchMailPreview();
      adminMailPreview.innerHTML = '';
      for (const mail of data.mails) {
        const details = document.createElement('details');
        details.className = 'admin-mail-preview';
        const summary = document.createElement('summary');
        const when = document.createElement('span');
        when.className = 'admin-mail-preview-when';
        when.textContent = mail.when;
        const subject = document.createElement('strong');
        subject.textContent = mail.subject;
        summary.append(when, subject);
        const body = document.createElement('pre');
        body.textContent = mail.body;
        details.append(summary, body);
        adminMailPreview.appendChild(details);
      }
      adminMailPreview.classList.remove('hidden');
    } catch (err) {
      console.error('Mail-Vorschau fehlgeschlagen', err);
      showToast(RJI18n.t('admin.previewFailed', { error: err.message || err }));
    } finally {
      adminMailPreviewBtn.disabled = false;
    }
  });

  adminInvoicesExportBtn.addEventListener('click', () => {
    const rows = filteredAdminInvoices();
    const header = ['Datum', 'Rechnungsnummer', 'Kunde', 'E-Mail', 'Betrag', 'Währung', 'Status', 'Quelle', 'Fällig am', 'Bezahlt am'];
    const lines = [header.map(csvField).join(';')];
    for (const invoice of rows) {
      lines.push([
        invoice.issued_at ? new Date(invoice.issued_at).toLocaleDateString('de-DE') : '',
        invoice.invoice_number,
        invoice.customer_name || '',
        invoice.user_email,
        (invoice.amount_gross_cents / 100).toFixed(2).replace('.', ','),
        invoice.currency,
        invoice.status,
        invoice.source,
        invoice.due_at ? new Date(invoice.due_at).toLocaleDateString('de-DE') : '',
        invoice.paid_at ? new Date(invoice.paid_at).toLocaleDateString('de-DE') : '',
      ].map(csvField).join(';'));
    }
    const blob = new Blob(['\uFEFF' + lines.join('\r\n')], { type: 'text/csv;charset=utf-8;' });
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = `rechnungen-${new Date().toISOString().slice(0, 10)}.csv`;
    document.body.appendChild(a);
    a.click();
    a.remove();
    setTimeout(() => URL.revokeObjectURL(url), 4000);
  });

  async function loadAdminInvoices() {
    try {
      adminInvoicesCache = await RJSync.adminInvoices();
      renderAdminInvoices();
      adminInvoicesLoaded = true;
    } catch (err) {
      console.error('Admin: Rechnungen laden fehlgeschlagen', err);
      showToast(RJI18n.t('admin.actionFailedToast'));
    }
  }

  function updateInvoiceCreateFieldVisibility() {
    invoiceCreateDueDaysField.classList.toggle('hidden', invoiceCreatePaymentMode.value !== 'open');
    invoiceCreateAdFreeDaysField.classList.toggle('hidden', !invoiceCreateGrantsAdFree.checked);
  }
  invoiceCreatePaymentMode.addEventListener('change', updateInvoiceCreateFieldVisibility);
  invoiceCreateGrantsAdFree.addEventListener('change', updateInvoiceCreateFieldVisibility);

  adminInvoiceCreateBtn.addEventListener('click', async () => {
    invoiceCreateForm.reset();
    // Default amount = current "Werbefrei" price from Verwaltung > Stripe.
    RJSync.fetchBillingOffer().then((offer) => {
      if (offer && invoiceCreateAmount.value === invoiceCreateAmount.defaultValue) {
        invoiceCreateAmount.value = (offer.price_cents / 100).toFixed(2);
      }
    });
    invoiceCreateMessage.classList.add('hidden');
    updateInvoiceCreateFieldVisibility();

    invoiceCreateUser.innerHTML = '';
    try {
      const users = adminUsersCache.length ? adminUsersCache : await RJSync.adminUserStats();
      for (const user of users) {
        const option = document.createElement('option');
        option.value = user.user_id;
        option.textContent = user.email;
        invoiceCreateUser.appendChild(option);
      }
    } catch (err) {
      console.error('Admin: Nutzerliste laden fehlgeschlagen', err);
    }

    invoiceCreateDialog.showModal();
  });

  invoiceCreateForm.addEventListener('submit', async (e) => {
    e.preventDefault();
    invoiceCreateMessage.classList.add('hidden');

    const charge = {
      user_id: invoiceCreateUser.value,
      amount_gross_cents: Math.round(parseFloat(invoiceCreateAmount.value) * 100),
      description: invoiceCreateDescription.value.trim(),
      payment_mode: invoiceCreatePaymentMode.value,
      due_days: parseInt(invoiceCreateDueDays.value, 10) || 14,
    };
    if (invoiceCreateGrantsAdFree.checked) {
      charge.grants_ad_free_days = parseInt(invoiceCreateAdFreeDays.value, 10);
    }
    const addressName = invoiceCreateAddressName.value.trim();
    if (addressName) {
      charge.customer_name = addressName;
      charge.customer_address_line1 = invoiceCreateAddressLine1.value.trim();
      charge.customer_zip = invoiceCreateAddressZip.value.trim();
      charge.customer_city = invoiceCreateAddressCity.value.trim();
      charge.customer_country = invoiceCreateAddressCountry.value.trim();
    }

    const submitBtn = invoiceCreateForm.querySelector('button[type="submit"]');
    submitBtn.disabled = true;
    try {
      await RJSync.adminCreateInvoice(charge);
      showToast(RJI18n.t('admin.invoiceCreatedToast'));
      closeDialog(invoiceCreateDialog);
      await loadAdminInvoices();
    } catch (err) {
      console.error('Admin: Rechnung erstellen fehlgeschlagen', err);
      invoiceCreateMessage.textContent = err.message || RJI18n.t('admin.invoiceCreateFailedToast');
      invoiceCreateMessage.classList.remove('hidden');
    } finally {
      submitBtn.disabled = false;
    }
  });

  function updateAdminVatRateFieldVisibility() {
    const isKleinunternehmer = adminVatRegime.value === 'kleinunternehmer';
    adminVatRateField.classList.toggle('hidden', isKleinunternehmer);
  }
  adminVatRegime.addEventListener('change', updateAdminVatRateFieldVisibility);
  updateAdminVatRateFieldVisibility();

  adminVatForm.addEventListener('submit', async (e) => {
    e.preventDefault();
    adminVatFormMessage.classList.add('hidden');

    if (!adminVatEffectiveFrom.value) return;
    const effectiveFromIso = new Date(adminVatEffectiveFrom.value).toISOString();
    const kleinunternehmer = adminVatRegime.value === 'kleinunternehmer';
    const vatRatePercent = kleinunternehmer ? 0 : parseFloat(adminVatRate.value);

    const submitBtn = adminVatForm.querySelector('button[type="submit"]');
    submitBtn.disabled = true;
    try {
      await RJSync.adminCreateVatSetting(effectiveFromIso, kleinunternehmer, vatRatePercent);
      showToast(RJI18n.t('admin.vatCreatedToast'));
      adminVatForm.reset();
      updateAdminVatRateFieldVisibility();
      await loadAdminVat();
    } catch (err) {
      console.error('Admin: VAT-Regelung anlegen fehlgeschlagen', err);
      adminVatFormMessage.textContent = err.message || RJI18n.t('admin.vatCreateFailedToast');
      adminVatFormMessage.classList.remove('hidden');
    } finally {
      submitBtn.disabled = false;
    }
  });

  adminStripeForm.addEventListener('submit', async (e) => {
    e.preventDefault();
    adminStripeFormMessage.classList.add('hidden');

    // Partial update: only fields the admin actually typed into are sent -
    // an empty/untouched password field must never overwrite the stored
    // secret with an empty string (that's what the "Entfernen" buttons are
    // for, explicitly).
    const values = {};
    if (adminStripeSecretKey.value.trim() !== '') values.secret_key = adminStripeSecretKey.value.trim();
    if (adminStripeWebhookSecret.value.trim() !== '') values.webhook_secret = adminStripeWebhookSecret.value.trim();
    // Price only when actually changed.
    const priceCents = Math.round(parseFloat(String(adminStripePrice.value).replace(',', '.')) * 100);
    if (Number.isFinite(priceCents) && priceCents !== adminStripeStoredPriceCents) values.adfree_price_cents = priceCents;
    if (!Object.keys(values).length) return;

    const submitBtn = adminStripeForm.querySelector('button[type="submit"]');
    submitBtn.disabled = true;
    try {
      await RJSync.adminSaveStripeSettings(values);
      RJSync.resetBillingOffer();
      showToast(RJI18n.t('admin.stripeSavedToast'));
      adminStripeSecretKey.value = '';
      adminStripeWebhookSecret.value = '';
      await loadAdminStripe();
      adminStripeFormMessage.textContent = RJI18n.t('admin.stripeSavedToast');
      adminStripeFormMessage.classList.remove('hidden');
    } catch (err) {
      console.error('Admin: Stripe-Einstellungen speichern fehlgeschlagen', err);
      adminStripeFormMessage.textContent = err.message || RJI18n.t('admin.stripeSaveFailedToast');
      adminStripeFormMessage.classList.remove('hidden');
    } finally {
      submitBtn.disabled = false;
    }
  });

  async function clearAdminStripeField(key, confirmMessageKey) {
    if (!window.confirm(RJI18n.t(confirmMessageKey))) return;
    try {
      await RJSync.adminSaveStripeSettings({ [key]: '' });
      showToast(RJI18n.t('admin.stripeSavedToast'));
      await loadAdminStripe();
    } catch (err) {
      console.error('Admin: Stripe-Feld entfernen fehlgeschlagen', err);
      showToast(RJI18n.t('admin.actionFailedToast'));
    }
  }
  adminStripeSecretKeyClear.addEventListener('click', () => clearAdminStripeField('secret_key', 'admin.stripeClearSecretKeyConfirm'));
  adminStripeWebhookSecretClear.addEventListener('click', () => clearAdminStripeField('webhook_secret', 'admin.stripeClearWebhookSecretConfirm'));

  async function enterAdminRoute() {
    // Legacy bookmarks/links used the #/admin hash - normalize those to the
    // real /platform path so the URL bar always reflects the real route.
    if (window.location.hash === '#/admin') {
      window.history.replaceState(null, '', ADMIN_PATH);
    }

    appViewEl.classList.add('hidden');
    consentBanner.classList.add('hidden');
    document.body.classList.add('admin-route');
    adminView.classList.remove('hidden');
    adminContent.classList.add('hidden');
    adminLoginForm.classList.add('hidden');
    adminNoAccess.classList.add('hidden');
    adminDenied.classList.add('hidden');

    const status = RJSync.getStatus();

    if (!status.authenticated) {
      adminLoading.classList.add('hidden');
      adminLoginMessage.classList.add('hidden');
      adminLoginSendBtn.disabled = false;
      adminLoginForm.classList.remove('hidden');
      return;
    }

    if (!status.isAdmin) {
      adminLoading.classList.add('hidden');
      adminNoAccessMessage.textContent = RJI18n.t('admin.noAccess', { email: status.email || '' });
      adminNoAccess.classList.remove('hidden');
      return;
    }

    // Only a superadmin may change the VAT regime (server/api/admin/vat-
    // settings*.php enforce this too) - hiding the tab for a plain admin
    // avoids a confusing 403 when they click it.
    const vatTabBtn = adminTabs.querySelector('[data-admin-tab="vat"]');
    vatTabBtn.classList.toggle('hidden', !status.isSuperAdmin);
    // Manuelle Rechnung erstellen hat dieselbe finanzielle Tragweite wie die
    // VAT-Regelung - deshalb ebenfalls superadmin-only, auch wenn die reine
    // Rechnungsübersicht für jeden Admin sichtbar bleibt.
    adminInvoiceCreateBtn.classList.toggle('hidden', !status.isSuperAdmin);
    // Stripe-Zugangsdaten sind mindestens so sensibel wie die VAT-Regelung.
    const stripeTabBtn = adminTabs.querySelector('[data-admin-tab="stripe"]');
    stripeTabBtn.classList.toggle('hidden', !status.isSuperAdmin);

    adminLoading.classList.remove('hidden');
    try {
      adminStatusLoaded = false;
      adminVatLoaded = false;
      adminInvoicesLoaded = false;
      adminStripeLoaded = false;
      setAdminTab('users');
      await loadAdminUsers();
      adminContent.classList.remove('hidden');
    } catch (err) {
      console.error('Admin: Laden fehlgeschlagen', err);
      adminDenied.textContent = RJI18n.t('admin.loadFailed');
      adminDenied.classList.remove('hidden');
    } finally {
      adminLoading.classList.add('hidden');
    }
  }

  function exitAdminRoute() {
    adminView.classList.add('hidden');
    appViewEl.classList.remove('hidden');
    document.body.classList.remove('admin-route');
    updateConsentBanner();
  }

  function applyRoute() {
    if (isAdminRouteActive()) enterAdminRoute();
    else exitAdminRoute();
  }

  adminBtn.addEventListener('click', () => navigateToAdmin());
  adminBackBtn.addEventListener('click', () => navigateFromAdmin());
  window.addEventListener('hashchange', applyRoute);
  window.addEventListener('popstate', applyRoute);

  adminLoginForm.addEventListener('submit', async (e) => {
    e.preventDefault();
    const email = adminLoginEmail.value.trim();
    if (!email) return;
    adminLoginSendBtn.disabled = true;
    adminLoginMessage.textContent = RJI18n.t('account.sendingLink');
    adminLoginMessage.classList.remove('hidden');
    try {
      await RJSync.signInWithEmail(email);
      adminLoginMessage.textContent = RJI18n.t('account.linkSent', { email });
    } catch (err) {
      console.error(err);
      adminLoginMessage.textContent = RJI18n.t('account.sendFailed', { error: err.message || err });
    } finally {
      adminLoginSendBtn.disabled = false;
    }
  });

  adminSwitchAccountBtn.addEventListener('click', async () => {
    await RJSync.signOut();
    applyRoute();
  });

  // ---- Speicherschutz ----
  // Jingles liegen in der IndexedDB. Ohne "persistent storage" darf der
  // Browser sie bei Speichermangel (oder Safari nach 7 Tagen ohne Nutzung)
  // von sich aus löschen. Sobald es Jingles gibt, bitten wir deshalb um
  // dauerhaften Speicher: Chrome/Edge/Safari entscheiden still, Firefox
  // fragt einmal nach. Gegen bewusstes Löschen der Websitedaten hilft nur
  // Cloud-Sync oder ein Export - darauf weist storageNote hin.
  function hasAnyJingles() {
    for (const list of state.jinglesByCategory.values()) {
      if (list.length > 0) return true;
    }
    return false;
  }

  async function storagePersisted() {
    try {
      if (navigator.storage && navigator.storage.persisted) return await navigator.storage.persisted();
    } catch (err) {
      console.warn('storage.persisted() fehlgeschlagen', err);
    }
    return null; // vom Browser nicht unterstützt
  }

  let persistRequested = false;
  async function ensurePersistentStorage() {
    if (persistRequested || !hasAnyJingles() || !navigator.storage || !navigator.storage.persist) return;
    persistRequested = true;
    try {
      if (!(await navigator.storage.persisted())) await navigator.storage.persist();
    } catch (err) {
      console.warn('storage.persist() fehlgeschlagen', err);
    }
  }

  async function updateStorageInfo() {
    storageNote.classList.toggle('hidden', RJSync.getStatus().authenticated);
    const persisted = await storagePersisted();
    storageStatus.classList.toggle('hidden', persisted === null);
    if (persisted !== null) {
      storageStatus.textContent = RJI18n.t(persisted ? 'settings.storagePersisted' : 'settings.storageNotPersisted');
    }
  }

  // ---- Settings (language + view mode + ad-cookie consent) ----
  settingsBtn.addEventListener('click', () => {
    languageSelect.value = RJI18n.getLanguage();
    syncThemeSwitch();
    viewModeSelect.value = getViewMode();
    adConsentSelect.value = RJConsent.getStatus() === 'granted' ? 'granted' : 'denied';
    updateStorageInfo();
    settingsDialog.showModal();
  });

  // Footer support link opens the same Settings dialog rather than picking
  // one of the two donation links itself — both stay equally one click away.
  footerSupportBtn.addEventListener('click', () => settingsBtn.click());

  function syncThemeSwitch() {
    const current = window.RJTheme ? RJTheme.get() : 'system';
    themeSwitch.querySelectorAll('input[name="theme"]').forEach((input) => {
      input.checked = input.value === current;
    });
  }
  themeSwitch.addEventListener('change', (e) => {
    if (e.target.name === 'theme' && window.RJTheme) RJTheme.set(e.target.value);
  });
  // Wechsel aus einem anderen Tab übernehmen.
  window.addEventListener('rj-theme-change', syncThemeSwitch);
  window.addEventListener('storage', (e) => { if (e.key === 'rj_theme') syncThemeSwitch(); });

  languageSelect.addEventListener('change', () => {
    RJI18n.setLanguage(languageSelect.value).then(() => RJSync.pushSoon());
  });

  viewModeSelect.addEventListener('change', () => {
    setViewMode(viewModeSelect.value);
  });

  adConsentSelect.addEventListener('change', () => {
    RJConsent.setStatus(adConsentSelect.value);
  });

  // ---- Trash / undo for deleted jingles (Phase 8) ----
  function formatHoursRemaining(deletedAt) {
    const remainingMs = deletedAt + RJDB.TRASH_MAX_AGE_MS - Date.now();
    const hours = Math.max(1, Math.ceil(remainingMs / (60 * 60 * 1000)));
    return RJI18n.t('trash.expiresIn', { hours });
  }

  async function renderTrash() {
    const trash = await RJDB.getTrash();
    trashList.innerHTML = '';
    trashEmptyHint.classList.toggle('hidden', trash.length > 0);
    trash.forEach((jingle) => {
      const li = document.createElement('li');
      li.className = 'trash-item';

      const info = document.createElement('div');
      info.className = 'trash-item-info';
      const name = document.createElement('span');
      name.className = 'trash-item-name';
      name.textContent = jingle.name;
      const expiry = document.createElement('span');
      expiry.className = 'trash-item-expiry';
      expiry.textContent = formatHoursRemaining(jingle.deletedAt);
      info.append(name, expiry);

      const restoreBtn = document.createElement('button');
      restoreBtn.type = 'button';
      restoreBtn.className = 'btn btn-ghost';
      restoreBtn.textContent = RJI18n.t('trash.restore');
      restoreBtn.addEventListener('click', async () => {
        await RJDB.restoreJingle(jingle.id);
        await loadState();
        await renderTrash();
        showToast(RJI18n.t('trash.restoredToast', { name: jingle.name }));
        RJSync.pushSoon();
      });

      li.append(info, restoreBtn);
      trashList.appendChild(li);
    });
  }

  openTrashBtn.addEventListener('click', async () => {
    closeDialog(settingsDialog);
    await renderTrash();
    trashDialog.showModal();
  });

  // Runs once at boot and then hourly: hard-removes trash entries older than
  // 24h (locally always; remotely best-effort, see RJSync.purgeExpiredTrash).
  // A short poll interval isn't needed since nothing in the UI depends on the
  // purge happening the instant an item expires.
  async function purgeExpiredTrashAndRefresh() {
    const purged = await RJSync.purgeExpiredTrash();
    if (purged.length) {
      await loadState();
      if (trashDialog.open) await renderTrash();
    }
  }

  // ---- Local export/import (Phase 5) ----
  exportDataBtn.addEventListener('click', async () => {
    closeDialog(settingsDialog);
    try {
      await RJExport.exportAll();
    } catch (err) {
      console.error(err);
      showToast(RJI18n.t('settings.exportFailed', { error: err.message || err }));
    }
  });

  importDataBtn.addEventListener('click', () => importFileInput.click());

  // Resolves 'merge' | 'overwrite' | null (cancelled) once the user picks a
  // button in importChoiceDialog, including the native Esc/cancel path.
  function askImportMode() {
    return new Promise((resolve) => {
      function finish(mode) {
        importMergeBtn.removeEventListener('click', onMerge);
        importOverwriteBtn.removeEventListener('click', onOverwrite);
        importCancelBtn.removeEventListener('click', onCancel);
        importChoiceDialog.removeEventListener('cancel', onCancel);
        closeDialog(importChoiceDialog);
        resolve(mode);
      }
      const onMerge = () => finish('merge');
      const onOverwrite = () => finish('overwrite');
      const onCancel = () => finish(null);
      importMergeBtn.addEventListener('click', onMerge);
      importOverwriteBtn.addEventListener('click', onOverwrite);
      importCancelBtn.addEventListener('click', onCancel);
      importChoiceDialog.addEventListener('cancel', onCancel);
      importChoiceDialog.showModal();
    });
  }

  importFileInput.addEventListener('change', async () => {
    const file = importFileInput.files[0];
    importFileInput.value = '';
    if (!file) return;
    closeDialog(settingsDialog);
    try {
      const parsed = await RJExport.readImportFile(file);
      let mode = 'merge';
      if (state.categories.length > 0) {
        mode = await askImportMode();
        if (!mode) return;
      }
      const result = await RJExport.applyImport(parsed, mode);
      await loadState();
      RJSync.pushSoon();
      showToast(RJI18n.t('settings.importDone', { categories: result.categoriesImported, jingles: result.jinglesImported }));
    } catch (err) {
      console.error(err);
      showToast(RJI18n.t('settings.importFailed', { error: err.message || err }));
    }
  });

  RJI18n.onChange(() => {
    // data-i18n elements are already updated by RJI18n itself; re-render
    // dynamic, JS-generated text (category counts, button titles, the
    // empty-jingle-list hint) and refresh whatever's currently open.
    render();
    renderPriceTexts();
    if (accountDialog.open) refreshAccountDialog();
    updateLegalLinks();
  });

  // ---- Ads ----
  // Only Monetag In-Page-Push (A-Ads banner removed in v75), loaded after
  // ad-cookie consent; see js/ads.js and updatePushAds() below.
  // (ADS_CONSENT_GATE_ENABLED itself is declared near ADMIN_PATH above -
  // see the comment there for why.)

  function updateAdArea() {
    if (!ADS_CONSENT_GATE_ENABLED) return;
    updatePushAds(RJConsent.getStatus(), RJSync.getStatus().adFree, navigator.onLine);
  }

  // Monetag In-Page-Push: only decided once RJSync.init() has finished
  // (pushAdsReady), so a paying ad-free account never sees an ad just
  // because its billing status wasn't loaded yet. Not on the admin pages,
  // not offline. Withdrawn consent / ad-free after the banner was loaded
  // reloads the page once (RJAds.unloadIfActive) so it really goes away.
  // (pushAdsReady is declared up by ADS_CONSENT_GATE_ENABLED, same TDZ reason.)
  function updatePushAds(consent, adFree, online) {
    if (!pushAdsReady) return;
    if (consent !== 'granted' || adFree) {
      RJAds.unloadIfActive();
      return;
    }
    if (online && !isAdminRouteActive()) RJAds.loadInPagePush();
  }

  function updateConsentBanner() {
    if (!ADS_CONSENT_GATE_ENABLED || RJSync.getStatus().adFree || isAdminRouteActive()) {
      consentBanner.classList.add('hidden');
      return;
    }
    consentBanner.classList.toggle('hidden', RJConsent.getStatus() !== null);
  }

  consentAcceptBtn.addEventListener('click', () => RJConsent.setStatus('granted'));
  consentDeclineBtn.addEventListener('click', () => RJConsent.setStatus('denied'));
  // Not a consent decision - just a shortcut into the same account dialog
  // the cloud icon opens, so someone who'd rather pay than decide right
  // now can start the Werbefrei checkout straight from the banner.
  consentBuyBtn.addEventListener('click', () => {
    refreshAccountDialog();
    accountDialog.showModal();
  });

  RJConsent.onChange(() => {
    updateAdArea();
    updateConsentBanner();
    // Re-runs the same consent-gate check RJSync.onSignedIn() applies at
    // sign-in time (see js/sync.js) for someone who's already mid-session,
    // in either direction: declining ads pauses Cloud-Sync (unless they're
    // an admin/superadmin or already ad-free - reevaluateSyncGate() itself
    // is a no-op while signed out), and accepting ads (e.g. via the new
    // "mit Werbung nutzen" button the paused state shows) resumes it again
    // immediately, no re-login needed.
    const status = RJSync.getStatus();
    if (status.authenticated && !status.isAdmin) {
      RJSync.reevaluateSyncGate();
    }
    if (accountDialog.open) refreshAccountDialog();
  });

  window.addEventListener('online', updateAdArea);
  window.addEventListener('offline', updateAdArea);

  // ---- Help/guide accordion: plain expand/collapse, no exclusivity
  // between sections (opening one doesn't close the others) - the content
  // is short text, so there's no real cost to letting several sections
  // stay open at once. ----
  function wireAccordionToggle(toggleBtn, panelEl) {
    toggleBtn.addEventListener('click', () => {
      const expanded = toggleBtn.getAttribute('aria-expanded') === 'true';
      toggleBtn.setAttribute('aria-expanded', String(!expanded));
      panelEl.classList.toggle('hidden', expanded);
    });
  }
  wireAccordionToggle(helpToggle, helpPanel);
  helpPanel.querySelectorAll('.help-sub-toggle').forEach((subToggle) => {
    const body = document.getElementById(subToggle.getAttribute('aria-controls'));
    wireAccordionToggle(subToggle, body);
  });

  // ---- Init ----
  async function boot() {
    RJAudio.setMasterVolume(Number(masterVolumeInput.value) / 100);
    updateAdArea();
    updateConsentBanner();
    try {
      await RJI18n.init();
    } catch (err) {
      console.error('RJI18n.init fehlgeschlagen', err);
    }
    updateLegalLinks();
    try {
      await loadState();
    } catch (err) {
      console.error(err);
      showToast(RJI18n.t('toast.loadFailed'));
    }
    applyRoute();

    // Stripe Checkout redirects back to "?billing=success|cancel", with
    // &session_id=... on success. billing/confirm.php books that right away
    // (no waiting for the webhook); the status is refreshed afterwards and
    // once more a few seconds later in case a SEPA payment is still
    // processing or the webhook was faster.
    const params = new URLSearchParams(window.location.search);
    const billingParam = params.get('billing');
    const checkoutSessionId = params.get('session_id');
    const billingToasts = {
      success: 'account.billing.successToast',
      cancel: 'account.billing.cancelToast',
    };
    if (billingToasts[billingParam]) {
      const url = new URL(window.location.href);
      url.searchParams.delete('billing');
      url.searchParams.delete('session_id');
      window.history.replaceState(null, '', url.pathname + url.search + url.hash);
      showToast(RJI18n.t(billingToasts[billingParam]));
    }

    const rjSyncInitPromise = RJSync.init().catch((err) => console.error('RJSync.init fehlgeschlagen', err));
    rjSyncInitPromise.then(() => {
      pushAdsReady = true;
      updateAdArea();
    });
    // "?billing=extend" comes from the reminder mails (server/lib/adfree.php):
    // open the account dialog, where the "extend by a year" button sits.
    if (billingParam === 'extend') {
      const url = new URL(window.location.href);
      url.searchParams.delete('billing');
      window.history.replaceState(null, '', url.pathname + url.search + url.hash);
      rjSyncInitPromise.then(() => {
        refreshAccountDialog();
        if (!accountDialog.open) accountDialog.showModal();
      });
    }
    if (billingParam === 'success' && checkoutSessionId) {
      rjSyncInitPromise
        .then(() => RJSync.confirmCheckout(checkoutSessionId))
        .catch((err) => console.error('Checkout-Bestätigung fehlgeschlagen', err))
        .then(() => RJSync.refreshBillingStatus())
        .then(updateAdArea)
        .then(() => new Promise((resolve) => setTimeout(resolve, 4000)))
        .then(() => RJSync.refreshBillingStatus())
        .then(updateAdArea);
    }
    purgeExpiredTrashAndRefresh().catch((err) => console.error('Papierkorb-Bereinigung fehlgeschlagen', err));
    setInterval(() => {
      purgeExpiredTrashAndRefresh().catch((err) => console.error('Papierkorb-Bereinigung fehlgeschlagen', err));
    }, 60 * 60 * 1000);
  }
  boot();
})();
