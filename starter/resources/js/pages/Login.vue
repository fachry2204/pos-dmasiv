<script setup>
import { ref } from 'vue';
import { login } from '../lib/auth';
import { errorMessage } from '../lib/api';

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
    <section class="login-panel"><div class="login-brand"><div class="brand-mark large">P</div><div><strong>POS-DMASIV</strong><small>UMKM MANAGEMENT SYSTEM</small></div></div><div class="login-heading"><span class="eyebrow">SELAMAT DATANG KEMBALI</span><h1>Kelola bisnis,<br><em>lebih mudah.</em></h1><p>Masuk untuk mengelola penjualan, stok, event, dan pelanggan dalam satu tempat.</p></div>
      <form class="login-form" @submit.prevent="submit"><label>Username<input v-model="username" type="text" placeholder="Masukkan username" required autocomplete="username" autocapitalize="none"></label><label>Password<input v-model="password" type="password" placeholder="Masukkan password" required autocomplete="current-password"></label><p v-if="error" class="form-error">{{ error }}</p><button class="btn btn-primary btn-full" :disabled="loading">{{ loading ? 'Memproses…' : 'Masuk ke Dashboard' }} <span>→</span></button></form>
      <div class="login-foot"><span>◈</span> Sistem operasional terintegrasi untuk UMKM</div>
    </section><aside class="login-visual"><div class="visual-grid"></div><div class="visual-content"><div class="visual-tag">ONE PLATFORM. TOTAL CONTROL.</div><h2>Semua aktivitas<br>bisnis dalam<br><span>satu kendali.</span></h2><p>Pantau toko, kelola event, dan bangun loyalitas pelanggan dengan lebih terukur.</p><div class="visual-stat-row"><div><strong>01</strong><small>Inventory</small></div><div><strong>02</strong><small>Point of Sale</small></div><div><strong>03</strong><small>Event Sales</small></div></div></div><div class="visual-orbit orbit-a"></div><div class="visual-orbit orbit-b"></div><div class="visual-footer">BUILT FOR GROWING BUSINESSES</div></aside>
  </main>
</template>
