<template>
  <AppLayout>
    <div class="page-scroll">
      <div class="page-header">
        <div>
          <div class="t-title">Riwayat Transaksi</div>
          <div class="t-caption">
            {{ auth.can('sale.refund') ? 'Menampilkan seluruh transaksi toko' : 'Menampilkan transaksi Anda saja' }}
          </div>
        </div>
      </div>

      <div class="card">
        <div style="display:flex;gap:10px;margin-bottom:14px;flex-wrap:wrap;">
          <input v-model="search" class="form-input" style="max-width:260px;" placeholder="Cari nomor nota / pelanggan..." @input="load(1)" />
          <select v-model="terminalFilter" class="form-select" style="max-width:190px;" @change="load(1)">
            <option value="">Semua Terminal</option>
            <option v-for="t in terminals" :key="t.id" :value="t.id">{{ t.code }} · {{ t.name }}</option>
          </select>
          <select v-model="statusFilter" class="form-select" style="max-width:190px;" @change="load(1)">
            <option value="">Semua Status</option>
            <option value="completed">Selesai</option>
            <option value="partial_return">Retur Sebagian</option>
            <option value="returned">Diretur Penuh</option>
            <option value="void">Void</option>
          </select>
        </div>

        <div v-if="loading" class="skeleton" style="height:220px;"></div>
        <div v-else-if="!sales.length" class="t-caption" style="text-align:center;padding:28px 0;">
          Belum ada transaksi yang cocok.
        </div>
        <div v-else class="table-wrap">
          <table>
            <thead>
              <tr>
                <th>No. Nota</th>
                <th>Terminal</th>
                <th>Waktu</th>
                <th>Kasir</th>
                <th>Pelanggan</th>
                <th>Pembayaran</th>
                <th>Total</th>
                <th>Status</th>
                <th>Aksi</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="s in sales" :key="s.id">
                <td class="fw-800 tabular">{{ s.number }}</td>
                <td><span class="status-pill status-ok">{{ s.terminal?.code || 'K1' }}</span></td>
                <td class="tabular">{{ formatDateTime(s.completed_at || s.created_at) }}</td>
                <td>{{ s.user?.name || '-' }}</td>
                <td>{{ s.customer?.name || 'Umum' }}</td>
                <td>{{ (s.payments || []).map((p) => p.payment_method?.name).join(' + ') }}</td>
                <td class="fw-800 tabular">{{ rp(s.total) }}</td>
                <td>
                  <span class="status-pill" :class="statusClass(s.status)">{{ statusLabel(s.status) }}</span>
                </td>
                <td style="display:flex;gap:10px;">
                  <button type="button" class="t-caption fw-800" style="color:var(--primary-text);" @click="openReceipt(s)">Struk</button>
                  <button
                    v-if="s.status === 'completed' || s.status === 'partial_return'"
                    type="button"
                    class="t-caption fw-800"
                    style="color:var(--danger);"
                    @click="openRefundModal(s)"
                  >
                    Retur / Void
                  </button>
                </td>
              </tr>
            </tbody>
          </table>
        </div>

        <div style="display:flex;justify-content:space-between;align-items:center;padding-top:12px;" class="t-caption fw-600">
          <span>Halaman {{ meta.current_page }} dari {{ meta.last_page }} (Total {{ meta.total }} transaksi · maks 50/halaman)</span>
          <div style="display:flex;gap:8px;">
            <button type="button" class="btn-pill btn-sm btn-outline" :disabled="meta.current_page <= 1" @click="load(meta.current_page - 1)">Sebelumnya</button>
            <button type="button" class="btn-pill btn-sm btn-outline" :disabled="meta.current_page >= meta.last_page" @click="load(meta.current_page + 1)">Berikutnya</button>
          </div>
        </div>
      </div>
    </div>

    <!-- RETURN / VOID MODAL -->
    <div v-if="refundModalOpen && activeSale" class="modal-backdrop" role="dialog" aria-modal="true" @click.self="refundModalOpen = false">
      <div class="modal">
        <div class="modal-header">
          <div>
            <div class="t-title">Retur / Void {{ activeSale.number }}</div>
            <div class="t-caption">Transaksi tidak dihapus; stok dan laporan disesuaikan otomatis.</div>
          </div>
          <button type="button" class="modal-close" @click="refundModalOpen = false">&times;</button>
        </div>

        <div class="modal-body">
          <div class="tabs-bar" style="margin:0;">
            <button type="button" class="tab-btn" :class="{ active: refundMode === 'return' }" @click="refundMode = 'return'">Retur Item</button>
            <button
              v-if="activeSale.status === 'completed'"
              type="button"
              class="tab-btn"
              :class="{ active: refundMode === 'void' }"
              @click="refundMode = 'void'"
            >
              Void Seluruh Nota
            </button>
          </div>

          <div v-if="refundMode === 'return'" class="table-wrap">
            <table>
              <thead>
                <tr><th>Produk</th><th>Terjual</th><th>Qty Retur</th><th>Kembali ke Stok</th></tr>
              </thead>
              <tbody>
                <tr v-for="item in returnLines" :key="item.sale_item_id">
                  <td class="fw-600">{{ item.name }} ({{ item.unit_name }})</td>
                  <td class="tabular">{{ item.max_qty }}</td>
                  <td>
                    <input v-model.number="item.qty" type="number" min="0" :max="item.max_qty" class="form-input" style="width:84px;height:36px;" />
                  </td>
                  <td>
                    <input v-model="item.restock" type="checkbox" style="width:16px;height:16px;accent-color:var(--primary);" />
                  </td>
                </tr>
              </tbody>
            </table>
          </div>

          <div class="grid-2">
            <div class="form-field">
              <label class="form-label">Metode Pengembalian Dana</label>
              <select v-model="refundForm.refund_method" class="form-select">
                <option value="cash">Tunai (potong laci shift)</option>
                <option value="non_cash">Non-Tunai</option>
              </select>
            </div>
            <div v-if="refundMode === 'void'" class="form-field">
              <label class="form-label">Kembalikan Stok?</label>
              <select v-model="refundForm.restock" class="form-select">
                <option :value="true">Ya, kembalikan ke stok</option>
                <option :value="false">Tidak (barang rusak)</option>
              </select>
            </div>
          </div>

          <div class="form-field">
            <label class="form-label">Alasan Retur / Void *</label>
            <input v-model="refundForm.reason" class="form-input" required placeholder="Wajib diisi, mis. barang rusak / salah input" />
          </div>

          <div v-if="!auth.can('sale.refund')" class="card" style="margin:0;background:#FFF7ED;border-color:#FDBA74;">
            <div class="fw-800" style="margin-bottom:8px;color:var(--accent-ink);">Persetujuan Owner / Admin</div>
            <div class="grid-2">
              <input v-model="refundForm.approver_username" class="form-input" placeholder="Username Owner/Admin" />
              <input v-model="refundForm.approver_password" type="password" class="form-input" placeholder="Password" />
            </div>
          </div>
        </div>

        <div class="modal-footer">
          <button type="button" class="btn-pill btn-outline" @click="refundModalOpen = false">Batal</button>
          <button type="button" class="btn-pill btn-danger" :disabled="savingRefund" @click="submitRefund">
            {{ savingRefund ? 'Memproses...' : (refundMode === 'void' ? 'Konfirmasi Void' : 'Proses Retur') }}
          </button>
        </div>
      </div>
    </div>

    <ReceiptModal
      :open="receiptOpen"
      :receipt="receiptData"
      :sale-id="receiptSaleId"
      @close="receiptOpen = false"
    />
  </AppLayout>
</template>

<script setup>
import { onMounted, reactive, ref } from 'vue';
import AppLayout from '../components/AppLayout.vue';
import ReceiptModal from '../components/ReceiptModal.vue';
import { api } from '../lib/api';
import { formatDateTime, rp } from '../lib/format';
import { useAuthStore } from '../stores/auth';
import { useToastStore } from '../stores/toast';

const auth = useAuthStore();
const toast = useToastStore();

const sales = ref([]);
const terminals = ref([]);
const loading = ref(true);
const search = ref('');
const terminalFilter = ref('');
const statusFilter = ref('');
const meta = reactive({ current_page: 1, last_page: 1, total: 0 });

const receiptOpen = ref(false);
const receiptData = ref(null);
const receiptSaleId = ref(null);

const refundModalOpen = ref(false);
const activeSale = ref(null);
const refundMode = ref('return');
const returnLines = ref([]);
const savingRefund = ref(false);
const refundForm = reactive({
  reason: '',
  refund_method: 'cash',
  restock: true,
  approver_username: '',
  approver_password: '',
});

function statusLabel(st) {
  return { completed: 'Selesai', void: 'Void', partial_return: 'Retur Sebagian', returned: 'Diretur' }[st] || st;
}
function statusClass(st) {
  return st === 'completed' ? 'status-ok' : st === 'void' ? 'status-danger' : 'status-warn';
}

async function load(page = 1) {
  loading.value = true;
  try {
    const params = new URLSearchParams({ page: String(page), per_page: '50' });
    if (search.value.trim()) params.set('search', search.value.trim());
    if (terminalFilter.value) params.set('terminal_id', String(terminalFilter.value));
    if (statusFilter.value) params.set('status', statusFilter.value);
    const res = await api.get(`/sales?${params.toString()}`);
    sales.value = res.data || [];
    meta.current_page = res.current_page || 1;
    meta.last_page = res.last_page || 1;
    meta.total = res.total || 0;
  } catch (e) {
    toast.error(e.message);
  } finally {
    loading.value = false;
  }
}

async function openReceipt(sale) {
  try {
    const res = await api.get(`/sales/${sale.id}/receipt`);
    receiptData.value = res.data;
    receiptSaleId.value = sale.id;
    receiptOpen.value = true;
  } catch (e) {
    toast.error(e.message);
  }
}

async function openRefundModal(sale) {
  try {
    const res = await api.get(`/sales/${sale.id}`);
    activeSale.value = res.data;
    refundMode.value = 'return';
    refundForm.reason = '';
    refundForm.refund_method = 'cash';
    refundForm.restock = true;
    refundForm.approver_username = '';
    refundForm.approver_password = '';
    returnLines.value = (res.data.items || []).map((it) => {
      const returned = (it.return_items || []).reduce((a, b) => a + b.qty, 0);
      return {
        sale_item_id: it.id,
        name: it.product?.name || 'Produk',
        unit_name: it.unit_name,
        max_qty: Math.max(0, it.qty - returned),
        qty: 0,
        restock: true,
      };
    });
    refundModalOpen.value = true;
  } catch (e) {
    toast.error(e.message);
  }
}

async function submitRefund() {
  if (!refundForm.reason.trim()) {
    toast.error('Alasan wajib diisi.');
    return;
  }
  savingRefund.value = true;
  try {
    if (refundMode.value === 'void') {
      await api.post(`/sales/${activeSale.value.id}/void`, { ...refundForm });
      toast.success('Transaksi berhasil di-void.');
    } else {
      const items = returnLines.value.filter((l) => l.qty > 0).map((l) => ({
        sale_item_id: l.sale_item_id,
        qty: l.qty,
        restock: l.restock,
      }));
      if (!items.length) {
        toast.error('Pilih minimal 1 item untuk diretur.');
        savingRefund.value = false;
        return;
      }
      await api.post(`/sales/${activeSale.value.id}/return`, { ...refundForm, items });
      toast.success('Retur berhasil diproses.');
    }
    refundModalOpen.value = false;
    load(meta.current_page);
  } catch (e) {
    toast.error(e.message);
  } finally {
    savingRefund.value = false;
  }
}

onMounted(async () => {
  try {
    const tRes = await api.get('/terminals');
    terminals.value = tRes.data || [];
  } catch {
    // ignore
  }
  load(1);
});
</script>
