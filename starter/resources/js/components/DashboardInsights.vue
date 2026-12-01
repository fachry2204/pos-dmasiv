<script setup>
import { computed, onMounted, ref } from 'vue';
import api, { errorMessage, money } from '../lib/api';

const props = defineProps({ heading: { type: Boolean, default: true } });
const range = ref('month');
const data = ref(null); const loading = ref(false); const error = ref('');
const RANGES = [['today', 'Hari ini'], ['week', '7 hari'], ['month', 'Bulan ini']];
const PAY = { cash: 'Tunai', qris: 'QRIS', transfer: 'Transfer', debit: 'Kartu debit', credit: 'Kartu kredit', other: 'Lainnya' };
const s = computed(() => data.value?.summary || {});
const maxEvent = computed(() => Math.max(1, ...(data.value?.events || []).map(e => e.revenue)));
const short = (v) => { const n = Number(v || 0); if (n >= 1e9) return `Rp ${(n / 1e9).toLocaleString('id-ID', { maximumFractionDigits: 1 })} M`; if (n >= 1e6) return `Rp ${(n / 1e6).toLocaleString('id-ID', { maximumFractionDigits: 1 })} jt`; return money(n); };
const pct = (v) => `${Number(v || 0).toLocaleString('id-ID', { maximumFractionDigits: 1 })}%`;
const vsLabel = computed(() => ({ today: 'vs kemarin', week: 'vs 7 hari sebelumnya', month: 'vs periode lalu' }[range.value]));

async function load() {
  loading.value = true; error.value = '';
  try { data.value = (await api.get('/dashboard/insights', { params: { range: range.value } })).data; }
  catch (e) { error.value = errorMessage(e); } finally { loading.value = false; }
}
function setRange(v) { range.value = v; load(); }
onMounted(load);
</script>

<template>
  <section class="insights">
    <div class="ins-head" :class="{ 'ins-head-bare': !heading }">
      <div v-if="heading"><span class="eyebrow">STATISTIK &amp; INSIGHT</span><h2>Analisis Penjualan</h2><p>Dibandingkan dengan periode sebelumnya yang sama panjangnya.</p></div><p v-else class="ins-period">Periode dibandingkan dengan periode sebelumnya yang sama panjangnya.</p>
      <div class="quick-range"><button v-for="[v, l] in RANGES" :key="v" :class="{ active: range === v }" @click="setRange(v)">{{ l }}</button></div>
    </div>
    <div v-if="error" class="alert alert-error">{{ error }}</div>
    <div v-if="loading && !data" class="empty-state">Menghitung statistik…</div>
    <template v-if="data">
      <div class="kpis">
        <div class="kpi"><small>Omzet bersih</small><b>{{ money(s.revenue) }}</b><span v-if="s.revenue_change !== null" :class="s.revenue_change >= 0 ? 'up' : 'down'">{{ s.revenue_change >= 0 ? '▲' : '▼' }} {{ pct(Math.abs(s.revenue_change)) }}</span> <em>{{ s.revenue_change === null ? 'belum ada pembanding' : vsLabel }}</em></div>
        <div class="kpi"><small>Transaksi</small><b>{{ s.transactions }}</b><span v-if="s.transactions_change !== null" :class="s.transactions_change >= 0 ? 'up' : 'down'">{{ s.transactions_change >= 0 ? '▲' : '▼' }} {{ pct(Math.abs(s.transactions_change)) }}</span> <em>rata-rata {{ (s.transactions / (s.days || 1)).toLocaleString('id-ID', { maximumFractionDigits: 1 }) }} / hari</em></div>
        <div class="kpi"><small>Rata-rata per transaksi</small><b>{{ money(s.average) }}</b><span v-if="s.average_change !== null" :class="s.average_change >= 0 ? 'up' : 'down'">{{ s.average_change >= 0 ? '▲' : '▼' }} {{ pct(Math.abs(s.average_change)) }}</span> <em>{{ vsLabel }}</em></div>
        <div class="kpi" v-if="s.gross_profit !== null"><small>Laba kotor · margin</small><b>{{ money(s.gross_profit) }}</b><span class="up">{{ pct(s.margin_percent) }}</span> <em>setelah HPP</em></div>
        <div class="kpi" v-else><small>Kanal toko · event</small><b>{{ pct(data.channels.store.share) }} · {{ pct(data.channels.event.share) }}</b><em>porsi omzet</em></div>
      </div>

      <div class="cards">
        <div v-for="(ins, i) in data.insights" :key="i" class="ins-card" :class="{ dark: i === 0 }"><small>{{ { trend: 'TREN', product: 'PRODUK UNGGULAN', event: 'EVENT TERAMAI', action: 'PERLU TINDAKAN' }[ins.type] || 'INSIGHT' }}</small><b>{{ ins.title }}</b><p>{{ ins.text }}</p></div>
      </div>

      <div class="row3">
        <div class="box"><h3>Produk terlaris</h3><p class="cap">Berdasarkan omzet bersih periode ini</p>
          <table class="mini"><thead><tr><th>Produk</th><th class="r">Qty</th><th class="r">Omzet</th><th v-if="data.top_products[0]?.margin_percent !== null && data.top_products.length" class="r">Margin</th></tr></thead>
            <tbody><tr v-if="!data.top_products.length"><td colspan="4" class="muted">Belum ada penjualan.</td></tr>
              <tr v-for="(p, i) in data.top_products" :key="p.product_id"><td><span class="rank">{{ i + 1 }}</span>{{ p.name }}</td><td class="r">{{ p.quantity }}</td><td class="r">{{ money(p.revenue) }}</td><td v-if="p.margin_percent !== null" class="r">{{ pct(p.margin_percent) }}</td></tr></tbody></table></div>
        <div class="box"><h3>Kanal penjualan</h3><p class="cap">Toko utama dibanding event</p>
          <div class="split"><i :style="{ width: data.channels.store.share + '%' }"></i><i class="ev" :style="{ width: data.channels.event.share + '%' }"></i></div>
          <div class="legend"><span>Toko {{ pct(data.channels.store.share) }} · {{ short(data.channels.store.amount) }}</span><span class="ev">Event {{ pct(data.channels.event.share) }} · {{ short(data.channels.event.amount) }}</span></div>
          <h3 class="mt">Metode pembayaran</h3><p class="cap">Porsi nilai transaksi</p>
          <p v-if="!data.payments.length" class="muted">Belum ada pembayaran.</p>
          <div v-for="pay in data.payments" :key="pay.method" class="bar"><span>{{ PAY[pay.method] || pay.method }}</span><div class="t"><i :style="{ width: pay.share + '%' }"></i></div><b>{{ pct(pay.share) }}</b></div></div>
        <div class="box"><h3>Pelanggan member</h3><p class="cap">Porsi omzet dari member</p>
          <div class="donut" :style="{ background: `conic-gradient(#8a1126 0 ${data.members.member_share}%, #f3c3cc ${data.members.member_share}% 100%)` }"><div>{{ pct(data.members.member_share) }}</div></div>
          <div class="bar"><span>Member</span><div class="t"><i :style="{ width: data.members.member_share + '%' }"></i></div><b>{{ short(data.members.member_revenue) }}</b></div>
          <div class="bar"><span>Umum</span><div class="t"><i :style="{ width: (100 - data.members.member_share) + '%' }"></i></div><b>{{ short(data.members.other_revenue) }}</b></div>
          <p class="cap mt-s">{{ data.members.new_members }} member baru · {{ data.members.points_given.toLocaleString('id-ID') }} poin diberikan</p></div>
      </div>

      <div class="row2">
        <div class="box"><h3>Event teramai</h3><p class="cap">Total penjualan per event pada periode ini</p>
          <p v-if="!data.events.length" class="muted">Belum ada penjualan event pada periode ini.</p>
          <div v-else class="ev-chart">
            <div v-for="ev in data.events" :key="ev.event_id" class="ev-col" :title="`${ev.name}: ${money(ev.revenue)} · ${ev.transactions} transaksi`">
              <span class="ev-val">{{ short(ev.revenue) }}</span>
              <div class="ev-bar" :style="{ height: Math.max(6, ev.revenue / maxEvent * 100) + '%' }"></div>
              <span class="ev-name">{{ ev.name }}</span><span class="ev-sub">{{ ev.transactions }} transaksi</span>
            </div>
          </div></div>
        <div class="box"><h3>Kategori terlaris</h3><p class="cap">Porsi omzet per kategori</p>
          <p v-if="!data.categories.length" class="muted">Belum ada penjualan.</p>
          <div v-for="c in data.categories" :key="c.name" class="bar"><span>{{ c.name }}</span><div class="t"><i :style="{ width: c.share + '%' }"></i></div><b>{{ pct(c.share) }}</b></div></div>
      </div>
    </template>
  </section>
</template>

<style scoped>
.ins-head-bare { align-items: center; }
.ins-period { margin: 0; color: #8a7d80; font-size: 14px; }
.insights { margin-top: 26px; }
.ins-head { display: flex; justify-content: space-between; align-items: flex-end; gap: 16px; margin-bottom: 16px; flex-wrap: wrap; }
.ins-head h2 { font-size: 24px; margin: 6px 0 4px; color: #24181a; letter-spacing: -.5px; }
.ins-head p { margin: 0; font-size: 13.5px; color: #8a7d80; }
.kpis, .cards { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 16px; margin-bottom: 16px; }
.kpi, .box, .ins-card { background: #fff; border: 1px solid #efe6e7; border-radius: 18px; padding: 18px 20px; box-shadow: 0 12px 34px #2a060c0d; }
.kpi small { display: block; font-size: 13px; color: #8a7d80; }
.kpi b { display: block; font-size: 26px; color: #24181a; margin: 8px 0 6px; letter-spacing: -.5px; }
.kpi em { font-style: normal; font-size: 12px; color: #a99ea1; }
.up { color: #13a66b; font-weight: 800; font-size: 13px; } .down { color: #c0263f; font-weight: 800; font-size: 13px; }
.ins-card small { font-size: 11px; letter-spacing: 1.4px; font-weight: 800; color: #9b1230; }
.ins-card b { display: block; font-size: 16px; margin: 8px 0 6px; line-height: 1.35; color: #24181a; }
.ins-card p { margin: 0; font-size: 13px; color: #6f6366; line-height: 1.5; }
.ins-card.dark { background: linear-gradient(140deg, #8a1126, #4a0712); border: 0; }
.ins-card.dark small, .ins-card.dark b, .ins-card.dark p { color: #fff; } .ins-card.dark small { opacity: .8; } .ins-card.dark p { opacity: .9; }
.row3 { display: grid; grid-template-columns: 1.25fr 1fr 1fr; gap: 16px; margin-bottom: 16px; }
.row2 { display: grid; grid-template-columns: 1.4fr 1fr; gap: 16px; }
.box h3 { margin: 0 0 4px; font-size: 16px; color: #24181a; } .cap { margin: 0 0 14px; font-size: 12.5px; color: #8a7d80; } .mt, .box h3.mt { margin-top: 26px; } .mt-s { margin-top: 10px; }
.muted { color: #a99ea1; font-size: 13px; }
.mini { width: 100%; border-collapse: collapse; } .mini th { background: none; padding: 8px 6px; font-size: 11.5px; } .mini td { padding: 10px 6px; font-size: 13px; } .r { text-align: right; }
.rank { display: inline-grid; place-items: center; width: 22px; height: 22px; border-radius: 7px; background: #fbeef1; color: #9b1230; font-weight: 800; font-size: 12px; margin-right: 8px; }
.split { display: flex; height: 14px; border-radius: 8px; overflow: hidden; background: #f6e6e9; margin: 4px 0 12px; } .split i { display: block; background: #8a1126; } .split i.ev { background: #f09aa8; }
.legend { display: flex; flex-wrap: wrap; gap: 8px 14px; font-size: 13px; color: #4a3d40; } .legend span:before { content: ""; display: inline-block; width: 10px; height: 10px; border-radius: 3px; background: #8a1126; margin-right: 6px; } .legend span.ev:before { background: #f09aa8; }
.bar { display: grid; grid-template-columns: 110px 1fr 80px; align-items: center; gap: 10px; margin: 10px 0; font-size: 13px; color: #4a3d40; }
.bar .t { height: 9px; border-radius: 6px; background: #f6e6e9; overflow: hidden; } .bar .t i { display: block; height: 100%; border-radius: 6px; background: linear-gradient(90deg, #d94559, #8a1126); }
.bar b { text-align: right; color: #24181a; }
.donut { width: 118px; height: 118px; border-radius: 50%; display: grid; place-items: center; margin: 2px auto 10px; } .donut div { width: 76px; height: 76px; border-radius: 50%; background: #fff; display: grid; place-items: center; font-weight: 800; font-size: 17px; color: #24181a; }
.ev-chart { display: flex; align-items: flex-end; gap: 14px; height: 220px; padding-top: 8px; }
.ev-col { flex: 1; min-width: 0; height: 100%; display: flex; flex-direction: column; align-items: center; justify-content: flex-end; gap: 6px; }
.ev-bar { width: min(56px, 80%); border-radius: 8px 8px 0 0; background: linear-gradient(180deg, #e87584, #8a1126); }
.ev-val { font-size: 12px; font-weight: 800; color: #24181a; }
.ev-name { font-size: 12px; color: #4a3d40; font-weight: 700; text-align: center; max-width: 100%; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.ev-sub { font-size: 11px; color: #a99ea1; }
@media (max-width: 1100px) { .kpis, .cards { grid-template-columns: repeat(2, 1fr); } .row3, .row2 { grid-template-columns: 1fr; } }
@media (max-width: 560px) { .kpis, .cards { gap: 10px; } .kpi, .box, .ins-card { padding: 14px; min-width: 0; } .kpi b { font-size: 19px; overflow-wrap: anywhere; } .ins-head .quick-range { width: 100%; } .ins-head .quick-range button { flex: 1; } }
</style>
