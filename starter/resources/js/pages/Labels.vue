<script setup>
import { computed, onMounted, ref, watch } from 'vue';
import QRCode from 'qrcode';
import api, { errorMessage, money, unwrapPage } from '../lib/api';
import { smartFilter } from '../lib/smartSearch';
import BarcodeSvg from '../components/BarcodeSvg.vue';

const SIZES = {
  a4: { label: 'A4 · 40 label (5×8)', page: 'A4', w: '38mm', h: '33.8mm', perPage: 40, cols: 5 },
  t5030: { label: 'Thermal 50×30 mm', page: '50mm 30mm', w: '50mm', h: '30mm', perPage: 1, cols: 1 },
  t4020: { label: 'Thermal 40×20 mm', page: '40mm 20mm', w: '40mm', h: '20mm', perPage: 1, cols: 1 },
};
const products = ref([]); const loading = ref(false); const error = ref(''); const notice = ref(''); const generating = ref(false);
const search = ref(''); const selected = ref({}); // id -> qty
const size = ref('a4'); const show = ref({ name: true, price: true, sku: false, qr: false });
const qrCache = ref({});

const shown = computed(() => smartFilter(products.value.filter((p) => p.is_active), search.value, (p) => [p.name, p.sku, p.barcode, p.category?.name], { exact: (p) => [p.barcode, p.sku] }));
const chosen = computed(() => products.value.filter((p) => selected.value[p.id] > 0));
const missing = computed(() => chosen.value.filter((p) => !p.barcode));
const labels = computed(() => chosen.value.flatMap((p) => Array.from({ length: Math.min(500, selected.value[p.id] || 0) }, () => p)));
const codeOf = (p) => p.barcode || p.sku;
const total = computed(() => labels.value.length);
const s = computed(() => SIZES[size.value]);

async function load() {
  loading.value = true; error.value = '';
  try { products.value = unwrapPage(await api.get('/products', { params: { per_page: 500 } })); }
  catch (e) { error.value = errorMessage(e); } finally { loading.value = false; }
}
function toggle(p) { selected.value = { ...selected.value, [p.id]: selected.value[p.id] ? 0 : 1 }; }
function setQty(p, v) { selected.value = { ...selected.value, [p.id]: Math.max(0, Math.min(500, Number(v) || 0)) }; }
function selectAllShown() { const next = { ...selected.value }; shown.value.forEach((p) => { if (!next[p.id]) next[p.id] = 1; }); selected.value = next; }
async function generate() {
  generating.value = true; error.value = '';
  try {
    const { data } = await api.post('/products/generate-barcodes', { product_ids: missing.value.map((p) => p.id) });
    const map = Object.fromEntries(data.assigned.map((a) => [a.id, a.barcode]));
    products.value = products.value.map((p) => (map[p.id] ? { ...p, barcode: map[p.id] } : p));
    notice.value = `${data.assigned.length} produk dibuatkan barcode.`;
  } catch (e) { error.value = errorMessage(e); } finally { generating.value = false; }
}
watch([labels, () => show.value.qr], async () => {
  if (!show.value.qr) return;
  for (const p of chosen.value) {
    const code = codeOf(p);
    if (!qrCache.value[code]) qrCache.value = { ...qrCache.value, [code]: await QRCode.toDataURL(code, { margin: 0, width: 160 }) };
  }
}, { immediate: true });
function print() {
  let style = document.getElementById('label-page-style');
  if (!style) { style = document.createElement('style'); style.id = 'label-page-style'; document.head.appendChild(style); }
  style.textContent = `@page { size: ${s.value.page}; margin: ${size.value === 'a4' ? '8mm 5mm' : '0'}; }`;
  window.print();
}
onMounted(load);
</script>

<template>
  <div class="no-print">
    <div class="page-head"><div><span class="eyebrow">INVENTORY / PRODUK</span><h1>Cetak Label Barcode</h1><p>Produk tanpa barcode dibuatkan kode otomatis (EAN-13 internal toko, awalan 200), lalu dicetak sebagai label tempel.</p></div></div>
    <div v-if="error" class="alert alert-error">{{ error }} <button @click="error = ''">×</button></div>
    <div v-if="notice" class="alert alert-success">{{ notice }} <button @click="notice = ''">×</button></div>
  </div>
  <div class="labels-grid">
    <section class="panel panel-pad no-print">
      <div class="lp-head"><h2>Pilih produk</h2><button class="text-button" @click="selectAllShown">Pilih semua yang tampil</button></div>
      <div class="search-box"><span>⌕</span><input v-model="search" placeholder="Smart search: nama, SKU, barcode…"><button v-if="search" class="icon-action" @click="search = ''">×</button></div>
      <div class="lp-list">
        <p v-if="loading" class="muted-text">Memuat produk…</p>
        <div v-for="p in shown" :key="p.id" class="lp-row" :class="{ on: selected[p.id] > 0 }">
          <label><input type="checkbox" :checked="selected[p.id] > 0" @change="toggle(p)"><span><b>{{ p.name }}</b><span class="soft-pill" :class="p.barcode ? 'pill-green' : 'pill-amber'">{{ p.barcode || 'Belum ada barcode' }}</span></span></label>
          <input class="table-input" type="number" min="0" max="500" :value="selected[p.id] || 0" @input="setQty(p, $event.target.value)" title="Jumlah label">
        </div>
      </div>
      <button v-if="missing.length" class="btn btn-secondary btn-full" :disabled="generating" @click="generate">{{ generating ? 'Membuat…' : `⚙ Buatkan barcode untuk ${missing.length} produk tanpa barcode` }}</button>
      <p v-if="missing.length" class="helper-text">Tanpa barcode, label memakai SKU (Code 128) dan tetap bisa di-scan di kasir.</p>
      <h2 class="mt">Ukuran label</h2>
      <div class="quick-range"><button v-for="(v, k) in SIZES" :key="k" :class="{ active: size === k }" @click="size = k">{{ v.label }}</button></div>
      <h2 class="mt">Isi label</h2>
      <div class="quick-range"><button :class="{ active: show.name }" @click="show.name = !show.name">Nama</button><button :class="{ active: show.price }" @click="show.price = !show.price">Harga</button><button :class="{ active: show.sku }" @click="show.sku = !show.sku">SKU</button><button :class="{ active: show.qr }" @click="show.qr = !show.qr">QR Code</button></div>
      <button class="btn btn-primary btn-full mt" :disabled="!total" @click="print">🖨 Cetak {{ total }} label</button>
    </section>
    <section class="panel panel-pad preview">
      <h2 class="no-print">Pratinjau</h2>
      <p v-if="!total" class="muted-text no-print">Pilih produk dan jumlah label untuk melihat pratinjau.</p>
      <div class="sheet" :class="`sheet-${size}`" :style="{ '--lw': s.w, '--lh': s.h, '--cols': s.cols }">
        <div v-for="(p, i) in labels" :key="i" class="lbl">
          <b v-if="show.name" class="lbl-name">{{ p.name }}</b>
          <div class="lbl-code"><img v-if="show.qr && qrCache[codeOf(p)]" :src="qrCache[codeOf(p)]" alt="" class="lbl-qr"><BarcodeSvg :value="codeOf(p)" :height="size === 't4020' ? 22 : 34" :width="size === 'a4' ? 1.2 : 1.4" :font-size="size === 't4020' ? 9 : 10" /></div>
          <span v-if="show.sku" class="lbl-sku">{{ p.sku }}</span>
          <span v-if="show.price" class="lbl-price">{{ money(p.selling_price) }}</span>
        </div>
      </div>
    </section>
  </div>
</template>

<style scoped>
.labels-grid { display: grid; grid-template-columns: 420px minmax(0, 1fr); gap: 18px; align-items: start; }
.lp-head { display: flex; justify-content: space-between; align-items: center; margin-bottom: 10px; }
h2 { font-size: 16px; margin: 0 0 10px; color: #24181a; } .mt { margin-top: 18px; }
.lp-list { max-height: 330px; overflow: auto; margin: 12px 0; border: 1px solid #efe6e7; border-radius: 14px; }
.lp-row { display: flex; justify-content: space-between; align-items: center; gap: 10px; padding: 10px 12px; border-bottom: 1px solid #f5eef0; }
.lp-row:last-child { border-bottom: 0; } .lp-row.on { background: #fffafb; }
.lp-row label { flex: 1; min-width: 0; } .lp-row label > span { display: grid; gap: 4px; } .lp-row b { color: #24181a; font-size: 13.5px; }
.lp-row .soft-pill { justify-self: start; font-family: monospace; }
.sheet { display: grid; grid-template-columns: repeat(auto-fill, minmax(150px, 1fr)); gap: 12px; background: #fff; border: 1px dashed #d9c9cc; border-radius: 12px; padding: 14px; }
.lbl { border: 1px solid #e9e1e2; border-radius: 8px; padding: 6px 6px 5px; text-align: center; display: flex; flex-direction: column; justify-content: center; gap: 2px; overflow: hidden; background: #fff; }
.lbl-name { font-size: 11px; color: #24181a; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.lbl-code { display: flex; align-items: center; justify-content: center; gap: 4px; }
.lbl-qr { width: 34px; height: 34px; }
.lbl-sku { font-size: 9px; color: #6f6366; font-family: monospace; }
.lbl-price { font-size: 12px; font-weight: 800; color: #9b1230; }
@media (max-width: 1000px) { .labels-grid { grid-template-columns: 1fr; } }
@media print {
  .labels-grid { display: block; }
  .preview { border: 0 !important; box-shadow: none !important; padding: 0 !important; }
  .sheet { border: 0; padding: 0; border-radius: 0; gap: 0; }
  .sheet-a4 { grid-template-columns: repeat(var(--cols), var(--lw)); }
  .sheet-a4 .lbl { width: var(--lw); height: var(--lh); border: 0; border-radius: 0; break-inside: avoid; }
  .sheet-t5030, .sheet-t4020 { display: block; }
  .sheet-t5030 .lbl, .sheet-t4020 .lbl { width: var(--lw); height: var(--lh); border: 0; border-radius: 0; break-after: page; padding: 1.5mm; }
}
</style>
