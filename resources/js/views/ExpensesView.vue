<template>
  <AppLayout>
    <div class="page-scroll">
      <div class="page-header">
        <div>
          <div class="t-title">Pengeluaran Operasional</div>
          <div class="t-caption">Pengeluaran yang diambil dari laci kas otomatis mengurangi ekspektasi kas tutup shift.</div>
        </div>
        <button type="button" class="btn-pill btn-primary" @click="modalOpen = true">+ Catat Pengeluaran</button>
      </div>

      <div class="card">
        <div class="table-wrap">
          <table>
            <thead>
              <tr><th>Tanggal</th><th>Kategori</th><th>Catatan</th><th>Dari Laci Kas</th><th>Nominal</th><th>User</th><th>Aksi</th></tr>
            </thead>
            <tbody>
              <tr v-for="e in expenses" :key="e.id">
                <td class="tabular">{{ formatDateTime(e.spent_at) }}</td>
                <td><span class="status-pill status-warn">{{ e.category }}</span></td>
                <td class="fw-600">{{ e.note }}</td>
                <td>{{ e.from_cash_drawer ? 'Ya' : 'Tidak' }}</td>
                <td class="tabular fw-800" style="color:var(--danger);">{{ rp(e.amount) }}</td>
                <td>{{ e.user?.name || '-' }}</td>
                <td>
                  <button type="button" class="t-caption fw-800" style="color:var(--danger);" @click="remove(e)">Hapus</button>
                </td>
              </tr>
              <tr v-if="!expenses.length">
                <td colspan="7" class="t-caption" style="text-align:center;">Belum ada catatan pengeluaran.</td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>
    </div>

    <div v-if="modalOpen" class="modal-backdrop" role="dialog" aria-modal="true" @click.self="modalOpen = false">
      <div class="modal modal-sm">
        <div class="modal-header">
          <div class="t-title">Catat Pengeluaran</div>
          <button type="button" class="modal-close" @click="modalOpen = false">&times;</button>
        </div>
        <form @submit.prevent="save">
          <div class="modal-body">
            <div class="form-field">
              <label class="form-label">Kategori</label>
              <input v-model="form.category" class="form-input" placeholder="Operasional / Listrik / Kantong Plastik" />
            </div>
            <div class="form-field">
              <label class="form-label">Nominal (Rp) *</label>
              <input v-model.number="form.amount" type="number" min="1" step="500" class="form-input form-input-lg tabular" required />
            </div>
            <div class="form-field">
              <label class="form-label">Catatan *</label>
              <input v-model="form.note" class="form-input" required placeholder="Keterangan pengeluaran" />
            </div>
            <label style="display:inline-flex;align-items:center;gap:8px;font-weight:600;">
              <input v-model="form.from_cash_drawer" type="checkbox" style="width:16px;height:16px;accent-color:var(--primary);" />
              <span>Ambil uang dari laci kas shift aktif</span>
            </label>
          </div>
          <div class="modal-footer">
            <button type="button" class="btn-pill btn-outline" @click="modalOpen = false">Batal</button>
            <button type="submit" class="btn-pill btn-primary">Simpan</button>
          </div>
        </form>
      </div>
    </div>
  </AppLayout>
</template>

<script setup>
import { onMounted, reactive, ref } from 'vue';
import AppLayout from '../components/AppLayout.vue';
import { api } from '../lib/api';
import { formatDateTime, rp } from '../lib/format';
import { useToastStore } from '../stores/toast';

const toast = useToastStore();
const expenses = ref([]);
const modalOpen = ref(false);
const form = reactive({ category: 'Operasional', amount: 0, note: '', from_cash_drawer: true });

async function load() {
  const res = await api.get('/expenses?per_page=50');
  expenses.value = res.data || [];
}

async function save() {
  try {
    await api.post('/expenses', form);
    toast.success('Pengeluaran dicatat.');
    Object.assign(form, { category: 'Operasional', amount: 0, note: '', from_cash_drawer: true });
    modalOpen.value = false;
    load();
  } catch (e) {
    toast.error(e.message);
  }
}

async function remove(e) {
  if (!window.confirm('Hapus catatan pengeluaran ini?')) return;
  try {
    await api.del(`/expenses/${e.id}`);
    toast.info('Pengeluaran dihapus.');
    load();
  } catch (err) {
    toast.error(err.message);
  }
}

onMounted(load);
</script>
