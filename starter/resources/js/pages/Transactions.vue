<script setup>
import { computed, onMounted, ref } from 'vue';
import api, { dateTime, errorMessage, money, unwrapPage } from '../lib/api';
import ReceiptModal from '../components/ReceiptModal.vue';
import { currentUser, permissions } from '../lib/auth';

const rows = ref([]); const loading = ref(false); const error = ref(''); const channel = ref(''); const from = ref(''); const to = ref(''); const receiptSaleId = ref(null);
async function load() { loading.value = true; error.value = ''; try { const { data } = await api.get('/sales', { params: { channel: channel.value || undefined, from: from.value || undefined, to: to.value || undefined, per_page: 100 } }); rows.value = unwrapPage({ data }); } catch (e) { error.value = errorMessage(e); } finally { loading.value = false; } }
function setQuick(period) { const end = new Date(); const start = new Date(); if (period === 'week') start.setDate(end.getDate() - 6); else if (period === 'month') start.setDate(1); from.value = start.toISOString().slice(0,10); to.value = end.toISOString().slice(0,10); load(); }
const completedRows = computed(() => rows.value.filter(r => r.status === 'completed'));
const completedTotal = computed(() => completedRows.value.reduce((s, r) => s + Number(r.grand_total || 0), 0));
const canVoidDirectly = computed(() => permissions.value.includes('sales.void'));
const voidTarget = ref(null); const voidForm = ref({ reason: '', approver_email: '', approver_password: '' }); const voiding = ref(false); const voidError = ref(''); const notice = ref('');
function canRequestVoid(sale) { return sale.status === 'completed' && (canVoidDirectly.value || [sale.cashier_id, sale.sales_person_id].includes(currentUser.value?.id)); }
function openVoid(sale) { voidTarget.value = sale; voidForm.value = { reason: '', approver_email: '', approver_password: '' }; voidError.value = ''; }
async function submitVoid() {
  voiding.value = true; voidError.value = '';
  try {
    const payload = { reason: voidForm.value.reason };
    if (!canVoidDirectly.value) Object.assign(payload, { approver_email: voidForm.value.approver_email, approver_password: voidForm.value.approver_password });
    const { data } = await api.post(`/sales/${voidTarget.value.id}/void`, payload);
    notice.value = `Transaksi ${data.sale_number} dibatalkan. Stok dan poin member sudah dikembalikan.`;
    voidTarget.value = null;
    await load();
  } catch (e) { voidError.value = errorMessage(e); } finally { voiding.value = false; voidForm.value.approver_password = ''; }
}
/* Refund sebagian */
const refundTarget = ref(null); const refundSaving = ref(false); const refundError = ref(''); const refundLines = ref({}); const refundForm = ref({ reason: '', method: 'cash', approver_email: '', approver_password: '' });
async function openRefund(sale) {
  refundError.value = ''; refundForm.value = { reason: '', method: 'cash', approver_email: '', approver_password: '' };
  try {
    const { data } = await api.get(`/sales/${sale.id}`);
    refundTarget.value = data; refundLines.value = Object.fromEntries((data.items || []).map(i => [i.id, 0]));
  } catch (e) { error.value = errorMessage(e); }
}
const refundableLeft = (item) => Number(item.quantity) - Number(item.refunded_quantity || 0);
const refundTotalPreview = computed(() => {
  if (!refundTarget.value) return 0;
  const lines = refundTarget.value.items || [];
  const linesTotal = lines.reduce((s, i) => s + Number(i.line_total), 0);
  const ratio = linesTotal > 0 ? Number(refundTarget.value.grand_total) / linesTotal : 0;
  return lines.reduce((s, i) => s + (Number(refundLines.value[i.id] || 0) / Number(i.quantity)) * Number(i.line_total) * ratio, 0);
});
async function submitRefund() {
  refundSaving.value = true; refundError.value = '';
  try {
    const items = Object.entries(refundLines.value).filter(([, q]) => Number(q) > 0).map(([id, q]) => ({ sale_item_id: Number(id), quantity: Number(q) }));
    const payload = { reason: refundForm.value.reason, method: refundForm.value.method, items };
    if (!canVoidDirectly.value) Object.assign(payload, { approver_email: refundForm.value.approver_email, approver_password: refundForm.value.approver_password });
    const { data } = await api.post(`/sales/${refundTarget.value.id}/refunds`, payload);
    notice.value = `Refund ${money(data.amount)} untuk ${refundTarget.value.sale_number} tercatat. Stok dikembalikan.`;
    refundTarget.value = null; await load();
  } catch (e) { refundError.value = errorMessage(e); } finally { refundSaving.value = false; refundForm.value.approver_password = ''; }
}
const statusLabel = { completed: 'Selesai', void: 'Dibatalkan', refunded: 'Refund', draft: 'Draft' };
onMounted(load);
</script>

<template>
  <div class="page-head"><div><span class="eyebrow">FINANCE & REPORTS</span><h1>Transaksi Penjualan</h1><p>Riwayat transaksi kasir toko dan event dengan filter periode.</p></div><button class="btn btn-secondary" @click="load">↻ Perbarui data</button></div>
  <div v-if="error" class="alert alert-error">{{ error }}</div><div v-if="notice" class="alert alert-success">{{ notice }} <button @click="notice = ''">×</button></div><section class="panel"><div class="report-filter"><div class="quick-range"><button @click="setQuick('today')">Hari ini</button><button @click="setQuick('week')">7 hari</button><button @click="setQuick('month')">Bulan ini</button></div><label>Dari tanggal<input v-model="from" type="date"></label><label>Sampai tanggal<input v-model="to" type="date"></label><label>Kanal<select v-model="channel"><option value="">Semua kanal</option><option value="store">Toko</option><option value="event">Event</option></select></label><button class="btn btn-primary" @click="load">Terapkan filter</button></div><div class="report-totals"><div><small>Transaksi selesai tampil</small><b>{{ completedRows.length }}<small v-if="rows.length - completedRows.length" class="sub-cell">{{ rows.length - completedRows.length }} dibatalkan</small></b></div><div><small>Total penjualan tampil</small><b>{{ money(completedTotal) }}</b></div><div><small>Rata-rata transaksi</small><b>{{ money(completedRows.length ? completedTotal / completedRows.length : 0) }}</b></div></div><div class="table-wrap"><table><thead><tr><th>No. Transaksi</th><th>Tanggal</th><th>Kanal</th><th>Event / Lokasi</th><th>Kasir / Sales</th><th>Pelanggan</th><th class="align-right">Subtotal</th><th class="align-right">Diskon</th><th class="align-right">Total</th><th>Aksi</th></tr></thead><tbody><tr v-if="loading"><td colspan="10" class="table-empty">Memuat transaksi…</td></tr><tr v-else-if="!rows.length"><td colspan="10" class="table-empty">Tidak ada transaksi untuk filter ini.</td></tr><tr v-for="sale in rows" :key="sale.id"><td><b :class="{ 'text-muted': sale.status === 'void' }">{{ sale.sale_number }}</b><small class="sub-cell">{{ sale.items_count ?? '—' }} item · <span class="soft-pill" :class="sale.status === 'completed' ? 'pill-green' : 'pill-gray'">{{ statusLabel[sale.status] || sale.status }}</span></small></td><td>{{ dateTime(sale.completed_at) }}</td><td><span class="soft-pill" :class="sale.channel === 'event' ? 'pill-blue' : 'pill-violet'">{{ sale.channel === 'event' ? 'Event' : 'Toko' }}</span></td><td>{{ sale.event?.name || sale.location?.name || 'Toko Utama' }}</td><td>{{ sale.sales_person?.name || sale.cashier?.name || '—' }}</td><td>{{ sale.customer?.name || sale.customer_name_snapshot || 'Umum' }}</td><td class="align-right">{{ money(sale.subtotal) }}</td><td class="align-right discount-value">{{ money(sale.discount_amount) }}</td><td class="align-right strong-cell">{{ money(sale.grand_total) }}</td><td><div class="row-actions"><button class="btn btn-secondary btn-small" @click="receiptSaleId = sale.id">Cetak</button><button v-if="canRequestVoid(sale)" class="btn btn-secondary btn-small danger-text" @click="openVoid(sale)">Batalkan</button><button v-if="canRequestVoid(sale) && sale.status !== 'void'" class="btn btn-secondary btn-small" @click="openRefund(sale)">Refund</button></div></td></tr></tbody></table></div></section>
  <div v-if="voidTarget" class="modal-backdrop" @click.self="voidTarget = null"><section class="modal-card modal-small"><div class="modal-head"><div><span class="eyebrow">PEMBATALAN TRANSAKSI</span><h2>Batalkan {{ voidTarget.sale_number }}</h2></div><button class="icon-action" @click="voidTarget = null">×</button></div><div class="alert alert-warning">Total {{ money(voidTarget.grand_total) }} akan dibatalkan. Stok dikembalikan ke lokasi transaksi, poin member ditarik, dan kuota promo/voucher dipulihkan. Uang pembayaran dikembalikan ke pelanggan secara manual.</div><div v-if="voidError" class="alert alert-error">{{ voidError }}</div><form class="form-grid" @submit.prevent="submitVoid"><label class="field-span-2">Alasan pembatalan<textarea v-model="voidForm.reason" rows="2" required minlength="5" maxlength="500" placeholder="Contoh: salah input jumlah barang"></textarea></label><template v-if="!canVoidDirectly"><label>Email supervisor<input v-model="voidForm.approver_email" type="email" required autocomplete="off"></label><label>Password supervisor<input v-model="voidForm.approver_password" type="password" required autocomplete="new-password"></label></template><div class="modal-actions field-span-2"><button type="button" class="btn btn-secondary" @click="voidTarget = null">Batal</button><button class="btn btn-primary" :disabled="voiding">{{ voiding ? 'Memproses…' : 'Setujui Pembatalan' }}</button></div></form></section></div>
  <div v-if="refundTarget" class="modal-backdrop" @click.self="refundTarget = null"><section class="modal-card"><div class="modal-head"><div><span class="eyebrow">REFUND SEBAGIAN</span><h2>{{ refundTarget.sale_number }}</h2><small class="sub-cell">Total transaksi {{ money(refundTarget.grand_total) }} · sudah direfund {{ money(refundTarget.refunded_amount || 0) }}</small></div><button class="icon-action" @click="refundTarget = null">×</button></div>
    <div v-if="refundError" class="alert alert-error">{{ refundError }}</div>
    <div class="table-wrap"><table><thead><tr><th>Produk</th><th class="align-right">Sisa bisa direfund</th><th class="align-right">Jumlah refund</th></tr></thead><tbody>
      <tr v-for="item in refundTarget.items" :key="item.id"><td><b>{{ item.product?.name || item.product_name_snapshot }}</b><small class="sub-cell">{{ money(item.line_total) }}</small></td><td class="align-right">{{ refundableLeft(item) }}</td><td class="align-right"><input v-model.number="refundLines[item.id]" class="table-input" type="number" min="0" :max="refundableLeft(item)" :disabled="refundableLeft(item) < 1"></td></tr>
    </tbody></table></div>
    <form class="form-grid" style="margin-top:12px" @submit.prevent="submitRefund">
      <label class="field-span-2">Alasan refund<textarea v-model="refundForm.reason" rows="2" required minlength="5" maxlength="500"></textarea></label>
      <label>Dikembalikan lewat<select v-model="refundForm.method"><option value="cash">Tunai</option><option value="transfer">Transfer bank</option><option value="qris">QRIS</option><option value="debit">Kartu debit</option><option value="credit">Kartu kredit</option><option value="other">Lainnya</option></select></label>
      <div class="cart-totals field-span-2"><div class="grand-total"><span>Perkiraan jumlah refund</span><strong>{{ money(refundTotalPreview) }}</strong></div></div>
      <template v-if="!canVoidDirectly"><label>Email supervisor<input v-model="refundForm.approver_email" type="email" required autocomplete="off"></label><label>Password supervisor<input v-model="refundForm.approver_password" type="password" required autocomplete="new-password"></label></template>
      <p class="helper-text field-span-2">Uang dikembalikan ke pelanggan secara manual sesuai metode di atas. Poin member ikut ditarik secara proporsional.</p>
      <div class="modal-actions field-span-2"><button type="button" class="btn btn-secondary" @click="refundTarget = null">Batal</button><button class="btn btn-primary" :disabled="refundSaving">{{ refundSaving ? 'Memproses…' : 'Proses Refund' }}</button></div>
    </form>
  </section></div>
  <ReceiptModal v-if="receiptSaleId" :sale-id="receiptSaleId" @close="receiptSaleId = null" />
</template>
