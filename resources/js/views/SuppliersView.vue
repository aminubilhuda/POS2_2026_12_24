<template>
  <AppLayout>
    <div class="page-scroll">
      <div class="page-header">
        <div>
          <div class="t-title">Master Supplier</div>
          <div class="t-caption">Daftar pemasok barang untuk transaksi pembelian.</div>
        </div>
        <button type="button" class="btn-pill btn-primary" @click="openModal()">+ Tambah Supplier</button>
      </div>

      <div class="card">
        <div class="table-wrap">
          <table>
            <thead>
              <tr><th>Nama Supplier</th><th>Telepon</th><th>Alamat</th><th>Aksi</th></tr>
            </thead>
            <tbody>
              <tr v-for="s in suppliers" :key="s.id">
                <td class="fw-600">{{ s.name }}</td>
                <td>{{ s.phone || '-' }}</td>
                <td>{{ s.address || '-' }}</td>
                <td style="display:flex;gap:12px;">
                  <button type="button" class="t-caption fw-800" style="color:var(--primary-text);" @click="openModal(s)">Ubah</button>
                  <button type="button" class="t-caption fw-800" style="color:var(--danger);" @click="remove(s)">Hapus</button>
                </td>
              </tr>
              <tr v-if="!suppliers.length">
                <td colspan="4" class="t-caption" style="text-align:center;">Belum ada supplier.</td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>
    </div>

    <div v-if="modalOpen" class="modal-backdrop" role="dialog" aria-modal="true" @click.self="modalOpen = false">
      <div class="modal modal-sm">
        <div class="modal-header">
          <div class="t-title">{{ editingId ? 'Ubah Supplier' : 'Tambah Supplier' }}</div>
          <button type="button" class="modal-close" @click="modalOpen = false">&times;</button>
        </div>
        <form @submit.prevent="save">
          <div class="modal-body">
            <div class="form-field">
              <label class="form-label">Nama Supplier *</label>
              <input v-model="form.name" class="form-input" required />
            </div>
            <div class="form-field">
              <label class="form-label">Telepon</label>
              <input v-model="form.phone" class="form-input" />
            </div>
            <div class="form-field">
              <label class="form-label">Alamat</label>
              <input v-model="form.address" class="form-input" />
            </div>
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
import { useToastStore } from '../stores/toast';

const toast = useToastStore();
const suppliers = ref([]);
const modalOpen = ref(false);
const editingId = ref(null);
const form = reactive({ name: '', phone: '', address: '' });

async function load() {
  const res = await api.get('/suppliers?per_page=50');
  suppliers.value = res.data || [];
}

function openModal(s = null) {
  editingId.value = s?.id || null;
  Object.assign(form, { name: s?.name || '', phone: s?.phone || '', address: s?.address || '' });
  modalOpen.value = true;
}

async function save() {
  try {
    if (editingId.value) {
      await api.put(`/suppliers/${editingId.value}`, form);
      toast.success('Supplier diperbarui.');
    } else {
      await api.post('/suppliers', form);
      toast.success('Supplier ditambahkan.');
    }
    modalOpen.value = false;
    load();
  } catch (e) {
    toast.error(e.message);
  }
}

async function remove(s) {
  if (!window.confirm(`Hapus supplier "${s.name}"?`)) return;
  try {
    await api.del(`/suppliers/${s.id}`);
    toast.info('Supplier dihapus.');
    load();
  } catch (e) {
    toast.error(e.message);
  }
}

onMounted(load);
</script>
