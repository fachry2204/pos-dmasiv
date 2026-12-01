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
  { path: '/dashboard', component: Dashboard, meta: { permissions: ['dashboard.view'], title: 'Dashboard', section: 'Ringkasan' } },
  { path: '/statistics', component: Statistics, meta: { permissions: ['dashboard.view'], title: 'Statistik', section: 'Ringkasan' } },
  { path: '/pos/store', component: POS, props: { channel: 'store' }, meta: { permissions: ['pos.store'], title: 'Kasir Toko', section: 'Point of Sale' } },
  { path: '/pos/event', component: POS, props: { channel: 'event' }, meta: { permissions: ['pos.event'], title: 'Kasir Event', section: 'Point of Sale' } },
  { path: '/transactions', component: Transactions, meta: { permissions: ['sales.view', 'events.manage', 'reports.view'], title: 'Transaksi', section: 'Point of Sale' } },
  { path: '/products', component: Products, meta: { permissions: ['products.view'], title: 'Produk', section: 'Inventory' } },
  { path: '/inventory', component: Inventory, meta: { permissions: ['inventory.view'], title: 'Stok Gudang', section: 'Inventory' } },
  { path: '/purchases', component: Purchases, meta: { permissions: ['purchases.manage'], title: 'Barang Masuk', section: 'Inventory' } },
  { path: '/suppliers', component: Suppliers, meta: { permissions: ['purchases.manage', 'inventory.manage'], title: 'Supplier', section: 'Inventory' } },
  { path: '/labels', component: Labels, meta: { permissions: ['products.view'], title: 'Cetak Label', section: 'Inventory' } },
  { path: '/stock-counts', component: StockCounts, meta: { permissions: ['inventory.manage'], title: 'Stok Opname', section: 'Inventory' } },
  { path: '/transfers', component: Transfers, meta: { permissions: ['inventory.view'], title: 'Transfer Stok', section: 'Inventory' } },
  { path: '/events', component: Events, meta: { permissions: ['events.manage', 'pos.event', 'reports.view'], title: 'Manajemen Event', section: 'Event Management' } },
  { path: '/events/:id/closing', component: EventClosing, props: true, meta: { permissions: ['events.manage', 'events.close'], title: 'Tutup Event', section: 'Event Management' } },
  { path: '/customers', component: Customers, meta: { permissions: ['customers.manage', 'pos.store', 'pos.event'], title: 'Pelanggan & Member', section: 'Customer & Member' } },
  { path: '/promotions', component: Promotions, meta: { permissions: ['promotions.manage'], title: 'Promosi & Voucher', section: 'Marketing' } },
  { path: '/settings', component: Settings, meta: { permissions: ['settings.manage'], title: 'Pengaturan', section: 'Administrasi' } },
  { path: '/payables', component: Payables, meta: { permissions: ['purchases.manage'], title: 'Hutang Supplier', section: 'Finance & Reports' } },
  { path: '/expenses', component: Expenses, meta: { permissions: ['expenses.manage'], title: 'Biaya Operasional', section: 'Finance & Reports' } },
  { path: '/reports', component: Reports, meta: { permissions: ['reports.view'], title: 'Laporan Laba', section: 'Finance & Reports' } },
];

const router = createRouter({ history: createWebHistory(), routes });
export default router;
