<script setup>
import { computed, onMounted, ref } from 'vue';
import api, { dateOnly, errorMessage, money, unwrapPage } from '../lib/api';
import SmartSearchInput from '../components/SmartSearchInput.vue';

const purchases = ref([]); const suppliers = ref([]); const products = ref([]); const locations = ref([]);
const loading = ref(false); const saving = ref(false); const error = ref(''); const notice = ref(''); const statusFilter = ref('');
const modal = ref(false); const detail = ref(null);
const today = () => new Date().toLocaleDateString('en-CA');
const blank = () => ({ supplier_id: '', location_id: locations.value.find(l => l.type === 'main_store')?.id || '', supplier_invoice_number: '', purchase_date: today(), due_date: '', discount_amount: 0, notes: '', update_cost_price: true, items: [] });
const form = ref(blank()); const pick = ref({ product_id: '', quantity: 1, unit_cost: 0 });
const storeLocations = computed(() => locations.value.filter(l => l.type === 'main_store'));
const subtotal = computed(() => form.value.items.reduce((s, i) => s + i.quantity * Number(i.unit_cost || 0), 0));
const grandTotal = computed(() => Math.max(0, subtotal.value - Number(form.value.discount_amount || 0)));
const statusInfo = { draft: ['Draft', 'pill-amber'], received: ['Diterima', 'pill-green'], cancelled: ['Dibatalkan', 'pill-gray'] };
const product = (id) => products.value.find(p => p.id === Number(id));

async function load() {
  loading.value = true; error.value = '';
  try {
    const [pu, su, pr, lo] = await Promise.all([
      api.get('/purchases', { params: { status: statusFilter.value || undefined, per_page: 100 } }),
      api.get('/suppliers', { params: { active_only: 1, per_page: 200 } }),
      api.get('/products', { params: { per_page: 500 } }),
      api.get('/inventory/locations'),
    ]);
    purchases.value = unwrapPage(pu); suppliers.value = unwrapPage(su); products.value = unwrapPage(pr).filter(p => p.is_active); locations.value = unwrapPage(lo);
  } catch (e) { error.value = errorMessage(e); } finally { loading.value = false; }
}
function openCreate() { form.value = blank(); pick.value = { product_id: '', quantity: 1, unit_cost: 0 }; error.value = ''; modal.value = true; }
function onPickProduct() { const p = product(pick.value.product_id); if (p) pick.value.unit_cost = Number(p.cost_price || 0); }
function scanAddLine(p) { pick.value.product_id = p.id; onPickProduct(); addLine(); const line = form.value.items.find(i => i.product_id === p.id); return { ok: true, text: `Ditambahkan · total ${line?.quantity || 1} unit` }; }
function addLine() {
  const p = product(pick.value.product_id); if (!p || pick.value.quantity < 1) return;
  const existing = form.value.items.find(i => i.product_id === p.id);
  if (existing) { existing.quantity += Number(pick.value.quantity); existing.unit_cost = Number(pick.value.unit_cost); }
  else form.value.items.push({ product_id: p.id, quantity: Number(pick.value.quantity), unit_cost: Number(pick.value.unit_cost) });
  pick.value = { product_id: '', quantity: 1, unit_cost: 0 };
}
async function save(receiveNow) {
  if (!form.value.items.length) { error.value = 'Tambahkan minimal satu barang.'; return; }
  if (receiveNow && !confirm(`Terima barang sekarang? Stok akan bertambah${form.value.update_cost_price ? ' dan harga modal diperbarui (rata-rata tertimbang)' : ''}.`)) return;
  saving.value = true; error.value = '';
  try {
    const { data } = await api.post('/purchases', {
      ...form.value, due_date: form.value.due_date || null, supplier_id: Number(form.value.supplier_id), location_id: Number(form.value.location_id),
      discount_amount: Number(form.value.discount_amount || 0), receive_now: receiveNow,
      idempotency_key: `PB-${crypto.randomUUID()}`,
    });
    notice.value = receiveNow ? `Barang masuk ${data.purchase_number} diterima. Stok sudah bertambah.` : `Draft ${data.purchase_number} disimpan.`;
    modal.value = false; await load();
  } catch (e) { error.value = errorMessage(e); } finally { saving.value = false; }
}
async function openDetail(row) { try { detail.value = (await api.get(`/purchases/${row.id}`)).data; } catch (e) { error.value = errorMessage(e); } }
async function receive(row) {
  if (!confirm(`Terima barang ${row.purchase_number}? Stok akan bertambah dan harga modal diperbarui.`)) return;
  try { await api.post(`/purchases/${row.id}/receive`); notice.value = `${row.purchase_number} diterima.`; detail.value = null; await load(); } catch (e) { error.value = errorMessage(e); }
}
/* Retur ke supplier */
const returnLines = ref({}); const returnReason = ref(''); const returnSaving = ref(false); const showReturn = ref(false);
function openReturn() { showReturn.value = true; returnLines.value = Object.fromEntries((detail.value.items || []).map(i => [i.id, 0])); returnReason.value = ''; }
const returnLeft = (item) => Number(item.quantity) - Number(item.returned_quantity || 0);
async function submitReturn() {
  returnSaving.value = true; error.value = '';
  try {
    const items = Object.entries(returnLines.value).filter(([, q]) => Number(q) > 0).map(([id, q]) => ({ purchase_item_id: Number(id), quantity: Number(q) }));
    const { data } = await api.post(`/purchases/${detail.value.id}/returns`, { reason: returnReason.value, items });
    notice.value = `Retur ${money(data.amount)} tercatat. Stok keluar dan hutang supplier berkurang.`;
    showReturn.value = false; detail.value = (await api.get(`/purchases/${detail.value.id}`)).data; await load();
  } catch (e) { error.value = errorMessage(e); } finally { returnSaving.value = false; }
}
async function cancel(row) {
  if (!confirm(`Batalkan draft ${row.purchase_number}?`)) return;
  try { await api.post(`/purchases/${row.id}/cancel`); notice.value = `${row.purchase_number} dibatalkan.`; detail.value = null; await load(); } catch (e) { error.value = errorMessage(e); }
}
onMounted(load);
</script>

<template>
  <div class="page-head"><div><span class="eyebrow">INVENTORY / PEMBELIAN</span><h1>Barang Masuk</h1><p>Catat pembelian dari supplier. Stok bertambah dan harga modal diperbarui saat barang diterima.</p></div><button class="btn btn-primary" @click="openCreate">＋ Catat Barang Masuk</button></div>
  <div v-if="error && !modal" class="alert alert-error">{{ error }} <button @click="error = ''">×</button></div><div v-if="notice" class="alert alert-success">{{ notice }} <button @click="notice = ''">×</button></div>
  <div class="workflow-banner"><div class="workflow-step done"><span>1</span><div><b>Catat faktur supplier</b><small>Barang, qty, harga beli</small></div></div><div class="workflow-line"></div><div class="workflow-step current"><span>2</span><div><b>Cek fisik barang</b><small>Simpan draft bila belum datang</small></div></div><div class="workflow-line"></div><div class="workflow-step"><span>3</span><div><b>Terima barang</b><small>Stok & harga modal diperbarui</small></div></div></div>
  <section class="panel"><div class="toolbar"><select v-model="statusFilter" class="select-control" @change="load"><option value="">Semua status</option><option value="draft">Draft</option><option value="received">Diterima</option><option value="cancelled">Dibatalkan</option></select><div class="toolbar-spacer"></div><span class="muted-count">{{ purchases.length }} dokumen</span></div>
    <div class="table-wrap"><table><thead><tr><th>No. Pembelian</th><th>Tanggal</th><th>Supplier</th><th>No. Faktur</th><th>Item</th><th class="align-right">Total</th><th>Status</th><th></th></tr></thead><tbody>
      <tr v-if="loading"><td colspan="8" class="table-empty">Memuat data barang masuk…</td></tr>
      <tr v-else-if="!purchases.length"><td colspan="8" class="table-empty">Belum ada barang masuk. Tambahkan supplier lalu catat pembelian pertama.</td></tr>
      <tr v-for="row in purchases" v-else :key="row.id"><td><b>{{ row.purchase_number }}</b><small class="sub-cell">oleh {{ row.creator?.name || '—' }}</small></td><td>{{ dateOnly(row.purchase_date) }}</td><td>{{ row.supplier?.name || '—' }}</td><td>{{ row.supplier_invoice_number || '—' }}</td><td>{{ row.items_count }} jenis</td><td class="align-right strong-cell">{{ money(row.grand_total) }}</td><td><span class="soft-pill" :class="statusInfo[row.status]?.[1]">{{ statusInfo[row.status]?.[0] || row.status }}</span></td><td><div class="row-actions"><button class="btn btn-secondary btn-small" @click="openDetail(row)">Detail</button><button v-if="row.status === 'draft'" class="btn btn-primary btn-small" @click="receive(row)">Terima</button></div></td></tr>
    </tbody></table></div>
  </section>

  <div v-if="modal" class="modal-backdrop" @click.self="modal = false"><section class="modal-card"><div class="modal-head"><div><span class="eyebrow">PEMBELIAN SUPPLIER</span><h2>Catat Barang Masuk</h2></div><button class="icon-action" @click="modal = false">×</button></div>
    <div v-if="error" class="alert alert-error">{{ error }}</div>
    <div v-if="!suppliers.length" class="alert alert-warning">Belum ada supplier aktif. Tambahkan dulu di menu Supplier.</div>
    <form @submit.prevent="save(true)"><div class="form-grid">
      <label>Supplier<select v-model="form.supplier_id" required><option value="">Pilih supplier</option><option v-for="s in suppliers" :key="s.id" :value="s.id">{{ s.name }}</option></select></label>
      <label>Diterima di<select v-model="form.location_id" required><option v-for="l in storeLocations" :key="l.id" :value="l.id">{{ l.name }}</option></select></label>
      <label>No. faktur supplier<input v-model="form.supplier_invoice_number" maxlength="80" placeholder="Opsional"></label>
      <label>Tanggal faktur<input v-model="form.purchase_date" type="date" :max="today()" required></label>
      <label>Jatuh tempo<input v-model="form.due_date" type="date" :min="form.purchase_date" placeholder="Kosongkan jika tunai"></label>
    </div>
    <div class="form-divider"></div><p class="section-subtitle">Barang</p>
    <div class="add-line"><SmartSearchInput :items="products" :fields="(p) => [p.name, p.sku, p.barcode, p.category?.name]" :exact="(p) => [p.barcode, p.sku]" :meta="(p) => [p.sku, p.barcode].filter(Boolean).join(' · ')" scan scan-title="Scan barang masuk" placeholder="Ketik atau scan produk untuk menambah…" @select="(p) => { pick.product_id = p.id; onPickProduct(); addLine(); }" :scan-action="scanAddLine" /><input v-model.number="pick.quantity" type="number" min="1" style="width:80px" title="Qty"><input v-model.number="pick.unit_cost" type="number" min="0" style="width:120px" title="Harga beli per unit"><button type="button" class="btn btn-secondary" @click="addLine">Tambah</button></div>
    <div class="table-wrap" v-if="form.items.length"><table><thead><tr><th>Produk</th><th class="align-right">Qty</th><th class="align-right">Harga beli / unit</th><th class="align-right">Modal saat ini</th><th class="align-right">Jumlah</th><th></th></tr></thead><tbody>
      <tr v-for="item in form.items" :key="item.product_id"><td><b>{{ product(item.product_id)?.name }}</b></td><td class="align-right"><input v-model.number="item.quantity" class="table-input" type="number" min="1"></td><td class="align-right"><input v-model.number="item.unit_cost" class="table-input" style="width:110px" type="number" min="0"></td><td class="align-right" :class="Number(item.unit_cost) > Number(product(item.product_id)?.cost_price) ? 'text-red' : 'text-muted'">{{ money(product(item.product_id)?.cost_price) }}</td><td class="align-right">{{ money(item.quantity * item.unit_cost) }}</td><td><button type="button" class="remove-line" @click="form.items = form.items.filter(i => i !== item)">×</button></td></tr>
    </tbody></table></div>
    <div class="form-grid" style="margin-top:13px">
      <label>Diskon faktur (Rp)<input v-model.number="form.discount_amount" type="number" min="0"></label>
      <div class="cart-totals"><div><span>Subtotal</span><b>{{ money(subtotal) }}</b></div><div class="grand-total"><span>Total faktur</span><strong>{{ money(grandTotal) }}</strong></div></div>
      <label class="field-span-2">Catatan<textarea v-model="form.notes" rows="2"></textarea></label>
      <label class="field-span-2" style="flex-direction:row;align-items:center;gap:8px"><input v-model="form.update_cost_price" type="checkbox"> Perbarui harga modal produk (rata-rata tertimbang stok lama + barang masuk)</label>
      <div class="modal-actions field-span-2"><button type="button" class="btn btn-secondary" @click="modal = false">Batal</button><button type="button" class="btn btn-secondary" :disabled="saving" @click="save(false)">Simpan Draft</button><button class="btn btn-primary" :disabled="saving || !suppliers.length">{{ saving ? 'Menyimpan…' : 'Simpan & Terima Barang' }}</button></div>
    </div></form>
  </section></div>

  <div v-if="detail" class="modal-backdrop" @click.self="detail = null"><section class="modal-card"><div class="modal-head"><div><span class="eyebrow">{{ statusInfo[detail.status]?.[0] }}</span><h2>{{ detail.purchase_number }}</h2><small class="sub-cell">{{ detail.supplier?.name }} · faktur {{ detail.supplier_invoice_number || '—' }} · {{ dateOnly(detail.purchase_date) }}</small></div><button class="icon-action" @click="detail = null">×</button></div>
    <div class="table-wrap"><table><thead><tr><th>Produk</th><th class="align-right">Qty</th><th class="align-right">Harga beli</th><th class="align-right">Jumlah</th></tr></thead><tbody><tr v-for="item in detail.items" :key="item.id"><td><b>{{ item.product?.name }}</b><small class="sub-cell">{{ item.product?.sku }}</small></td><td class="align-right">{{ item.quantity }}</td><td class="align-right">{{ money(item.unit_cost) }}</td><td class="align-right">{{ money(item.line_total) }}</td></tr></tbody></table></div>
    <div class="cart-totals"><div><span>Subtotal</span><b>{{ money(detail.subtotal) }}</b></div><div><span>Diskon faktur</span><b class="discount-value">-{{ money(detail.discount_amount) }}</b></div><div class="grand-total"><span>Total</span><strong>{{ money(detail.grand_total) }}</strong></div></div>
    <p v-if="detail.received_at" class="helper-text">Diterima {{ dateOnly(detail.received_at) }} oleh {{ detail.receiver?.name || '—' }}</p>
    <div v-if="detail.status === 'received' && !showReturn" class="modal-actions"><button class="btn btn-secondary" @click="openReturn">Retur ke Supplier</button></div>
    <div v-if="showReturn" class="form-divider"></div>
    <form v-if="showReturn" @submit.prevent="submitReturn"><p class="section-subtitle">Retur ke supplier</p>
      <div class="table-wrap"><table><thead><tr><th>Produk</th><th class="align-right">Bisa diretur</th><th class="align-right">Jumlah retur</th></tr></thead><tbody><tr v-for="item in detail.items" :key="item.id"><td><b>{{ item.product?.name }}</b></td><td class="align-right">{{ returnLeft(item) }}</td><td class="align-right"><input v-model.number="returnLines[item.id]" class="table-input" type="number" min="0" :max="returnLeft(item)" :disabled="returnLeft(item) < 1"></td></tr></tbody></table></div>
      <label style="display:flex;flex-direction:column;gap:6px;margin-top:12px">Alasan retur<textarea v-model="returnReason" rows="2" required minlength="5" maxlength="500" style="width:100%"></textarea></label>
      <p class="helper-text">Nilai retur dihitung dari harga beli bersih (setelah diskon faktur) dan mengurangi hutang ke supplier.</p>
      <div class="modal-actions"><button type="button" class="btn btn-secondary" @click="showReturn = false">Batal</button><button class="btn btn-primary" :disabled="returnSaving">{{ returnSaving ? 'Memproses…' : 'Kirim Retur' }}</button></div>
    </form>
    <div v-if="detail.status === 'draft'" class="modal-actions"><button class="btn btn-secondary danger-text" @click="cancel(detail)">Batalkan Draft</button><button class="btn btn-primary" @click="receive(detail)">Terima Barang</button></div>
  </section></div>
</template>
