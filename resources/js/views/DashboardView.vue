<template>
  <AppLayout @shift-updated="load">
    <div class="page-scroll">
      <div class="page-header" style="margin-bottom:14px;">
        <div class="t-caption">
          Ringkasan aktivitas harian <strong>{{ data?.store?.name || auth.storeName }}</strong> · Pengguna: <strong>{{ auth.user?.name }}</strong>
        </div>
      </div>

      <div v-if="loading" class="kpi-grid">
        <div v-for="i in 4" :key="i" class="skeleton" style="height:104px;"></div>
      </div>

      <template v-else-if="data">
        <div
          v-if="data.backup?.warning"
          class="card"
          style="background:#FFF7ED;border-color:#FDBA74;color:var(--accent-ink);display:flex;align-items:center;justify-content:space-between;gap:14px;flex-wrap:wrap;"
        >
          <div>
            <div class="fw-800">Peringatan Backup Harian</div>
            <div class="t-caption" style="color:var(--accent-ink);">{{ data.backup.message }}</div>
          </div>
          <button
            v-if="auth.can('setting.manage')"
            type="button"
            class="btn-pill btn-accent btn-sm"
            :disabled="backingUp"
            @click="runBackupNow"
          >
            {{ backingUp ? 'Membackup...' : 'Backup Sekarang' }}
          </button>
        </div>

        <div class="kpi-grid">
          <div class="card" style="margin:0;">
            <div class="t-caption fw-800">Penjualan Hari Ini</div>
            <div class="t-title tabular" style="color:var(--primary-text);margin-top:6px;">
              {{ rp(data.today.sales_total) }}
            </div>
            <div class="t-caption" style="margin-top:4px;">Omzet bersih hari ini</div>
          </div>

          <div class="card" style="margin:0;">
            <div class="t-caption fw-800">Jumlah Transaksi</div>
            <div class="t-title tabular" style="margin-top:6px;">{{ data.today.transactions_count }} nota</div>
            <div class="t-caption" style="margin-top:4px;">
              {{ data.current_shift ? 'Shift aktif' : 'Shift belum dibuka' }}
            </div>
          </div>

          <div class="card" style="margin:0;">
            <div class="t-caption fw-800">Stok Menipis / Habis</div>
            <div class="t-title tabular" style="color:var(--danger);margin-top:6px;">
              {{ data.today.low_stock_count }} produk
            </div>
            <div class="t-caption" style="margin-top:4px;">Stok ≤ stok minimum</div>
          </div>

          <div class="card" style="margin:0;">
            <div class="t-caption fw-800">Pengeluaran Hari Ini</div>
            <div class="t-title tabular" style="margin-top:6px;">{{ rp(data.today.expenses_total) }}</div>
            <div class="t-caption" style="margin-top:4px;">Total operasional</div>
          </div>
        </div>

        <div class="card">
          <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:12px;">
            <div class="t-title" style="font-size:16px;">Produk Stok Menipis</div>
            <RouterLink v-if="auth.can('stock.manage')" to="/stok" class="t-caption fw-800" style="color:var(--primary-text);">
              Kelola Stok &rarr;
            </RouterLink>
          </div>
          <div v-if="!data.low_stock_products?.length" class="t-caption" style="padding:16px 0;text-align:center;">
            Semua stok produk dalam kondisi aman.
          </div>
          <div v-else class="table-wrap">
            <table>
              <thead>
                <tr>
                  <th>Barcode</th>
                  <th>Nama Produk</th>
                  <th>Kategori</th>
                  <th>Stok</th>
                  <th>Stok Minimum</th>
                  <th>Status</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="p in data.low_stock_products" :key="p.id">
                  <td class="tabular">{{ p.barcode }}</td>
                  <td class="fw-600">{{ p.name }}</td>
                  <td>{{ p.category?.name || '-' }}</td>
                  <td class="tabular fw-800">{{ p.stock }}</td>
                  <td class="tabular">{{ p.min_stock }}</td>
                  <td>
                    <span class="status-pill" :class="p.stock <= 0 ? 'status-danger' : 'status-warn'">
                      {{ p.stock <= 0 ? 'Stok Habis' : 'Stok Menipis' }}
                    </span>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
        </div>
      </template>
    </div>

    <ShiftModal
      :open="shiftModalOpen"
      :shift="shiftContext.shift"
      :summary="shiftContext.summary"
      @close="shiftModalOpen = false"
      @updated="load"
    />
  </AppLayout>
</template>

<script setup>
import { onMounted, reactive, ref } from 'vue';
import AppLayout from '../components/AppLayout.vue';
import ShiftModal from '../components/ShiftModal.vue';
import { api } from '../lib/api';
import { rp } from '../lib/format';
import { useAuthStore } from '../stores/auth';
import { useToastStore } from '../stores/toast';

const auth = useAuthStore();
const toast = useToastStore();

const data = ref(null);
const loading = ref(true);
const backingUp = ref(false);
const shiftModalOpen = ref(false);
const shiftContext = reactive({ shift: null, summary: null });

async function load() {
  loading.value = true;
  try {
    data.value = await api.get('/dashboard');
    if (data.value?.store?.name) {
      auth.storeName = data.value.store.name;
    }
  } catch (e) {
    toast.error(e.message);
  } finally {
    loading.value = false;
  }
}

async function openShiftModal() {
  try {
    const res = await api.get('/shifts/current');
    shiftContext.shift = res.shift;
    shiftContext.summary = res.summary;
    shiftModalOpen.value = true;
  } catch (e) {
    toast.error(e.message);
  }
}

async function runBackupNow() {
  backingUp.value = true;
  try {
    const res = await api.post('/backups', {});
    toast.success(`Backup tersimpan: ${res.data.filename}`);
    await load();
  } catch (e) {
    toast.error(e.message);
  } finally {
    backingUp.value = false;
  }
}

onMounted(load);
</script>
