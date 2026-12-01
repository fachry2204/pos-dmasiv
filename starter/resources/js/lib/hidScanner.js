// USB / Bluetooth barcode scanners act like a keyboard that types very fast and
// ends with Enter. This listens for that pattern anywhere on the page, so a scan
// works even when no search box has focus. Inputs marked data-scan-input handle
// scans themselves and are skipped here.
export function listenForHidScanner(onScan, { minLength = 4, maxGap = 45 } = {}) {
  let buffer = '';
  let last = 0;
  function onKey(event) {
    if (event.target?.closest?.('[data-scan-input]')) return;
    const now = performance.now();
    if (now - last > maxGap) buffer = '';
    last = now;
    if (event.key === 'Enter') {
      if (buffer.length >= minLength) {
        const code = buffer;
        buffer = '';
        event.preventDefault();
        const t = event.target;
        if (t && 'value' in t && typeof t.value === 'string' && t.value.endsWith(code)) {
          t.value = t.value.slice(0, -code.length);
          t.dispatchEvent(new Event('input', { bubbles: true }));
        }
        onScan(code);
      }
      buffer = '';
      return;
    }
    if (event.key.length === 1 && !event.ctrlKey && !event.metaKey && !event.altKey) buffer += event.key;
  }
  window.addEventListener('keydown', onKey, true);
  return () => window.removeEventListener('keydown', onKey, true);
}

let audio;
export function scanFeedback(ok = true) {
  try {
    audio ??= new (window.AudioContext || window.webkitAudioContext)();
    const osc = audio.createOscillator();
    const gain = audio.createGain();
    osc.frequency.value = ok ? 1320 : 330;
    gain.gain.setValueAtTime(0.08, audio.currentTime);
    gain.gain.exponentialRampToValueAtTime(0.0001, audio.currentTime + (ok ? 0.12 : 0.3));
    osc.connect(gain).connect(audio.destination);
    osc.start();
    osc.stop(audio.currentTime + (ok ? 0.12 : 0.3));
  } catch { /* audio not available */ }
  try { navigator.vibrate?.(ok ? 60 : [80, 60, 80]); } catch { /* no vibration */ }
}
