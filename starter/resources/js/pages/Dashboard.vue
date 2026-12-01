<script setup>
import { computed, onMounted, ref, watch } from 'vue';
import api, { dateTime, errorMessage, money } from '../lib/api';
import DashboardInsights from '../components/DashboardInsights.vue';

const range = ref('today');
const loading = ref(true);
const error = ref('');
const payload = ref({ stats: {}, recent_sales: [], daily_sales: [] });
const stats = computed(() => [
  { label: 'Omzet Periode Ini', value: money(payload.value.stats?.revenue), icon: '↗', tone: 'violet', caption: 'Total penjualan berhasil' },
  { label: 'Transaksi', value: Number(payload.value.stats?.transactions || 0).toLocaleString('id-ID'), icon: '▣', tone: 'blue', caption: 'Transaksi selesai' },
  { label: 'Pelanggan Aktif', value: Number(payload.value.stats?.customers || 0).toLocaleString('id-ID'), icon: '♙', tone: 'green', caption: `${payload.value.stats?.members || 0} pelanggan member` },
  { label: 'Stok Menipis', value: `${payload.value.stats?.low_stock_products || 0} produk`, icon: '⚑', tone: 'amber', caption: (payload.value.stats?.low_stock_products || 0) ? 'Perlu restock segera' : 'Semua stok aman' },
]);
const chartBars = computed(() => {
  const rows = payload.value.daily_sales || [];
  const max = Math.max(...rows.map((r) => Number(r.total || 0)), 1);
  return rows.map((row) => ({ ...row, height: Math.max(6, (Number(row.total || 0) / max) * 100) }));
});

async function load() {
  loading.value = true; error.value = '';
  try { const { data } = await api.get('/dashboard', { params: { range: range.value } }); payload.value = data; }
  catch (err) { error.value = errorMessage(err); }
  finally { loading.value = false; }
}
onMounted(load);
watch(range, load);
</script>

<template>
  <div class="page-head"><div><span class="eyebrow">RINGKASAN OPERASIONAL</span><h1>Dashboard</h1><p>Pantau kondisi toko dan performa penjualan event hari ini.</p></div><div class="head-actions"><select v-model="range" class="select-control"><option value="today">Hari ini</option><option value="week">7 hari terakhir</option><option value="month">Bulan ini</option></select><button class="btn btn-primary" @click="$router.push('/pos/store')">＋ Transaksi Baru</button></div></div>
  <div v-if="error" class="alert alert-error">{{ error }} <button @click="load">Coba lagi</button></div>
  <section class="stat-grid"><article v-for="item in stats" :key="item.label" class="stat-card"><div class="stat-top"><span>{{ item.label }}</span><span class="stat-icon" :class="`tone-${item.tone}`">{{ item.icon }}</span></div><strong>{{ loading ? '…' : item.value }}</strong><small>{{ item.caption }}</small></article></section>
  <section class="dashboard-grid"><article class="panel chart-panel"><div class="panel-head"><div><h2>Tren Penjualan</h2><p>Ringkasan omzet dalam periode terpilih</p></div><span class="legend-dot">● <small>Omzet</small></span></div><div v-if="loading" class="empty-state">Memuat data penjualan…</div><div v-else-if="!chartBars.length" class="empty-state">Belum ada transaksi pada periode ini.</div><div v-else class="bar-chart"><div class="chart-y-axis"><span>100%</span><span>75%</span><span>50%</span><span>25%</span><span>0</span></div><div class="chart-bars"><div v-for="bar in chartBars" :key="bar.day" class="chart-column"><div class="bar-value" :style="{ height: `${bar.height}%` }" :title="money(bar.total)"></div><small>{{ new Date(bar.day).toLocaleDateString('id-ID', { day: '2-digit', month: 'short' }) }}</small></div></div></div><div class="chart-foot"><span>Data diambil dari transaksi berstatus selesai.</span><b>{{ money(payload.stats?.revenue) }}</b></div></article>
    <article class="panel quick-panel"><div class="panel-head"><div><h2>Akses Cepat</h2><p>Aktivitas yang sering digunakan</p></div></div><div class="quick-grid"><button @click="$router.push('/pos/store')"><i class="quick-icon purple">▣</i><b>Kasir Toko</b><small>Mulai penjualan</small></button><button @click="$router.push('/pos/event')"><i class="quick-icon blue">⌂</i><b>Kasir Event</b><small>Penjualan lapangan</small></button><button @click="$router.push('/products')"><i class="quick-icon green">＋</i><b>Tambah Produk</b><small>Kelola katalog</small></button><button @click="$router.push('/events')"><i class="quick-icon orange">▦</i><b>Buat Event</b><small>Jadwalkan kegiatan</small></button></div></article></section>
  <section class="dashboard-grid lower-grid"><article class="panel"><div class="panel-head"><div><h2>Transaksi Terbaru</h2><p>Aktivitas penjualan terakhir</p></div><button class="text-button" @click="$router.push('/transactions')">Lihat semua →</button></div><div v-if="loading" class="empty-state">Memuat transaksi…</div><div v-else-if="!payload.recent_sales?.length" class="empty-state">Belum ada transaksi tercatat.</div><div v-else class="table-wrap"><table><thead><tr><th>No. Transaksi</th><th>Lokasi</th><th>Pelanggan</th><th>Waktu</th><th class="align-right">Total</th></tr></thead><tbody><tr v-for="sale in payload.recent_sales" :key="sale.id"><td><b>{{ sale.sale_number }}</b><small class="sub-cell">{{ sale.channel === 'event' ? 'Penjualan event' : 'Penjualan toko' }}</small></td><td>{{ sale.event?.name || 'Toko Utama' }}</td><td>{{ sale.customer?.name || 'Pelanggan umum' }}</td><td>{{ dateTime(sale.completed_at) }}</td><td class="align-right strong-cell">{{ money(sale.grand_total) }}</td></tr></tbody></table></div></article>
    <article class="panel event-summary"><div class="panel-head"><div><h2>Ringkasan Bisnis</h2><p>Status data saat ini</p></div><span class="soft-pill pill-green">Live data</span></div><div class="summary-row"><span>Produk aktif</span><b>{{ payload.stats?.active_products ?? '—' }}</b></div><div class="summary-row"><span>Event berjalan</span><b>{{ payload.stats?.active_events ?? '—' }}</b></div><div class="summary-row"><span>Total pelanggan</span><b>{{ payload.stats?.customers ?? '—' }}</b></div><div class="summary-row"><span>Member aktif</span><b>{{ payload.stats?.members ?? '—' }}</b></div><button class="btn btn-secondary btn-full summary-button" @click="$router.push('/inventory')">Lihat persediaan →</button></article></section>
  <DashboardInsights />
</template>
