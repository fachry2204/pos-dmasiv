<script setup>
import { computed, onMounted, ref } from 'vue';
import api, { dateOnly, errorMessage, money } from '../lib/api';

const METHODS = [['transfer', 'Transfer bank'], ['cash', 'Tunai'], ['qris', 'QRIS'], ['debit', 'Kartu debit'], ['credit', 'Kartu kredit'], ['other', 'Lainnya']];
const today = () => new Date().toLocaleDateString('en-CA');
const data = ref({ total_outstanding: 0, total_overdue: 0, by_supplier: [], invoices: [] });
const loading = ref(false); const error = ref(''); const notice = ref(''); const supplierFilter = ref('');
const target = ref(null); const saving = ref(false); const payError = ref('');
const blankPay = () => ({ amount: '', method: 'transfer', reference_number: '', paid_at: today(), notes: '' });
const pay = ref(blankPay());
const invoices = computed(() => data.value.invoices);

async function load() {
  loading.value = true; error.value = '';
  try { data.value = (await api.get('/supplier-payables', { params: { supplier_id: supplierFilter.value || undefined } })).data; }
  catch (e) { error.value = errorMessage(e); } finally { loading.value = false; }
}
function openPay(row) { target.value = row; pay.value = { ...blankPay(), amount: row.outstanding }; payError.value = ''; }
async function submitPay() {
  saving.value = true; payError.value = '';
  try {
    await api.post(`/purchases/${target.value.id}/payments`, { ...pay.value, amount: Number(pay.value.amount), reference_number: pay.value.reference_number || null, notes: pay.value.notes || null });
    notice.value = `Pembayaran untuk ${target.value.purchase_number} tercatat.`; target.value = null; await load();
  } catch (e) { payError.value = errorMessage(e); } finally { saving.value = false; }
}
onMounted(load);
</script>

<template>
  <div class="page-head"><div><span class="eyebrow">FINANCE & REPORTS</span><h1>Hutang Supplier</h1><p>Faktur barang masuk yang belum lunas. Catat pembayaran sebagian atau lunas per faktur.</p></div><button class="btn btn-secondary" @click="load">↻ Perbarui</button></div>
  <div v-if="error" class="alert alert-error">{{ error }} <button @click="error = ''">×</button></div>
  <div v-if="notice" class="alert alert-success">{{ notice }} <button @click="notice = ''">×</button></div>
  <section class="panel">
    <div class="report-filter">
      <label>Supplier<select v-model="supplierFilter" @change="load"><option value="">Semua supplier</option><option v-for="s in data.by_supplier" :key="s.supplier_id" :value="s.supplier_id">{{ s.supplier_name }}</option></select></label>
    </div>
    <div class="report-totals">
      <div><small>Total hutang</small><b>{{ money(data.total_outstanding) }}</b><small class="sub-cell">{{ invoices.length }} faktur belum lunas</small></div>
      <div><small>Sudah jatuh tempo</small><b class="text-red">{{ money(data.total_overdue) }}</b><small class="sub-cell">Perlu segera dibayar</small></div>
      <div><small>Supplier dengan hutang</small><b>{{ data.by_supplier.length }}</b></div>
    </div>
  </section>
  <section class="panel">
    <div class="panel-head panel-pad"><div><h2>Faktur belum lunas</h2><p>Diurutkan dari jatuh tempo terdekat.</p></div></div>
    <div class="table-wrap"><table><thead><tr><th>No. Pembelian</th><th>Supplier</th><th>No. Faktur</th><th>Tanggal</th><th>Jatuh tempo</th><th class="align-right">Total</th><th class="align-right">Sudah dibayar</th><th class="align-right">Sisa hutang</th><th></th></tr></thead><tbody>
      <tr v-if="loading"><td colspan="9" class="table-empty">Memuat hutang…</td></tr>
      <tr v-else-if="!invoices.length"><td colspan="9" class="table-empty">Tidak ada hutang supplier. Semua faktur sudah lunas.</td></tr>
      <tr v-for="row in invoices" v-else :key="row.id"><td><b>{{ row.purchase_number }}</b></td><td>{{ row.supplier_name }}</td><td>{{ row.supplier_invoice_number || '—' }}</td><td>{{ dateOnly(row.purchase_date) }}</td><td><span v-if="row.due_date" class="soft-pill" :class="row.overdue ? 'pill-amber' : 'pill-gray'">{{ dateOnly(row.due_date) }}{{ row.overdue ? ' · lewat' : '' }}</span><span v-else class="muted-text">Tanpa jatuh tempo</span></td><td class="align-right">{{ money(row.grand_total) }}</td><td class="align-right">{{ money(row.paid_amount) }}</td><td class="align-right strong-cell" :class="row.overdue ? 'text-red' : ''">{{ money(row.outstanding) }}</td><td><button class="btn btn-primary btn-small" @click="openPay(row)">Bayar</button></td></tr>
    </tbody></table></div>
  </section>

  <div v-if="target" class="modal-backdrop" @click.self="target = null"><section class="modal-card modal-small"><div class="modal-head"><div><span class="eyebrow">PEMBAYARAN SUPPLIER</span><h2>{{ target.supplier_name }}</h2><small class="sub-cell">{{ target.purchase_number }} · sisa {{ money(target.outstanding) }}</small></div><button class="icon-action" @click="target = null">×</button></div>
    <div v-if="payError" class="alert alert-error">{{ payError }}</div>
    <form class="form-grid" @submit.prevent="submitPay">
      <label>Jumlah bayar (Rp)<input v-model="pay.amount" type="number" min="1" :max="target.outstanding" required></label>
      <label>Metode<select v-model="pay.method"><option v-for="[v, l] in METHODS" :key="v" :value="v">{{ l }}</option></select></label>
      <label>Tanggal bayar<input v-model="pay.paid_at" type="date" :max="today()" required></label>
      <label>No. referensi<input v-model="pay.reference_number" maxlength="100" placeholder="Opsional"></label>
      <label class="field-span-2">Catatan<input v-model="pay.notes" maxlength="500" placeholder="Opsional"></label>
      <div class="modal-actions field-span-2"><button type="button" class="btn btn-secondary" @click="target = null">Batal</button><button class="btn btn-primary" :disabled="saving">{{ saving ? 'Menyimpan…' : 'Catat Pembayaran' }}</button></div>
    </form>
  </section></div>
</template>
