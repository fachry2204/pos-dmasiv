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
    <section class="login-panel">
      <div class="login-brand">
        <div class="brand-mark"><img :src="planeSrc" alt="" class="brand-plane"></div>
        <div><strong>D'MASIV</strong><small>STOK OPNAME MERCHANDISE</small></div>
      </div>
      <div class="login-body">
      <div class="login-heading">
        <span class="eyebrow">SELAMAT DATANG KEMBALI</span>
        <h1>System <em>Stok Opname</em></h1>
        <p>Masuk dan kelola penjualan, stok, event, dan pelanggan D'MASIV dalam satu tempat.</p>
      </div>
      <form class="login-form" @submit.prevent="submit">
        <label>Username<input v-model="username" type="text" placeholder="Masukkan username" required autocomplete="username" autocapitalize="none"></label>
        <label>Password<input v-model="password" type="password" placeholder="Masukkan password" required autocomplete="current-password"></label>
        <p v-if="error" class="form-error">{{ error }}</p>
        <button class="login-btn" :disabled="loading">{{ loading ? 'Memproses…' : 'Masuk ke Dashboard' }} <span>→</span></button>
      </form>
      </div>
      <div class="login-foot"><span>◈</span> Sistem Informasi Stok Opname Merchandise D'MASIV</div>
    </section>

    <aside class="login-visual">
      <div class="login-card">
        <div class="visual-grid"></div>
        <svg class="deco-swirl" viewBox="0 0 800 800" preserveAspectRatio="none" aria-hidden="true"><path d="M60 640 C 180 580, 240 700, 320 650 S 440 520, 500 570 S 580 690, 660 610 S 800 430, 730 320 S 570 260, 600 370 S 720 470, 860 360" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round"/><path d="M140 170 C 240 110, 320 210, 280 270 S 160 290, 190 210 S 320 70, 440 130" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" opacity=".6"/></svg>
        <img :src="planeSrc" alt="" class="login-plane-img">
        <div class="visual-content">
          <span class="visual-tag">D'MASIV · TOTAL CONTROL</span>
          <h2>System Informasi <span>Stok Opname Merchandise</span></h2>
          <p>Dari toko sampai event, pantau setiap transaksi dan bangun loyalitas pelanggan D'MASIV.</p>
          <div class="visual-stats"><div><strong>01</strong><small>Inventory</small></div><div><strong>02</strong><small>Point of Sale</small></div><div><strong>03</strong><small>Event Sales</small></div></div>
        </div>
      </div>
    </aside>
  </main>
</template>

<style scoped>
.login-screen { display: grid; grid-template-columns: 44% 56%; min-height: 100vh; background: #fff; }
/* Brand on top, form centred, footer at the bottom — all in normal flow so nothing can overlap. */
.login-panel { min-height: 100vh; padding: clamp(28px, 5vh, 56px) clamp(24px, 7vw, 120px); display: flex; flex-direction: column; gap: 32px; }
.login-brand { position: static; display: flex; align-items: center; gap: 14px; flex: none; }
.login-brand > div:last-child { min-width: 0; }
.login-body { flex: 1; display: flex; flex-direction: column; justify-content: center; }
.brand-mark { width: 58px; height: 58px; border-radius: 17px; background: linear-gradient(135deg, #b3122e, #4a0712); display: grid; place-items: center; box-shadow: 0 10px 26px #4a071255; }
.brand-plane { width: 36px; height: 36px; object-fit: contain; filter: brightness(0) invert(1); }
.login-brand strong { display: block; font-size: 30px; font-weight: 800; color: #2b1217; line-height: 1.1; }
.login-brand small { display: block; font-size: 11px; letter-spacing: 2.4px; color: #8a5a62; margin-top: 4px; line-height: 1.4; }
.login-heading { margin: 0; }
.eyebrow { display: block; font-size: 14px; letter-spacing: 2.4px; color: #b3122e; font-weight: 800; margin-bottom: 18px; }
.login-heading h1 { font-size: clamp(28px, 3vw, 40px); white-space: nowrap; line-height: 1.06; letter-spacing: -2px; color: #2b1217; margin: 0 0 20px; font-weight: 800; }
.login-heading h1 em { color: #b3122e; font-style: normal; }
.login-heading p { font-size: clamp(16px, 1.3vw, 20px); color: #8a5a62; line-height: 1.6; max-width: 560px; margin: 0; }
.login-form { margin-top: clamp(24px, 4vh, 44px); display: grid; gap: 22px; max-width: 560px; }
.login-form label { display: grid; gap: 10px; font-size: 17px; font-weight: 800; color: #4d2a30; }
.login-form input { height: 60px; border: 1.5px solid #e2c2c8; border-radius: 16px; padding: 0 20px; font-size: 18px; font-weight: 600; color: #2b1217; background: #fff; box-shadow: 0 6px 18px #6b0c1b0d; }
.login-form input:focus { outline: none; border-color: #8a1126; box-shadow: 0 0 0 4px #8a112620; }
.form-error { margin: 0; font-size: 16px; font-weight: 700; color: #b3122e; }
.login-btn { height: 66px; border: 0; border-radius: 18px; background: linear-gradient(135deg, #8a1126, #4a0712); color: #fff; font-size: 20px; font-weight: 800; cursor: pointer; box-shadow: 0 18px 36px #4a071266; margin-top: 6px; }
.login-btn:disabled { opacity: .6; cursor: wait; }
.login-foot { position: static; margin: 0; flex: none; font-size: 14px; color: #b07c85; }
.login-visual { padding: 28px 28px 28px 0; background: none; }
.login-card { position: relative; height: 100%; min-height: calc(100vh - 56px); border-radius: 44px; overflow: hidden; color: #fff; padding: clamp(40px, 4.5vw, 60px); background: radial-gradient(ellipse 70% 60% at 78% 18%, #a0203d 0%, rgba(160,32,61,0) 70%), radial-gradient(ellipse 60% 70% at 20% 95%, #5c0d1c 0%, rgba(92,13,28,0) 70%), linear-gradient(160deg, #8a1126 0%, #5a0a18 45%, #2a060c 100%); }
.visual-grid { position: absolute; inset: 0; background-image: linear-gradient(#ffffff0c 1px, transparent 1px), linear-gradient(90deg, #ffffff0c 1px, transparent 1px); background-size: 56px 56px; }
.deco-swirl { position: absolute; inset: 0; width: 100%; height: 100%; color: #ffb3c0; opacity: .5; }
.login-plane-img { position: absolute; right: -40px; top: 200px; width: 620px; opacity: .16; transform: rotate(-14deg); filter: brightness(1.6) saturate(.8); }
.visual-content { position: relative; max-width: 700px; }
.visual-tag { display: inline-block; border: 1px solid #ffffff33; border-radius: 40px; padding: 12px 20px; font-size: 13px; letter-spacing: 2.4px; color: #f6c9d1; background: #ffffff0d; }
.visual-content h2 { font-size: clamp(38px, 4vw, 60px); line-height: 1.08; letter-spacing: -1.4px; margin: 38px 0 22px; font-weight: 800; }
.visual-content h2 span { color: #f7a3b2; }
.visual-content p { font-size: 21px; color: #f0cdd3; line-height: 1.65; max-width: 620px; margin: 0; }
.visual-stats { display: flex; gap: 44px; margin-top: 56px; }
.visual-stats div { display: grid; gap: 6px; }
.visual-stats strong { font-size: 34px; color: #fbd2d9; }
.visual-stats small { font-size: 14px; color: #e8b3bc; }
@media (max-width: 900px) {
  .login-screen { grid-template-columns: 1fr; }
  .login-visual { display: none; }
  .login-panel { padding: 48px 28px; }
  .login-panel { min-height: 100vh; }
  .login-heading h1 { font-size: clamp(24px, 7vw, 36px); }
}

/* Centred login column; right-hand heading on one line. */
.login-panel { align-items: center; text-align: center; }
.login-brand { justify-content: center; }
.login-brand > div:last-child { text-align: left; }
.login-body { width: 100%; align-items: center; }
.login-heading { width: 100%; }
.login-heading p { margin: 0 auto; }
.login-form { width: min(100%, 420px); margin-left: auto; margin-right: auto; }
.login-form label { text-align: left; }
.login-form input { width: 100%; }
.login-foot { text-align: center; }
.visual-content h2 { font-size: clamp(20px, 2.05vw, 28px); white-space: nowrap; letter-spacing: -.3px; }
</style>
