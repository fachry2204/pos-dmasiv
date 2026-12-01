<script setup>
import { computed, onMounted, ref } from 'vue';
import api, { deleteWithConfirm, errorMessage, unwrapPage } from '../lib/api';
import { smartFilter } from '../lib/smartSearch';

const suppliers = ref([]); const search = ref(''); const loading = ref(false); const saving = ref(false); const error = ref(''); const notice = ref('');
const modal = ref(false); const editId = ref(null);
const blank = () => ({ code: '', name: '', contact_person: '', phone: '', email: '', address: '', notes: '', is_active: true });
const form = ref(blank());
async function load() {
  loading.value = true; error.value = '';
  try { suppliers.value = unwrapPage(await api.get('/suppliers', { params: { per_page: 200 } })); }
  catch (e) { error.value = errorMessage(e); } finally { loading.value = false; }
}
function openCreate() { editId.value = null; form.value = blank(); modal.value = true; }
function openEdit(row) { editId.value = row.id; form.value = { ...blank(), ...Object.fromEntries(Object.entries(row).filter(([k]) => k in blank()).map(([k, v]) => [k, v ?? ''])) }; modal.value = true; }
async function save() {
  saving.value = true; error.value = '';
  try {
    const payload = { ...form.value, code: form.value.code || null, email: form.value.email || null };
    if (editId.value) await api.patch(`/suppliers/${editId.value}`, payload); else await api.post('/suppliers', payload);
    notice.value = editId.value ? 'Supplier diperbarui.' : 'Supplier ditambahkan.'; modal.value = false; await load();
  } catch (e) { error.value = errorMessage(e); } finally { saving.value = false; }
}
async function toggle(row) { try { await api.patch(`/suppliers/${row.id}`, { is_active: !row.is_active }); await load(); } catch (e) { error.value = errorMessage(e); } }
const shownSuppliers = computed(() => smartFilter(suppliers.value, search.value, (s) => [s.name, s.code, s.contact_person, s.phone, s.email]));
async function removeSupplier(row) { const r = await deleteWithConfirm(`Hapus supplier "${row.name}"? Tindakan ini tidak dapat dibatalkan.`, `/suppliers/${row.id}`); if (r.cancelled) return; if (r.ok) { notice.value = r.message; error.value = ''; await load(); } else { error.value = r.message; notice.value = ""; } }
onMounted(load);
</script>

<template>
  <div class="page-head"><div><span class="eyebrow">INVENTORY / PEMBELIAN</span><h1>Supplier</h1><p>Daftar pemasok barang untuk pencatatan barang masuk.</p></div><button class="btn btn-primary" @click="openCreate">＋ Tambah Supplier</button></div>
  <div v-if="error && !modal" class="alert alert-error">{{ error }} <button @click="error = ''">×</button></div><div v-if="notice" class="alert alert-success">{{ notice }} <button @click="notice = ''">×</button></div>
  <section class="panel"><div class="toolbar"><div class="search-box"><span>⌕</span><input v-model="search" placeholder="Smart search: nama, kode, kontak, telepon…"><button v-if="search" class="icon-action" @click="search = ''">×</button></div><div class="toolbar-spacer"></div><span class="muted-count">{{ shownSuppliers.length }} supplier</span></div>
    <div class="table-wrap"><table><thead><tr><th>Supplier</th><th>Kontak</th><th>Telepon / Email</th><th class="align-right">Pembelian diterima</th><th>Status</th><th></th></tr></thead><tbody>
      <tr v-if="loading"><td colspan="6" class="table-empty">Memuat supplier…</td></tr>
      <tr v-else-if="!suppliers.length"><td colspan="6" class="table-empty">Belum ada supplier. Tambahkan supplier pertama.</td></tr>
      <tr v-for="row in shownSuppliers" v-else :key="row.id"><td><b>{{ row.name }}</b><small class="sub-cell">{{ row.code }}</small></td><td>{{ row.contact_person || '—' }}</td><td>{{ row.phone || '—' }}<small class="sub-cell">{{ row.email || '' }}</small></td><td class="align-right">{{ row.purchases_count || 0 }}</td><td><span class="soft-pill" :class="row.is_active ? 'pill-green' : 'pill-gray'">{{ row.is_active ? 'Aktif' : 'Nonaktif' }}</span></td><td><div class="row-actions"><button class="icon-action" title="Edit supplier" @click="openEdit(row)">✎</button><button class="icon-action" :title="row.is_active ? 'Nonaktifkan' : 'Aktifkan'" @click="toggle(row)">⋯</button><button class="icon-action danger-action" title="Hapus supplier" @click="removeSupplier(row)">✕</button></div></td></tr>
    </tbody></table></div>
  </section>
  <div v-if="modal" class="modal-backdrop" @click.self="modal = false"><section class="modal-card"><div class="modal-head"><div><span class="eyebrow">DATA SUPPLIER</span><h2>{{ editId ? 'Edit Supplier' : 'Tambah Supplier' }}</h2></div><button class="icon-action" @click="modal = false">×</button></div>
    <div v-if="error" class="alert alert-error">{{ error }}</div>
    <form class="form-grid" @submit.prevent="save"><label class="field-span-2">Nama supplier<input v-model="form.name" required maxlength="180" placeholder="Contoh: CV Konveksi Maju"></label><label>Kode<input v-model="form.code" maxlength="40" placeholder="Otomatis jika kosong"></label><label>Nama kontak<input v-model="form.contact_person" maxlength="120"></label><label>Telepon<input v-model="form.phone" maxlength="40"></label><label>Email<input v-model="form.email" type="email"></label><label class="field-span-2">Alamat<textarea v-model="form.address" rows="2"></textarea></label><label class="field-span-2">Catatan<textarea v-model="form.notes" rows="2" placeholder="Termin pembayaran, minimal order, dll."></textarea></label><div class="modal-actions field-span-2"><button type="button" class="btn btn-secondary" @click="modal = false">Batal</button><button class="btn btn-primary" :disabled="saving">{{ saving ? 'Menyimpan…' : 'Simpan Supplier' }}</button></div></form>
  </section></div>
</template>
