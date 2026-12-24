<template>
  <AppLayout>
    <div class="page-scroll">
      <div class="page-header">
        <div>
          <div class="t-title">Laporan Keuangan &amp; Usaha</div>
          <div class="t-caption">Penjualan, laba rugi, produk terlaris, stok, pengeluaran, piutang — filter per terminal &amp; ekspor Excel.</div>
        </div>
        <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
          <select
            v-if="supportsTerminalFilter"
            v-model="terminalId"
            class="form-select select-sm"
            style="width:auto;min-width:165px;"
            @change="loadCurrent"
          >
            <option value="">Semua Terminal</option>
            <option v-for="t in terminals" :key="t.id" :value="t.id">{{ t.code }} · {{ t.name }}</option>
          </select>
          <input v-model="fromDate" type="date" class="form-input" style="width:auto;height:38px;" @change="loadCurrent" />
          <span class="t-caption fw-800">s/d</span>
          <input v-model="toDate" type="date" class="form-input" style="width:auto;height:38px;" @change="loadCurrent" />
          <button type="button" class="btn-pill btn-primary btn-sm" @click="exportExcel">
            Ekspor Excel
          </button>
        </div>
      </div>

      <div class="tabs-bar">
        <button v-for="t in TABS" :key="t.id" type="button" class="tab-btn" :class="{ active: tab === t.id }" @click="tab = t.id; loadCurrent()">
          {{ t.label }}
        </button>
      </div>

      <div v-if="loading" class="skeleton" style="height:240px;"></div>

      <!-- PENJUALAN -->
      <template v-else-if="tab === 'sales' && report">
        <div class="kpi-grid">
          <div class="card" style="margin:0;"><div class="t-caption fw-800">Transaksi</div><div class="t-title tabular">{{ report.summary.transactions_count }}</div></div>
          <div class="card" style="margin:0;"><div class="t-caption fw-800">Penjualan Kotor</div><div class="t-title tabular">{{ rp(report.summary.gross_sales) }}</div></div>
          <div class="card" style="margin:0;"><div class="t-caption fw-800">Total Diskon</div><div class="t-title tabular">{{ rp(report.summary.total_discount) }}</div></div>
          <div class="card" style="margin:0;"><div class="t-caption fw-800">Penjualan Bersih</div><div class="t-title tabular" style="color:var(--primary-text);">{{ rp(report.summary.net_sales) }}</div></div>
        </div>
        <div class="grid-2" style="margin-bottom:16px;">
          <div class="card" style="margin:0;">
            <div class="fw-800" style="margin-bottom:10px;">Per Metode Pembayaran</div>
            <div class="table-wrap">
              <table>
                <thead><tr><th>Metode</th><th>Jumlah</th><th>Total</th></tr></thead>
                <tbody>
                  <tr v-for="m in report.by_payment_method" :key="m.name">
                    <td class="fw-600">{{ m.name }}</td><td class="tabular">{{ m.count }}x</td><td class="tabular fw-800">{{ rp(m.total) }}</td>
                  </tr>
                  <tr v-if="!report.by_payment_method?.length"><td colspan="3" class="t-caption" style="text-align:center;">Belum ada data.</td></tr>
                </tbody>
              </table>
            </div>
          </div>

          <div class="card" style="margin:0;">
            <div class="fw-800" style="margin-bottom:10px;">Per Terminal / Kasir</div>
            <div class="table-wrap">
              <table>
                <thead><tr><th>Terminal</th><th>Nota</th><th>Total</th></tr></thead>
                <tbody>
                  <tr v-for="t in report.by_terminal || []" :key="t.terminal">
                    <td class="fw-600">{{ t.terminal }}</td><td class="tabular">{{ t.transactions }}</td><td class="tabular fw-800">{{ rp(t.total) }}</td>
                  </tr>
                  <tr v-if="!report.by_terminal?.length"><td colspan="3" class="t-caption" style="text-align:center;">Belum ada data.</td></tr>
                </tbody>
              </table>
            </div>
          </div>
        </div>

        <div class="card">
          <div class="fw-800" style="margin-bottom:10px;">Ringkasan Penjualan Harian</div>
          <div class="table-wrap">
            <table>
              <thead><tr><th>Tanggal</th><th>Transaksi</th><th>Subtotal</th><th>Diskon</th><th>PPN</th><th>Total Bersih</th></tr></thead>
              <tbody>
                <tr v-for="d in report.daily || []" :key="d.date">
                  <td class="tabular fw-600">{{ d.date }}</td>
                  <td class="tabular">{{ d.transactions }} nota</td>
                  <td class="tabular">{{ rp(d.subtotal) }}</td>
                  <td class="tabular">- {{ rp(d.discount) }}</td>
                  <td class="tabular">{{ rp(d.tax) }}</td>
                  <td class="tabular fw-800" style="color:var(--primary-text);">{{ rp(d.total) }}</td>
                </tr>
                <tr v-if="!report.daily?.length"><td colspan="6" class="t-caption" style="text-align:center;">Belum ada transaksi pada periode ini.</td></tr>
              </tbody>
            </table>
          </div>
        </div>
      </template>

      <!-- LABA RUGI -->
      <template v-else-if="tab === 'profit-loss' && report">
        <div class="card" style="max-width:620px;">
          <div style="display:flex;flex-direction:column;gap:10px;">
            <div style="display:flex;justify-content:space-between;"><span>Omzet Penjualan</span><strong class="tabular">{{ rp(report.revenue) }}</strong></div>
            <div style="display:flex;justify-content:space-between;"><span>Potongan Retur</span><strong class="tabular" style="color:var(--danger);">- {{ rp(report.returns_deduction) }}</strong></div>
            <div style="display:flex;justify-content:space-between;"><span>Pendapatan Bersih</span><strong class="tabular">{{ rp(report.net_revenue) }}</strong></div>
            <div style="display:flex;justify-content:space-between;"><span>HPP (Harga Pokok Penjualan)</span><strong class="tabular" style="color:var(--danger);">- {{ rp(report.cogs) }}</strong></div>
            <div style="display:flex;justify-content:space-between;padding-top:8px;border-top:1px solid var(--border);"><strong>Laba Kotor</strong><strong class="tabular">{{ rp(report.gross_profit) }}</strong></div>
            <div style="display:flex;justify-content:space-between;"><span>Pengeluaran Operasional</span><strong class="tabular" style="color:var(--danger);">- {{ rp(report.expenses) }}</strong></div>
            <div class="total-box">
              <span class="fw-800">LABA BERSIH</span>
              <span class="t-title tabular">{{ rp(report.net_profit) }}</span>
            </div>
          </div>
        </div>
      </template>

      <!-- PRODUK TERLARIS -->
      <template v-else-if="tab === 'top-products' && report">
        <div class="card">
          <div class="table-wrap">
            <table>
              <thead><tr><th>Barcode</th><th>Nama Produk</th><th>Terjual (Satuan Dasar)</th><th>Omzet</th><th>Laba Kotor</th></tr></thead>
              <tbody>
                <tr v-for="p in report.data" :key="p.product_id">
                  <td class="tabular">{{ p.barcode }}</td>
                  <td class="fw-600">{{ p.name }}</td>
                  <td class="tabular fw-800">{{ p.base_qty_sold }}</td>
                  <td class="tabular">{{ rp(p.revenue) }}</td>
                  <td class="tabular fw-800" style="color:var(--primary-text);">{{ rp(p.profit) }}</td>
                </tr>
                <tr v-if="!report.data?.length"><td colspan="5" class="t-caption" style="text-align:center;">Belum ada data penjualan.</td></tr>
              </tbody>
            </table>
          </div>
        </div>
      </template>

      <!-- STOK -->
      <template v-else-if="tab === 'stock' && report">
        <div class="kpi-grid">
          <div class="card" style="margin:0;"><div class="t-caption fw-800">Total Produk Aktif</div><div class="t-title tabular">{{ report.summary.total_products }}</div></div>
          <div class="card" style="margin:0;"><div class="t-caption fw-800">Stok Menipis</div><div class="t-title tabular" style="color:var(--danger);">{{ report.summary.low_stock_count }}</div></div>
          <div class="card" style="margin:0;"><div class="t-caption fw-800">Total Unit Stok</div><div class="t-title tabular">{{ report.summary.total_stock_units }}</div></div>
          <div class="card" style="margin:0;"><div class="t-caption fw-800">Nilai Inventori (HPP)</div><div class="t-title tabular" style="color:var(--primary-text);">{{ rp(report.summary.inventory_valuation) }}</div></div>
        </div>
        <div class="card">
          <div class="table-wrap">
            <table>
              <thead><tr><th>Nama Produk</th><th>Barcode</th><th>Kategori</th><th>HPP</th><th>Stok</th><th>Nilai Stok</th><th>Status</th></tr></thead>
              <tbody>
                <tr v-for="p in report.data || []" :key="p.id">
                  <td class="fw-600">{{ p.name }}</td>
                  <td class="tabular">{{ p.barcode }}</td>
                  <td>{{ p.category?.name || '-' }}</td>
                  <td class="tabular">{{ rp(p.cost_price) }}</td>
                  <td class="tabular fw-800">{{ p.stock }}</td>
                  <td class="tabular fw-800">{{ rp(Math.max(0, p.stock) * p.cost_price) }}</td>
                  <td>
                    <span class="status-pill" :class="p.stock <= 0 ? 'status-danger' : p.stock <= p.min_stock ? 'status-warn' : 'status-ok'">
                      {{ p.stock <= 0 ? 'Stok Habis' : p.stock <= p.min_stock ? 'Stok Menipis' : 'Aman' }}
                    </span>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
        </div>
      </template>

      <!-- PENGELUARAN -->
      <template v-else-if="tab === 'expenses' && report">
        <div class="card">
          <div class="t-title" style="margin-bottom:12px;">Total Pengeluaran: <span class="tabular" style="color:var(--danger);">{{ rp(report.total) }}</span></div>
          <div class="table-wrap">
            <table>
              <thead><tr><th>Kategori</th><th>Jumlah</th><th>Total</th></tr></thead>
              <tbody>
                <tr v-for="c in report.by_category" :key="c.category">
                  <td class="fw-600">{{ c.category }}</td><td class="tabular">{{ c.count }}x</td><td class="tabular fw-800">{{ rp(c.total) }}</td>
                </tr>
                <tr v-if="!report.by_category?.length"><td colspan="3" class="t-caption" style="text-align:center;">Belum ada pengeluaran pada periode ini.</td></tr>
              </tbody>
            </table>
          </div>
        </div>
      </template>

      <!-- PIUTANG -->
      <template v-else-if="tab === 'receivables' && report">
        <div class="kpi-grid">
          <div class="card" style="margin:0;"><div class="t-caption fw-800">Nota Belum Lunas</div><div class="t-title tabular">{{ report.summary.unpaid_count }}</div></div>
          <div class="card" style="margin:0;"><div class="t-caption fw-800">Total Piutang</div><div class="t-title tabular">{{ rp(report.summary.total_outstanding) }}</div></div>
          <div class="card" style="margin:0;"><div class="t-caption fw-800">Piutang Jatuh Tempo</div><div class="t-title tabular" style="color:var(--danger);">{{ rp(report.summary.overdue_total) }}</div></div>
        </div>
        <div class="card">
          <div class="table-wrap">
            <table>
              <thead><tr><th>No Nota</th><th>Pelanggan</th><th>Total Piutang</th><th>Terbayar</th><th>Sisa</th><th>Jatuh Tempo</th><th>Status</th></tr></thead>
              <tbody>
                <tr v-for="r in report.data || []" :key="r.sale_payment_id">
                  <td class="tabular fw-800">{{ r.sale_number }}</td>
                  <td class="fw-600">{{ r.customer_name }}</td>
                  <td class="tabular">{{ rp(r.amount) }}</td>
                  <td class="tabular">{{ rp(r.paid_amount) }}</td>
                  <td class="tabular fw-800" style="color:var(--danger);">{{ rp(r.remaining) }}</td>
                  <td class="tabular">{{ r.due_date || '-' }}</td>
                  <td><span class="status-pill" :class="r.is_overdue ? 'status-danger' : 'status-warn'">{{ r.is_overdue ? 'Jatuh Tempo' : 'Aktif' }}</span></td>
                </tr>
                <tr v-if="!report.data?.length"><td colspan="7" class="t-caption" style="text-align:center;">Tidak ada piutang belum lunas.</td></tr>
              </tbody>
            </table>
          </div>
        </div>
      </template>
    </div>
  </AppLayout>
</template>

<script setup>
import { computed, onMounted, ref } from 'vue';
import AppLayout from '../components/AppLayout.vue';
import { api } from '../lib/api';
import { rp } from '../lib/format';
import { useToastStore } from '../stores/toast';

const toast = useToastStore();

const TABS = [
  { id: 'sales', label: 'Penjualan' },
  { id: 'profit-loss', label: 'Laba Rugi' },
  { id: 'top-products', label: 'Produk Terlaris' },
  { id: 'stock', label: 'Stok' },
  { id: 'expenses', label: 'Pengeluaran' },
  { id: 'receivables', label: 'Piutang' },
];

const now = new Date();
const fromDate = ref(new Date(now.getFullYear(), now.getMonth(), 1).toISOString().slice(0, 10));
const toDate = ref(now.toISOString().slice(0, 10));
const tab = ref('sales');
const terminalId = ref('');
const terminals = ref([]);
const loading = ref(true);
const report = ref(null);

const supportsTerminalFilter = computed(() => ['sales', 'profit-loss', 'top-products', 'expenses'].includes(tab.value));

function buildQuery() {
  let q = `?from=${fromDate.value}&to=${toDate.value}`;
  if (supportsTerminalFilter.value && terminalId.value) {
    q += `&terminal_id=${terminalId.value}`;
  }
  return q;
}

async function loadCurrent() {
  loading.value = true;
  try {
    report.value = await api.get(`/reports/${tab.value}${buildQuery()}`);
  } catch (e) {
    toast.error(e.message);
  } finally {
    loading.value = false;
  }
}

async function exportExcel() {
  try {
    await api.download(
      `/reports/export/${tab.value}${buildQuery()}`,
      `laporan_${tab.value}_${fromDate.value}.xlsx`,
    );
    toast.success('Laporan Excel berhasil diunduh.');
  } catch (e) {
    toast.error(e.message);
  }
}

onMounted(async () => {
  try {
    const tRes = await api.get('/terminals');
    terminals.value = tRes.data || [];
  } catch {
    // ignore
  }
  loadCurrent();
});
</script>
