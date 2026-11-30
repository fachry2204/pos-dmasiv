<script setup>
import { computed, onMounted, ref, watch } from 'vue';
import api, { dateTime, errorMessage, money } from '../lib/api';

const props = defineProps({ saleId: { type: [Number, String], required: true } });
const emit = defineEmits(['close']);
const sale = ref(null); const loading = ref(true); const error = ref('');
const profile = ref({ store_name: 'POS-DMASIV', store_address: '', store_phone: '', receipt_footer: 'Terima kasih atas kunjungan Anda!' });
async function loadProfile() { try { profile.value = { ...profile.value, ...(await api.get('/store-profile')).data }; } catch { /* keep defaults */ } }
const paperWidth = ref(localStorage.getItem('pos_dmasiv_receipt_width') || '80');
const paymentLabels = { cash: 'Tunai', transfer: 'Transfer bank', debit: 'Kartu debit', credit: 'Kartu kredit', qris: 'QRIS', other: 'Lainnya' };
const discountRows = computed(() => [
  { label: 'Diskon member', value: Number(sale.value?.membership_discount_amount || 0) },
  { label: 'Diskon promosi', value: Number(sale.value?.promotion_discount_amount || 0) },
].filter((row) => row.value > 0));
async function loadReceipt() {
  loading.value = true; error.value = '';
  try { const { data } = await api.get(`/sales/${props.saleId}`); sale.value = data; }
  catch (err) { error.value = errorMessage(err, 'Detail transaksi tidak dapat dimuat.'); }
  finally { loading.value = false; }
}
function printReceipt() { window.print(); }
watch(paperWidth, (value) => localStorage.setItem('pos_dmasiv_receipt_width', value));
onMounted(() => { loadProfile(); loadReceipt(); });
</script>

<template>
  <div class="receipt-backdrop" role="presentation" @click.self="emit('close')">
    <section class="receipt-modal" role="dialog" aria-modal="true" aria-label="Struk transaksi">
      <header class="receipt-toolbar">
        <div><b>Struk transaksi</b><small>Pratinjau cetak thermal</small></div>
        <div class="receipt-actions"><label>Lebar kertas<select v-model="paperWidth" aria-label="Lebar kertas struk"><option value="58">58 mm</option><option value="80">80 mm</option></select></label><button class="btn btn-primary" :disabled="loading || !sale" @click="printReceipt">Cetak struk</button><button class="btn btn-secondary" @click="emit('close')">Tutup</button></div>
      </header>
      <div v-if="loading" class="empty-state">Memuat detail transaksi…</div>
      <div v-else-if="error" class="alert alert-error">{{ error }} <button class="btn btn-secondary" @click="loadReceipt">Coba lagi</button></div>
      <article v-else-if="sale" class="receipt-paper" :class="`receipt-${paperWidth}`">
        <div class="receipt-brand"><div class="receipt-logo">{{ profile.store_name.slice(0,1).toUpperCase() }}</div><h1>{{ profile.store_name }}</h1><p v-if="profile.store_address">{{ profile.store_address }}</p><p v-if="profile.store_phone">Telp. {{ profile.store_phone }}</p><p>{{ sale.location?.name || 'Toko Utama' }}</p><p v-if="sale.event">EVENT: {{ sale.event.name }}</p></div>
        <div v-if="sale.status === 'void'" class="receipt-meta"><div><span>*** TRANSAKSI DIBATALKAN ***</span><b>{{ dateTime(sale.voided_at) }}</b></div><div><span>Alasan</span><b>{{ sale.void_reason }}</b></div><div v-if="sale.void_approver"><span>Disetujui</span><b>{{ sale.void_approver.name }}</b></div></div>
        <div class="receipt-rule"></div>
        <div class="receipt-meta"><div><span>No. transaksi</span><b>{{ sale.sale_number }}</b></div><div><span>Tanggal</span><b>{{ dateTime(sale.completed_at) }}</b></div><div><span>Kasir</span><b>{{ sale.cashier?.name || '—' }}</b></div><div v-if="sale.sales_person"><span>Sales</span><b>{{ sale.sales_person.name }}</b></div><div><span>Pelanggan</span><b>{{ sale.customer_name_snapshot || sale.customer?.name || 'Pelanggan umum' }}</b></div><div v-if="sale.member_number_snapshot"><span>No. member</span><b>{{ sale.member_number_snapshot }}</b></div></div>
        <div class="receipt-rule"></div><div class="receipt-items"><div v-for="item in sale.items || []" :key="item.id" class="receipt-item"><b>{{ item.product_name_snapshot }}</b><div><span>{{ item.quantity }} x {{ money(item.unit_price) }}</span><b>{{ money(item.line_total) }}</b></div><small v-if="Number(item.discount_amount || 0) > 0">Diskon item: -{{ money(item.discount_amount) }}</small></div></div>
        <div class="receipt-rule"></div><div class="receipt-totals"><div><span>Subtotal</span><b>{{ money(sale.subtotal) }}</b></div><template v-if="discountRows.length"><div v-for="row in discountRows" :key="row.label"><span>{{ row.label }}</span><b>-{{ money(row.value) }}</b></div></template><div v-else-if="Number(sale.discount_amount || 0) > 0"><span>Total diskon</span><b>-{{ money(sale.discount_amount) }}</b></div><div v-if="Number(sale.tax_amount || 0) > 0"><span>Pajak</span><b>{{ money(sale.tax_amount) }}</b></div><div class="receipt-grand"><span>TOTAL</span><b>{{ money(sale.grand_total) }}</b></div><div v-for="payment in sale.payments || []" :key="payment.id"><span>{{ paymentLabels[payment.method] || payment.method }}</span><b>{{ money(payment.amount) }}</b></div><div><span>Dibayar</span><b>{{ money(sale.paid_amount) }}</b></div><div><span>Kembalian</span><b>{{ money(sale.change_amount) }}</b></div></div>
        <div class="receipt-rule"></div><div class="receipt-footer"><b>{{ profile.receipt_footer }}</b><p>Simpan struk ini sebagai bukti transaksi.</p><p v-if="sale.points_earned > 0">Poin member diperoleh: {{ sale.points_earned }}</p><small>POS-DMASIV • {{ sale.sale_number }}</small></div>
      </article>
    </section>
  </div>
</template>
