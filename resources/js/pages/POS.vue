<script setup>
import { computed, onMounted, onUnmounted, ref, watch } from 'vue';
import api, { errorMessage, money, unwrapPage } from '../lib/api';
import ReceiptModal from '../components/ReceiptModal.vue';
import {
  createOfflineTransaction,
  getOfflineBootstrap,
  getOfflineCredentials,
  getOfflineSession,
  countPendingOfflineTransactions,
  listOfflineTransactions,
  saveOfflineBootstrap,
} from '../lib/offlineStore';

const props = defineProps({ channel: { type: String, default: 'store' } });
const isEvent = computed(() => props.channel === 'event');
const products = ref([]); const stocks = ref([]); const customers = ref([]); const events = ref([]); const locations = ref([]);
const eventId = ref(''); const search = ref(''); const category = ref('Semua'); const cart = ref([]); const customerId = ref(''); const promotionCode = ref(''); const voucherCode = ref(''); const paymentMethod = ref('cash'); const paidAmount = ref(0); const notes = ref(''); const loading = ref(false); const saving = ref(false); const error = ref(''); const success = ref(null); const receiptSaleId = ref(null);
const offlineMode = ref(false); const offlineBootstrap = ref(null); const pendingCount = ref(0); const offlineReceipt = ref(null); const offlineTransactions = ref([]);
const selectedEvent = computed(() => events.value.find(e => String(e.id) === String(eventId.value)));
const locationId = computed(() => offlineMode.value ? offlineBootstrap.value?.grant?.location?.id : (isEvent.value ? selectedEvent.value?.location_id : locations.value.find(l => l.type === 'main_store')?.id));
const categories = computed(() => ['Semua', ...new Set(products.value.map(p => p.category?.name).filter(Boolean))]);
const stockMap = computed(() => Object.fromEntries(stocks.value.map(row => [row.product_id, Number(row.quantity) - Number(row.reserved_quantity || 0)])));
const filteredProducts = computed(() => products.value.filter(p => p.is_active && (!search.value || `${p.name} ${p.sku} ${p.barcode || ''}`.toLowerCase().includes(search.value.toLowerCase())) && (category.value === 'Semua' || p.category?.name === category.value) && (stockMap.value[p.id] || 0) > 0));
const cartCount = computed(() => cart.value.reduce((sum, line) => sum + line.quantity, 0));
const subtotal = computed(() => cart.value.reduce((sum, line) => sum + line.quantity * Number(isEvent.value && line.product.event_price ? line.product.event_price : line.product.selling_price), 0));
const customer = computed(() => customers.value.find(c => String(c.id) === String(customerId.value)));
const memberDiscountEstimate = computed(() => !offlineMode.value && customer.value?.is_member ? subtotal.value * Number(customer.value.membership_tier?.discount_percent || 0) / 100 : 0);
const totalEstimate = computed(() => Math.max(0, subtotal.value - memberDiscountEstimate.value));
const productPrice = (p) => Number(isEvent.value && p.event_price ? p.event_price : p.selling_price);

async function isApiReachable() {
  if (!navigator.onLine) return false;
  try {
    await api.get('/health', { timeout: 4000 });
    return true;
  } catch {
    return false;
  }
}

async function refreshOfflineBootstrap() {
  const credentials = await getOfflineCredentials();
  if (!credentials?.device_token || !credentials?.grant_token) return;
  const { data } = await api.post('/offline/bootstrap', {
    device_uuid: credentials.device_uuid,
    grant_token: credentials.grant_token,
  }, { headers: { 'X-POS-Device-Token': credentials.device_token } });
  await saveOfflineBootstrap(data);
}

async function refreshOfflineQueue() {
  offlineTransactions.value = await listOfflineTransactions();
  pendingCount.value = await countPendingOfflineTransactions();
}

async function loadOfflineBase() {
  const session = await getOfflineSession();
  if (!session) throw new Error('Perangkat belum memiliki offline grant yang aktif. Hubungkan ke server dan atur perangkat pada menu Perangkat Offline.');
  const bootstrap = session.bootstrap;
  if (isEvent.value && !bootstrap.grant.event) throw new Error('Perangkat ini memiliki grant POS toko, bukan POS event.');
  if (!isEvent.value && bootstrap.grant.event) throw new Error('Perangkat ini memiliki grant untuk event. Buka halaman Kasir Event.');

  offlineMode.value = true;
  paymentMethod.value = 'cash';
  paidAmount.value = 0;
  customerId.value = '';
  promotionCode.value = '';
  voucherCode.value = '';
  offlineBootstrap.value = bootstrap;
  products.value = (bootstrap.catalog || []).map(product => ({
    ...product,
    is_active: true,
    category: null,
  }));
  const offlineProducts = new Map(products.value.map(product => [Number(product.id), product]));
  cart.value = cart.value.map(line => {
    const product = offlineProducts.get(Number(line.product.id));
    if (!product) return null;
    return { product, quantity: Math.min(Number(line.quantity), Number(product.offline_quantity)) };
  }).filter(line => line && line.quantity > 0);
  customers.value = [];
  locations.value = [bootstrap.grant.location];
  events.value = bootstrap.grant.event ? [bootstrap.grant.event] : [];
  eventId.value = bootstrap.grant.event ? String(bootstrap.grant.event.id) : '';
  stocks.value = products.value.map(product => ({
    product_id: product.id,
    quantity: Number(product.offline_quantity),
    reserved_quantity: 0,
  }));
  await refreshOfflineQueue();
}

async function loadBase() {
  loading.value = true;
  error.value = '';
  try {
    if (!await isApiReachable()) {
      await loadOfflineBase();
      return;
    }

    const [p, c, e, l] = await Promise.all([
      api.get('/products', { params: { per_page: 100 } }),
      api.get('/customers', { params: { per_page: 100 } }),
      isEvent.value ? api.get('/events', { params: { status: 'active', per_page: 100 } }) : Promise.resolve({ data: [] }),
      api.get('/inventory/locations'),
    ]);
    offlineMode.value = false;
    offlineBootstrap.value = null;
    products.value = unwrapPage(p);
    customers.value = unwrapPage(c);
    events.value = unwrapPage(e);
    locations.value = unwrapPage(l);
    if (isEvent.value && !eventId.value) eventId.value = String(events.value[0]?.id || '');
    try { await refreshOfflineBootstrap(); } catch { /* A grant is optional for online-only POS devices. */ }
    await loadStocks();
    await refreshOfflineQueue();
  } catch (loadError) {
    try {
      await loadOfflineBase();
      error.value = 'Server tidak dapat dijangkau. POS berjalan dengan katalog dan kuota offline tersimpan.';
    } catch (offlineError) {
      error.value = errorMessage(loadError, offlineError.message);
    }
  } finally {
    loading.value = false;
  }
}

async function loadStocks() {
  if (offlineMode.value) {
    const bootstrap = await getOfflineBootstrap();
    if (bootstrap) {
      offlineBootstrap.value = bootstrap;
      products.value = (bootstrap.catalog || []).map(product => ({ ...product, is_active: true, category: null }));
      stocks.value = products.value.map(product => ({
        product_id: product.id,
        quantity: Number(product.offline_quantity),
        reserved_quantity: 0,
      }));
    }
    return;
  }
  if (!locationId.value) { stocks.value = []; return; }
  try {
    const { data } = await api.get('/inventory/summary', { params: { location_id: locationId.value, per_page: 100 } });
    stocks.value = unwrapPage({ data });
  } catch (loadError) {
    error.value = errorMessage(loadError);
  }
}

watch([eventId], () => { if (!offlineMode.value) loadStocks(); });
function addProduct(product) {
  const current = cart.value.find(line => line.product.id === product.id);
  const available = stockMap.value[product.id] || 0;
  if (current) {
    if (current.quantity >= available) { error.value = `Stok/kuota ${product.name} tidak mencukupi.`; return; }
    current.quantity += 1;
  } else {
    if (available < 1) return;
    cart.value.push({ product, quantity: 1 });
  }
  error.value = '';
}
function addSearchedProduct() {
  const term = search.value.trim().toLowerCase();
  if (!term) return;
  const match = products.value.find(p => p.is_active && [p.barcode, p.sku].some(value => value && String(value).toLowerCase() === term));
  if (match && (stockMap.value[match.id] || 0) > 0) { addProduct(match); search.value = ''; return; }
  error.value = 'Barcode / SKU tidak ditemukan atau kuota stok lokasi ini kosong.';
}
function setQty(line, value) {
  const available = stockMap.value[line.product.id] || 0;
  line.quantity = Math.max(1, Math.min(Number(value) || 1, available));
}
function removeLine(id) { cart.value = cart.value.filter(line => line.product.id !== id); }

function resetCart() {
  cart.value = [];
  customerId.value = '';
  promotionCode.value = '';
  voucherCode.value = '';
  notes.value = '';
  paidAmount.value = 0;
}

async function checkoutOffline() {
  if (paymentMethod.value !== 'cash') throw new Error('Mode offline hanya menerima pembayaran tunai.');
  if (customerId.value || promotionCode.value || voucherCode.value) throw new Error('Mode offline tahap ini tidak mendukung member, promosi, atau voucher.');
  const amount = Number(paidAmount.value || totalEstimate.value);
  if (amount < totalEstimate.value) throw new Error('Jumlah tunai diterima masih kurang dari total transaksi.');
  const record = await createOfflineTransaction({
    channel: props.channel,
    eventId: isEvent.value ? Number(eventId.value) : null,
    items: cart.value.map(line => ({ product_id: line.product.id, quantity: line.quantity })),
    payments: [{ method: 'cash', amount }],
  });
  offlineReceipt.value = {
    ...record,
    lines: (record.lines || []).map(line => ({ ...line, total: line.line_total })),
  };
  success.value = {
    id: record.local_transaction_id,
    sale_number: record.receipt_code,
    grand_total: record.grand_total,
    points_earned: 0,
    offline: true,
  };
  resetCart();
  await loadStocks();
  await refreshOfflineQueue();
}

async function checkout() {
  if (!cart.value.length) { error.value = 'Keranjang masih kosong.'; return; }
  if (isEvent.value && !eventId.value) { error.value = 'Pilih event yang aktif terlebih dahulu.'; return; }
  saving.value = true;
  error.value = '';
  try {
    const apiOnline = await isApiReachable();
    if (!apiOnline) {
      if (!offlineMode.value) await loadOfflineBase();
      await checkoutOffline();
      return;
    }
    if (offlineMode.value) {
      offlineMode.value = false;
      await loadBase();
      if (offlineMode.value) {
        await checkoutOffline();
        return;
      }
    }

    const amount = paymentMethod.value === 'cash' ? Number(paidAmount.value || totalEstimate.value) : totalEstimate.value;
    if (amount < totalEstimate.value) throw new Error('Jumlah pembayaran masih kurang dari total transaksi.');
    const { data } = await api.post('/sales', {
      idempotency_key: `POS-${crypto.randomUUID()}`,
      channel: props.channel,
      event_id: isEvent.value ? Number(eventId.value) : null,
      customer_id: customerId.value ? Number(customerId.value) : null,
      promotion_code: promotionCode.value || null,
      voucher_code: voucherCode.value || null,
      notes: notes.value || null,
      items: cart.value.map(line => ({ product_id: line.product.id, quantity: line.quantity })),
      payments: [{ method: paymentMethod.value, amount }],
    });
    success.value = data;
    receiptSaleId.value = data.id;
    resetCart();
    await loadStocks();
    try { await refreshOfflineBootstrap(); } catch { /* Keep the previous valid offline snapshot if refresh is unavailable. */ }
  } catch (checkoutError) {
    error.value = errorMessage(checkoutError, checkoutError.message || 'Transaksi gagal diproses.');
  } finally {
    saving.value = false;
  }
}

function printStoredOfflineReceipt(row) {
  offlineReceipt.value = { ...row, lines: (row.lines || []).map(line => ({ ...line, total: line.line_total })) };
  printOfflineReceipt();
}

function printOfflineReceipt() {
  if (!offlineReceipt.value) return;
  const receipt = offlineReceipt.value;
  const escapeHtml = value => String(value ?? '').replace(/[&<>\"']/g, char => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '\"': '&quot;', "'": '&#39;' }[char]));
  const rows = receipt.lines.map(line => `<tr><td>${escapeHtml(line.name)} × ${line.quantity}</td><td style="text-align:right">${money(line.total)}</td></tr>`).join('');
  const html = `<!doctype html><html><head><meta charset="utf-8"><title>Struk Offline ${receipt.receipt_code}</title><style>body{font:12px monospace;width:280px;margin:12px auto;color:#111}h2,p{text-align:center;margin:4px 0}table{width:100%;border-collapse:collapse;margin:12px 0}td{padding:4px 0;border-bottom:1px dashed #aaa}.total{font-weight:bold;border-top:1px solid #111;padding-top:8px}.notice{border:1px dashed #111;padding:6px;text-align:center;margin-top:12px}</style></head><body><h2>POS-DMASIV</h2><p>STRUK PENJUALAN</p><p>${receipt.created_at}</p><p>${receipt.receipt_code}</p><table>${rows}</table><p class="total">TOTAL: ${money(receipt.grand_total)}</p><p>TUNAI: ${money(receipt.paid_amount)}</p><p>KEMBALI: ${money(receipt.change_amount)}</p><div class="notice">OFFLINE — BELUM TERSINKRONISASI</div><p>Simpan struk ini sampai transaksi tersinkronisasi.</p></body></html>`;
  const printWindow = window.open('', '_blank', 'width=360,height=640');
  if (!printWindow) { error.value = 'Izinkan pop-up browser untuk mencetak struk offline.'; return; }
  printWindow.document.write(html);
  printWindow.document.close();
  printWindow.focus();
  printWindow.print();
}

function handleOfflineSync() { refreshOfflineQueue(); }

onMounted(() => {
  loadBase();
  window.addEventListener('pos:offline-sync', handleOfflineSync);
});
onUnmounted(() => window.removeEventListener('pos:offline-sync', handleOfflineSync));
</script>

<template>
  <div class="page-head pos-page-head"><div><span class="eyebrow">POINT OF SALE / {{ isEvent ? 'EVENT SALES' : 'STORE SALES' }}</span><h1>{{ isEvent ? 'Kasir Event' : 'Kasir Toko' }}</h1><p>{{ isEvent ? 'Penjualan sales lapangan hanya memakai stok event yang dipilih.' : 'Transaksi langsung dari persediaan toko utama.' }}</p></div><span class="pos-channel-badge" :class="isEvent ? 'badge-event' : 'badge-store'">{{ isEvent ? '⌂ Lokasi event' : '▣ Toko utama' }}</span></div>
  <div v-if="error" class="alert alert-error">{{ error }} <button @click="error = ''">×</button></div>
  <div v-if="success" class="checkout-success"><div class="success-check">✓</div><div><b>{{ success.offline ? 'Transaksi offline tersimpan di perangkat' : 'Transaksi berhasil disimpan' }}</b><p>{{ success.sale_number }} · {{ money(success.grand_total) }} <span v-if="success.offline">· BELUM TERSINKRONISASI</span><span v-else> · {{ success.points_earned || 0 }} poin didapat</span></p></div><button v-if="success.offline" class="btn btn-primary" @click="printOfflineReceipt">Cetak struk offline</button><button v-else class="btn btn-primary" @click="receiptSaleId = success.id">Cetak struk</button><button class="btn btn-secondary" @click="success = null">Tutup</button></div>
  <div v-if="offlineMode" class="alert alert-warning">MODE OFFLINE · Tunai saja · {{ pendingCount }} transaksi menunggu sinkronisasi · Grant berlaku sampai {{ new Date(offlineBootstrap.grant.expires_at).toLocaleString('id-ID') }}</div>
  <section v-if="offlineTransactions.length" class="panel offline-queue-panel">
    <div class="panel-heading"><div><h2>Riwayat transaksi perangkat</h2><p>Transaksi lokal tersimpan di browser ini. Data pending tidak dihapus otomatis.</p></div><b>{{ pendingCount }} pending</b></div>
    <div v-for="row in offlineTransactions.slice().reverse().slice(0,8)" :key="row.local_transaction_id" class="offline-queue-row">
      <div><b>{{ row.receipt_code }}</b><small>{{ new Date(row.created_at).toLocaleString('id-ID') }} · {{ money(row.grand_total) }}</small><small v-if="row.sync_error" class="danger-text">{{ row.sync_error }}</small></div>
      <span :class="'offline-status-'+row.status.toLowerCase()">{{ row.status === 'SYNCED' ? 'Tersinkronisasi' : row.status === 'NEEDS_REVIEW' ? 'Perlu ditinjau' : row.status === 'SYNCING' ? 'Sedang sync' : 'Menunggu sync' }}</span>
      <button class="btn btn-secondary" @click="printStoredOfflineReceipt(row)">Cetak</button>
    </div>
  </section>
  <div class="pos-layout"><section class="pos-products panel"><div class="pos-context" v-if="isEvent"><label>Event aktif<select v-model="eventId"><option value="">Pilih event</option><option v-for="event in events" :key="event.id" :value="String(event.id)">{{ event.name }} — {{ event.event_code }}</option></select></label><div v-if="!events.length" class="alert alert-warning">Belum ada event aktif. Aktifkan event dan pastikan stok sudah diterima.</div></div><div class="product-search-row"><div class="search-box"><span>⌕</span><input v-model="search" placeholder="Cari produk atau scan barcode…" autofocus @keyup.enter="addSearchedProduct"></div><select v-model="category" class="select-control"><option v-for="item in categories" :key="item">{{ item }}</option></select></div><div class="product-grid-pos"><button v-for="product in filteredProducts" :key="product.id" class="pos-product" @click="addProduct(product)"><div class="pos-product-art">{{ product.name.slice(0,1).toUpperCase() }}</div><div class="pos-product-body"><b>{{ product.name }}</b><small>{{ product.sku }} · {{ stockMap[product.id] }} {{ product.unit }}</small><strong>{{ money(productPrice(product)) }}</strong></div><span class="add-product">＋</span></button><div v-if="!filteredProducts.length" class="empty-state pos-empty">{{ loading ? 'Memuat produk…' : 'Tidak ada produk dengan stok tersedia di lokasi ini.' }}</div></div></section>
    <aside class="pos-cart panel"><div class="cart-header"><div><h2>Keranjang</h2><p>{{ cartCount }} item dipilih</p></div><button class="text-button danger-text" @click="cart = []" :disabled="!cart.length">Hapus semua</button></div><div class="cart-lines"><div v-for="line in cart" :key="line.product.id" class="cart-line"><div class="cart-line-thumb">{{ line.product.name.slice(0,1).toUpperCase() }}</div><div class="cart-line-main"><b>{{ line.product.name }}</b><small>{{ money(productPrice(line.product)) }} / {{ line.product.unit }}</small><div class="quantity-control"><button @click="setQty(line, line.quantity - 1)">−</button><input :value="line.quantity" type="number" min="1" :max="stockMap[line.product.id]" @change="setQty(line, $event.target.value)"><button @click="setQty(line, line.quantity + 1)">＋</button></div></div><div class="cart-line-total"><b>{{ money(productPrice(line.product) * line.quantity) }}</b><button @click="removeLine(line.product.id)">×</button></div></div><div v-if="!cart.length" class="cart-empty"><div>▣</div><b>Keranjang masih kosong</b><span>Pilih produk untuk memulai transaksi.</span></div></div>
      <div class="cart-checkout"><label>Pelanggan / Member<select v-model="customerId" :disabled="offlineMode"><option value="">Pelanggan umum</option><option v-for="c in customers" :key="c.id" :value="String(c.id)">{{ c.name }}{{ c.is_member ? ` · ${c.membership_tier?.name || 'Member'}` : '' }}</option></select></label><div v-if="customer?.is_member" class="member-benefit"><span>✦ {{ customer.membership_tier?.name || 'Member' }}</span><b>Diskon {{ customer.membership_tier?.discount_percent || 0 }}%</b></div><div class="promo-fields"><input v-model="promotionCode" placeholder="Kode promo" :disabled="offlineMode"><input v-model="voucherCode" placeholder="Kode voucher" :disabled="offlineMode"></div><div class="cart-totals"><div><span>Subtotal</span><b>{{ money(subtotal) }}</b></div><div v-if="memberDiscountEstimate"><span>Estimasi diskon member</span><b class="discount-value">-{{ money(memberDiscountEstimate) }}</b></div><div class="grand-total"><span>Total estimasi</span><strong>{{ money(totalEstimate) }}</strong></div></div><label>Metode pembayaran<select v-model="paymentMethod" :disabled="offlineMode"><option value="cash">Tunai</option><option v-if="!offlineMode" value="qris">QRIS</option><option v-if="!offlineMode" value="transfer">Transfer bank</option><option v-if="!offlineMode" value="debit">Kartu debit</option><option v-if="!offlineMode" value="credit">Kartu kredit</option></select></label><label>{{ paymentMethod === 'cash' ? 'Jumlah tunai diterima' : 'Jumlah pembayaran' }}<input :value="paymentMethod === 'cash' ? (paidAmount || totalEstimate) : totalEstimate" type="number" min="0" :placeholder="String(Math.ceil(totalEstimate))" :disabled="paymentMethod !== 'cash'" @input="paidAmount = Number($event.target.value)"></label><button class="btn btn-primary btn-full checkout-button" :disabled="saving || !cart.length || (isEvent && !eventId)" @click="checkout">{{ saving ? 'Memproses transaksi…' : `Bayar ${money(totalEstimate)} →` }}</button><small class="checkout-note">Harga, diskon, validasi stok, dan perhitungan akhir divalidasi ulang oleh server.</small></div>
    </aside>
  </div>
  <ReceiptModal v-if="receiptSaleId && !success?.offline" :sale-id="receiptSaleId" @close="receiptSaleId = null" />
</template>
