<script setup>
import { onMounted, ref } from 'vue';
import api, { dateOnly, errorMessage, money, unwrapPage } from '../lib/api';

const CATEGORIES = ['Sewa booth', 'Transport', 'Makan & minum', 'Listrik & air', 'Gaji harian', 'Perlengkapan', 'Promosi', 'Lain-lain'];
const today = () => new Date().toLocaleDateString('en-CA');
const expenses = ref([]); const events = ref([]); const loading = ref(false); const saving = ref(false); const error = ref(''); const notice = ref('');
const filterEvent = ref(''); const filterFrom = ref(''); const filterTo = ref(''); const modal = ref(false);
const blank = () => ({ event_id: '', category: CATEGORIES[0], description: '', amount: '', expense_date: today() });
const form = ref(blank());

async function load() {
  loading.value = true; error.value = '';
  try {
    const params = { event_id: filterEvent.value || undefined, from: filterFrom.value || undefined, to: filterTo.value || undefined, per_page: 100 };
    expenses.value = unwrapPage(await api.get('/expenses', { params }));
  } catch (e) { error.value = errorMessage(e); } finally { loading.value = false; }
}
async function loadEvents() { try { events.value = unwrapPage(await api.get('/events', { params: { per_page: 100 } })); } catch { events.value = []; } }
function openCreate() { form.value = blank(); error.value = ''; modal.value = true; }
async function save() {
  saving.value = true; error.value = '';
  try {
    await api.post('/expenses', { ...form.value, event_id: form.value.event_id ? Number(form.value.event_id) : null, amount: Number(form.value.amount) });
    notice.value = 'Biaya tersimpan.'; modal.value = false; await load();
  } catch (e) { error.value = errorMessage(e); } finally { saving.value = false; }
}
async function remove(row) {
  if (!confirm(`Hapus biaya ${row.expense_number} sebesar ${money(row.amount)}?`)) return;
  try { await api.delete(`/expenses/${row.id}`); notice.value = 'Biaya dihapus.'; await load(); } catch (e) { error.value = errorMessage(e); }
}
onMounted(async () => { await Promise.all([load(), loadEvents()]); });
</script>

<template>
  <div class="page-head"><div><span class="eyebrow">FINANCE & REPORTS</span><h1>Biaya Operasional</h1><p>Catat biaya sewa booth, transport, gaji, dan lainnya. Biaya per event dipotong dari laba event; biaya tanpa event dianggap biaya toko.</p></div><button class="btn btn-primary" @click="openCreate">＋ Catat Biaya</button></div>
  <div v-if="error && !modal" class="alert alert-error">{{ error }} <button @click="error = ''">×</button></div>
  <div v-if="notice" class="alert alert-success">{{ notice }} <button @click="notice = ''">×</button></div>
  <section class="panel">
    <div class="report-filter">
      <label>Event<select v-model="filterEvent" @change="load"><option value="">Semua (toko & event)</option><option v-for="e in events" :key="e.id" :value="e.id">{{ e.name }}</option></select></label>
      <label>Dari tanggal<input v-model="filterFrom" type="date" @change="load"></label>
      <label>Sampai tanggal<input v-model="filterTo" type="date" @change="load"></label>
      <div class="toolbar-spacer"></div>
      <div class="report-totals" style="padding:0"><div><small>Total tampil</small><b>{{ money(expenses.reduce((s, r) => s + Number(r.amount), 0)) }}</b></div></div>
    </div>
    <div class="table-wrap"><table><thead><tr><th>No. Biaya</th><th>Tanggal</th><th>Kategori</th><th>Keterangan</th><th>Event / Toko</th><th class="align-right">Jumlah</th><th></th></tr></thead><tbody>
      <tr v-if="loading"><td colspan="7" class="table-empty">Memuat biaya…</td></tr>
      <tr v-else-if="!expenses.length"><td colspan="7" class="table-empty">Belum ada biaya pada filter ini.</td></tr>
      <tr v-for="row in expenses" v-else :key="row.id"><td><b>{{ row.expense_number }}</b><small class="sub-cell">oleh {{ row.creator?.name || '—' }}</small></td><td>{{ dateOnly(row.expense_date) }}</td><td>{{ row.category }}</td><td>{{ row.description }}</td><td><span class="soft-pill" :class="row.event ? 'pill-blue' : 'pill-violet'">{{ row.event ? row.event.name : 'Biaya toko' }}</span></td><td class="align-right strong-cell">{{ money(row.amount) }}</td><td><button class="icon-action danger-text" title="Hapus biaya" @click="remove(row)">×</button></td></tr>
    </tbody></table></div>
  </section>

  <div v-if="modal" class="modal-backdrop" @click.self="modal = false"><section class="modal-card modal-small"><div class="modal-head"><div><span class="eyebrow">BIAYA OPERASIONAL</span><h2>Catat Biaya</h2></div><button class="icon-action" @click="modal = false">×</button></div>
    <div v-if="error" class="alert alert-error">{{ error }}</div>
    <form class="form-grid" @submit.prevent="save">
      <label class="field-span-2">Untuk event<select v-model="form.event_id"><option value="">Biaya toko (bukan event)</option><option v-for="e in events" :key="e.id" :value="e.id">{{ e.name }}</option></select></label>
      <label>Kategori<select v-model="form.category"><option v-for="c in CATEGORIES" :key="c" :value="c">{{ c }}</option></select></label>
      <label>Tanggal<input v-model="form.expense_date" type="date" :max="today()" required></label>
      <label class="field-span-2">Keterangan<input v-model="form.description" maxlength="180" required placeholder="Contoh: Sewa booth hari pertama"></label>
      <label class="field-span-2">Jumlah (Rp)<input v-model="form.amount" type="number" min="1" required></label>
      <div class="modal-actions field-span-2"><button type="button" class="btn btn-secondary" @click="modal = false">Batal</button><button class="btn btn-primary" :disabled="saving">{{ saving ? 'Menyimpan…' : 'Simpan Biaya' }}</button></div>
    </form>
  </section></div>
</template>
