<script setup>
import { computed, onMounted, ref } from 'vue';
import api, { errorMessage, money, unwrapPage } from '../lib/api';

const groups = [
  { value: 'product', label: 'Per produk / varian' },
  { value: 'product_group', label: 'Per produk (gabung varian)' },
  { value: 'category', label: 'Per kategori' },
  { value: 'event', label: 'Per event' },
  { value: 'sales_person', label: 'Per sales / kasir' },
  { value: 'day', label: 'Per hari' },
];
const today = () => new Date().toLocaleDateString('en-CA');
const monthStart = () => { const d = new Date(); d.setDate(1); return d.toLocaleDateString('en-CA'); };

const from = ref(monthStart()); const to = ref(today()); const channel = ref(''); const eventId = ref(''); const groupBy = ref('product');
const report = ref(null); const events = ref([]); const loading = ref(false); const exporting = ref(false); const error = ref('');
const summary = computed(() => report.value?.summary || {});
const rows = computed(() => report.value?.rows || []);
const groupLabel = computed(() => groups.find(g => g.value === groupBy.value)?.label.replace('Per ', '').replace(' / varian', '') || '');
const maxProfit = computed(() => Math.max(1, ...rows.value.map(r => Math.abs(Number(r.gross_profit)))));
const params = () => ({ from: from.value || undefined, to: to.value || undefined, channel: channel.value || undefined, event_id: eventId.value || undefined, group_by: groupBy.value });

async function load() {
  loading.value = true; error.value = '';
  try { const { data } = await api.get('/reports/profit', { params: params() }); report.value = data; }
  catch (e) { error.value = errorMessage(e); }
  finally { loading.value = false; }
}
function setGroup(value) { groupBy.value = value; load(); }
function setQuick(period) {
  const end = new Date(); const start = new Date();
  if (period === 'week') start.setDate(end.getDate() - 6);
  else if (period === 'month') start.setDate(1);
  else if (period === 'last-month') { start.setMonth(start.getMonth() - 1, 1); end.setDate(0); }
  from.value = start.toLocaleDateString('en-CA'); to.value = end.toLocaleDateString('en-CA'); load();
}
async function exportCsv() {
  exporting.value = true; error.value = '';
  try {
    const { data } = await api.get('/reports/profit', { params: { ...params(), format: 'csv' }, responseType: 'blob' });
    const url = URL.createObjectURL(data);
    const link = document.createElement('a');
    link.href = url; link.download = `laporan-laba-${groupBy.value}-${from.value}-${to.value}.csv`;
    link.click(); URL.revokeObjectURL(url);
  } catch (e) { error.value = errorMessage(e, 'Gagal mengekspor laporan.'); }
  finally { exporting.value = false; }
}
const marginClass = (value) => Number(value) < 0 ? 'text-red' : (Number(value) < 20 ? 'text-amber' : 'text-green');
onMounted(async () => {
  try { events.value = unwrapPage(await api.get('/events', { params: { per_page: 100 } })); } catch { events.value = []; }
  await load();
});
</script>

<template>
  <div class="page-head"><div><span class="eyebrow">FINANCE & REPORTS</span><h1>Laporan Laba Kotor</h1><p>Omzet bersih setelah diskon, HPP berdasarkan harga modal saat transaksi, dan margin. Transaksi yang dibatalkan tidak dihitung.</p></div><div class="head-actions"><button class="btn btn-secondary" :disabled="exporting || loading" @click="exportCsv">{{ exporting ? 'Mengekspor…' : '⇩ Ekspor CSV' }}</button><button class="btn btn-secondary" @click="load">↻ Perbarui</button></div></div>
  <div v-if="error" class="alert alert-error">{{ error }} <button @click="error = ''">×</button></div>
  <section class="panel">
    <div class="report-filter">
      <div class="quick-range"><button @click="setQuick('today')">Hari ini</button><button @click="setQuick('week')">7 hari</button><button @click="setQuick('month')">Bulan ini</button><button @click="setQuick('last-month')">Bulan lalu</button></div>
      <label>Dari tanggal<input v-model="from" type="date"></label>
      <label>Sampai tanggal<input v-model="to" type="date"></label>
      <label>Kanal<select v-model="channel"><option value="">Semua kanal</option><option value="store">Toko</option><option value="event">Event</option></select></label>
      <label>Event<select v-model="eventId"><option value="">Semua event</option><option v-for="event in events" :key="event.id" :value="event.id">{{ event.name }}</option></select></label>
      <button class="btn btn-primary" @click="load">Terapkan filter</button>
    </div>
    <div class="report-totals">
      <div><small>Omzet bersih</small><b>{{ money(summary.revenue) }}</b><small class="sub-cell">{{ summary.transactions || 0 }} transaksi · rata-rata {{ money(summary.average_transaction) }}</small></div>
      <div><small>HPP (harga modal)</small><b>{{ money(summary.cost) }}</b><small class="sub-cell">{{ summary.quantity || 0 }} unit terjual</small></div>
      <div><small>Laba kotor</small><b :class="marginClass(summary.margin_percent)">{{ money(summary.gross_profit) }}</b><small class="sub-cell">Margin {{ Number(summary.margin_percent || 0).toFixed(1) }}%</small></div>
      <div><small>Biaya operasional</small><b class="discount-value">{{ money(summary.operating_expenses) }}</b><small class="sub-cell">Dari menu Biaya Operasional</small></div><div><small>Laba bersih</small><b :class="marginClass(summary.net_margin_percent)">{{ money(summary.net_profit) }}</b><small class="sub-cell">Margin bersih {{ Number(summary.net_margin_percent || 0).toFixed(1) }}%</small></div><div><small>Pajak bersih</small><b>{{ money(summary.tax_collected) }}</b><small class="sub-cell">Setelah refund</small></div><div><small>Diskon diberikan</small><b class="discount-value">{{ money(summary.discount) }}</b><small class="sub-cell" v-if="summary.voided_count">{{ summary.voided_count }} transaksi dibatalkan ({{ money(summary.voided_amount) }})</small></div>
    </div>
  </section>
  <section class="panel">
    <div class="toolbar"><div class="quick-range"><button v-for="group in groups" :key="group.value" :class="{ active: groupBy === group.value }" :aria-pressed="groupBy === group.value" @click="setGroup(group.value)">{{ group.label }}</button></div><div class="toolbar-spacer"></div><span class="muted-count">{{ rows.length }} baris</span></div>
    <div class="table-wrap"><table>
      <thead><tr><th class="capitalize">{{ groupLabel }}</th><th class="align-right">Qty</th><th class="align-right">Transaksi</th><th class="align-right">Omzet Bersih</th><th class="align-right">HPP</th><th class="align-right">Laba Kotor</th><th class="align-right">Margin</th><th v-if="groupBy === 'event'" class="align-right">Biaya Event</th><th v-if="groupBy === 'event'" class="align-right">Laba Bersih</th></tr></thead>
      <tbody>
        <tr v-if="loading"><td colspan="9" class="table-empty">Menghitung laporan…</td></tr>
        <tr v-else-if="!rows.length"><td colspan="9" class="table-empty">Belum ada penjualan pada periode ini.</td></tr>
        <tr v-for="row in rows" v-else :key="String(row.id)">
          <td><b>{{ row.label }}</b><small v-if="row.code" class="sub-cell">{{ row.code }}</small><div class="profit-bar" :style="{ width: `${Math.abs(row.gross_profit) / maxProfit * 100}%` }" :class="{ 'profit-bar-negative': row.gross_profit < 0 }"></div></td>
          <td class="align-right">{{ row.quantity }}</td>
          <td class="align-right">{{ row.transactions }}</td>
          <td class="align-right">{{ money(row.revenue) }}</td>
          <td class="align-right">{{ money(row.cost) }}</td>
          <td class="align-right strong-cell" :class="marginClass(row.margin_percent)">{{ money(row.gross_profit) }}</td>
          <td class="align-right" :class="marginClass(row.margin_percent)">{{ Number(row.margin_percent).toFixed(1) }}%</td><td v-if="groupBy === 'event'" class="align-right">{{ money(row.operating_expenses) }}</td><td v-if="groupBy === 'event'" class="align-right strong-cell" :class="Number(row.net_profit) < 0 ? 'text-red' : 'text-green'">{{ money(row.net_profit) }}</td>
        </tr>
      </tbody>
    </table></div>
  </section>
</template>

<style scoped>
.profit-bar { height: 4px; margin-top: 6px; border-radius: 999px; background: currentColor; color: #16a34a; opacity: .55; max-width: 100%; }
.profit-bar-negative { color: #dc2626; }
.quick-range button.active { font-weight: 700; text-decoration: underline; text-underline-offset: 4px; }
.capitalize { text-transform: capitalize; }
.report-totals { grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); }
</style>
