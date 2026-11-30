<script setup>
import { onMounted, onUnmounted, ref, watch } from 'vue';
import { RouterView, useRoute, useRouter } from 'vue-router';
import Login from './pages/Login.vue';
import { clearSession, currentUser, hydrateSession, isAuthenticated, logout, permissions, roles } from './lib/auth';
import api from './lib/api';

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

async function signOut() {
  await logout();
  router.push('/dashboard');
}

function navigationGroups() {
  return [
    { label: 'Ringkasan', items: [{ title: 'Dashboard', path: '/dashboard', icon: '▦' }] },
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
      { title: 'Stok Opname', path: '/stock-counts', icon: '☷' },
      { title: 'Transfer Stok', path: '/transfers', icon: '⇄' },
    ] },
    { label: 'Event Management', items: [
      { title: 'Daftar Event', path: '/events', icon: '▧' },
    ] },
    { label: 'Customer & Member', items: [{ title: 'Pelanggan', path: '/customers', icon: '♙' }] },
    { label: 'Marketing', items: [{ title: 'Promosi & Voucher', path: '/promotions', icon: '◇' }] },
    ...(permissions.value.includes('settings.manage') ? [{ label: 'Administrasi', items: [{ title: 'Pengaturan', path: '/settings', icon: '⚙' }] }] : []),
    { label: 'Finance & Reports', items: [{ title: 'Hutang Supplier', path: '/payables', icon: '◔' }, { title: 'Biaya Operasional', path: '/expenses', icon: '▭' }, { title: 'Laporan Laba', path: '/reports', icon: '▨' }] },
  ];
}
</script>

<template>
  <div v-if="!ready" class="boot-screen"><div class="brand-mark">P</div><span>Menyiapkan POS-DMASIV…</span></div>
  <Login v-else-if="!isAuthenticated" :notice="sessionError" />
  <div v-else class="app-shell">
    <div v-if="mobileNav" class="mobile-scrim" @click="mobileNav = false"></div>
    <aside class="sidebar" :class="{ 'sidebar-open': mobileNav }">
      <div class="brand-lockup"><div class="brand-mark">P</div><div><strong>POS-DMASIV</strong><small>UMKM MANAGEMENT</small></div><button class="mobile-close" @click="mobileNav = false">×</button></div>
      <div class="store-chip"><span class="online-dot"></span><span><b>Toko Utama</b><small>Operasional aktif</small></span><span class="chevron">⌄</span></div>
      <nav class="side-nav">
        <div v-for="group in navigationGroups()" :key="group.label" class="nav-group">
          <p class="nav-caption">{{ group.label }}</p>
          <RouterLink v-for="item in group.items" :key="item.path" :to="item.path" class="nav-link" :class="{ active: route.path === item.path || (item.path === '/events' && route.path.includes('/events/')) }" @click="mobileNav = false">
            <span class="nav-icon">{{ item.icon }}</span><span>{{ item.title }}</span><span v-if="item.title === 'Stok Gudang'" class="nav-dot"></span>
          </RouterLink>
        </div>
      </nav>
      <div class="sidebar-bottom"><div class="help-card"><div class="help-icon">✦</div><b>Butuh bantuan?</b><p>Pusat panduan operasional POS-DMASIV.</p><a href="mailto:support@dmasiv.id">Hubungi support ↗</a></div><div class="sidebar-version">POS-DMASIV <span>v0.2.0 • Beta</span></div></div>
    </aside>
    <div class="workspace">
      <header class="topbar">
        <div class="topbar-left"><button class="icon-button mobile-menu" @click="mobileNav = true">☰</button><div class="breadcrumb"><span>POS-DMASIV</span><b>/</b><strong>{{ route.meta.section || 'Operasional' }}</strong></div></div>
        <div class="topbar-actions"><div class="top-date">◷ <span>{{ new Intl.DateTimeFormat('id-ID', { dateStyle: 'full' }).format(new Date()) }}</span></div><div class="notif-wrap"><button class="icon-button notification" title="Notifikasi" @click="notifOpen = !notifOpen">♧<i v-if="notif.total" class="notif-badge">{{ notif.total > 99 ? '99+' : notif.total }}</i></button><div v-if="notifOpen" class="notif-panel"><div class="notif-head"><b>Perlu perhatian</b><small>{{ notif.total }} hal</small></div><p v-if="!notif.total" class="notif-empty">Tidak ada yang perlu ditindaklanjuti.</p><template v-if="notif.sections.low_stock?.count"><div class="notif-group"><b>Stok menipis ({{ notif.sections.low_stock.count }})</b><RouterLink to="/inventory" @click="notifOpen = false">Lihat stok gudang →</RouterLink><div v-for="row in notif.sections.low_stock.items" :key="row.sku + row.location_name" class="notif-row"><span>{{ row.product_name }} <small>{{ row.location_name }}</small></span><b class="text-red">{{ row.quantity - row.reserved_quantity }} / min {{ row.low_stock_threshold }}</b></div></div></template><template v-if="notif.sections.overdue_payables?.count"><div class="notif-group"><b>Hutang jatuh tempo ({{ notif.sections.overdue_payables.count }})</b><RouterLink to="/payables" @click="notifOpen = false">Buka hutang supplier →</RouterLink><div v-for="row in notif.sections.overdue_payables.items" :key="row.id" class="notif-row"><span>{{ row.supplier_name }} <small>{{ row.purchase_number }}</small></span><b class="text-red">{{ Math.round(row.outstanding).toLocaleString('id-ID') }}</b></div></div></template><template v-if="notif.sections.open_stock_counts?.count"><div class="notif-group"><b>Stok opname belum selesai ({{ notif.sections.open_stock_counts.count }})</b><RouterLink to="/stock-counts" @click="notifOpen = false">Lanjutkan opname →</RouterLink></div></template></div></div><div class="user-menu"><div class="avatar">{{ (currentUser?.name || 'A').slice(0,1).toUpperCase() }}</div><div class="user-info"><b>{{ currentUser?.name || 'Administrator' }}</b><small>{{ roles[0] || 'Pengguna' }}</small></div><button class="logout-button" @click="signOut" title="Keluar">⌄</button></div></div>
      </header>
      <main class="page-content"><RouterView /></main>
      <footer class="app-footer"><span>© {{ new Date().getFullYear() }} POS-DMASIV</span><span>Inventory • Point of Sale • Event Management</span></footer>
    </div>
  </div>
</template>

<style scoped>
.notif-wrap { position: relative; }
.notification { position: relative; }
.notif-badge { position: absolute; top: -4px; right: -4px; min-width: 16px; height: 16px; padding: 0 4px; border-radius: 8px; background: #d54e60; color: #fff; font-size: 9px; font-style: normal; font-weight: 700; display: grid; place-items: center; }
.notif-panel { position: absolute; right: 0; top: calc(100% + 10px); width: 340px; max-height: 70vh; overflow: auto; background: #fff; border: 1px solid #eaecf3; border-radius: 12px; box-shadow: 0 18px 50px #11142d26; padding: 14px; z-index: 60; text-align: left; }
.notif-head { display: flex; justify-content: space-between; align-items: baseline; margin-bottom: 8px; }
.notif-head b { font-size: 12px; color: #262d4b; }
.notif-head small, .notif-empty { color: #9ba1b3; font-size: 10px; }
.notif-group { border-top: 1px solid #f0f1f6; padding: 10px 0; display: grid; gap: 6px; }
.notif-group > b { font-size: 10px; color: #4c5672; }
.notif-group > a { font-size: 9px; color: #6d4bd4; font-weight: 700; }
.notif-row { display: flex; justify-content: space-between; gap: 8px; font-size: 10px; color: #4c5672; }
.notif-row small { display: block; color: #a0a6b6; font-size: 8px; }
</style>
