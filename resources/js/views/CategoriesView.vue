<template>
  <AppLayout>
    <div class="page-scroll">
      <div class="page-header">
        <div>
          <div class="t-title">Kategori Produk</div>
          <div class="t-caption">Kelompokkan produk untuk mempercepat pencarian di layar kasir &amp; opname.</div>
        </div>
      </div>

      <div class="card" style="max-width:680px;">
        <form style="display:flex;gap:10px;margin-bottom:16px;" @submit.prevent="addCategory">
          <input v-model="newName" class="form-input" placeholder="Nama kategori baru (mis. Minuman)" required />
          <button type="submit" class="btn-pill btn-primary" :disabled="saving">+ Tambah</button>
        </form>

        <div class="table-wrap">
          <table>
            <thead>
              <tr><th>Nama Kategori</th><th>Jumlah Produk</th><th>Aksi</th></tr>
            </thead>
            <tbody>
              <tr v-for="c in categories" :key="c.id">
                <td class="fw-600">{{ c.name }}</td>
                <td class="tabular">{{ c.products_count }} produk</td>
                <td style="display:flex;gap:12px;">
                  <button type="button" class="t-caption fw-800" style="color:var(--primary-text);" @click="renameCategory(c)">Ubah</button>
                  <button type="button" class="t-caption fw-800" style="color:var(--danger);" @click="deleteCategory(c)">Hapus</button>
                </td>
              </tr>
              <tr v-if="!categories.length">
                <td colspan="3" class="t-caption" style="text-align:center;">Belum ada kategori.</td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>
    </div>
  </AppLayout>
</template>

<script setup>
import { onMounted, ref } from 'vue';
import AppLayout from '../components/AppLayout.vue';
import { api } from '../lib/api';
import { useToastStore } from '../stores/toast';

const toast = useToastStore();
const categories = ref([]);
const newName = ref('');
const saving = ref(false);

async function load() {
  const res = await api.get('/categories');
  categories.value = res.data || [];
}

async function addCategory() {
  if (!newName.value.trim()) return;
  saving.value = true;
  try {
    await api.post('/categories', { name: newName.value.trim() });
    newName.value = '';
    toast.success('Kategori ditambahkan.');
    await load();
  } catch (e) {
    toast.error(e.message);
  } finally {
    saving.value = false;
  }
}

async function renameCategory(c) {
  const name = window.prompt('Ubah nama kategori:', c.name);
  if (!name || !name.trim()) return;
  try {
    await api.put(`/categories/${c.id}`, { name: name.trim() });
    toast.success('Kategori diperbarui.');
    await load();
  } catch (e) {
    toast.error(e.message);
  }
}

async function deleteCategory(c) {
  if (!window.confirm(`Hapus kategori "${c.name}"?`)) return;
  try {
    await api.del(`/categories/${c.id}`);
    toast.info('Kategori dihapus.');
    await load();
  } catch (e) {
    toast.error(e.message);
  }
}

onMounted(load);
</script>
