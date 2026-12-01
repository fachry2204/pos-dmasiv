<script setup>
import { computed, onMounted, onUnmounted, ref, watch } from 'vue';
import api, { errorMessage, money, unwrapPage } from '../lib/api';
import ReceiptModal from '../components/ReceiptModal.vue';
import SmartSearchInput from '../components/SmartSearchInput.vue';
import { findByCode, smartFilter } from '../lib/smartSearch';
import { listenForHidScanner, scanFeedback } from '../lib/hidScanner';

const props = defineProps({ channel: { type: String, default: 'store' } });
const isEvent = computed(() => props.channel === 'event');
const products = ref([]); const stocks = ref([]); const customers = ref([]); const events = ref([]); const locations = ref([]);
const eventId = ref(''); const search = ref(''); const category = ref('Semua'); const cart = ref([]); const customerId = ref(''); const promotionCode = ref(''); const voucherCode = ref(''); const paymentMethod = ref('cash'); const paidAmount = ref(0); const notes = ref(''); const loading = ref(false); const saving = ref(false); const error = ref(''); const success = ref(null); const receiptSaleId = ref(null);
const selectedEvent = computed(() => events.value.find(e => String(e.id) === String(eventId.value)));
const locationId = computed(() => isEvent.value ? selectedEvent.value?.location_id : locations.value.find(l => l.type === 'main_store')?.id);
const categories = computed(() => ['Semua', ...new Set(products.value.map(p => p.category?.name).filter(Boolean))]);
const stockMap = computed(() => Object.fromEntries(stocks.value.map(row => [row.product_id, Number(row.quantity) - Number(row.reserved_quantity)])));
const productFields = (p) => [p.name, p.sku, p.barcode, p.category?.name];
const productCodes = (p) => [p.barcode, p.sku];
const productMeta = (p) => [p.sku, p.barcode, p.category?.name, `stok ${stockMap.value[p.id] || 0}`].filter(Boolean).join(' · ');
const sellable = computed(() => products.value.filter(p => p.is_active && (category.value === 'Semua' || p.category?.name === category.value) && (stockMap.value[p.id] || 0) > 0));
const filteredProducts = computed(() => smartFilter(sellable.value, search.value, productFields, { exact: productCodes }));
/* ---------- products sold in variants: one tile per group, a picker for colour/size ---------- */
const tiles = computed(() => {
  const out = []; const seen = new Set();
  for (const p of filteredProducts.value) {
    if (!p.parent_id) { out.push({ key: `p${p.id}`, kind: 'single', p }); continue; }
    if (seen.has(p.parent_id)) continue; seen.add(p.parent_id);
    const kids = sellable.value.filter(k => k.parent_id === p.parent_id).sort((a, b) => a.id - b.id);
    const total = products.value.filter(k => k.parent_id === p.parent_id && k.is_active).length;
    out.push({ key: `g${p.parent_id}`, kind: 'group', parentId: p.parent_id, name: p.parent?.name || p.name, unit: p.unit, kids, total, stock: kids.reduce((n, k) => n + (stockMap.value[k.id] || 0), 0) });
  }
  return out;
});
function tilePrice(tile) { const prices = tile.kids.map(productPrice); const lo = Math.min(...prices), hi = Math.max(...prices); return lo === hi ? money(lo) : `${money(lo)} – ${money(hi)}`; }
const picker = ref(null);
const pickerKids = computed(() => picker.value ? products.value.filter(p => p.parent_id === picker.value.parentId && p.is_active).sort((a, b) => a.id - b.id) : []);
const pickerAttrs = computed(() => { const kids = pickerKids.value; return Object.keys(kids[0]?.variant_values || {}).map(name => ({ name, values: [...new Set(kids.map(k => k.variant_values?.[name]).filter(Boolean))] })); });
const pickerMatch = computed(() => picker.value ? pickerKids.value.find(k => pickerAttrs.value.every(a => k.variant_values?.[a.name] === picker.value.selected[a.name])) : null);
const pickerStock = computed(() => pickerMatch.value ? (stockMap.value[pickerMatch.value.id] || 0) : 0);
function chipState(attr, value) {
  const sel = picker.value.selected;
  const available = pickerKids.value.some(k => k.variant_values?.[attr.name] === value && (stockMap.value[k.id] || 0) > 0 && pickerAttrs.value.every(a => a.name === attr.name || !sel[a.name] || k.variant_values?.[a.name] === sel[a.name]));
  return { on: sel[attr.name] === value, off: !available };
}
function pickValue(attr, value) {
  const sel = picker.value.selected;
  const withStock = pickerKids.value.filter(k => k.variant_values?.[attr.name] === value && (stockMap.value[k.id] || 0) > 0);
  const best = withStock.find(k => pickerAttrs.value.every(a => a.name === attr.name || !sel[a.name] || k.variant_values?.[a.name] === sel[a.name])) || withStock[0];
  picker.value.selected = best ? { ...best.variant_values } : { ...sel, [attr.name]: value };
}
function openPicker(tile) { const first = tile.kids[0]; picker.value = { parentId: tile.parentId, name: tile.name, selected: { ...(first?.variant_values || {}) } }; }
function addPicked() { const kid = pickerMatch.value; if (!kid) return; const r = addProduct(kid); if (r.ok) picker.value = null; }
function onNotFound(code) { error.value = `Produk "${code}" tidak ditemukan atau stoknya kosong di lokasi ini.`; }
// Scans look in every active product (not only the selected category) and add straight to the cart.
const scanPool = computed(() => products.value.filter(p => p.is_active));
function scanAdd(product) {
  const r = addProduct(product);
  if (r.ok) search.value = '';
  return r;
}
function addByCode(code) {
  const match = findByCode(scanPool.value, code, productCodes);
  if (!match) { scanFeedback(false); onNotFound(code); return; }
  scanFeedback(scanAdd(match).ok);
}
let stopHid = null;
onMounted(() => { stopHid = listenForHidScanner(addByCode); });
onUnmounted(() => stopHid?.());
const cartCount = computed(() => cart.value.reduce((sum, line) => sum + line.quantity, 0));
const subtotal = computed(() => cart.value.reduce((sum, line) => sum + line.quantity * Number(isEvent.value && line.product.event_price ? line.product.event_price : line.product.selling_price), 0));
const customer = computed(() => customers.value.find(c => String(c.id) === String(customerId.value)));
const memberDiscountEstimate = computed(() => customer.value?.is_member ? subtotal.value * Number(customer.value.membership_tier?.discount_percent || 0) / 100 : 0);
const quote = ref(null); const quoteError = ref(''); const quoting = ref(false); let quoteTimer = null; let quoteSeq = 0;
const localEstimate = computed(() => Math.max(0, subtotal.value - memberDiscountEstimate.value));
const totalEstimate = computed(() => quote.value ? Number(quote.value.grand_total) : localEstimate.value);
const cartPayload = () => ({
  channel: props.channel,
  event_id: isEvent.value ? Number(eventId.value) : null,
  customer_id: customerId.value ? Number(customerId.value) : null,
  promotion_code: promotionCode.value || null,
  voucher_code: voucherCode.value || null,
  items: cart.value.map(line => ({ product_id: line.product.id, quantity: line.quantity })),
});
async function refreshQuote() {
  const seq = ++quoteSeq;
  if (!cart.value.length || (isEvent.value && !eventId.value)) { quote.value = null; quoteError.value = ''; quoting.value = false; return; }
  quoting.value = true;
  try {
    const { data } = await api.post('/sales/quote', cartPayload());
    if (seq === quoteSeq) { quote.value = data; quoteError.value = ''; }
  } catch (quoteFailure) {
    if (seq === quoteSeq) { quote.value = null; quoteError.value = errorMessage(quoteFailure); }
  } finally {
    if (seq === quoteSeq) quoting.value = false;
  }
}
function scheduleQuote() { quote.value = null; clearTimeout(quoteTimer); quoteTimer = setTimeout(refreshQuote, 350); }
watch([cart, customerId, promotionCode, voucherCode, eventId], scheduleQuote, { deep: true });
const productPrice = (p) => Number(isEvent.value && p.event_price ? p.event_price : p.selling_price);
async function loadBase() {
  loading.value = true;
  error.value = '';
  try {
    const [p, c, e, l] = await Promise.all([
      api.get('/products', { params: { per_page: 500 } }),
      api.get('/customers', { params: { per_page: 100 } }),
      isEvent.value ? api.get('/events', { params: { status: 'active', per_page: 100 } }) : Promise.resolve({ data: [] }),
      api.get('/inventory/locations'),
    ]);
    products.value = unwrapPage(p);
    customers.value = unwrapPage(c);
    events.value = unwrapPage(e);
    locations.value = unwrapPage(l);
    if (isEvent.value && !eventId.value) eventId.value = String(events.value[0]?.id || '');
    await loadStocks();
  } catch (loadError) {
    error.value = errorMessage(loadError);
  } finally {
    loading.value = false;
  }
}
async function loadStocks() {
  if (!locationId.value) { stocks.value = []; return; }
  try {
    const { data } = await api.get('/inventory/summary', { params: { location_id: locationId.value, per_page: 500 } });
    stocks.value = unwrapPage({ data });
  } catch (loadError) {
    error.value = errorMessage(loadError);
  }
}
watch([eventId], loadStocks);
function addProduct(product) {
  const current = cart.value.find(line => line.product.id === product.id);
  const available = stockMap.value[product.id] || 0;
  if (available < 1) { error.value = `Stok ${product.name} kosong di lokasi ini.`; return { ok: false, text: 'Stok kosong di lokasi ini — tidak ditambahkan.' }; }
  if (current) {
    if (current.quantity >= available) { error.value = `Stok ${product.name} tidak mencukupi.`; return { ok: false, text: `Stok tinggal ${available} — sudah semua di keranjang.` }; }
    current.quantity += 1;
  } else cart.value.push({ product, quantity: 1 });
  error.value = '';
  const qty = current ? current.quantity : 1;
  return { ok: true, text: `Masuk keranjang · jumlah ${qty} · ${money(productPrice(product))}` };
}
function addSearchedProduct() { const term = search.value.trim().toLowerCase(); if (!term) return; const match = products.value.find(p => p.is_active && [p.barcode, p.sku].some(value => value && String(value).toLowerCase() === term)); if (match && (stockMap.value[match.id] || 0) > 0) { addProduct(match); search.value = ''; return; } error.value = 'Barcode / SKU tidak ditemukan atau stok lokasi ini kosong.'; }
function setQty(line, value) { const available = stockMap.value[line.product.id] || 0; line.quantity = Math.max(1, Math.min(Number(value) || 1, available)); }
function removeLine(id) { cart.value = cart.value.filter(line => line.product.id !== id); }
async function checkout() {
  if (!cart.value.length) { error.value = 'Keranjang masih kosong.'; return; }
  if (isEvent.value && !eventId.value) { error.value = 'Pilih event yang aktif terlebih dahulu.'; return; }
  saving.value = true;
  error.value = '';
  try {
    clearTimeout(quoteTimer);
    await refreshQuote();
    if (quoteError.value) { error.value = quoteError.value; return; }
    const amount = paymentMethod.value === 'cash' ? Math.max(Number(paidAmount.value || totalEstimate.value), totalEstimate.value) : totalEstimate.value;
    const { data } = await api.post('/sales', {
      ...cartPayload(),
      idempotency_key: `POS-${crypto.randomUUID()}`,
      notes: notes.value || null,
      payments: [{ method: paymentMethod.value, amount }],
    });
    success.value = data;
    receiptSaleId.value = data.id;
    cart.value = [];
    customerId.value = '';
    promotionCode.value = '';
    voucherCode.value = '';
    notes.value = '';
    paidAmount.value = 0;
    await loadStocks();
  } catch (checkoutError) {
    error.value = errorMessage(checkoutError);
  } finally {
    saving.value = false;
  }
}
onMounted(loadBase);
</script>

<template>
  <div class="page-head pos-page-head"><div><span class="eyebrow">POINT OF SALE / {{ isEvent ? 'EVENT SALES' : 'STORE SALES' }}</span><h1>{{ isEvent ? 'Kasir Event' : 'Kasir Toko' }}</h1><p>{{ isEvent ? 'Penjualan sales lapangan hanya memakai stok event yang dipilih.' : 'Transaksi langsung dari persediaan toko utama.' }}</p></div><span class="pos-channel-badge" :class="isEvent ? 'badge-event' : 'badge-store'">{{ isEvent ? '⌂ Lokasi event' : '▣ Toko utama' }}</span></div>
  <div v-if="error" class="alert alert-error">{{ error }} <button @click="error = ''">×</button></div>
  <div v-if="success" class="checkout-success"><div class="success-check">✓</div><div><b>Transaksi berhasil disimpan</b><p>{{ success.sale_number }} · {{ money(success.grand_total) }} · {{ success.points_earned || 0 }} poin didapat</p></div><button class="btn btn-primary" @click="receiptSaleId = success.id">Cetak struk</button><button class="btn btn-secondary" @click="success = null">Tutup</button></div>
  <div class="pos-layout"><section class="pos-products panel"><div class="pos-context" v-if="isEvent"><label>Event aktif<select v-model="eventId"><option value="">Pilih event</option><option v-for="event in events" :key="event.id" :value="String(event.id)">{{ event.name }} — {{ event.event_code }}</option></select></label><div v-if="!events.length" class="alert alert-warning">Belum ada event aktif. Aktifkan event dan pastikan stok sudah diterima.</div></div><div class="product-search-row"><SmartSearchInput v-model="search" :items="scanPool" :fields="productFields" :exact="productCodes" :scan-action="scanAdd" :not-found-text="() => 'Kode belum terdaftar. Buat barcode di menu Cetak Label.'" :meta="productMeta" :aside="p => money(productPrice(p))" scan scan-title="Scan produk ke keranjang" placeholder="Cari nama, SKU, barcode… atau scan" @select="addProduct" @not-found="onNotFound" /><select v-model="category" class="select-control"><option v-for="item in categories" :key="item">{{ item }}</option></select></div><div class="product-grid-pos"><template v-for="tile in tiles" :key="tile.key"><button v-if="tile.kind === 'single'" class="pos-product" @click="addProduct(tile.p)"><div class="pos-product-art">{{ tile.p.name.slice(0,1).toUpperCase() }}</div><div class="pos-product-body"><b>{{ tile.p.name }}</b><small>{{ tile.p.sku }} · {{ stockMap[tile.p.id] }} {{ tile.p.unit }}</small><strong>{{ money(productPrice(tile.p)) }}</strong></div><span class="add-product">＋</span></button><button v-else class="pos-product pos-group" @click="openPicker(tile)"><div class="pos-product-art">{{ tile.name.slice(0,1).toUpperCase() }}</div><div class="pos-product-body"><b>{{ tile.name }}</b><small>{{ tile.total }} varian · stok {{ tile.stock }} {{ tile.unit }}</small><strong>{{ tilePrice(tile) }}</strong></div><span class="variant-badge">{{ tile.total }} varian</span></button></template><div v-if="!tiles.length" class="empty-state pos-empty">{{ loading ? 'Memuat produk…' : 'Tidak ada produk dengan stok tersedia di lokasi ini.' }}</div></div></section>
    <aside class="pos-cart panel"><div class="cart-header"><div><h2>Keranjang</h2><p>{{ cartCount }} item dipilih</p></div><button class="text-button danger-text" @click="cart = []" :disabled="!cart.length">Hapus semua</button></div><div class="cart-lines"><div v-for="line in cart" :key="line.product.id" class="cart-line"><div class="cart-line-thumb">{{ line.product.name.slice(0,1).toUpperCase() }}</div><div class="cart-line-main"><b>{{ line.product.name }}</b><small>{{ money(productPrice(line.product)) }} / {{ line.product.unit }}</small><div class="quantity-control"><button @click="setQty(line, line.quantity - 1)">−</button><input :value="line.quantity" type="number" min="1" :max="stockMap[line.product.id]" @change="setQty(line, $event.target.value)"><button @click="setQty(line, line.quantity + 1)">＋</button></div></div><div class="cart-line-total"><b>{{ money(productPrice(line.product) * line.quantity) }}</b><button @click="removeLine(line.product.id)">×</button></div></div><div v-if="!cart.length" class="cart-empty"><div>▣</div><b>Keranjang masih kosong</b><span>Pilih produk untuk memulai transaksi.</span></div></div>
      <div class="cart-checkout"><label>Pelanggan / Member<select v-model="customerId"><option value="">Pelanggan umum</option><option v-for="c in customers" :key="c.id" :value="String(c.id)">{{ c.name }}{{ c.is_member ? ` · ${c.membership_tier?.name || 'Member'}` : '' }}</option></select></label><div v-if="customer?.is_member" class="member-benefit"><span>✦ {{ customer.membership_tier?.name || 'Member' }}</span><b>Diskon {{ customer.membership_tier?.discount_percent || 0 }}%</b></div><div class="promo-fields"><input v-model="promotionCode" placeholder="Kode promo"><input v-model="voucherCode" placeholder="Kode voucher"></div><div class="cart-totals"><div><span>Subtotal</span><b>{{ money(subtotal) }}</b></div><template v-if="quote"><div v-if="Number(quote.membership_discount_amount)"><span>Diskon member</span><b class="discount-value">-{{ money(quote.membership_discount_amount) }}</b></div><div v-if="Number(quote.promotion_discount_amount)"><span>Diskon promo{{ quote.voucher_code ? ` (${quote.voucher_code})` : (quote.promotion_code ? ` (${quote.promotion_code})` : '') }}</span><b class="discount-value">-{{ money(quote.promotion_discount_amount) }}</b></div></template><div v-else-if="memberDiscountEstimate"><span>Estimasi diskon member</span><b class="discount-value">-{{ money(memberDiscountEstimate) }}</b></div><div v-if="quoteError" class="alert alert-warning">{{ quoteError }}</div><div class="grand-total"><span>{{ quote ? 'Total' : (quoting ? 'Menghitung total…' : 'Total estimasi') }}</span><strong>{{ money(totalEstimate) }}</strong></div></div><label>Metode pembayaran<select v-model="paymentMethod"><option value="cash">Tunai</option><option value="qris">QRIS</option><option value="transfer">Transfer bank</option><option value="debit">Kartu debit</option><option value="credit">Kartu kredit</option></select></label><label>{{ paymentMethod === 'cash' ? 'Jumlah tunai diterima' : 'Jumlah pembayaran' }}<input :value="paymentMethod === 'cash' ? (paidAmount || totalEstimate) : totalEstimate" type="number" min="0" :placeholder="String(Math.ceil(totalEstimate))" :disabled="paymentMethod !== 'cash'" @input="paidAmount = Number($event.target.value)"></label><button class="btn btn-primary btn-full checkout-button" :disabled="saving || quoting || !cart.length || (isEvent && !eventId)" @click="checkout">{{ saving ? 'Memproses transaksi…' : `Bayar ${money(totalEstimate)} →` }}</button><small class="checkout-note">Harga, diskon, validasi stok, dan perhitungan akhir divalidasi ulang oleh server.</small></div>
    </aside>
  </div>
  <div v-if="picker" class="modal-backdrop" @click.self="picker = null"><section class="modal-card modal-small variant-picker"><div class="modal-head"><div><span class="eyebrow">PILIH VARIAN</span><h2>{{ picker.name }}</h2></div><button class="icon-action" @click="picker = null">×</button></div>
    <div v-for="attr in pickerAttrs" :key="attr.name" class="picker-attr"><label>{{ attr.name }}</label><div class="picker-chips"><button v-for="value in attr.values" :key="value" type="button" class="picker-chip" :class="{ on: chipState(attr, value).on, off: chipState(attr, value).off }" @click="pickValue(attr, value)">{{ value }}</button></div></div>
    <div class="picker-card"><div v-if="pickerMatch"><b>{{ pickerMatch.variant_label }}</b><small>{{ pickerMatch.sku }} · stok <span :class="pickerStock <= 0 ? 'text-red' : pickerStock <= Number(pickerMatch.low_stock_threshold || 0) ? 'text-amber' : ''">{{ pickerStock }}</span></small></div><div v-else><b>Kombinasi tidak tersedia</b><small>Pilih ukuran/warna lain.</small></div><strong v-if="pickerMatch">{{ money(productPrice(pickerMatch)) }}</strong></div>
    <div class="modal-actions"><button type="button" class="btn btn-secondary" @click="picker = null">Batal</button><button type="button" class="btn btn-primary" :disabled="!pickerMatch || pickerStock < 1" @click="addPicked">Tambah ke keranjang</button></div>
    <p class="helper-text">Scan barcode varian langsung memasukkannya ke keranjang tanpa memilih lagi.</p></section></div>
  <ReceiptModal v-if="receiptSaleId" :sale-id="receiptSaleId" @close="receiptSaleId = null" />
</template>
