import { createRouter, createWebHistory } from 'vue-router';
import { useAuthStore } from '../stores/auth';

import SetupView from '../views/SetupView.vue';
import LoginView from '../views/LoginView.vue';
import LicenseView from '../views/LicenseView.vue';
import DashboardView from '../views/DashboardView.vue';
import PosView from '../views/PosView.vue';
import SalesHistoryView from '../views/SalesHistoryView.vue';
import ProductsView from '../views/ProductsView.vue';
import CategoriesView from '../views/CategoriesView.vue';
import CustomersView from '../views/CustomersView.vue';
import SuppliersView from '../views/SuppliersView.vue';
import StockView from '../views/StockView.vue';
import PurchasesView from '../views/PurchasesView.vue';
import ExpensesView from '../views/ExpensesView.vue';
import ReportsView from '../views/ReportsView.vue';
import SettingsView from '../views/SettingsView.vue';

const routes = [
  { path: '/setup', name: 'setup', component: SetupView, meta: { public: true } },
  { path: '/login', name: 'login', component: LoginView, meta: { public: true } },
  { path: '/license', name: 'license', component: LicenseView, meta: { public: true } },
  { path: '/', redirect: '/kasir' },
  { path: '/dashboard', name: 'dashboard', component: DashboardView, meta: { group: 'Utama', title: 'Dashboard' } },
  { path: '/kasir', name: 'kasir', component: PosView, meta: { perm: 'sale.create', group: 'Transaksi', title: 'Layar Kasir' } },
  { path: '/riwayat', name: 'riwayat', component: SalesHistoryView, meta: { perm: 'sale.view', group: 'Transaksi', title: 'Riwayat Transaksi' } },
  { path: '/produk', name: 'produk', component: ProductsView, meta: { perm: 'product.manage', group: 'Master', title: 'Produk' } },
  { path: '/kategori', name: 'kategori', component: CategoriesView, meta: { perm: 'product.manage', group: 'Master', title: 'Kategori' } },
  { path: '/pelanggan', name: 'pelanggan', component: CustomersView, meta: { perm: 'customer.manage', group: 'Master', title: 'Pelanggan & Piutang' } },
  { path: '/supplier', name: 'supplier', component: SuppliersView, meta: { perm: 'supplier.manage', group: 'Master', title: 'Supplier' } },
  { path: '/stok', name: 'stok', component: StockView, meta: { perm: 'stock.manage', group: 'Inventori', title: 'Stok & Opname' } },
  { path: '/pembelian', name: 'pembelian', component: PurchasesView, meta: { perm: 'stock.manage', group: 'Inventori', title: 'Pembelian' } },
  { path: '/pengeluaran', name: 'pengeluaran', component: ExpensesView, meta: { perm: 'expense.manage', group: 'Keuangan', title: 'Pengeluaran' } },
  { path: '/laporan', name: 'laporan', component: ReportsView, meta: { perm: 'report.view', group: 'Keuangan', title: 'Laporan' } },
  { path: '/pengaturan', name: 'pengaturan', component: SettingsView, meta: { perm: 'setting.manage', group: 'Pengaturan', title: 'Pengaturan' } },
];

const router = createRouter({
  history: createWebHistory(),
  routes,
});

router.beforeEach(async (to) => {
  const auth = useAuthStore();
  await auth.bootstrap();

  if (!auth.setupCompleted && to.name !== 'setup') {
    return { name: 'setup' };
  }

  if (auth.setupCompleted && to.name === 'setup') {
    return auth.isAuthenticated ? { name: 'dashboard' } : { name: 'login' };
  }

  if (to.meta.public) {
    if (to.name === 'login' && auth.isAuthenticated) {
      return auth.can('sale.create') ? { name: 'kasir' } : { name: 'dashboard' };
    }
    return true;
  }

  if (!auth.isAuthenticated) {
    return { name: 'login' };
  }

  if (auth.license && !auth.license.is_valid && to.name !== 'license') {
    return { name: 'license' };
  }

  if (to.meta.perm && !auth.can(to.meta.perm)) {
    return { name: 'dashboard' };
  }

  return true;
});

export default router;
