<script setup>
import { RouterLink } from 'vue-router';
import { roles } from '../lib/auth';
</script>

<template>
  <section class="forbidden">
    <div class="forbidden-icon">⌧</div>
    <span class="eyebrow">AKSES DIBATASI</span>
    <h1>Anda tidak punya akses ke halaman ini</h1>
    <p>Akun Anda ({{ roles[0] || 'Pengguna' }}) belum diberi izin untuk membuka halaman ini. Jika Anda membutuhkannya, minta Owner mengubah role akun Anda.</p>
    <RouterLink to="/dashboard" class="btn btn-primary">← Kembali ke Dashboard</RouterLink>
  </section>
</template>

<style scoped>
.forbidden { max-width: 520px; margin: 8vh auto 0; text-align: center; background: #fff; border: 1px solid #efe6e7; border-radius: 22px; padding: 44px 36px; box-shadow: 0 18px 44px #2a060c12; }
.forbidden-icon { width: 64px; height: 64px; margin: 0 auto 16px; border-radius: 20px; background: #fbeef1; color: #9b1230; display: grid; place-items: center; font-size: 32px; }
.forbidden h1 { font-size: 26px; margin: 8px 0 10px; color: #24181a; letter-spacing: -.5px; }
.forbidden p { color: #8a7d80; line-height: 1.6; margin: 0 0 24px; font-size: 14.5px; }
</style>
