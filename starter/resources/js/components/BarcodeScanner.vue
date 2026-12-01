<script setup>
import { onBeforeUnmount, onMounted, ref } from 'vue';
import { scanFeedback } from '../lib/hidScanner';

const props = defineProps({
  title: { type: String, default: 'Scan barcode / QR' },
  result: { type: Object, default: null }, // { ok, title, text } shown after each scan
});
const emit = defineEmits(['detected', 'close']);
const video = ref(null);
const error = ref('');
const starting = ref(true);
const continuous = ref(true);
const torchOn = ref(false);
const torchSupported = ref(false);
let stream = null; let track = null; let timer = null; let controls = null; let lastCode = ''; let lastAt = 0; let stopped = false;

function handle(code) {
  const now = Date.now();
  if (!code || (code === lastCode && now - lastAt < 1800)) return;
  lastCode = code; lastAt = now;
  scanFeedback(true);
  emit('detected', String(code).trim());
  if (!continuous.value) close();
}

async function start() {
  if (!window.isSecureContext) { error.value = 'Kamera hanya bisa dipakai jika situs dibuka lewat HTTPS.'; starting.value = false; return; }
  if (!navigator.mediaDevices?.getUserMedia) { error.value = 'Perangkat atau browser ini tidak mendukung kamera.'; starting.value = false; return; }
  try {
    stream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: { ideal: 'environment' }, width: { ideal: 1280 }, height: { ideal: 720 } }, audio: false });
    if (stopped) { stream.getTracks().forEach((t) => t.stop()); return; }
    video.value.srcObject = stream;
    await video.value.play();
    track = stream.getVideoTracks()[0];
    torchSupported.value = !!track?.getCapabilities?.()?.torch;
    if ('BarcodeDetector' in window) {
      const wanted = ['ean_13', 'ean_8', 'upc_a', 'upc_e', 'code_128', 'code_39', 'qr_code', 'itf', 'codabar'];
      const supported = await window.BarcodeDetector.getSupportedFormats();
      const detector = new window.BarcodeDetector({ formats: wanted.filter((f) => supported.includes(f)) });
      const loop = async () => {
        if (stopped) return;
        try { const codes = await detector.detect(video.value); if (codes[0]?.rawValue) handle(codes[0].rawValue); } catch { /* frame not ready */ }
        timer = setTimeout(loop, 200);
      };
      loop();
    } else {
      const { BrowserMultiFormatReader } = await import('@zxing/browser');
      const reader = new BrowserMultiFormatReader();
      controls = await reader.decodeFromVideoElement(video.value, (res) => { if (res) handle(res.getText()); });
    }
  } catch (e) {
    error.value = e?.name === 'NotAllowedError'
      ? 'Izin kamera ditolak. Izinkan kamera di pengaturan browser, lalu coba lagi.'
      : e?.name === 'NotFoundError' ? 'Kamera tidak ditemukan di perangkat ini.' : 'Kamera tidak bisa dibuka. Tutup aplikasi lain yang sedang memakai kamera.';
  } finally { starting.value = false; }
}

function stop() {
  stopped = true;
  clearTimeout(timer);
  try { controls?.stop(); } catch { /* already stopped */ }
  stream?.getTracks().forEach((t) => t.stop());
}
function close() { stop(); emit('close'); }
async function toggleTorch() {
  try { await track.applyConstraints({ advanced: [{ torch: !torchOn.value }] }); torchOn.value = !torchOn.value; } catch { torchSupported.value = false; }
}
function onKey(e) { if (e.key === 'Escape') close(); }
onMounted(() => { start(); window.addEventListener('keydown', onKey); });
onBeforeUnmount(() => { stop(); window.removeEventListener('keydown', onKey); });
</script>

<template>
  <div class="scan-overlay" role="dialog" aria-modal="true" :aria-label="title">
    <div class="scan-sheet">
      <video ref="video" class="scan-video" playsinline muted></video>
      <div class="scan-frame"><span class="laser"></span></div>
      <div class="scan-top"><button type="button" @click="close">✕ Tutup</button><b>{{ title }}</b><button v-if="torchSupported" type="button" @click="toggleTorch">{{ torchOn ? '⚡ Senter on' : '⚡ Senter' }}</button><span v-else></span></div>
      <div class="scan-bottom">
        <p v-if="error" class="scan-error">{{ error }}</p>
        <template v-else>
          <small v-if="result" :class="result.ok ? 'ok' : 'bad'">{{ result.ok ? 'TERBACA · BEEP ✓' : 'TIDAK DITEMUKAN' }}</small>
          <small v-else>{{ starting ? 'MEMBUKA KAMERA…' : 'ARAHKAN KE BARCODE ATAU QR' }}</small>
          <b>{{ result?.title || 'Letakkan kode di dalam bingkai' }}</b>
          <p>{{ result?.text || 'Bisa membaca EAN-13, Code 128, QR, dan barcode umum lainnya.' }}</p>
        </template>
        <div class="scan-modes"><button type="button" :class="{ on: continuous }" @click="continuous = true">Scan terus</button><button type="button" :class="{ on: !continuous }" @click="continuous = false">Sekali scan</button></div>
      </div>
    </div>
  </div>
</template>

<style scoped>
.scan-overlay { position: fixed; inset: 0; background: #0b0506e6; z-index: 900; display: grid; place-items: center; padding: 16px; }
.scan-sheet { position: relative; width: min(440px, 100%); height: min(760px, 100%); border-radius: 28px; overflow: hidden; background: #1d1715; box-shadow: 0 30px 70px #0008; }
.scan-video { position: absolute; inset: 0; width: 100%; height: 100%; object-fit: cover; }
.scan-frame { position: absolute; left: 50%; top: 40%; width: 76%; height: 170px; transform: translate(-50%, -50%); border-radius: 18px; box-shadow: 0 0 0 999px #00000080; border: 3px solid #ff8aa0; }
.laser { position: absolute; left: 8%; right: 8%; top: 50%; height: 2px; background: #ff5a78; box-shadow: 0 0 12px #ff5a78; animation: sweep 1.6s ease-in-out infinite alternate; }
@keyframes sweep { from { transform: translateY(-60px); } to { transform: translateY(60px); } }
.scan-top { position: absolute; top: 14px; left: 14px; right: 14px; display: flex; justify-content: space-between; align-items: center; color: #fff; font-size: 14px; }
.scan-top button { border: 0; background: #ffffff26; color: #fff; font-weight: 800; padding: 9px 13px; border-radius: 12px; cursor: pointer; }
.scan-bottom { position: absolute; left: 0; right: 0; bottom: 0; background: #fff; border-radius: 24px 24px 0 0; padding: 18px 18px 20px; }
.scan-bottom small { font-size: 11px; letter-spacing: 1.2px; font-weight: 800; color: #8a7d80; } .scan-bottom small.ok { color: #9b1230; } .scan-bottom small.bad { color: #b9770e; }
.scan-bottom b { display: block; font-size: 17px; color: #24181a; margin: 6px 0 2px; }
.scan-bottom p { margin: 0; font-size: 13px; color: #8a7d80; }
.scan-error { color: #b54254 !important; font-weight: 700; }
.scan-modes { display: flex; gap: 8px; margin-top: 14px; }
.scan-modes button { flex: 1; padding: 11px; border-radius: 12px; border: 1px solid #efe6e7; background: #fff; font-weight: 800; color: #4a3d40; cursor: pointer; }
.scan-modes button.on { background: #9b1230; border-color: #9b1230; color: #fff; }
</style>
