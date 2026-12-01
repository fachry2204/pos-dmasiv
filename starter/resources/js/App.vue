<script setup>
import { computed, onMounted, onUnmounted, ref, watch } from 'vue';
import { RouterView, useRoute, useRouter } from 'vue-router';
import Login from './pages/Login.vue';
import { clearSession, currentUser, hydrateSession, isAuthenticated, logout, permissions, roles } from './lib/auth';
import { can } from './lib/access';
import Forbidden from './pages/Forbidden.vue';
import api, { errorMessage } from './lib/api';

const planeSrc = '/brand/plane.webp';
const forbidden = computed(() => !!route.meta.permissions && !can(route.meta.permissions));
const route = useRoute();
const router = useRouter();
const ready = ref(false);
const mobileNav = ref(false);
const sessionError = ref('');
const notif = ref({ total: 0, sections: {} }); const notifOpen = ref(false);
async function loadNotifications() { if (!isAuthenticated.value) return; try { notif.value = (await api.get('/notifications')).data; } catch { /* keep last known */ } }
watch(() => route.path, () => { notifOpen.value = false; loadNotifications(); });
let notifTimer = null;

onMounted(async () => {
  if (isAuthenticated.value) {
    try { await hydrateSession(); }
    catch { sessionError.value = 'Sesi berakhir. Silakan masuk kembali.'; clearSession(); }
  }
  ready.value = true;
  loadNotifications();
  notifTimer = setInterval(loadNotifications, 300000);
  window.addEventListener('pos:unauthorized', handleUnauthorized);
});

function handleUnauthorized() { clearSession(); }
onUnmounted(() => { window.removeEventListener('pos:unauthorized', handleUnauthorized); clearInterval(notifTimer); });

const pwModal = ref(false); const pwSaving = ref(false); const pwError = ref(''); const pwDone = ref('');
const pwForm = ref({ current_password: '', password: '', password_confirmation: '' });
function openPassword() { userOpen.value = false; pwForm.value = { current_password: '', password: '', password_confirmation: '' }; pwError.value = ''; pwDone.value = ''; pwModal.value = true; }
async function savePassword() {
  pwSaving.value = true; pwError.value = ''; pwDone.value = '';
  try { const { data } = await api.post('/me/password', pwForm.value); pwDone.value = data.message; pwForm.value = { current_password: '', password: '', password_confirmation: '' }; }
  catch (e) { pwError.value = errorMessage(e); } finally { pwSaving.value = false; }
}
const userOpen = ref(false); const signingOut = ref(false);
watch(() => route.path, () => { userOpen.value = false; });
async function signOut() {
  signingOut.value = true;
  try { await logout(); } catch { clearSession(); } finally { signingOut.value = false; userOpen.value = false; }
  router.push('/dashboard');
}

function navigationGroups() {
  const groups = [
    { label: 'Ringkasan', items: [{ title: 'Dashboard', path: '/dashboard', icon: '▦' }, { title: 'Statistik', path: '/statistics', icon: '◈' }] },
    { label: 'Point of Sale', items: [
      { title: 'Kasir Toko', path: '/pos/store', icon: '▣' },
      { title: 'Kasir Event', path: '/pos/event', icon: '⌂' },
      { title: 'Transaksi', path: '/transactions', icon: '↔' },
    ] },
    { label: 'Inventory', items: [
      { title: 'Produk', path: '/products', icon: '▤' },
      { title: 'Stok Gudang', path: '/inventory', icon: '▥' },
      { title: 'Barang Masuk', path: '/purchases', icon: '⇩' },
      { title: 'Supplier', path: '/suppliers', icon: '◫' },
      { title: 'Cetak Label', path: '/labels', icon: '▮' },
      { title: 'Stok Opname', path: '/stock-counts', icon: '☷' },
      { title: 'Transfer Stok', path: '/transfers', icon: '⇄' },
    ] },
    { label: 'Event Management', items: [
      { title: 'Daftar Event', path: '/events', icon: '▧' },
    ] },
    { label: 'Customer & Member', items: [{ title: 'Pelanggan', path: '/customers', icon: '♙' }] },
    { label: 'Marketing', items: [{ title: 'Promosi & Voucher', path: '/promotions', icon: '◇' }] },
    { label: 'Administrasi', items: [{ title: 'Pengaturan', path: '/settings', icon: '⚙' }] },
    { label: 'Finance & Reports', items: [{ title: 'Hutang Supplier', path: '/payables', icon: '◔' }, { title: 'Biaya Operasional', path: '/expenses', icon: '▭' }, { title: 'Laporan Laba', path: '/reports', icon: '▨' }] },
  ];
  // Each user only sees the pages their role may open (same rules as the router meta).
  const needs = Object.fromEntries(router.getRoutes().map((r) => [r.path, r.meta?.permissions]));
  return groups
    .map((group) => ({ ...group, items: group.items.filter((item) => can(needs[item.path] || [])) }))
    .filter((group) => group.items.length);
}
</script>

<template>
  <div v-if="!ready" class="boot-screen"><div class="brand-mark"><img :src="planeSrc" alt="" class="brand-plane"></div><span>Menyiapkan D'MASIV…</span></div>
  <Login v-else-if="!isAuthenticated" :notice="sessionError" />
  <div v-else class="app-shell">
    <div v-if="mobileNav" class="mobile-scrim" @click="mobileNav = false"></div>
    <aside class="sidebar" :class="{ 'sidebar-open': mobileNav }">
      <div class="brand-lockup"><div class="brand-mark"><img :src="planeSrc" alt="" class="brand-plane"></div><div><strong>D'MASIV</strong><small>STOK OPNAME MERCHANDISE</small></div><button class="mobile-close" @click="mobileNav = false">×</button></div>
      <div class="store-chip"><span class="online-dot"></span><span><b>Toko Utama</b><small>Operasional aktif</small></span><span class="chevron">⌄</span></div>
      <nav class="side-nav">
        <div v-for="group in navigationGroups()" :key="group.label" class="nav-group">
          <p class="nav-caption">{{ group.label }}</p>
          <RouterLink v-for="item in group.items" :key="item.path" :to="item.path" class="nav-link" :class="{ active: route.path === item.path || (item.path === '/events' && route.path.includes('/events/')) }" @click="mobileNav = false">
            <span class="nav-icon">{{ item.icon }}</span><span>{{ item.title }}</span><span v-if="item.title === 'Stok Gudang'" class="nav-dot"></span>
          </RouterLink>
        </div>
      </nav>
      <div class="sidebar-bottom"><div class="help-card"><div class="help-icon">✦</div><b>Butuh bantuan?</b><p>Pusat panduan operasional D'MASIV.</p><a href="mailto:support@dmasiv.id">Hubungi support ↗</a></div><div class="sidebar-version">POS-DMASIV <span>v0.2.0 • Beta</span></div></div>
    </aside>
    <div class="workspace">
      <header class="topbar">
        <div class="topbar-left"><button class="icon-button mobile-menu" @click="mobileNav = true">☰</button><div class="breadcrumb"><span>D'MASIV</span><b>/</b><strong>{{ route.meta.section || 'Operasional' }}</strong></div></div>
        <div class="topbar-actions"><div class="top-date">◷ <span>{{ new Intl.DateTimeFormat('id-ID', { dateStyle: 'full' }).format(new Date()) }}</span></div><div class="notif-wrap"><button class="icon-button notification" title="Notifikasi" @click="notifOpen = !notifOpen">♧<i v-if="notif.total" class="notif-badge">{{ notif.total > 99 ? '99+' : notif.total }}</i></button><div v-if="notifOpen" class="notif-panel"><div class="notif-head"><b>Perlu perhatian</b><small>{{ notif.total }} hal</small></div><p v-if="!notif.total" class="notif-empty">Tidak ada yang perlu ditindaklanjuti.</p><template v-if="notif.sections.low_stock?.count"><div class="notif-group"><b>Stok menipis ({{ notif.sections.low_stock.count }})</b><RouterLink to="/inventory" @click="notifOpen = false">Lihat stok gudang →</RouterLink><div v-for="row in notif.sections.low_stock.items" :key="row.sku + row.location_name" class="notif-row"><span>{{ row.product_name }} <small>{{ row.location_name }}</small></span><b class="text-red">{{ row.quantity - row.reserved_quantity }} / min {{ row.low_stock_threshold }}</b></div></div></template><template v-if="notif.sections.overdue_payables?.count"><div class="notif-group"><b>Hutang jatuh tempo ({{ notif.sections.overdue_payables.count }})</b><RouterLink to="/payables" @click="notifOpen = false">Buka hutang supplier →</RouterLink><div v-for="row in notif.sections.overdue_payables.items" :key="row.id" class="notif-row"><span>{{ row.supplier_name }} <small>{{ row.purchase_number }}</small></span><b class="text-red">{{ Math.round(row.outstanding).toLocaleString('id-ID') }}</b></div></div></template><template v-if="notif.sections.open_stock_counts?.count"><div class="notif-group"><b>Stok opname belum selesai ({{ notif.sections.open_stock_counts.count }})</b><RouterLink to="/stock-counts" @click="notifOpen = false">Lanjutkan opname →</RouterLink></div></template></div></div><div class="user-wrap"><button type="button" class="user-menu user-trigger" :class="{ open: userOpen }" :aria-expanded="userOpen" @click="userOpen = !userOpen; notifOpen = false"><span class="avatar">{{ (currentUser?.name || 'A').slice(0,1).toUpperCase() }}</span><span class="user-info"><b>{{ currentUser?.name || 'Administrator' }}</b><small>{{ roles[0] || 'Pengguna' }}</small></span><span class="user-caret">⌄</span></button>
          <div v-if="userOpen" class="user-scrim" @click="userOpen = false"></div>
          <div v-if="userOpen" class="user-panel"><div class="user-panel-head"><span class="avatar">{{ (currentUser?.name || 'A').slice(0,1).toUpperCase() }}</span><div><b>{{ currentUser?.name || 'Administrator' }}</b><small><template v-if="currentUser?.username">@{{ currentUser.username }} · </template>{{ roles[0] || 'Pengguna' }}</small></div></div>
            <RouterLink v-if="permissions.includes('settings.manage')" to="/settings" class="user-item" @click="userOpen = false">⚙ Pengaturan</RouterLink>
            <button type="button" class="user-item" @click="openPassword">⚿ Ubah password saya</button>
            <button type="button" class="user-item user-logout" :disabled="signingOut" @click="signOut">↪ {{ signingOut ? 'Keluar…' : 'Keluar' }}</button></div></div></div>
      </header>
      <div class="deco" aria-hidden="true"><img :src="planeSrc" alt="" class="deco-plane"><svg class="deco-swirl" viewBox="0 0 900 700" preserveAspectRatio="none" aria-hidden="true"><path d="M40 600 C 160 540, 220 640, 300 590 S 420 470, 480 520 S 560 640, 640 560 S 780 380, 720 280 S 560 220, 600 330 S 720 430, 860 320" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round"/><path d="M120 120 C 220 60, 300 160, 260 220 S 140 240, 170 160 S 300 20, 420 80" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" opacity=".7"/></svg></div>
      <main class="page-content"><Forbidden v-if="forbidden" /><RouterView v-else /></main>
      <div v-if="pwModal" class="modal-backdrop" @click.self="pwModal = false"><section class="modal-card modal-small"><div class="modal-head"><div><span class="eyebrow">KEAMANAN AKUN</span><h2>Ubah Password</h2><small class="sub-cell">Setelah diganti, perangkat lain yang sedang masuk dikeluarkan.</small></div><button class="icon-action" @click="pwModal = false">×</button></div>
        <div v-if="pwError" class="alert alert-error">{{ pwError }}</div><div v-if="pwDone" class="alert alert-success">{{ pwDone }}</div>
        <form class="form-grid" @submit.prevent="savePassword"><label class="field-span-2">Password saat ini<input v-model="pwForm.current_password" type="password" required autocomplete="current-password"></label><label class="field-span-2">Password baru (minimal 10 karakter)<input v-model="pwForm.password" type="password" required minlength="10" autocomplete="new-password"></label><label class="field-span-2">Ulangi password baru<input v-model="pwForm.password_confirmation" type="password" required minlength="10" autocomplete="new-password"></label><div class="modal-actions field-span-2"><button type="button" class="btn btn-secondary" @click="pwModal = false">Tutup</button><button class="btn btn-primary" :disabled="pwSaving">{{ pwSaving ? 'Menyimpan…' : 'Simpan Password' }}</button></div></form>
      </section></div>
      <footer class="app-footer"><span>© {{ new Date().getFullYear() }} D'MASIV</span><span>Sistem Informasi Stok Opname Merchandise</span></footer>
    </div>
  </div>
</template>

<style scoped>
.notif-wrap { position: relative; }
.notification { position: relative; }
.notif-badge { position: absolute; top: -4px; right: -4px; min-width: 16px; height: 16px; padding: 0 4px; border-radius: 8px; background: #d54e60; color: #fff; font-size: 11px; font-style: normal; font-weight: 700; display: grid; place-items: center; }
.notif-panel { position: absolute; right: 0; top: calc(100% + 10px); width: 340px; max-height: 70vh; overflow: auto; background: #fff; border: 1px solid #F6E7E9; border-radius: 12px; box-shadow: 0 18px 50px #11142d26; padding: 14px; z-index: 60; text-align: left; }
.notif-head { display: flex; justify-content: space-between; align-items: baseline; margin-bottom: 8px; }
.notif-head b { font-size: 14.5px; color: #562128; }
.notif-head small, .notif-empty { color: #CF7F8A; font-size: 12px; }
.notif-group { border-top: 1px solid #F8EEEF; padding: 10px 0; display: grid; gap: 6px; }
.notif-group > b { font-size: 12px; color: #4c5672; }
.notif-group > a { font-size: 11px; color: #D44B5D; font-weight: 700; }
.notif-row { display: flex; justify-content: space-between; gap: 8px; font-size: 12px; color: #4c5672; }
.notif-row small { display: block; color: #a0a6b6; font-size: 10px; }
</style>

<style scoped>
.user-wrap { position: relative; }
.user-trigger { border: 0; border-left: 1px solid var(--line); background: transparent; cursor: pointer; text-align: left; font: inherit; padding-top: 6px; padding-bottom: 6px; border-radius: 0; }
.user-trigger:hover .user-caret, .user-trigger.open .user-caret { background: #fbeef1; color: #9b1230; }
.user-caret { width: 28px; height: 28px; border-radius: 9px; display: grid; place-items: center; color: #8a7d80; transition: transform .15s; }
.user-trigger.open .user-caret { transform: rotate(180deg); }
.user-scrim { position: fixed; inset: 0; z-index: 55; }
.user-panel { position: absolute; right: 0; top: calc(100% + 12px); width: 250px; background: #fff; border: 1px solid #efe6e7; border-radius: 14px; box-shadow: 0 22px 50px #2a060c26; padding: 8px; z-index: 60; }
.user-panel-head { display: flex; align-items: center; gap: 10px; padding: 8px 8px 12px; border-bottom: 1px solid #f3eaeb; margin-bottom: 6px; }
.user-panel-head b { display: block; font-size: 14px; color: #24181a; }
.user-panel-head small { display: block; font-size: 12px; color: #8a7d80; margin-top: 2px; }
.user-item { display: flex; align-items: center; gap: 10px; width: 100%; padding: 11px 10px; border: 0; background: transparent; border-radius: 10px; font: inherit; font-size: 14px; font-weight: 700; color: #4d2a30; cursor: pointer; text-align: left; }
.user-item:hover { background: #fbeef1; }
.user-logout { color: #b3122e; }
.brand-plane { width: 22px; height: 22px; object-fit: contain; filter: brightness(0) invert(1); }
.deco { position: fixed; right: -160px; top: 80px; width: 760px; height: 620px; pointer-events: none; z-index: 0; color: #B3122E; }
.deco-plane { position: absolute; right: 40px; top: 40px; width: 420px; opacity: .07; transform: rotate(-14deg); filter: saturate(1.2); }
.deco-swirl { position: absolute; left: 0; top: 0; width: 100%; height: 100%; opacity: .09; }
/* page-content must not create its own stacking context, otherwise modals inside it end up under the sidebar and topbar. */
.page-content { position: relative; }
.topbar { position: relative; z-index: 20; }
</style>
