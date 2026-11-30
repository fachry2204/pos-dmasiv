<script setup>
import { ref } from 'vue';
import { login } from '../lib/auth';
import { errorMessage } from '../lib/api';

const planeSrc = '/brand/plane.webp';
const props = defineProps({ notice: { type: String, default: '' } });
const username = ref('');
const password = ref('');
const loading = ref(false);
const error = ref(props.notice);

async function submit() {
  loading.value = true; error.value = '';
  try { await login({ username: username.value.trim(), password: password.value }); window.location.href = '/dashboard'; }
  catch (err) { error.value = errorMessage(err, 'Username atau password tidak sesuai.'); }
  finally { loading.value = false; }
}
</script>

<template>
  <main class="login-screen">
    <div class="login-decoration decoration-one"></div><div class="login-decoration decoration-two"></div>
    <section class="login-panel"><div class="login-brand"><div class="brand-mark large"><img :src="planeSrc" alt="" class="brand-plane"></div><div><strong>POS-DMASIV</strong><small>UMKM MANAGEMENT SYSTEM</small></div></div><div class="login-heading"><span class="eyebrow">SELAMAT DATANG KEMBALI</span><h1>Kelola bisnis,<br><em>lebih mudah.</em></h1><p>Masuk untuk mengelola penjualan, stok, event, dan pelanggan dalam satu tempat.</p></div>
      <form class="login-form" @submit.prevent="submit"><label>Username<input v-model="username" type="text" placeholder="Masukkan username" required autocomplete="username" autocapitalize="none"></label><label>Password<input v-model="password" type="password" placeholder="Masukkan password" required autocomplete="current-password"></label><p v-if="error" class="form-error">{{ error }}</p><button class="btn btn-primary btn-full" :disabled="loading">{{ loading ? 'Memproses…' : 'Masuk ke Dashboard' }} <span>→</span></button></form>
      <div class="login-foot"><span>◈</span> Sistem operasional terintegrasi untuk UMKM</div>
    </section><aside class="login-visual"><div class="visual-grid"></div><div class="login-plane-deco" aria-hidden="true"><img :src="planeSrc" alt="" class="login-plane-img"><svg class="deco-swirl" viewBox="0 0 900 700" preserveAspectRatio="none" aria-hidden="true"><path d="M40 600 C 160 540, 220 640, 300 590 S 420 470, 480 520 S 560 640, 640 560 S 780 380, 720 280 S 560 220, 600 330 S 720 430, 860 320" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round"/><path d="M120 120 C 220 60, 300 160, 260 220 S 140 240, 170 160 S 300 20, 420 80" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" opacity=".7"/></svg></div><div class="visual-content"><div class="visual-tag">ONE PLATFORM. TOTAL CONTROL.</div><h2>Semua aktivitas<br>bisnis dalam<br><span>satu kendali.</span></h2><p>Pantau toko, kelola event, dan bangun loyalitas pelanggan dengan lebih terukur.</p><div class="visual-stat-row"><div><strong>01</strong><small>Inventory</small></div><div><strong>02</strong><small>Point of Sale</small></div><div><strong>03</strong><small>Event Sales</small></div></div></div><div class="visual-orbit orbit-a"></div><div class="visual-orbit orbit-b"></div><div class="visual-footer">BUILT FOR GROWING BUSINESSES</div></aside>
  </main>
</template>

<style scoped>
.brand-plane { width: 30px; height: 30px; object-fit: contain; filter: brightness(0) invert(1); }
.login-plane-deco { position: absolute; right: -80px; bottom: -60px; width: 640px; height: 520px; pointer-events: none; color: #ffb3c0; }
.login-plane-img { position: absolute; right: 60px; top: 40px; width: 380px; opacity: .14; transform: rotate(-14deg); filter: brightness(1.6) saturate(.8); }
.login-plane-deco .deco-swirl { position: absolute; left: 0; top: 0; width: 100%; height: 100%; opacity: .35; }
</style>
