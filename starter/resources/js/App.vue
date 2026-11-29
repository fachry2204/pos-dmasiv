<script setup>
import { onMounted, onUnmounted, ref } from 'vue';
import { RouterView, useRoute, useRouter } from 'vue-router';
import Login from './pages/Login.vue';
import { activateOfflineSession, clearSession, currentUser, hydrateSession, isAuthenticated, logout, roles } from './lib/auth';
import { getOfflineSession } from './lib/offlineStore';

const route = useRoute();
const router = useRouter();
const ready = ref(false);
const mobileNav = ref(false);
const sessionError = ref('');
const offlineMode = ref(false);

async function restoreOfflineSession() {
  try {
    const session = await getOfflineSession();
    if (!session) return false;
    activateOfflineSession(session.bootstrap.grant.user, session.bootstrap.grant.permissions || []);
    offlineMode.value = true;
    return true;
  } catch {
    return false;
  }
}

onMounted(async () => {
  if (isAuthenticated.value && navigator.onLine) {
    try { await hydrateSession(); }
    catch {
      if (!await restoreOfflineSession()) {
        sessionError.value = 'Sesi berakhir. Silakan masuk kembali.';
        clearSession();
      }
    }
  } else {
    await restoreOfflineSession();
  }
  ready.value = true;
  window.addEventListener('pos:unauthorized', handleUnauthorized);
});

async function handleUnauthorized() {
  if (!await restoreOfflineSession()) clearSession();
}
onUnmounted(() => window.removeEventListener('pos:unauthorized', handleUnauthorized));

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
      { title: 'Perangkat Offline', path: '/offline', icon: '⇄' },
    ] },
    { label: 'Inventory', items: [
      { title: 'Produk', path: '/products', icon: '▤' },
      { title: 'Stok Gudang', path: '/inventory', icon: '▥' },
      { title: 'Transfer Stok', path: '/transfers', icon: '⇄' },
    ] },
    { label: 'Event Management', items: [
      { title: 'Daftar Event', path: '/events', icon: '▧' },
    ] },
    { label: 'Customer & Member', items: [{ title: 'Pelanggan', path: '/customers', icon: '♙' }] },
    { label: 'Marketing', items: [{ title: 'Promosi & Voucher', path: '/promotions', icon: '◇' }] },
    { label: 'Finance & Reports', items: [{ title: 'Laporan Penjualan', path: '/reports', icon: '▨' }] },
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
        <div class="topbar-actions"><div class="top-date">◷ <span>{{ new Intl.DateTimeFormat('id-ID', { dateStyle: 'full' }).format(new Date()) }}</span></div><button class="icon-button notification" title="Notifikasi">♧<i></i></button><div class="user-menu"><div class="avatar">{{ (currentUser?.name || 'A').slice(0,1).toUpperCase() }}</div><div class="user-info"><b>{{ currentUser?.name || 'Administrator' }}</b><small>{{ roles[0] || 'Pengguna' }}</small></div><button class="logout-button" @click="signOut" title="Keluar">⌄</button></div></div>
      </header>
      <div v-if="offlineMode" class="alert alert-warning offline-session-banner">Mode offline aktif · transaksi tunai disimpan di perangkat dan menunggu sinkronisasi.</div><main class="page-content"><RouterView /></main>
      <footer class="app-footer"><span>© {{ new Date().getFullYear() }} POS-DMASIV</span><span>Inventory • Point of Sale • Event Management</span></footer>
    </div>
  </div>
</template>
