<template>
  <AppLayout>
    <div class="page-scroll">
      <div class="page-header">
        <div>
          <div class="t-title">Master Produk</div>
          <div class="t-caption">Kelola barcode, harga beli, multi-satuan, stok minimum, serta impor/ekspor Excel.</div>
        </div>
        <div style="display:flex;gap:10px;flex-wrap:wrap;">
          <button type="button" class="btn-pill btn-outline" @click="doExport">Ekspor Excel</button>
          <button type="button" class="btn-pill btn-outline" @click="importModalOpen = true">Impor Excel</button>
          <button type="button" class="btn-pill btn-primary" @click="openCreate">+ Tambah Produk</button>
        </div>
      </div>

      <div class="card">
        <div style="display:flex;gap:10px;margin-bottom:14px;flex-wrap:wrap;">
          <input v-model="search" class="form-input" style="max-width:300px;" placeholder="Cari barcode atau nama produk..." @input="debouncedLoad" />
          <select v-model="categoryId" class="form-select" style="max-width:200px;" @change="load(1)">
            <option value="">Semua Kategori</option>
            <option v-for="c in categories" :key="c.id" :value="c.id">{{ c.name }}</option>
          </select>
          <label style="display:inline-flex;align-items:center;gap:6px;font-weight:600;">
            <input v-model="lowStockOnly" type="checkbox" style="width:16px;height:16px;accent-color:var(--primary);" @change="load(1)" />
            <span>Stok menipis saja</span>
          </label>
        </div>

        <div v-if="loading" class="skeleton" style="height:220px;"></div>
        <div v-else-if="!products.length" class="t-caption" style="text-align:center;padding:28px 0;">
          Belum ada produk. Tambahkan produk atau impor dari Excel.
        </div>
        <div v-else class="table-wrap">
          <table>
            <thead>
              <tr>
                <th class="sticky-col">Nama Produk</th>
                <th>Barcode</th>
                <th>Kategori</th>
                <th>Harga Beli</th>
                <th>Harga Jual &amp; Satuan</th>
                <th>Stok</th>
                <th>Status</th>
                <th>Aksi</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="p in products" :key="p.id">
                <td class="sticky-col fw-600">{{ p.name }}</td>
                <td class="tabular">{{ p.barcode }}</td>
                <td>{{ p.category?.name || '-' }}</td>
                <td class="tabular">{{ rp(p.cost_price) }}</td>
                <td style="font-variant-numeric:tabular-nums;">
                  <div v-for="u in p.units || []" :key="u.id" style="white-space:nowrap;">
                    {{ rp(u.sell_price) }} <span class="t-caption">/ {{ u.name }}</span>
                  </div>
                </td>
                <td class="tabular fw-800">{{ p.stock }} <span class="t-caption">(min {{ p.min_stock }})</span></td>
                <td>
                  <span class="status-pill" :class="p.stock <= 0 ? 'status-danger' : p.stock <= p.min_stock ? 'status-warn' : 'status-ok'">
                    {{ p.stock <= 0 ? 'Stok Habis' : p.stock <= p.min_stock ? 'Stok Menipis' : 'Aman' }}
                  </span>
                </td>
                <td style="display:flex;gap:10px;">
                  <button type="button" class="t-caption fw-800" style="color:var(--primary-text);" @click="openEdit(p)">Ubah</button>
                  <button type="button" class="t-caption fw-800" style="color:var(--danger);" @click="removeProduct(p)">Hapus</button>
                </td>
              </tr>
            </tbody>
          </table>
        </div>

        <div style="display:flex;justify-content:space-between;align-items:center;padding-top:12px;" class="t-caption fw-600">
          <span>Halaman {{ meta.current_page }} dari {{ meta.last_page }} (Total {{ meta.total }} produk)</span>
          <div style="display:flex;gap:8px;">
            <button type="button" class="btn-pill btn-sm btn-outline" :disabled="meta.current_page <= 1" @click="load(meta.current_page - 1)">Sebelumnya</button>
            <button type="button" class="btn-pill btn-sm btn-outline" :disabled="meta.current_page >= meta.last_page" @click="load(meta.current_page + 1)">Berikutnya</button>
          </div>
        </div>
      </div>
    </div>

    <!-- CREATE / EDIT PRODUCT MODAL -->
    <div v-if="formModalOpen" class="modal-backdrop" role="dialog" aria-modal="true" @click.self="formModalOpen = false">
      <div class="modal modal-lg">
        <div class="modal-header">
          <div class="t-title">{{ editingId ? 'Ubah Produk' : 'Tambah Produk' }}</div>
          <button type="button" class="modal-close" @click="formModalOpen = false">&times;</button>
        </div>
        <form @submit.prevent="saveProduct">
          <div class="modal-body">
            <div class="grid-2">
              <div class="form-field">
                <label class="form-label">Barcode Utama *</label>
                <input v-model="form.barcode" class="form-input" required />
              </div>
              <div class="form-field">
                <label class="form-label">Kategori</label>
                <select v-model="form.category_id" class="form-select">
                  <option :value="null">Tanpa Kategori</option>
                  <option v-for="c in categories" :key="c.id" :value="c.id">{{ c.name }}</option>
                </select>
              </div>
            </div>

            <div class="form-field">
              <label class="form-label">Nama Produk *</label>
              <input v-model="form.name" class="form-input" required />
            </div>

            <div class="grid-3">
              <div class="form-field">
                <label class="form-label">Harga Beli Dasar (Rp) *</label>
                <input v-model.number="form.cost_price" type="number" min="0" class="form-input tabular" required />
              </div>
              <div v-if="!editingId" class="form-field">
                <label class="form-label">Stok Awal</label>
                <input v-model.number="form.stock" type="number" class="form-input tabular" />
              </div>
              <div class="form-field">
                <label class="form-label">Stok Minimum</label>
                <input v-model.number="form.min_stock" type="number" min="0" class="form-input tabular" />
              </div>
            </div>

            <div>
              <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px;">
                <span class="form-label">Satuan &amp; Harga Jual *</span>
                <button type="button" class="btn-pill btn-sm btn-soft" @click="addUnitRow">+ Tambah Satuan</button>
              </div>
              <div class="grid-unit-row grid-col-headers" style="margin-bottom:4px;">
                <span class="t-caption fw-800">Satuan</span>
                <span class="t-caption fw-800">Isi</span>
                <span class="t-caption fw-800">Harga Jual</span>
                <span class="t-caption fw-800">Barcode Satuan (ops)</span>
                <span></span>
              </div>
              <div v-for="(u, i) in form.units" :key="i" class="grid-unit-row" style="margin-bottom:8px;">
                <input v-model="u.name" class="form-input" placeholder="pcs / dus" required />
                <input v-model.number="u.qty_per_unit" type="number" min="1" class="form-input tabular" placeholder="1" required />
                <input v-model.number="u.sell_price" type="number" min="0" class="form-input tabular" placeholder="0" required />
                <input v-model="u.barcode" class="form-input" placeholder="Opsional" />
                <button type="button" class="t-caption fw-800" style="color:var(--danger);" :disabled="form.units.length <= 1" @click="form.units.splice(i, 1)">
                  Hapus
                </button>
              </div>
            </div>
          </div>

          <div class="modal-footer">
            <button type="button" class="btn-pill btn-outline" @click="formModalOpen = false">Batal</button>
            <button type="submit" class="btn-pill btn-primary" :disabled="saving">{{ saving ? 'Menyimpan...' : 'Simpan Produk' }}</button>
          </div>
        </form>
      </div>
    </div>

    <!-- IMPORT EXCEL MODAL -->
    <div v-if="importModalOpen" class="modal-backdrop" role="dialog" aria-modal="true" @click.self="importModalOpen = false">
      <div class="modal">
        <div class="modal-header">
          <div class="t-title">Impor Produk dari Excel / CSV</div>
          <button type="button" class="modal-close" @click="importModalOpen = false">&times;</button>
        </div>
        <div class="modal-body">
          <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;">
            <div class="t-caption">
              Kolom header baris 1: <code>barcode, name, category, cost_price, unit_name, qty_per_unit, sell_price, stock, min_stock</code>.
            </div>
            <button type="button" class="btn-pill btn-sm btn-soft" @click="downloadTemplate">Unduh Template .xlsx</button>
          </div>
          <input type="file" accept=".xlsx,.xls,.csv" @change="onFilePick" />
          <label style="display:inline-flex;align-items:center;gap:8px;font-weight:600;">
            <input v-model="updateExisting" type="checkbox" style="accent-color:var(--primary);" />
            <span>Perbarui produk jika barcode sudah terdaftar</span>
          </label>

          <div v-if="importResult" class="card" style="margin:0;background:var(--surface);">
            <div class="fw-800">
              Berhasil masuk: {{ importResult.imported }} · Diperbarui: {{ importResult.updated }} · Gagal: {{ importResult.failed_count }}
            </div>
            <div v-if="importResult.failed_rows?.length" style="max-height:180px;overflow-y:auto;margin-top:8px;">
              <div v-for="fr in importResult.failed_rows" :key="fr.row" class="t-caption" style="color:var(--danger);margin-bottom:4px;">
                Baris {{ fr.row }} ({{ fr.barcode || '-' }}): {{ fr.errors.join(', ') }}
              </div>
            </div>
          </div>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn-pill btn-outline" @click="importModalOpen = false">Tutup</button>
          <button type="button" class="btn-pill btn-primary" :disabled="!importFile || importing" @click="runImport">
            {{ importing ? 'Mengimpor...' : 'Mulai Impor' }}
          </button>
        </div>
      </div>
    </div>
  </AppLayout>
</template>

<script setup>
import { onMounted, reactive, ref } from 'vue';
import AppLayout from '../components/AppLayout.vue';
import { api } from '../lib/api';
import { rp } from '../lib/format';
import { useToastStore } from '../stores/toast';

const toast = useToastStore();

const products = ref([]);
const categories = ref([]);
const loading = ref(true);
const search = ref('');
const categoryId = ref('');
const lowStockOnly = ref(false);
const meta = reactive({ current_page: 1, last_page: 1, total: 0 });

const formModalOpen = ref(false);
const editingId = ref(null);
const saving = ref(false);
const form = reactive({
  barcode: '',
  name: '',
  category_id: null,
  cost_price: 0,
  stock: 0,
  min_stock: 5,
  units: [{ name: 'pcs', qty_per_unit: 1, sell_price: 0, barcode: '' }],
});

const importModalOpen = ref(false);
const importFile = ref(null);
const updateExisting = ref(false);
const importing = ref(false);
const importResult = ref(null);

let timer = null;
function debouncedLoad() {
  clearTimeout(timer);
  timer = setTimeout(() => load(1), 180);
}

async function load(page = 1) {
  loading.value = true;
  try {
    const params = new URLSearchParams({ page: String(page), per_page: '50' });
    if (search.value.trim()) params.set('search', search.value.trim());
    if (categoryId.value) params.set('category_id', String(categoryId.value));
    if (lowStockOnly.value) params.set('low_stock', '1');
    const res = await api.get(`/products?${params.toString()}`);
    products.value = res.data || [];
    meta.current_page = res.current_page || 1;
    meta.last_page = res.last_page || 1;
    meta.total = res.total || 0;
  } catch (e) {
    toast.error(e.message);
  } finally {
    loading.value = false;
  }
}

function addUnitRow() {
  form.units.push({ name: 'dus', qty_per_unit: 12, sell_price: 0, barcode: '' });
}

function openCreate() {
  editingId.value = null;
  Object.assign(form, {
    barcode: '',
    name: '',
    category_id: null,
    cost_price: 0,
    stock: 0,
    min_stock: 5,
    units: [{ name: 'pcs', qty_per_unit: 1, sell_price: 0, barcode: '' }],
  });
  formModalOpen.value = true;
}

function openEdit(p) {
  editingId.value = p.id;
  Object.assign(form, {
    barcode: p.barcode,
    name: p.name,
    category_id: p.category_id,
    cost_price: p.cost_price,
    stock: p.stock,
    min_stock: p.min_stock,
    units: (p.units || []).map((u) => ({
      name: u.name,
      qty_per_unit: u.qty_per_unit,
      sell_price: u.sell_price,
      barcode: u.barcode || '',
    })),
  });
  formModalOpen.value = true;
}

async function saveProduct() {
  saving.value = true;
  try {
    const payload = {
      ...form,
      units: form.units.map((u, idx) => ({
        name: u.name,
        qty_per_unit: Number(u.qty_per_unit) || 1,
        sell_price: Number(u.sell_price) || 0,
        barcode: u.barcode?.trim() || null,
        is_default: idx === 0,
      })),
    };
    if (editingId.value) {
      await api.put(`/products/${editingId.value}`, payload);
      toast.success('Produk diperbarui.');
    } else {
      await api.post('/products', payload);
      toast.success('Produk ditambahkan.');
    }
    formModalOpen.value = false;
    load(meta.current_page);
  } catch (e) {
    toast.error(e.message);
  } finally {
    saving.value = false;
  }
}

async function removeProduct(p) {
  if (!window.confirm(`Hapus produk "${p.name}"?`)) return;
  try {
    await api.del(`/products/${p.id}`);
    toast.info('Produk dihapus.');
    load(meta.current_page);
  } catch (e) {
    toast.error(e.message);
  }
}

function onFilePick(e) {
  importFile.value = e.target.files?.[0] || null;
  importResult.value = null;
}

async function runImport() {
  if (!importFile.value) return;
  importing.value = true;
  try {
    const fd = new FormData();
    fd.append('file', importFile.value);
    if (updateExisting.value) fd.append('update_existing', '1');
    const res = await api.post('/products/import', fd);
    importResult.value = res.result;
    toast.success(`Impor selesai: ${res.result.imported} baru, ${res.result.updated} diperbarui.`);
    load(1);
  } catch (e) {
    toast.error(e.message);
  } finally {
    importing.value = false;
  }
}

async function doExport() {
  try {
    await api.download('/products/export', 'daftar_produk.xlsx');
  } catch (e) {
    toast.error(e.message);
  }
}

async function downloadTemplate() {
  try {
    await api.download('/products/import-template', 'template_impor_produk.xlsx');
    toast.success('Template Excel berhasil diunduh.');
  } catch (e) {
    toast.error(e.message);
  }
}

onMounted(async () => {
  const catRes = await api.get('/categories');
  categories.value = catRes.data || [];
  load(1);
});
</script>
