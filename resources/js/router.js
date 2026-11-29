import { createRouter, createWebHistory } from 'vue-router';
import Dashboard from './pages/Dashboard.vue';
import Products from './pages/Products.vue';
import Inventory from './pages/Inventory.vue';
import Transfers from './pages/Transfers.vue';
import Events from './pages/Events.vue';
import POS from './pages/POS.vue';
import Customers from './pages/Customers.vue';
import Promotions from './pages/Promotions.vue';
import Transactions from './pages/Transactions.vue';
import EventClosing from './pages/EventClosing.vue';
import OfflineSetup from './pages/OfflineSetup.vue';

const routes = [
  { path: '/', redirect: '/dashboard' },
  { path: '/dashboard', component: Dashboard, meta: { title: 'Dashboard', section: 'Ringkasan' } },
  { path: '/pos/store', component: POS, props: { channel: 'store' }, meta: { title: 'Kasir Toko', section: 'Point of Sale' } },
  { path: '/pos/event', component: POS, props: { channel: 'event' }, meta: { title: 'Kasir Event', section: 'Point of Sale' } },
  { path: '/offline', component: OfflineSetup, meta: { title: 'Perangkat Offline', section: 'Point of Sale' } },
  { path: '/transactions', component: Transactions, meta: { title: 'Transaksi', section: 'Point of Sale' } },
  { path: '/products', component: Products, meta: { title: 'Produk', section: 'Inventory' } },
  { path: '/inventory', component: Inventory, meta: { title: 'Stok Gudang', section: 'Inventory' } },
  { path: '/transfers', component: Transfers, meta: { title: 'Transfer Stok', section: 'Inventory' } },
  { path: '/events', component: Events, meta: { title: 'Manajemen Event', section: 'Event Management' } },
  { path: '/events/:id/closing', component: EventClosing, props: true, meta: { title: 'Tutup Event', section: 'Event Management' } },
  { path: '/customers', component: Customers, meta: { title: 'Pelanggan & Member', section: 'Customer & Member' } },
  { path: '/promotions', component: Promotions, meta: { title: 'Promosi & Voucher', section: 'Marketing' } },
  { path: '/reports', component: Transactions, meta: { title: 'Laporan Penjualan', section: 'Finance & Reports' } },
];

const router = createRouter({ history: createWebHistory(), routes });
export default router;
