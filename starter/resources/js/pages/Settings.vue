<script setup>
import { computed, onMounted, ref } from 'vue';
import api, { dateTime, errorMessage, money, unwrapPage } from '../lib/api';
import { permissions } from '../lib/auth';

const tab = ref('store');
if (!permissions.value.includes('settings.manage') && permissions.value.includes('users.manage')) tab.value = 'users';
const error = ref(''); const notice = ref('');
const ALL_TABS = [['store', 'Toko & Pajak', 'settings.manage'], ['users', 'Pengguna & Role', 'users.manage'], ['logs', 'Log Aktivitas', 'settings.manage']];
const TABS = computed(() => ALL_TABS.filter(([, , perm]) => permissions.value.includes(perm)).map(([value, label]) => [value, label]));

/* Toko & pajak */
const settings = ref({ store_name: '', store_address: '', store_phone: '', receipt_footer: '', tax_percent: 0, points_redeem_rate: 0 });
const savingSettings = ref(false);
async function loadSettings() { try { settings.value = { ...settings.value, ...(await api.get('/settings')).data }; } catch (e) { error.value = errorMessage(e); } }
async function saveSettings() {
  savingSettings.value = true; error.value = '';
  try { const { data } = await api.patch('/settings', settings.value); settings.value = { ...settings.value, ...data }; notice.value = 'Pengaturan tersimpan. Pajak berlaku untuk transaksi berikutnya.'; }
  catch (e) { error.value = errorMessage(e); } finally { savingSettings.value = false; }
}

/* Pengguna */
const users = ref([]); const roles = ref([]); const userModal = ref(false); const userSaving = ref(false); const editingUser = ref(null);
const blankUser = () => ({ name: '', username: '', email: '', password: '', role: 'Cashier', is_active: true });
const userForm = ref(blankUser());
async function loadUsers() { try { const [u, r] = await Promise.all([api.get('/users'), api.get('/roles')]); users.value = u.data; roles.value = r.data; } catch (e) { error.value = errorMessage(e); } }
function openCreateUser() { editingUser.value = null; userForm.value = blankUser(); userModal.value = true; error.value = ''; }
function openEditUser(u) { editingUser.value = u; userForm.value = { name: u.name, username: u.username || '', email: u.email, password: '', role: u.roles?.[0]?.name || 'Cashier', is_active: !!u.is_active }; userModal.value = true; error.value = ''; }
async function saveUser() {
  userSaving.value = true; error.value = '';
  try {
    const payload = { ...userForm.value };
    if (!payload.password) delete payload.password;
    if (editingUser.value) await api.patch(`/users/${editingUser.value.id}`, payload);
    else await api.post('/users', payload);
    notice.value = editingUser.value ? 'Data pengguna diperbarui.' : 'Pengguna ditambahkan.'; userModal.value = false; await loadUsers();
  } catch (e) { error.value = errorMessage(e); } finally { userSaving.value = false; }
}
async function toggleUser(u) {
  try { await api.patch(`/users/${u.id}`, { is_active: !u.is_active }); notice.value = `${u.name} ${u.is_active ? 'dinonaktifkan' : 'diaktifkan'}.`; await loadUsers(); }
  catch (e) { error.value = errorMessage(e); }
}

/* Log aktivitas */
const logs = ref([]); const logAction = ref(''); const logsLoading = ref(false);
async function loadLogs() {
  logsLoading.value = true;
  try { logs.value = unwrapPage(await api.get('/audit-logs', { params: { action: logAction.value || undefined, per_page: 100 } })); }
  catch (e) { error.value = errorMessage(e); } finally { logsLoading.value = false; }
}
const detail = (row) => { const d = row.after_data || row.before_data; if (!d) return '—'; try { return Object.entries(JSON.parse(d)).map(([k, v]) => `${k}: ${typeof v === 'object' ? JSON.stringify(v) : v}`).join(' · '); } catch { return d; } };

function switchTab(t) { tab.value = t; error.value = ''; notice.value = ''; if (t === 'users') loadUsers(); if (t === 'logs') loadLogs(); }
onMounted(() => { loadSettings(); });
</script>

<template>
  <div class="page-head"><div><span class="eyebrow">ADMINISTRASI</span><h1>Pengaturan</h1><p>Profil toko untuk struk, pajak, pengguna dan role, serta log aktivitas.</p></div></div>
  <div v-if="error" class="alert alert-error">{{ error }} <button @click="error = ''">×</button></div>
  <div v-if="notice" class="alert alert-success">{{ notice }} <button @click="notice = ''">×</button></div>
  <div class="quick-range" style="margin-bottom:14px"><button v-for="[value, label] in TABS" :key="value" :class="{ active: tab === value }" @click="switchTab(value)">{{ label }}</button></div>

  <section v-if="tab === 'store'" class="panel panel-pad">
    <form class="form-grid" @submit.prevent="saveSettings">
      <label>Nama toko (struk)<input v-model="settings.store_name" required maxlength="120"></label>
      <label>Telepon<input v-model="settings.store_phone" maxlength="40"></label>
      <label class="field-span-2">Alamat (struk)<input v-model="settings.store_address" maxlength="255"></label>
      <label class="field-span-2">Catatan kaki struk<input v-model="settings.receipt_footer" maxlength="255"></label>
      <label>Pajak (%)<input v-model.number="settings.tax_percent" type="number" min="0" max="100" step="0.01"></label>
      <label>Nilai tukar poin (Rp per poin)<input v-model.number="settings.points_redeem_rate" type="number" min="0"></label>
      <p class="helper-text field-span-2">Pajak dihitung di server dari (subtotal − diskon). Nilai 0 berarti tanpa pajak. Tukar poin menghasilkan voucher sekali pakai berlaku 30 hari.</p>
      <div class="modal-actions field-span-2"><button class="btn btn-primary" :disabled="savingSettings">{{ savingSettings ? 'Menyimpan…' : 'Simpan Pengaturan' }}</button></div>
    </form>
  </section>

  <section v-if="tab === 'users'" class="panel">
    <div class="panel-head panel-pad"><div><h2>Pengguna</h2><p>Hanya Owner yang dapat mengelola pengguna. Akun nonaktif tidak bisa login.</p></div><button class="btn btn-primary" @click="openCreateUser">＋ Tambah Pengguna</button></div>
    <div class="table-wrap"><table><thead><tr><th>Nama</th><th>Email</th><th>Role</th><th>Status</th><th></th></tr></thead><tbody>
      <tr v-for="u in users" :key="u.id"><td><b>{{ u.name }}</b><small class="sub-cell">@{{ u.username }}</small></td><td>{{ u.email }}</td><td>{{ u.roles?.map(r => r.name).join(', ') || '—' }}</td><td><span class="soft-pill" :class="u.is_active ? 'pill-green' : 'pill-gray'">{{ u.is_active ? 'Aktif' : 'Nonaktif' }}</span></td><td><div class="row-actions"><button class="btn btn-secondary btn-small" @click="openEditUser(u)">Edit</button><button class="btn btn-secondary btn-small" @click="toggleUser(u)">{{ u.is_active ? 'Nonaktifkan' : 'Aktifkan' }}</button></div></td></tr>
    </tbody></table></div>
  </section>

  <section v-if="tab === 'logs'" class="panel">
    <div class="toolbar"><select v-model="logAction" class="select-control" @change="loadLogs"><option value="">Semua aksi</option><option value="sale.">Penjualan</option><option value="purchase.">Pembelian</option><option value="expense.">Biaya</option><option value="user.">Pengguna</option><option value="settings.">Pengaturan</option><option value="event.">Event</option><option value="inventory.">Stok</option></select><div class="toolbar-spacer"></div><span class="muted-count">{{ logs.length }} kejadian terbaru</span></div>
    <div class="table-wrap"><table><thead><tr><th>Waktu</th><th>Pengguna</th><th>Aksi</th><th>Detail</th><th>IP</th></tr></thead><tbody>
      <tr v-if="logsLoading"><td colspan="5" class="table-empty">Memuat log…</td></tr>
      <tr v-else-if="!logs.length"><td colspan="5" class="table-empty">Belum ada aktivitas tercatat.</td></tr>
      <tr v-for="row in logs" v-else :key="row.id"><td>{{ dateTime(row.created_at) }}</td><td>{{ row.user_name || 'Sistem' }}</td><td><code>{{ row.action }}</code></td><td class="sub-cell" style="white-space:normal;max-width:420px">{{ detail(row) }}</td><td>{{ row.ip_address || '—' }}</td></tr>
    </tbody></table></div>
  </section>

  <div v-if="userModal" class="modal-backdrop" @click.self="userModal = false"><section class="modal-card modal-small"><div class="modal-head"><div><span class="eyebrow">PENGGUNA</span><h2>{{ editingUser ? 'Edit Pengguna' : 'Tambah Pengguna' }}</h2></div><button class="icon-action" @click="userModal = false">×</button></div>
    <div v-if="error" class="alert alert-error">{{ error }}</div>
    <form class="form-grid" @submit.prevent="saveUser">
      <label class="field-span-2">Nama<input v-model="userForm.name" required maxlength="120"></label>
      <label>Username (untuk login)<input v-model="userForm.username" required minlength="3" maxlength="60" pattern="[a-z0-9._-]+" placeholder="contoh: kasir1" autocapitalize="none"></label>
      <label>Email<input v-model="userForm.email" type="email" required></label>
      <label>Role<select v-model="userForm.role"><option v-for="r in roles" :key="r" :value="r">{{ r }}</option></select></label>
      <label>Status<select v-model="userForm.is_active"><option :value="true">Aktif</option><option :value="false">Nonaktif</option></select></label>
      <label class="field-span-2">{{ editingUser ? 'Password baru (kosongkan jika tidak diubah)' : 'Password (minimal 10 karakter)' }}<input v-model="userForm.password" type="password" autocomplete="new-password" :required="!editingUser" minlength="10"></label>
      <div class="modal-actions field-span-2"><button type="button" class="btn btn-secondary" @click="userModal = false">Batal</button><button class="btn btn-primary" :disabled="userSaving">{{ userSaving ? 'Menyimpan…' : 'Simpan' }}</button></div>
    </form>
  </section></div>
</template>
