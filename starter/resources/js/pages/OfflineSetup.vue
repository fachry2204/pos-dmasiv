<script setup>
import { computed, onMounted, ref, watch } from 'vue';
import api, { errorMessage, unwrapPage, dateTime, money } from '../lib/api';
import { getOfflineCredentials, saveOfflineBootstrap, saveOfflineCredentials } from '../lib/offlineStore';

const devices = ref([]);
const products = ref([]);
const locations = ref([]);
const staff = ref([]);
const events = ref([]);
const selectedDeviceId = ref('');
const deviceName = ref('POS Kasir');
const localCredentials = ref(null);
const deviceTokenNotice = ref('');
const loading = ref(false);
const saving = ref(false);
const error = ref('');
const success = ref('');

const allocation = ref({
  location_id: '',
  product_id: '',
  quantity: 1,
  expires_at: new Date(Date.now() + 13 * 60 * 60 * 1000).toISOString(),
});
const grant = ref({
  user_id: '',
  location_id: '',
  event_id: '',
  expires_at: new Date(Date.now() + 12 * 60 * 60 * 1000).toISOString(),
  confirm_no_pending_transactions: false,
});

const selectedDevice = computed(() => devices.value.find(device => String(device.id) === String(selectedDeviceId.value)));
const selectedEvent = computed(() => events.value.find(event => String(event.id) === String(grant.value.event_id)));
watch(() => grant.value.event_id, () => { if (selectedEvent.value?.location_id) grant.value.location_id = String(selectedEvent.value.location_id); });
const toLocalInput = value => { const date = new Date(value); return new Date(date.getTime() - date.getTimezoneOffset() * 60000).toISOString().slice(0, 16); };
function copyToken() { if (deviceTokenNotice.value) navigator.clipboard?.writeText(deviceTokenNotice.value); }

async function loadData() {
  loading.value = true;
  error.value = '';
  try {
    const [deviceResponse, productResponse, locationResponse, staffResponse, eventResponse] = await Promise.all([
      api.get('/offline/devices'),
      api.get('/products', { params: { per_page: 100 } }),
      api.get('/inventory/locations'),
      api.get('/staff'),
      api.get('/events', { params: { per_page: 100 } }),
    ]);
    devices.value = deviceResponse.data?.data || [];
    products.value = unwrapPage(productResponse);
    locations.value = unwrapPage(locationResponse);
    staff.value = Array.isArray(staffResponse.data) ? staffResponse.data : (staffResponse.data?.data || []);
    events.value = unwrapPage(eventResponse);
    localCredentials.value = await getOfflineCredentials();
    if (localCredentials.value?.device_id) selectedDeviceId.value = String(localCredentials.value.device_id);
  } catch (loadError) {
    error.value = errorMessage(loadError, 'Gagal memuat data perangkat dan stok. Pastikan akun memiliki akses Admin.');
  } finally {
    loading.value = false;
  }
}

async function registerThisDevice() {
  saving.value = true;
  error.value = '';
  success.value = '';
  deviceTokenNotice.value = '';
  try {
    const uuid = crypto.randomUUID();
    const { data } = await api.post('/offline/devices', {
      uuid,
      name: deviceName.value.trim() || 'POS Kasir',
      platform: navigator.userAgent.slice(0, 80),
    });
    localCredentials.value = {
      device_id: data.device.id,
      device_uuid: data.device.uuid,
      device_token: data.device_token,
      grant_token: null,
    };
    await saveOfflineCredentials(localCredentials.value);
    selectedDeviceId.value = String(data.device.id);
    deviceTokenNotice.value = data.device_token;
    success.value = 'Perangkat ini berhasil didaftarkan. Simpan kredensial di browser ini, lalu alokasikan kuota stok.';
    await loadData();
  } catch (saveError) {
    error.value = errorMessage(saveError);
  } finally {
    saving.value = false;
  }
}

async function allocateStock() {
  if (!selectedDeviceId.value) { error.value = 'Daftarkan atau pilih perangkat terlebih dahulu.'; return; }
  saving.value = true;
  error.value = '';
  success.value = '';
  try {
    await api.post('/offline/devices/'+selectedDeviceId.value+'/allocations', {
      location_id: Number(allocation.value.location_id),
      product_id: Number(allocation.value.product_id),
      quantity: Number(allocation.value.quantity),
      expires_at: allocation.value.expires_at,
    });
    success.value = 'Kuota stok berhasil dialokasikan untuk perangkat.';
    await loadData();
  } catch (saveError) {
    error.value = errorMessage(saveError);
  } finally {
    saving.value = false;
  }
}

async function issueOfflineGrant() {
  if (!selectedDeviceId.value) { error.value = 'Pilih perangkat terlebih dahulu.'; return; }
  if (!grant.value.user_id || !grant.value.location_id) { error.value = 'Pilih kasir dan lokasi.'; return; }
  saving.value = true;
  error.value = '';
  success.value = '';
  try {
    const payload = {
      user_id: Number(grant.value.user_id),
      location_id: Number(grant.value.location_id),
      event_id: grant.value.event_id ? Number(grant.value.event_id) : null,
      expires_at: grant.value.expires_at,
      confirm_no_pending_transactions: grant.value.confirm_no_pending_transactions,
    };
    const { data } = await api.post('/offline/devices/'+selectedDeviceId.value+'/grants', payload);
    const isThisBrowserDevice = localCredentials.value?.device_id === Number(selectedDeviceId.value);
    if (isThisBrowserDevice) {
      localCredentials.value = { ...localCredentials.value, grant_token: data.grant_token };
      await saveOfflineCredentials(localCredentials.value);
      const bootstrapResponse = await api.post('/offline/bootstrap', {
        device_uuid: localCredentials.value.device_uuid,
        grant_token: data.grant_token,
      }, { headers: { 'X-POS-Device-Token': localCredentials.value.device_token } });
      await saveOfflineBootstrap(bootstrapResponse.data);
      success.value = 'Grant aktif dan katalog offline sudah tersimpan di perangkat ini.';
    } else {
      success.value = 'Grant berhasil diterbitkan. Token hanya ditampilkan sekali; perangkat kasir tujuan harus menyimpan token dan menjalankan bootstrap pada perangkatnya.';
      deviceTokenNotice.value = data.grant_token;
    }
    await loadData();
  } catch (saveError) {
    error.value = errorMessage(saveError);
  } finally {
    saving.value = false;
  }
}

onMounted(loadData);
</script>

<template>
  <div class="page-head">
    <div><span class="eyebrow">OFFLINE POS / DEVICE CONTROL</span><h1>Perangkat & Mode Offline</h1><p>Daftarkan perangkat kasir, cadangkan stok, lalu terbitkan izin offline untuk kasir dan lokasi tertentu.</p></div>
    <button class="btn btn-secondary" :disabled="loading" @click="loadData">↻ Muat ulang</button>
  </div>

  <div v-if="error" class="alert alert-error">{{ error }}</div>
  <div v-if="success" class="alert alert-success">{{ success }}</div>
  <div v-if="deviceTokenNotice" class="panel offline-token-panel">
    <b>Token perangkat / grant ditampilkan satu kali</b>
    <p>Jangan bagikan token ini. Jika token hilang, daftarkan ulang perangkat atau terbitkan grant baru.</p>
    <textarea readonly :value="deviceTokenNotice" rows="2"></textarea>
    <button class="btn btn-secondary" @click="copyToken">Salin token</button>
  </div>

  <section class="panel offline-setup-panel">
    <div class="panel-heading"><div><h2>1. Daftarkan perangkat ini</h2><p>UUID unik akan dibuat otomatis untuk browser/perangkat yang sedang digunakan.</p></div></div>
    <div class="form-grid">
      <label>Nama perangkat<input v-model="deviceName" maxlength="120" placeholder="Contoh: Kasir Toko 01"></label>
      <div class="form-actions"><button class="btn btn-primary" :disabled="saving" @click="registerThisDevice">{{ saving ? 'Memproses…' : 'Daftarkan perangkat ini' }}</button></div>
    </div>
    <div v-if="localCredentials?.device_uuid" class="inline-status">Perangkat lokal terdaftar: <b>{{ localCredentials.device_uuid }}</b></div>
  </section>

  <section class="panel offline-setup-panel">
    <div class="panel-heading"><div><h2>2. Alokasikan kuota stok</h2><p>Kuota ini dicadangkan khusus untuk perangkat terpilih dan tidak bisa dipakai kasir lain.</p></div></div>
    <div class="form-grid">
      <label>Perangkat<select v-model="selectedDeviceId"><option value="">Pilih perangkat</option><option v-for="device in devices" :key="device.id" :value="String(device.id)">{{ device.name }} · {{ device.uuid.slice(0, 8) }}</option></select></label>
      <label>Lokasi<select v-model="allocation.location_id"><option value="">Pilih lokasi</option><option v-for="location in locations" :key="location.id" :value="String(location.id)">{{ location.name }}</option></select></label>
      <label>Produk<select v-model="allocation.product_id"><option value="">Pilih produk</option><option v-for="product in products" :key="product.id" :value="String(product.id)">{{ product.name }} · {{ product.sku }}</option></select></label>
      <label>Jumlah kuota<input v-model.number="allocation.quantity" type="number" min="1"></label>
      <label>Masa alokasi<input :value="toLocalInput(allocation.expires_at)" type="datetime-local" @input="allocation.expires_at = new Date($event.target.value).toISOString()"></label>
      <div class="form-actions"><button class="btn btn-primary" :disabled="saving || !selectedDeviceId" @click="allocateStock">Simpan alokasi stok</button></div>
    </div>
  </section>

  <section class="panel offline-setup-panel">
    <div class="panel-heading"><div><h2>3. Terbitkan offline grant</h2><p>Grant maksimal 12 jam dan hanya mengizinkan transaksi tunai.</p></div></div>
    <div class="form-grid">
      <label>Kasir<select v-model="grant.user_id"><option value="">Pilih kasir</option><option v-for="user in staff" :key="user.id" :value="String(user.id)">{{ user.name }} · {{ user.email }}</option></select></label>
      <label>Lokasi<select v-model="grant.location_id"><option value="">Pilih lokasi</option><option v-for="location in locations" :key="location.id" :value="String(location.id)">{{ location.name }}</option></select></label>
      <label>Event (opsional)<select v-model="grant.event_id"><option value="">POS toko utama</option><option v-for="event in events.filter(item => item.status === 'active')" :key="event.id" :value="String(event.id)">{{ event.name }}</option></select></label>
      <label>Masa berlaku grant<input :value="toLocalInput(grant.expires_at)" type="datetime-local" @input="grant.expires_at = new Date($event.target.value).toISOString()"></label>
      <label class="offline-confirm"><input v-model="grant.confirm_no_pending_transactions" type="checkbox"> Saya memastikan perangkat tidak memiliki transaksi offline yang belum disinkronisasi.</label><div class="form-actions"><button class="btn btn-primary" :disabled="saving || !selectedDeviceId || !grant.confirm_no_pending_transactions" @click="issueOfflineGrant">Terbitkan grant & bootstrap</button></div>
    </div>
    <p class="checkout-note">Untuk grant event, pilih lokasi event yang sesuai dan pastikan kasir sudah ditugaskan pada event tersebut.</p>
  </section>

  <section class="panel">
    <div class="panel-heading"><div><h2>Perangkat terdaftar</h2><p>Monitoring jumlah transaksi pending berdasarkan laporan terakhir perangkat.</p></div></div>
    <div class="table-wrap"><table><thead><tr><th>Perangkat</th><th>Status</th><th>Pending</th><th>Terakhir aktif</th></tr></thead><tbody>
      <tr v-for="device in devices" :key="device.id"><td><b>{{ device.name }}</b><small>{{ device.uuid }}</small></td><td>{{ device.revoked_at ? 'Dicabut' : 'Aktif' }}</td><td>{{ device.pending_transactions_count }}</td><td>{{ dateTime(device.last_seen_at) }}</td></tr>
      <tr v-if="!devices.length"><td colspan="4">Belum ada perangkat terdaftar.</td></tr>
    </tbody></table></div>
  </section>
</template>
