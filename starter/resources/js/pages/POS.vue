<script setup>
import { computed, onMounted, onUnmounted, ref, watch } from 'vue';
import api, { errorMessage, money, unwrapPage } from '../lib/api';
import ReceiptModal from '../components/ReceiptModal.vue';
import { currentUser } from '../lib/auth';
import { deletePendingTransaction, getPosSnapshot, listPendingTransactions, savePendingTransaction, savePosSnapshot, updatePendingTransaction } from '../lib/transactionBuffer';

const props = defineProps({ channel: { type: String, default: 'store' } });
const isEvent = computed(() => props.channel === 'event');
const products = ref([]); const stocks = ref([]); const customers = ref([]); const events = ref([]); const locations = ref([]);
const eventId = ref(''); const search = ref(''); const category = ref('Semua'); const cart = ref([]); const customerId = ref(''); const promotionCode = ref(''); const voucherCode = ref(''); const paymentMethod = ref('cash'); const paidAmount = ref(0); const notes = ref(''); const loading = ref(false); const saving = ref(false); const error = ref(''); const success = ref(null); const receiptSaleId = ref(null); const pendingTransactions = ref([]); const syncing = ref(false); const online = ref(typeof navigator !== 'undefined' ? navigator.onLine : true); const bufferMessage = ref('');
const selectedEvent = computed(() => events.value.find(e => String(e.id) === String(eventId.value)));
const locationId = computed(() => isEvent.value ? selectedEvent.value?.location_id : locations.value.find(l => l.type === 'main_store')?.id);
const categories = computed(() => ['Semua', ...new Set(products.value.map(p => p.category?.name).filter(Boolean))]);
const pendingReservedByProduct = computed(() => {
  const reserved = {};
  for (const entry of pendingTransactions.value) {
    if (entry.status !== 'pending' || Number(entry.locationId) !== Number(locationId.value)) continue;
    for (const line of entry.payload.items || []) {
      reserved[line.product_id] = (reserved[line.product_id] || 0) + Number(line.quantity || 0);
    }
  }
  return reserved;
});
const stockMap = computed(() => Object.fromEntries(stocks.value.map(row => [row.product_id, Math.max(0, Number(row.quantity) - Number(row.reserved_quantity) - Number(pendingReservedByProduct.value[row.product_id] || 0))])));
const filteredProducts = computed(() => products.value.filter(p => p.is_active && (!search.value || `${p.name} ${p.sku} ${p.barcode || ''}`.toLowerCase().includes(search.value.toLowerCase())) && (category.value === 'Semua' || p.category?.name === category.value) && (stockMap.value[p.id] || 0) > 0));
const cartCount = computed(() => cart.value.reduce((sum, line) => sum + line.quantity, 0));
const subtotal = computed(() => cart.value.reduce((sum, line) => sum + line.quantity * Number(isEvent.value && line.product.event_price ? line.product.event_price : line.product.selling_price), 0));
const customer = computed(() => customers.value.find(c => String(c.id) === String(customerId.value)));
const memberDiscountEstimate = computed(() => customer.value?.is_member ? subtotal.value * Number(customer.value.membership_tier?.discount_percent || 0) / 100 : 0);
const totalEstimate = computed(() => Math.max(0, subtotal.value - memberDiscountEstimate.value));
const productPrice = (p) => Number(isEvent.value && p.event_price ? p.event_price : p.selling_price);
async function loadBase() {
  loading.value = true;
  error.value = '';
  if (!online.value) {
    try {
      const snapshot = await getPosSnapshot('pos-base');
      if (!snapshot) throw new Error('Data POS belum pernah disimpan untuk mode offline.');
      products.value = snapshot.products || [];
      customers.value = snapshot.customers || [];
      events.value = snapshot.events || [];
      locations.value = snapshot.locations || [];
      if (isEvent.value && !eventId.value) eventId.value = String(events.value[0]?.id || '');
      bufferMessage.value = 'Mode offline aktif. Katalog terakhir digunakan dari cache perangkat.';
      await loadStocks();
    } catch (offlineError) {
      error.value = errorMessage(offlineError, 'Data POS belum pernah disimpan untuk mode offline. Sambungkan internet dan muat halaman terlebih dahulu.');
    } finally {
      loading.value = false;
    }
    return;
  }
  try {
    const [p, c, e, l] = await Promise.all([
      api.get('/products', { params: { per_page: 100 } }),
      api.get('/customers', { params: { per_page: 100 } }),
      isEvent.value ? api.get('/events', { params: { status: 'active', per_page: 100 } }) : Promise.resolve({ data: [] }),
      api.get('/inventory/locations'),
    ]);
    products.value = unwrapPage(p);
    customers.value = unwrapPage(c);
    events.value = unwrapPage(e);
    locations.value = unwrapPage(l);
    try {
      await savePosSnapshot('pos-base', {
        products: products.value,
        customers: customers.value.map(customer => ({
          id: customer.id,
          name: customer.name,
          is_member: customer.is_member,
          member_number: customer.member_number,
          membership_tier: customer.membership_tier ? {
            name: customer.membership_tier.name,
            discount_percent: customer.membership_tier.discount_percent,
          } : null,
        })),
        events: events.value,
        locations: locations.value,
      });
    } catch {
      bufferMessage.value = 'Data POS termuat, tetapi cache offline tidak dapat disimpan di browser ini.';
    }
    if (isEvent.value && !eventId.value) eventId.value = String(events.value[0]?.id || '');
    await loadStocks();
  } catch (loadError) {
    try {
      const snapshot = await getPosSnapshot('pos-base');
      if (!snapshot) throw loadError;
      products.value = snapshot.products || [];
      customers.value = snapshot.customers || [];
      events.value = snapshot.events || [];
      locations.value = snapshot.locations || [];
      if (isEvent.value && !eventId.value) eventId.value = String(events.value[0]?.id || '');
      bufferMessage.value = 'Koneksi server tidak tersedia. Katalog terakhir digunakan dari cache perangkat.';
      await loadStocks();
    } catch {
      error.value = errorMessage(loadError, 'Data POS belum pernah disimpan untuk mode offline. Sambungkan internet dan muat halaman terlebih dahulu.');
    }
  } finally {
    loading.value = false;
  }
}
async function loadStocks() {
  if (!locationId.value) { stocks.value = []; return; }
  const snapshotKey = 'stock:' + locationId.value;
  if (!online.value) {
    try {
      const snapshot = await getPosSnapshot(snapshotKey);
      if (!snapshot) throw new Error('Data stok lokasi ini belum tersedia untuk mode offline.');
      stocks.value = snapshot;
      return;
    } catch (offlineError) {
      error.value = errorMessage(offlineError, 'Data stok lokasi ini belum tersedia untuk mode offline.');
      stocks.value = [];
      return;
    }
  }
  try {
    const { data } = await api.get('/inventory/summary', { params: { location_id: locationId.value, per_page: 100 } });
    stocks.value = unwrapPage({ data });
    try {
      await savePosSnapshot(snapshotKey, stocks.value);
    } catch {
      bufferMessage.value = 'Stok berhasil dimuat dari server, tetapi cache offline tidak tersedia.';
    }
  } catch (loadError) {
    const snapshot = await getPosSnapshot(snapshotKey);
    if (snapshot) {
      stocks.value = snapshot;
      bufferMessage.value = 'Stok menampilkan snapshot terakhir. Server akan memvalidasi ketersediaan saat sinkronisasi.';
    } else {
      error.value = errorMessage(loadError, 'Data stok lokasi ini belum tersedia untuk mode offline.');
    }
  }
}
watch([eventId], loadStocks);
function addProduct(product) { const current = cart.value.find(line => line.product.id === product.id); const available = stockMap.value[product.id] || 0; if (current) { if (current.quantity >= available) { error.value = `Stok ${product.name} tidak mencukupi.`; return; } current.quantity += 1; } else { if (available < 1) return; cart.value.push({ product, quantity: 1 }); } error.value = ''; }
function addSearchedProduct() { const term = search.value.trim().toLowerCase(); if (!term) return; const match = products.value.find(p => p.is_active && [p.barcode, p.sku].some(value => value && String(value).toLowerCase() === term)); if (match && (stockMap.value[match.id] || 0) > 0) { addProduct(match); search.value = ''; return; } error.value = 'Barcode / SKU tidak ditemukan atau stok lokasi ini kosong.'; }
function setQty(line, value) { const available = stockMap.value[line.product.id] || 0; line.quantity = Math.max(1, Math.min(Number(value) || 1, available)); }
function removeLine(id) { cart.value = cart.value.filter(line => line.product.id !== id); }
function resetCheckoutForm() {
  cart.value = [];
  customerId.value = '';
  promotionCode.value = '';
  voucherCode.value = '';
  notes.value = '';
  paidAmount.value = 0;
}

async function refreshPendingTransactions() {
  pendingTransactions.value = await listPendingTransactions();
}

async function bufferCheckout(payload) {
  await savePendingTransaction(payload, currentUser.value?.id ?? null, Number(locationId.value));
  await refreshPendingTransactions();
  resetCheckoutForm();
  bufferMessage.value = 'Transaksi disimpan di buffer perangkat dan menunggu sinkronisasi. Struk akan tersedia setelah server mengonfirmasi transaksi.';
}

async function discardPending(entry) {
  if (Number(entry.userId) !== Number(currentUser.value?.id)) return;
  if (!window.confirm('Hapus transaksi ini dari buffer lokal? Transaksi belum tercatat di server.')) return;
  await deletePendingTransaction(entry.idempotencyKey);
  await refreshPendingTransactions();
  bufferMessage.value = 'Transaksi dihapus dari buffer lokal.';
}

async function syncPendingTransactions() {
  if (syncing.value || !online.value || !pendingTransactions.value.length) return;
  syncing.value = true;
  let completed = 0;
  let attention = 0;
  try {
    const queued = await listPendingTransactions();
    for (const entry of queued) {
      if (entry.status === 'needs_attention') { attention += 1; continue; }
      if (Number(entry.userId) !== Number(currentUser.value?.id)) { attention += 1; continue; }
      try {
        const { data } = await api.post('/sales', entry.payload);
        await deletePendingTransaction(entry.idempotencyKey);
        completed += 1;
        success.value = data;
        receiptSaleId.value = data.id;
      } catch (syncError) {
        const status = syncError?.response?.status;
        const attempts = Number(entry.attempts || 0) + 1;
        if (status === 422 || status === 403) {
          await updatePendingTransaction(entry.idempotencyKey, {
            status: 'needs_attention',
            attempts,
            lastError: errorMessage(syncError),
          });
          attention += 1;
          continue;
        }
        await updatePendingTransaction(entry.idempotencyKey, {
          attempts,
          lastError: errorMessage(syncError),
        });
        break;
      }
    }
    await refreshPendingTransactions();
    if (completed > 0) {
      bufferMessage.value = completed + ' transaksi berhasil disinkronkan ke server.';
      await loadStocks();
    } else if (attention > 0) {
      bufferMessage.value = attention + ' transaksi masih menunggu pemeriksaan akun atau validasi.';
    } else if (!pendingTransactions.value.length) {
      bufferMessage.value = '';
    }
  } catch (syncError) {
    bufferMessage.value = errorMessage(syncError, 'Buffer transaksi tidak dapat dibaca dari perangkat ini.');
  } finally {
    syncing.value = false;
  }
}

function handleOnline() {
  online.value = true;
  syncPendingTransactions();
}

function handleOffline() {
  online.value = false;
  bufferMessage.value = 'Koneksi terputus. Transaksi baru dapat disimpan sementara di perangkat ini.';
}

async function checkout() {
  if (!cart.value.length) { error.value = 'Keranjang masih kosong.'; return; }
  if (isEvent.value && !eventId.value) { error.value = 'Pilih event yang aktif terlebih dahulu.'; return; }
  saving.value = true;
  error.value = '';
  try {
    const amount = paymentMethod.value === 'cash'
      ? Math.max(Number(paidAmount.value || totalEstimate.value), totalEstimate.value)
      : totalEstimate.value;
    const payload = {
      idempotency_key: `POS-${crypto.randomUUID()}`,
      channel: props.channel,
      event_id: isEvent.value ? Number(eventId.value) : null,
      customer_id: customerId.value ? Number(customerId.value) : null,
      promotion_code: promotionCode.value || null,
      voucher_code: voucherCode.value || null,
      notes: notes.value || null,
      items: cart.value.map(line => ({ product_id: line.product.id, quantity: line.quantity })),
      payments: [{ method: paymentMethod.value, amount }],
    };
    if (!online.value) {
      await bufferCheckout(payload);
      return;
    }
    try {
      const { data } = await api.post('/sales', payload);
      success.value = data;
      receiptSaleId.value = data.id;
      resetCheckoutForm();
      bufferMessage.value = '';
      await loadStocks();
    } catch (checkoutError) {
      if (!checkoutError?.response) {
        await bufferCheckout(payload);
        bufferMessage.value = 'Koneksi server terputus saat checkout. Transaksi disimpan di buffer dengan kunci yang sama agar aman saat dicoba ulang.';
      } else {
        error.value = errorMessage(checkoutError);
      }
    }
  } catch (checkoutError) {
    error.value = errorMessage(checkoutError, 'Transaksi tidak dapat disimpan di buffer perangkat.');
  } finally {
    saving.value = false;
  }
}
onMounted(async () => {
  window.addEventListener('online', handleOnline);
  window.addEventListener('offline', handleOffline);
  try {
    await refreshPendingTransactions();
  } catch (bufferError) {
    bufferMessage.value = errorMessage(bufferError, 'Buffer lokal tidak tersedia. POS tetap dapat digunakan saat online.');
  }
  await loadBase();
  if (online.value && pendingTransactions.value.length) await syncPendingTransactions();
});
onUnmounted(() => {
  window.removeEventListener('online', handleOnline);
  window.removeEventListener('offline', handleOffline);
});
</script>

<template>
  <div class="page-head pos-page-head"><div><span class="eyebrow">POINT OF SALE / {{ isEvent ? 'EVENT SALES' : 'STORE SALES' }}</span><h1>{{ isEvent ? 'Kasir Event' : 'Kasir Toko' }}</h1><p>{{ isEvent ? 'Penjualan sales lapangan hanya memakai stok event yang dipilih.' : 'Transaksi langsung dari persediaan toko utama.' }}</p></div><span class="pos-channel-badge" :class="isEvent ? 'badge-event' : 'badge-store'">{{ isEvent ? '⌂ Lokasi event' : '▣ Toko utama' }}</span></div>
  <div v-if="error" class="alert alert-error">{{ error }} <button @click="error = ''">×</button></div>
  <div v-if="bufferMessage || pendingTransactions.length || !online" class="alert alert-warning buffer-alert">
    <div><b>{{ online ? 'Buffer transaksi' : 'Mode offline' }}</b><span>{{ bufferMessage || (pendingTransactions.length + ' transaksi menunggu sinkronisasi.') }}</span><small v-if="pendingTransactions.length">{{ pendingTransactions.length }} transaksi tersimpan di perangkat ini. Stok yang terpakai oleh antrean lokal ditahan pada tampilan kasir.</small></div>
    <button class="btn btn-secondary" :disabled="!online || syncing || !pendingTransactions.some(item => item.status === 'pending' && Number(item.userId) === Number(currentUser?.id))" @click="syncPendingTransactions">{{ syncing ? 'Sinkronisasi…' : 'Sinkronkan sekarang' }}</button>
  </div>
  <div v-if="pendingTransactions.length" class="buffer-queue">
    <div v-for="entry in pendingTransactions" :key="entry.idempotencyKey" class="buffer-queue-item">
      <div><b>{{ entry.idempotencyKey }}</b><small>{{ entry.status === 'needs_attention' ? 'Perlu pemeriksaan' : 'Menunggu sinkronisasi' }} · {{ new Date(entry.createdAt).toLocaleString('id-ID') }}</small><small v-if="entry.lastError">{{ entry.lastError }}</small></div>
      <button v-if="entry.status === 'needs_attention' && Number(entry.userId) === Number(currentUser?.id)" class="text-button danger-text" @click="discardPending(entry)">Hapus antrean</button>
    </div>
  </div>
  <div v-if="success" class="checkout-success"><div class="success-check">✓</div><div><b>Transaksi berhasil disimpan</b><p>{{ success.sale_number }} · {{ money(success.grand_total) }} · {{ success.points_earned || 0 }} poin didapat</p></div><button class="btn btn-primary" @click="receiptSaleId = success.id">Cetak struk</button><button class="btn btn-secondary" @click="success = null">Tutup</button></div>
  <div class="pos-layout"><section class="pos-products panel"><div class="pos-context" v-if="isEvent"><label>Event aktif<select v-model="eventId"><option value="">Pilih event</option><option v-for="event in events" :key="event.id" :value="String(event.id)">{{ event.name }} — {{ event.event_code }}</option></select></label><div v-if="!events.length" class="alert alert-warning">Belum ada event aktif. Aktifkan event dan pastikan stok sudah diterima.</div></div><div class="product-search-row"><div class="search-box"><span>⌕</span><input v-model="search" placeholder="Cari produk atau scan barcode…" autofocus @keyup.enter="addSearchedProduct"></div><select v-model="category" class="select-control"><option v-for="item in categories" :key="item">{{ item }}</option></select></div><div class="product-grid-pos"><button v-for="product in filteredProducts" :key="product.id" class="pos-product" @click="addProduct(product)"><div class="pos-product-art">{{ product.name.slice(0,1).toUpperCase() }}</div><div class="pos-product-body"><b>{{ product.name }}</b><small>{{ product.sku }} · {{ stockMap[product.id] }} {{ product.unit }}</small><strong>{{ money(productPrice(product)) }}</strong></div><span class="add-product">＋</span></button><div v-if="!filteredProducts.length" class="empty-state pos-empty">{{ loading ? 'Memuat produk…' : 'Tidak ada produk dengan stok tersedia di lokasi ini.' }}</div></div></section>
    <aside class="pos-cart panel"><div class="cart-header"><div><h2>Keranjang</h2><p>{{ cartCount }} item dipilih</p></div><button class="text-button danger-text" @click="cart = []" :disabled="!cart.length">Hapus semua</button></div><div class="cart-lines"><div v-for="line in cart" :key="line.product.id" class="cart-line"><div class="cart-line-thumb">{{ line.product.name.slice(0,1).toUpperCase() }}</div><div class="cart-line-main"><b>{{ line.product.name }}</b><small>{{ money(productPrice(line.product)) }} / {{ line.product.unit }}</small><div class="quantity-control"><button @click="setQty(line, line.quantity - 1)">−</button><input :value="line.quantity" type="number" min="1" :max="stockMap[line.product.id]" @change="setQty(line, $event.target.value)"><button @click="setQty(line, line.quantity + 1)">＋</button></div></div><div class="cart-line-total"><b>{{ money(productPrice(line.product) * line.quantity) }}</b><button @click="removeLine(line.product.id)">×</button></div></div><div v-if="!cart.length" class="cart-empty"><div>▣</div><b>Keranjang masih kosong</b><span>Pilih produk untuk memulai transaksi.</span></div></div>
      <div class="cart-checkout"><label>Pelanggan / Member<select v-model="customerId"><option value="">Pelanggan umum</option><option v-for="c in customers" :key="c.id" :value="String(c.id)">{{ c.name }}{{ c.is_member ? ` · ${c.membership_tier?.name || 'Member'}` : '' }}</option></select></label><div v-if="customer?.is_member" class="member-benefit"><span>✦ {{ customer.membership_tier?.name || 'Member' }}</span><b>Diskon {{ customer.membership_tier?.discount_percent || 0 }}%</b></div><div class="promo-fields"><input v-model="promotionCode" placeholder="Kode promo"><input v-model="voucherCode" placeholder="Kode voucher"></div><div class="cart-totals"><div><span>Subtotal</span><b>{{ money(subtotal) }}</b></div><div v-if="memberDiscountEstimate"><span>Estimasi diskon member</span><b class="discount-value">-{{ money(memberDiscountEstimate) }}</b></div><div class="grand-total"><span>Total estimasi</span><strong>{{ money(totalEstimate) }}</strong></div></div><label>Metode pembayaran<select v-model="paymentMethod"><option value="cash">Tunai</option><option value="qris">QRIS</option><option value="transfer">Transfer bank</option><option value="debit">Kartu debit</option><option value="credit">Kartu kredit</option></select></label><label>{{ paymentMethod === 'cash' ? 'Jumlah tunai diterima' : 'Jumlah pembayaran' }}<input :value="paymentMethod === 'cash' ? (paidAmount || totalEstimate) : totalEstimate" type="number" min="0" :placeholder="String(Math.ceil(totalEstimate))" :disabled="paymentMethod !== 'cash'" @input="paidAmount = Number($event.target.value)"></label><button class="btn btn-primary btn-full checkout-button" :disabled="saving || !cart.length || (isEvent && !eventId)" @click="checkout">{{ saving ? 'Memproses transaksi…' : `Bayar ${money(totalEstimate)} →` }}</button><small class="checkout-note">Harga, diskon, validasi stok, dan perhitungan akhir divalidasi ulang oleh server.</small></div>
    </aside>
  </div>
  <ReceiptModal v-if="receiptSaleId" :sale-id="receiptSaleId" @close="receiptSaleId = null" />
</template>
