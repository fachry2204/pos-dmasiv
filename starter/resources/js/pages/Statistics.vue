<script setup>
import { RouterLink } from 'vue-router';
import DashboardInsights from '../components/DashboardInsights.vue';
import { permissions } from '../lib/auth';
</script>

<template>
  <div class="page-head">
    <div><span class="eyebrow">RINGKASAN / STATISTIK</span><h1>Statistik &amp; Insight</h1><p>Omzet, transaksi, event teramai, produk dan kategori terlaris, serta rekomendasi tindakan.</p></div>
    <RouterLink v-if="permissions.includes('reports.view')" to="/reports" class="btn btn-secondary">▨ Laporan Laba Lengkap</RouterLink>
  </div>
  <DashboardInsights :heading="false" />
</template>
