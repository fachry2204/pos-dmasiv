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
import Reports from './pages/Reports.vue';
import Purchases from './pages/Purchases.vue';
import Suppliers from './pages/Suppliers.vue';
import Expenses from './pages/Expenses.vue';
import Payables from './pages/Payables.vue';
import Settings from './pages/Settings.vue';
import StockCounts from './pages/StockCounts.vue';
const Labels = () => import('./pages/Labels.vue');
const Statistics = () => import('./pages/Statistics.vue');

const routes = [
  { path: '/', redirect: '/dashboard' },
  { path: '/dashboard', component: Dashboard, meta: { title: 'Dashboard', section: 'Ringkasan' } },
  { path: '/statistics', component: Statistics, meta: { title: 'Statistik', section: 'Ringkasan' } },
  { path: '/pos/store', component: POS, props: { channel: 'store' }, meta: { title: 'Kasir Toko', section: 'Point of Sale' } },
  { path: '/pos/event', component: POS, props: { channel: 'event' }, meta: { title: 'Kasir Event', section: 'Point of Sale' } },
  { path: '/transactions', component: Transactions, meta: { title: 'Transaksi', section: 'Point of Sale' } },
  { path: '/products', component: Products, meta: { title: 'Produk', section: 'Inventory' } },
  { path: '/inventory', component: Inventory, meta: { title: 'Stok Gudang', section: 'Inventory' } },
  { path: '/purchases', component: Purchases, meta: { title: 'Barang Masuk', section: 'Inventory' } },
  { path: '/suppliers', component: Suppliers, meta: { title: 'Supplier', section: 'Inventory' } },
  { path: '/labels', component: Labels, meta: { title: 'Cetak Label', section: 'Inventory' } },
  { path: '/stock-counts', component: StockCounts, meta: { title: 'Stok Opname', section: 'Inventory' } },
  { path: '/transfers', component: Transfers, meta: { title: 'Transfer Stok', section: 'Inventory' } },
  { path: '/events', component: Events, meta: { title: 'Manajemen Event', section: 'Event Management' } },
  { path: '/events/:id/closing', component: EventClosing, props: true, meta: { title: 'Tutup Event', section: 'Event Management' } },
  { path: '/customers', component: Customers, meta: { title: 'Pelanggan & Member', section: 'Customer & Member' } },
  { path: '/promotions', component: Promotions, meta: { title: 'Promosi & Voucher', section: 'Marketing' } },
  { path: '/settings', component: Settings, meta: { title: 'Pengaturan', section: 'Administrasi' } },
  { path: '/payables', component: Payables, meta: { title: 'Hutang Supplier', section: 'Finance & Reports' } },
  { path: '/expenses', component: Expenses, meta: { title: 'Biaya Operasional', section: 'Finance & Reports' } },
  { path: '/reports', component: Reports, meta: { title: 'Laporan Laba', section: 'Finance & Reports' } },
];

const router = createRouter({ history: createWebHistory(), routes });
export default router;
