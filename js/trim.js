/* Zuschnitt-Editor ("trim") für Random Jingle.
 *
 * Oben die Übersicht des ganzen Titels mit Start-/Endmarke und einer roten
 * Positionslinie, darunter eine Lupe, die einen kleinen Ausschnitt um die
 * aktuelle Position vergrößert zeigt (zum genauen Treffen einer Stelle).
 * Play/Pause, Schritte von 1 s / 0,1 s / 0,01 s und "Start/Ende hier"
 * arbeiten alle mit derselben Position. Die Audiodatei selbst wird nie
 * verändert - gespeichert werden nur trimStart/trimEnd (Sekunden), die
 * RJAudio.play() beim Abspielen anwendet (siehe js/audio.js).
 */
const RJTrimUI = (() => {
  // Eigene RJAudio-ID für alles, was der Editor abspielt. Sie wird bei
  // jedem Öffnen aus dem Dekodier-Cache geworfen, sonst würde nach dem
  // Wechsel zu einem anderen Jingle noch das alte Audio laufen.
  const PLAY_ID = '__trim_player__';
  const MIN_GAP = 0.05;
  const ZOOM_STORAGE_KEY = 'rj_trim_zoom';
  const FLAG_BAND_PX = 26; // Höhe des Fähnchen-Bereichs oben in der Lupe

  const dialog = document.getElementById('trimDialog');
  const form = dialog.querySelector('form');
  const nameEl = document.getElementById('trimJingleName');
  const loadingEl = document.getElementById('trimLoading');
  const timeNowEl = document.getElementById('trimTimeNow');
  const timeTotalEl = document.getElementById('trimTimeTotal');

  const wrap = document.getElementById('trimWaveformWrap');
  const canvas = document.getElementById('trimCanvas');
  const shadeLeft = document.getElementById('trimShadeLeft');
  const shadeRight = document.getElementById('trimShadeRight');
  const zoomWindowEl = document.getElementById('trimZoomWindow');
  const playheadEl = document.getElementById('trimPlayhead');
  const handleStart = document.getElementById('trimHandleStart');
  const handleEnd = document.getElementById('trimHandleEnd');

  const zoomWrap = document.getElementById('trimZoomWrap');
  const zoomCanvas = document.getElementById('trimZoomCanvas');
  const zoomButtons = Array.from(dialog.querySelectorAll('[data-zoom]'));

  const playPauseBtn = document.getElementById('trimPlayPauseBtn');
  const stepButtons = Array.from(dialog.querySelectorAll('[data-step]'));

  const startInput = document.getElementById('trimStartInput');
  const endInput = document.getElementById('trimEndInput');
  const setStartBtn = document.getElementById('trimSetStartBtn');
  const setEndBtn = document.getElementById('trimSetEndBtn');
  const gotoStartBtn = document.getElementById('trimGotoStartBtn');
  const gotoEndBtn = document.getElementById('trimGotoEndBtn');
  const durationHint = document.getElementById('trimDurationHint');

  const previewBtn = document.getElementById('trimPreviewBtn');
  const previewIcon = previewBtn.querySelector('.trim-preview-icon');
  const previewLabel = document.getElementById('trimPreviewLabel');
  const resetBtn = document.getElementById('trimResetBtn');

  const ICON_PLAY = '<svg class="icon icon-filled" viewBox="0 0 24 24"><path d="M8 5.5v13l10.5-6.5L8 5.5Z"/></svg>';
  const ICON_PAUSE = '<svg class="icon icon-filled" viewBox="0 0 24 24"><rect x="6.5" y="5" width="4" height="14" rx="1.2"/><rect x="13.5" y="5" width="4" height="14" rx="1.2"/></svg>';
  const ICON_STOP = '<svg class="icon icon-filled" viewBox="0 0 24 24"><rect x="6.5" y="6.5" width="11" height="11" rx="2"/></svg>';

  let buffer = null;
  let duration = 0;
  let start = 0;
  let end = 0;
  let playhead = 0;
  let zoomSpan = 5; // Sekunden, die die Lupe zeigt
  let currentBlob = null;
  let onSaveCb = null;

  // Wiedergabe: mode ist 'full' (ab Position bis Titelende) oder
  // 'selection' (Start bis Ende der Auswahl). playToken entwertet die
  // Rückrufe einer alten Wiedergabe, sobald pausiert/neu gestartet wird.
  let playing = false;
  let playMode = null;
  let playToken = 0;
  // Solange der Nutzer zieht, gehört die Position ihm, nicht dem Player.
  let userScrubbing = false;
  let colors = null;
  let zoomDrawQueued = false;

  function clamp(v, lo, hi) {
    return Math.min(hi, Math.max(lo, v));
  }

  // ---- Zahlen & Zeiten (Komma oder Punkt, je nach Sprache) ----
  function decimalSep() {
    try {
      return new Intl.NumberFormat(RJI18n.getLocale()).format(1.5).charAt(1) === ',' ? ',' : '.';
    } catch (e) {
      return '.';
    }
  }

  function formatSeconds(v) {
    return v.toFixed(2).replace('.', decimalSep());
  }

  function formatClock(t) {
    const total = Math.max(0, t);
    const m = Math.floor(total / 60);
    const s = total - m * 60;
    const sec = s.toFixed(2).padStart(5, '0'); // "07.25"
    return `${m}:${sec.replace('.', decimalSep())}`;
  }

  // Akzeptiert "83,81", "83.81", "83" und "1:23,5" (Minuten:Sekunden).
  function parseSeconds(text) {
    const raw = String(text || '').trim().replace(/\s+/g, '').replace(',', '.');
    if (raw === '') return NaN;
    const m = raw.match(/^(\d+):(\d+(?:\.\d*)?)$/);
    if (m) return Number(m[1]) * 60 + Number(m[2]);
    return /^\d*\.?\d*$/.test(raw) ? Number(raw) : NaN;
  }

  function formatStepLabel(step) {
    const abs = Math.abs(step);
    return `${String(abs).replace('.', decimalSep())} s`;
  }

  // ---- Zeichnen ----
  function readColors() {
    const cs = getComputedStyle(document.documentElement);
    const v = (name, fallback) => (cs.getPropertyValue(name).trim() || fallback);
    colors = {
      accent: v('--accent', '#7c3aed'),
      text: v('--text', '#f2f2f2'),
      muted: v('--text-muted', '#9a9aa5'),
      border: v('--border', '#2a2a2e'),
      bg: v('--bg', '#121212'),
      playhead: '#ef4444',
    };
  }

  function sizeCanvas(c, el) {
    const dpr = window.devicePixelRatio || 1;
    c.width = Math.max(1, Math.round(el.clientWidth * dpr));
    c.height = Math.max(1, Math.round(el.clientHeight * dpr));
    return dpr;
  }

  // Min/Max-Säulen eines Zeitbereichs in eine Canvas zeichnen.
  function drawPeaks(ctx, w, h, fromT, toT, color) {
    const data = buffer.getChannelData(0);
    const rate = buffer.sampleRate;
    const mid = h / 2;
    const samplesPerPx = ((toT - fromT) * rate) / w;
    ctx.fillStyle = color;
    for (let x = 0; x < w; x++) {
      const s0 = Math.floor((fromT * rate) + x * samplesPerPx);
      const s1 = Math.floor((fromT * rate) + (x + 1) * samplesPerPx);
      if (s1 < 0 || s0 >= data.length) continue;
      const a = Math.max(0, s0);
      const b = Math.min(data.length, Math.max(s1, a + 1));
      let min = 0;
      let max = 0;
      // Bei sehr vielen Samples pro Pixel reicht eine Stichprobe.
      const stride = Math.max(1, Math.floor((b - a) / 400));
      for (let i = a; i < b; i += stride) {
        const v = data[i];
        if (v < min) min = v;
        if (v > max) max = v;
      }
      const y1 = mid + min * mid * 0.95;
      const y2 = mid + max * mid * 0.95;
      ctx.fillRect(x, y1, 1, Math.max(1, y2 - y1));
    }
  }

  function drawOverview() {
    if (!buffer) return;
    sizeCanvas(canvas, wrap);
    const ctx = canvas.getContext('2d');
    ctx.clearRect(0, 0, canvas.width, canvas.height);
    drawPeaks(ctx, canvas.width, canvas.height, 0, duration, colors.accent);
  }

  function niceTickStep(span) {
    const target = span / 6;
    const steps = [0.01, 0.02, 0.05, 0.1, 0.2, 0.25, 0.5, 1, 2, 5, 10, 15, 30, 60];
    return steps.find((s) => s >= target) || 60;
  }

  function drawZoom() {
    zoomDrawQueued = false;
    if (!buffer || !dialog.open) return;
    const dpr = sizeCanvas(zoomCanvas, zoomWrap);
    const ctx = zoomCanvas.getContext('2d');
    const w = zoomCanvas.width;
    const h = zoomCanvas.height;
    const from = playhead - zoomSpan / 2;
    const to = playhead + zoomSpan / 2;
    const tx = (t) => ((t - from) / zoomSpan) * w;
    ctx.clearRect(0, 0, w, h);

    // Außerhalb des Titels: dezent schraffiert lassen (leer).
    // Wellenform: innerhalb der Auswahl kräftig, außerhalb gedämpft.
    drawPeaks(ctx, w, h, from, to, colors.accent);
    ctx.fillStyle = colors.bg;
    ctx.globalAlpha = 0.62;
    const xs = tx(start);
    const xe = tx(end);
    if (xs > 0) ctx.fillRect(0, 0, Math.min(w, xs), h);
    if (xe < w) ctx.fillRect(Math.max(0, xe), 0, w - Math.max(0, xe), h);
    ctx.globalAlpha = 1;

    // Zeitraster mit Beschriftung.
    const step = niceTickStep(zoomSpan);
    ctx.font = `${11 * dpr}px system-ui, sans-serif`;
    ctx.textBaseline = 'top';
    ctx.lineWidth = 1;
    for (let t = Math.ceil(Math.max(0, from) / step) * step; t <= Math.min(duration, to) + 1e-9; t += step) {
      const x = Math.round(tx(t)) + 0.5;
      ctx.strokeStyle = colors.border;
      ctx.beginPath();
      ctx.moveTo(x, h - 8 * dpr);
      ctx.lineTo(x, h);
      ctx.stroke();
      ctx.fillStyle = colors.muted;
      const decimals = step < 0.1 ? 2 : step < 1 ? 1 : 0;
      ctx.fillText(t.toFixed(decimals).replace('.', decimalSep()), x + 3 * dpr, h - 20 * dpr);
    }

    // Start-/Endlinie mit Fähnchen.
    const marker = (x, label, alignRight) => {
      if (x < -2 || x > w + 2) return;
      ctx.fillStyle = colors.text;
      ctx.fillRect(Math.round(x) - dpr, 0, 2 * dpr, h);
      ctx.font = `600 ${12 * dpr}px system-ui, sans-serif`;
      const tw = ctx.measureText(label).width + 12 * dpr;
      const bx = alignRight ? x - tw : x;
      ctx.fillRect(bx, 0, tw, 22 * dpr);
      ctx.fillStyle = colors.bg;
      ctx.fillText(label, bx + 5 * dpr, 5 * dpr);
    };
    marker(xs, RJI18n.t('trim.startShort'), false);
    marker(xe, RJI18n.t('trim.endShort'), true);

    // Position immer in der Mitte.
    ctx.fillStyle = colors.playhead;
    ctx.fillRect(Math.round(w / 2) - dpr, 0, 2 * dpr, h);
  }

  function queueZoomDraw() {
    if (zoomDrawQueued) return;
    zoomDrawQueued = true;
    requestAnimationFrame(drawZoom);
  }

  function timeToX(t) {
    return duration > 0 ? (t / duration) * wrap.clientWidth : 0;
  }
  function xToTime(x) {
    return duration > 0 ? clamp((x / wrap.clientWidth) * duration, 0, duration) : 0;
  }

  function renderSelection() {
    const xStart = timeToX(start);
    const xEnd = timeToX(end);
    handleStart.style.left = `${xStart}px`;
    handleEnd.style.left = `${xEnd}px`;
    shadeLeft.style.left = '0px';
    shadeLeft.style.width = `${xStart}px`;
    shadeRight.style.left = `${xEnd}px`;
    shadeRight.style.width = `${Math.max(0, wrap.clientWidth - xEnd)}px`;
    if (document.activeElement !== startInput) startInput.value = formatSeconds(start);
    if (document.activeElement !== endInput) endInput.value = formatSeconds(end);
    handleStart.setAttribute('aria-valuenow', start.toFixed(2));
    handleEnd.setAttribute('aria-valuenow', end.toFixed(2));
    durationHint.textContent = RJI18n.t('trim.selectionHint', {
      selected: formatSeconds(end - start),
      total: formatSeconds(duration),
    });
    queueZoomDraw();
  }

  function renderPlayhead() {
    const x = timeToX(playhead);
    playheadEl.style.left = `${x}px`;
    const zw = duration > 0 ? (zoomSpan / duration) * wrap.clientWidth : 0;
    zoomWindowEl.style.left = `${x - zw / 2}px`;
    zoomWindowEl.style.width = `${Math.max(2, zw)}px`;
    timeNowEl.textContent = formatClock(playhead);
    queueZoomDraw();
  }

  function setRange(newStart, newEnd, movingHandle) {
    newStart = clamp(newStart, 0, duration);
    newEnd = clamp(newEnd, 0, duration);
    if (newEnd - newStart < MIN_GAP) {
      if (movingHandle === 'start') newStart = Math.max(0, newEnd - MIN_GAP);
      else newEnd = Math.min(duration, newStart + MIN_GAP);
    }
    start = clamp(newStart, 0, duration);
    end = clamp(newEnd, Math.min(duration, start + MIN_GAP), duration);
    renderSelection();
  }

  // ---- Wiedergabe ----
  function setPlayButtons() {
    const fullPlaying = playing && playMode === 'full';
    playPauseBtn.innerHTML = playing ? ICON_PAUSE : ICON_PLAY;
    const playTitle = RJI18n.t(playing ? 'trim.pause' : 'trim.play');
    playPauseBtn.title = playTitle;
    playPauseBtn.setAttribute('aria-label', playTitle);
    playPauseBtn.classList.toggle('is-playing', fullPlaying || (playing && playMode === 'selection'));
    const selPlaying = playing && playMode === 'selection';
    previewIcon.innerHTML = selPlaying ? ICON_STOP : ICON_PLAY;
    previewLabel.textContent = RJI18n.t(selPlaying ? 'trim.stopPreview' : 'trim.preview');
  }

  function startPlayback(from, until, mode) {
    const token = ++playToken;
    playhead = clamp(from, 0, duration);
    const stopAt = clamp(until, playhead, duration);
    if (stopAt - playhead < 0.02) {
      // Am Titelende auf "Play" gedrückt: von vorn beginnen.
      if (mode === 'full') return startPlayback(0, duration, mode);
      return;
    }
    playing = true;
    playMode = mode;
    setPlayButtons();
    renderPlayhead();
    const from0 = playhead;
    try {
      RJAudio.ensureContext();
    } catch (e) { /* ignore */ }
    RJAudio.play(PLAY_ID, currentBlob, {
      start: from0,
      duration: Math.max(0.01, stopAt - from0),
      onProgress: (elapsed) => {
        if (token !== playToken || userScrubbing) return;
        playhead = from0 + elapsed;
        renderPlayhead();
      },
      onEnd: () => {
        if (token !== playToken) return;
        playing = false;
        playMode = null;
        // Nach dem Vorhören zurück an den Anfang der Auswahl, damit ein
        // zweiter Druck sofort wieder dieselbe Stelle spielt.
        if (mode === 'selection') playhead = start;
        setPlayButtons();
        renderPlayhead();
      },
    }).catch((err) => {
      if (token !== playToken) return;
      console.error('Wiedergabe im Zuschnitt fehlgeschlagen', err);
      playing = false;
      playMode = null;
      setPlayButtons();
    });
  }

  function pausePlayback() {
    playToken++;
    RJAudio.stop(PLAY_ID);
    playing = false;
    playMode = null;
    setPlayButtons();
    renderPlayhead();
  }

  function togglePlay() {
    if (playing) pausePlayback();
    else startPlayback(playhead, duration, 'full');
  }

  function togglePreview() {
    if (playing && playMode === 'selection') {
      pausePlayback();
      playhead = start;
      renderPlayhead();
      return;
    }
    startPlayback(start, end, 'selection');
  }

  // Position setzen; läuft gerade etwas, geht es von dort aus weiter.
  function seekTo(t) {
    const target = clamp(t, 0, duration);
    if (playing) {
      const until = playMode === 'selection' && target < end ? end : duration;
      startPlayback(target, until, playMode === 'selection' && target < end ? 'selection' : 'full');
    } else {
      playhead = target;
      renderPlayhead();
    }
  }

  // Ein Feld, das noch den Fokus hat, würde Tastenkürzel schlucken und
  // Änderungen durch Ziehen nicht anzeigen - beim Arbeiten mit Wellenform
  // oder Lupe den Fokus deshalb aus den Eingabefeldern nehmen.
  function releaseInputFocus() {
    const a = document.activeElement;
    if (a === startInput || a === endInput) a.blur();
  }

  // ---- Übersicht: Tippen/Ziehen = Position, Griffe = Marken ----
  wrap.addEventListener('pointerdown', (e) => {
    if (e.target === handleStart || e.target === handleEnd) return;
    if (!buffer) return;
    e.preventDefault();
    releaseInputFocus();
    const wasPlaying = playing;
    const wasMode = playMode;
    if (wasPlaying) pausePlayback();
    userScrubbing = true;
    wrap.setPointerCapture(e.pointerId);
    const rect = wrap.getBoundingClientRect();
    playhead = xToTime(e.clientX - rect.left);
    renderPlayhead();
    const move = (ev) => {
      playhead = xToTime(ev.clientX - rect.left);
      renderPlayhead();
    };
    const up = () => {
      wrap.removeEventListener('pointermove', move);
      wrap.removeEventListener('pointerup', up);
      wrap.removeEventListener('pointercancel', up);
      userScrubbing = false;
      if (wasPlaying) startPlayback(playhead, wasMode === 'selection' && playhead < end ? end : duration, wasMode === 'selection' && playhead < end ? 'selection' : 'full');
    };
    wrap.addEventListener('pointermove', move);
    wrap.addEventListener('pointerup', up);
    wrap.addEventListener('pointercancel', up);
  });

  function makeDraggable(handle, which) {
    handle.addEventListener('pointerdown', (e) => {
      e.preventDefault();
      e.stopPropagation();
      releaseInputFocus();
      handle.setPointerCapture(e.pointerId);
      const rect = wrap.getBoundingClientRect();
      const move = (ev) => {
        const t = xToTime(ev.clientX - rect.left);
        if (which === 'start') setRange(t, end, 'start');
        else setRange(start, t, 'end');
        // Die Lupe folgt der Marke, solange nichts läuft.
        if (!playing) {
          playhead = which === 'start' ? start : end;
          renderPlayhead();
        }
      };
      const up = () => {
        handle.removeEventListener('pointermove', move);
        handle.removeEventListener('pointerup', up);
        handle.removeEventListener('pointercancel', up);
      };
      handle.addEventListener('pointermove', move);
      handle.addEventListener('pointerup', up);
      handle.addEventListener('pointercancel', up);
    });
    handle.addEventListener('keydown', (e) => {
      const delta = e.altKey ? 0.01 : e.shiftKey ? 1 : 0.1;
      let dir = 0;
      if (e.key === 'ArrowLeft' || e.key === 'ArrowDown') dir = -1;
      else if (e.key === 'ArrowRight' || e.key === 'ArrowUp') dir = 1;
      if (!dir) return;
      e.preventDefault();
      e.stopPropagation();
      if (which === 'start') setRange(start + dir * delta, end, 'start');
      else setRange(start, end + dir * delta, 'end');
      if (!playing) {
        playhead = which === 'start' ? start : end;
        renderPlayhead();
      }
    });
  }
  makeDraggable(handleStart, 'start');
  makeDraggable(handleEnd, 'end');

  // ---- Lupe: Ziehen = fein spulen, Linien ziehen = Marken verschieben ----
  zoomWrap.addEventListener('pointerdown', (e) => {
    if (!buffer) return;
    e.preventDefault();
    releaseInputFocus();
    const rect = zoomWrap.getBoundingClientRect();
    const secPerPx = zoomSpan / rect.width;
    const tAt = (clientX) => playhead + (clientX - rect.left - rect.width / 2) * secPerPx;
    const startX = e.clientX;
    const downT = tAt(e.clientX);
    // Marken nur über ihr Fähnchen oben greifen. Sonst würde ein Ziehen
    // genau auf der Position (die oft auf einer Marke steht, z. B. direkt
    // nach "Start hier") die Marke verschieben statt zu spulen.
    const inFlagBand = e.clientY - rect.top <= FLAG_BAND_PX;
    const grabPx = e.pointerType === 'touch' ? 26 : 16;
    const nearStart = inFlagBand && (downT - start) / secPerPx >= -6 && (downT - start) / secPerPx <= grabPx + 40;
    const nearEnd = inFlagBand && (end - downT) / secPerPx >= -6 && (end - downT) / secPerPx <= grabPx + 40;
    let mode = 'scrub';
    if (nearStart || nearEnd) {
      mode = nearStart && nearEnd
        ? (Math.abs(downT - start) <= Math.abs(downT - end) ? 'start' : 'end')
        : (nearStart ? 'start' : 'end');
    }
    const wasPlaying = playing;
    const wasMode = playMode;
    if (wasPlaying && mode === 'scrub') pausePlayback();
    userScrubbing = mode === 'scrub';
    zoomWrap.setPointerCapture(e.pointerId);
    const p0 = playhead;
    const markerOffset = mode === 'start' ? start - downT : mode === 'end' ? end - downT : 0;
    let moved = false;
    zoomWrap.classList.add('is-dragging');
    const move = (ev) => {
      if (Math.abs(ev.clientX - startX) > 3) moved = true;
      if (mode === 'scrub') {
        // "Band ziehen": nach rechts ziehen = zurück, wie bei einer Tonspur.
        playhead = clamp(p0 - (ev.clientX - startX) * secPerPx, 0, duration);
        renderPlayhead();
      } else {
        // Marke unter dem Finger mitziehen (Lupe steht dabei still).
        const t = p0 + (ev.clientX - rect.left - rect.width / 2) * secPerPx + markerOffset;
        if (mode === 'start') setRange(t, end, 'start');
        else setRange(start, t, 'end');
      }
    };
    const up = (ev) => {
      zoomWrap.removeEventListener('pointermove', move);
      zoomWrap.removeEventListener('pointerup', up);
      zoomWrap.removeEventListener('pointercancel', up);
      zoomWrap.classList.remove('is-dragging');
      userScrubbing = false;
      if (mode === 'scrub') {
        // Nur angetippt: an die angetippte Stelle springen.
        if (!moved && ev && ev.type === 'pointerup') playhead = clamp(tAt(ev.clientX), 0, duration);
        renderPlayhead();
        if (wasPlaying) startPlayback(playhead, wasMode === 'selection' && playhead < end ? end : duration, wasMode === 'selection' && playhead < end ? 'selection' : 'full');
      }
    };
    zoomWrap.addEventListener('pointermove', move);
    zoomWrap.addEventListener('pointerup', up);
    zoomWrap.addEventListener('pointercancel', up);
  });

  // Mausrad / Touchpad in der Lupe: fein spulen.
  zoomWrap.addEventListener('wheel', (e) => {
    if (!buffer) return;
    e.preventDefault();
    const delta = (Math.abs(e.deltaX) > Math.abs(e.deltaY) ? e.deltaX : e.deltaY);
    seekTo(playhead + (delta / zoomWrap.clientWidth) * zoomSpan);
  }, { passive: false });

  function setZoom(span) {
    zoomSpan = span;
    zoomButtons.forEach((b) => {
      const active = Number(b.dataset.zoom) === span;
      b.classList.toggle('is-active', active);
      b.setAttribute('aria-pressed', String(active));
    });
    try { localStorage.setItem(ZOOM_STORAGE_KEY, String(span)); } catch (e) { /* ignore */ }
    renderPlayhead();
  }
  zoomButtons.forEach((b) => b.addEventListener('click', () => setZoom(Number(b.dataset.zoom))));

  // ---- Bedienung ----
  playPauseBtn.addEventListener('click', togglePlay);
  previewBtn.addEventListener('click', togglePreview);
  stepButtons.forEach((b) => b.addEventListener('click', () => seekTo(playhead + Number(b.dataset.step))));

  function setStartHere() {
    releaseInputFocus();
    if (playhead >= end - MIN_GAP) setRange(playhead, duration, 'start');
    else setRange(playhead, end, 'start');
  }
  function setEndHere() {
    releaseInputFocus();
    if (playhead <= start + MIN_GAP) setRange(0, playhead, 'end');
    else setRange(start, playhead, 'end');
  }
  setStartBtn.addEventListener('click', setStartHere);
  setEndBtn.addEventListener('click', setEndHere);
  gotoStartBtn.addEventListener('click', () => seekTo(start));
  gotoEndBtn.addEventListener('click', () => seekTo(end));
  resetBtn.addEventListener('click', () => setRange(0, duration));

  function applyInput(input, which) {
    const v = parseSeconds(input.value);
    if (Number.isFinite(v)) {
      if (which === 'start') setRange(v, end, 'start');
      else setRange(start, v, 'end');
      input.classList.remove('is-invalid');
    } else {
      input.classList.add('is-invalid');
    }
    input.value = formatSeconds(which === 'start' ? start : end);
    setTimeout(() => input.classList.remove('is-invalid'), 1200);
  }
  [[startInput, 'start'], [endInput, 'end']].forEach(([input, which]) => {
    input.addEventListener('change', () => applyInput(input, which));
    input.addEventListener('blur', () => applyInput(input, which));
    input.addEventListener('keydown', (e) => {
      if (e.key === 'Enter') {
        e.preventDefault();
        applyInput(input, which);
        // Fokus raus, damit Tastenkürzel (Leertaste, S, E, Pfeile) wieder
        // greifen und das Feld Änderungen per Ziehen sofort anzeigt.
        input.blur();
        // Die Lupe zeigt die eingetippte Stelle.
        if (!playing) {
          playhead = which === 'start' ? start : end;
          renderPlayhead();
        }
      }
    });
  });

  // Tastatur (nicht während der Eingabe in ein Feld). Am Dokument statt am
  // Dialog, weil nach einem Tipp in Wellenform/Lupe der Fokus auf <body>
  // liegt und Tasten sonst nicht ankämen.
  document.addEventListener('keydown', (e) => {
    if (!buffer || !dialog.open) return;
    if (e.target && e.target !== document.body && !dialog.contains(e.target)) return;
    const tag = e.target && e.target.tagName;
    if (tag === 'INPUT' || tag === 'TEXTAREA') return;
    if (e.ctrlKey || e.metaKey) return;
    if (e.key === ' ' || e.code === 'Space') {
      if (tag === 'BUTTON' && e.target !== playPauseBtn) return;
      e.preventDefault();
      togglePlay();
    } else if (e.key === 'ArrowLeft' || e.key === 'ArrowRight') {
      const delta = e.altKey ? 0.01 : e.shiftKey ? 1 : 0.1;
      e.preventDefault();
      seekTo(playhead + (e.key === 'ArrowLeft' ? -delta : delta));
    } else if (e.key === 's' || e.key === 'S') {
      e.preventDefault();
      setStartHere();
    } else if (e.key === 'e' || e.key === 'E') {
      e.preventDefault();
      setEndHere();
    } else if (e.key === 'Home') {
      e.preventDefault();
      seekTo(start);
    } else if (e.key === 'End') {
      e.preventDefault();
      seekTo(end);
    }
  });

  function stopAllTrimAudio() {
    if (playing) pausePlayback();
  }

  form.addEventListener('submit', () => {
    // Noch nicht bestätigte Eingaben (ohne Enter/Fokuswechsel) übernehmen.
    applyInput(startInput, 'start');
    applyInput(endInput, 'end');
    stopAllTrimAudio();
    const isFullRange = start <= 0.01 && end >= duration - 0.01;
    if (onSaveCb) {
      onSaveCb(isFullRange ? null : Number(start.toFixed(2)), isFullRange ? null : Number(end.toFixed(2)));
    }
  });

  dialog.addEventListener('close', () => {
    stopAllTrimAudio();
    buffer = null;
  });
  dialog.querySelectorAll('[data-close-dialog]').forEach((btn) => btn.addEventListener('click', stopAllTrimAudio));

  window.addEventListener('resize', () => {
    if (!dialog.open || !buffer) return;
    drawOverview();
    renderSelection();
    renderPlayhead();
  });

  function localizeStaticBits() {
    stepButtons.forEach((b) => {
      const step = Number(b.dataset.step);
      const label = formatStepLabel(step);
      const span = b.querySelector('span');
      // Zahl und Einheit getrennt, damit das Handy-Layout die Einheit
      // ausblenden kann ("−0,1" statt "0,1 s" plus Pfeil).
      if (span) {
        span.innerHTML = '';
        const num = document.createElement('span');
        num.className = 'trim-step-num';
        num.textContent = String(Math.abs(step)).replace('.', decimalSep());
        const unit = document.createElement('span');
        unit.className = 'trim-step-unit';
        unit.textContent = '\u00a0s';
        span.append(num, unit);
      }
      const title = RJI18n.t(step < 0 ? 'trim.stepBack' : 'trim.stepForward', { step: label });
      b.title = title;
      b.setAttribute('aria-label', title);
    });
    zoomButtons.forEach((b) => { b.textContent = formatStepLabel(Number(b.dataset.zoom)); });
  }

  // jingle: { id, name, trimStart, trimEnd }; blob: die Audiodatei.
  async function open(jingle, blob, { onSave }) {
    onSaveCb = onSave;
    currentBlob = blob;
    buffer = null;
    playing = false;
    playMode = null;
    playToken++;
    RJAudio.invalidate(PLAY_ID);
    nameEl.textContent = jingle.name;
    loadingEl.classList.remove('hidden');
    dialog.classList.add('is-loading');
    readColors();
    localizeStaticBits();
    let savedZoom = 5;
    try { savedZoom = Number(localStorage.getItem(ZOOM_STORAGE_KEY)) || 5; } catch (e) { /* ignore */ }
    if (!zoomButtons.some((b) => Number(b.dataset.zoom) === savedZoom)) savedZoom = 5;
    zoomSpan = savedZoom;
    setPlayButtons();
    dialog.showModal();

    try {
      const decoded = await RJAudio.decodeBuffer(jingle.id, blob);
      buffer = decoded;
      duration = decoded.duration;
      start = jingle.trimStart != null ? clamp(jingle.trimStart, 0, duration) : 0;
      end = jingle.trimEnd != null ? clamp(jingle.trimEnd, 0, duration) : duration;
      if (end - start < MIN_GAP) end = duration;
      playhead = start;
      timeTotalEl.textContent = formatClock(duration);
      loadingEl.classList.add('hidden');
      dialog.classList.remove('is-loading');
      drawOverview();
      setZoom(zoomSpan);
      renderSelection();
      renderPlayhead();
    } catch (err) {
      console.error('Wellenform konnte nicht geladen werden', err);
      closeDialogSafely();
    } finally {
      loadingEl.classList.add('hidden');
      dialog.classList.remove('is-loading');
    }
  }

  function closeDialogSafely() {
    if (dialog.open) dialog.close();
  }

  return { open };
})();
