<script setup>
import { onMounted, onUnmounted, ref } from 'vue';
import api, { dateTime, errorMessage, unwrapPage } from '../lib/api';
import SmartSearchInput from '../components/SmartSearchInput.vue';
import { findByCode } from '../lib/smartSearch';
import { listenForHidScanner, scanFeedback } from '../lib/hidScanner';

const counts = ref([]); const locations = ref([]); const active = ref(null); const loading = ref(false);
const error = ref(''); const notice = ref(''); const saving = ref(false);
const newLocation = ref(''); const newNotes = ref('');
const STATUS = { draft: ['Sedang dihitung', 'pill-amber'], finalized: ['Selesai', 'pill-green'], cancelled: ['Dibatalkan', 'pill-gray'] };

async function load() {
  loading.value = true; error.value = '';
  try { const [c, l] = await Promise.all([api.get('/stock-counts'), api.get('/inventory/locations')]); counts.value = unwrapPage(c); locations.value = unwrapPage(l); if (!newLocation.value && locations.value.length) newLocation.value = String(locations.value[0].id); }
  catch (e) { error.value = errorMessage(e); } finally { loading.value = false; }
}
async function start() {
  error.value = ''; saving.value = true;
  try { const { data } = await api.post('/stock-counts', { location_id: Number(newLocation.value), notes: newNotes.value || null }); newNotes.value = ''; notice.value = `Stok opname ${data.count_number} dimulai. Hitung semua produk sebelum finalisasi.`; await open(data.id); await load(); }
  catch (e) { error.value = errorMessage(e); } finally { saving.value = false; }
}
async function open(id) {
  error.value = '';
  try { const { data } = await api.get(`/stock-counts/${id}`); active.value = { ...data, items: data.items.map(i => ({ ...i, counted: i.counted_quantity ?? '', note: i.notes || '' })) }; }
  catch (e) { error.value = errorMessage(e); }
}
async function save() {
  saving.value = true; error.value = '';
  try {
    const items = active.value.items.map(i => ({ product_id: i.product_id, counted_quantity: i.counted === '' || i.counted === null ? null : Number(i.counted), notes: i.note || null }));
    const { data } = await api.post(`/stock-counts/${active.value.id}/items`, { items });
    notice.value = 'Hitungan tersimpan.'; active.value = { ...active.value, ...data, items: data.items.map(i => ({ ...i, counted: i.counted_quantity ?? '', note: i.notes || '' })) };
  } catch (e) { error.value = errorMessage(e); } finally { saving.value = false; }
}
async function finalize() {
  const uncounted = active.value.items.filter(i => i.counted === '' || i.counted === null).length;
  if (uncounted) { error.value = `Masih ada ${uncounted} produk belum dihitung.`; return; }
  if (!confirm('Finalisasi stok opname? Selisih akan langsung mengubah stok lokasi ini.')) return;
  saving.value = true; error.value = '';
  try { await save(); await api.post(`/stock-counts/${active.value.id}/finalize`); notice.value = 'Stok opname difinalisasi. Stok sudah disesuaikan.'; active.value = null; await load(); }
  catch (e) { error.value = errorMessage(e); } finally { saving.value = false; }
}
async function cancel() {
  if (!confirm('Batalkan stok opname ini? Hitungan yang sudah diisi tidak disimpan ke stok.')) return;
  try { await api.post(`/stock-counts/${active.value.id}/cancel`); notice.value = 'Stok opname dibatalkan.'; active.value = null; await load(); }
  catch (e) { error.value = errorMessage(e); }
}
const lastCounted = ref(null);
const itemFields = (i) => [i.product?.name, i.product?.sku, i.product?.barcode];
const itemCodes = (i) => [i.product?.barcode, i.product?.sku];
function countOne(i) {
  if (!active.value || active.value.status !== 'draft') return;
  i.counted = (i.counted === '' || i.counted === null ? 0 : Number(i.counted)) + 1;
  lastCounted.value = i.id;
  notice.value = `${i.product?.name}: dihitung ${i.counted} (+1)`;
  setTimeout(() => document.getElementById(`sc-row-${i.id}`)?.scrollIntoView({ block: 'center', behavior: 'smooth' }), 30);
  return { ok: true, text: `Dihitung ${i.counted} (+1) · stok sistem ${i.system_quantity}` };
}
function countByCode(code) {
  if (!active.value || active.value.status !== 'draft') return;
  const item = findByCode(active.value.items, code, itemCodes);
  if (item) { scanFeedback(true); countOne(item); } else { scanFeedback(false); error.value = `Kode "${code}" tidak ada di daftar opname lokasi ini.`; }
}
let stopHid = null;
onMounted(() => { stopHid = listenForHidScanner(countByCode); });
onUnmounted(() => stopHid?.());
const diff = (i) => (i.counted === '' || i.counted === null) ? null : Number(i.counted) - Number(i.system_quantity);
onMounted(load);
</script>

<template>
  <div class="page-head"><div><span class="eyebrow">INVENTORY / STOK</span><h1>Stok Opname</h1><p>Hitung stok fisik per lokasi. Selisih dicatat sebagai mutasi dan muncul di audit log.</p></div></div>
  <div v-if="error" class="alert alert-error">{{ error }} <button @click="error = ''">×</button></div>
  <div v-if="notice" class="alert alert-success">{{ notice }} <button @click="notice = ''">×</button></div>

  <section v-if="!active" class="panel">
    <div class="report-filter">
      <label>Lokasi<select v-model="newLocation"><option v-for="l in locations" :key="l.id" :value="String(l.id)">{{ l.name }}</option></select></label>
      <label style="flex:1">Catatan<input v-model="newNotes" maxlength="500" placeholder="Opsional, contoh: opname akhir bulan"></label>
      <button class="btn btn-primary" :disabled="saving || !newLocation" @click="start">Mulai Stok Opname</button>
    </div>
    <div class="table-wrap"><table><thead><tr><th>No. Opname</th><th>Lokasi</th><th>Produk</th><th>Mulai</th><th>Status</th><th></th></tr></thead><tbody>
      <tr v-if="loading"><td colspan="6" class="table-empty">Memuat…</td></tr>
      <tr v-else-if="!counts.length"><td colspan="6" class="table-empty">Belum ada stok opname.</td></tr>
      <tr v-for="c in counts" v-else :key="c.id"><td><b>{{ c.count_number }}</b></td><td>{{ c.location?.name }}</td><td>{{ c.items_count }}</td><td>{{ dateTime(c.created_at) }}</td><td><span class="soft-pill" :class="STATUS[c.status]?.[1]">{{ STATUS[c.status]?.[0] || c.status }}</span></td><td><button v-if="c.status === 'draft'" class="btn btn-secondary btn-small" @click="open(c.id)">Lanjutkan</button></td></tr>
    </tbody></table></div>
  </section>

  <section v-else class="panel">
    <div class="panel-head panel-pad"><div><h2>{{ active.count_number }}</h2><p>{{ active.location?.name }} · isi jumlah hitung fisik. Kosongkan jika belum dihitung.</p></div><span class="soft-pill" :class="STATUS[active.status]?.[1]">{{ STATUS[active.status]?.[0] }}</span></div>
    <div v-if="active.status === 'draft'" class="toolbar"><SmartSearchInput :items="active.items" :fields="itemFields" :exact="itemCodes" :label="(i) => i.product?.name" :meta="(i) => `${i.product?.sku || ''} · sistem ${i.system_quantity}`" :aside="(i) => (i.counted === '' || i.counted === null) ? 'belum' : `hitung ${i.counted}`" scan scan-title="Scan untuk menghitung (+1)" :scan-action="countOne" :not-found-text="() => 'Barang ini tidak ada di daftar opname lokasi ini.'" placeholder="Ketik atau scan barang: setiap scan menambah 1" @select="countOne" @not-found="(c) => error = `Kode &quot;${c}&quot; tidak ada di daftar opname.`" /></div>
    <div class="table-wrap"><table><thead><tr><th>Produk</th><th class="align-right">Stok sistem</th><th class="align-right">Hitung fisik</th><th class="align-right">Selisih</th><th>Catatan</th></tr></thead><tbody>
      <tr v-for="i in active.items" :id="`sc-row-${i.id}`" :key="i.id" :class="{ 'row-hit': lastCounted === i.id }"><td><b>{{ i.product?.name }}</b><small class="sub-cell">{{ i.product?.sku }}</small></td><td class="align-right">{{ i.system_quantity }} {{ i.product?.unit }}</td><td class="align-right"><input v-model="i.counted" class="table-input" type="number" min="0" :disabled="active.status !== 'draft'"></td><td class="align-right" :class="diff(i) ? (diff(i) < 0 ? 'text-red' : 'text-green') : 'text-muted'">{{ diff(i) === null ? '—' : (diff(i) > 0 ? '+' : '') + diff(i) }}</td><td><input v-model="i.note" class="table-note-input" placeholder="Wajib jika selisih" :disabled="active.status !== 'draft'"></td></tr>
    </tbody></table></div>
    <div class="closing-footer"><div><small>Produk dihitung</small><b>{{ active.items.filter(i => i.counted !== '' && i.counted !== null).length }} / {{ active.items.length }}</b></div><div class="closing-actions"><button class="btn btn-secondary" @click="active = null">Tutup</button><button v-if="active.status === 'draft'" class="btn btn-secondary danger-text" :disabled="saving" @click="cancel">Batalkan</button><button v-if="active.status === 'draft'" class="btn btn-secondary" :disabled="saving" @click="save">Simpan Hitungan</button><button v-if="active.status === 'draft'" class="btn btn-primary" :disabled="saving" @click="finalize">Finalisasi</button></div></div>
  </section>
</template>

<style scoped>
.row-hit td { background: #fbeef1 !important; transition: background .3s; }
</style>
