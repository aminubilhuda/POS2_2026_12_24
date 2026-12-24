<template>
  <AppLayout>
    <div class="page-scroll">
      <div class="page-header">
        <div>
          <div class="t-title">Stok &amp; Opname</div>
          <div class="t-caption">Semua perubahan stok dicatat di riwayat mutasi; opname dapat dilakukan per kategori.</div>
        </div>
        <div style="display:flex;gap:10px;">
          <button type="button" class="btn-pill btn-outline" @click="adjustModalOpen = true">Penyesuaian Manual</button>
          <button type="button" class="btn-pill btn-primary" @click="openOpnameModal">Mulai Opname per Kategori</button>
        </div>
      </div>

      <div class="tabs-bar">
        <button type="button" class="tab-btn" :class="{ active: tab === 'movements' }" @click="tab = 'movements'">Riwayat Mutasi Stok</button>
        <button type="button" class="tab-btn" :class="{ active: tab === 'opnames' }" @click="tab = 'opnames'; loadOpnames()">Riwayat Opname</button>
      </div>

      <div v-if="tab === 'movements'" class="card">
        <div class="table-wrap">
          <table>
            <thead>
              <tr><th>Waktu</th><th>Produk</th><th>Jenis</th><th>Perubahan</th><th>Stok Akhir</th><th>Referensi</th><th>Petugas</th></tr>
            </thead>
            <tbody>
              <tr v-for="m in movements" :key="m.id">
                <td class="tabular">{{ formatDateTime(m.created_at) }}</td>
                <td class="fw-600">{{ m.product?.name || '-' }}</td>
                <td><span class="status-pill status-ok">{{ m.type }}</span></td>
                <td class="tabular fw-800" :style="{ color: m.qty >= 0 ? 'var(--primary-text)' : 'var(--danger)' }">
                  {{ m.qty > 0 ? `+${m.qty}` : m.qty }}
                </td>
                <td class="tabular fw-800">{{ m.stock_after }}</td>
                <td class="tabular">{{ m.reference || '-' }}</td>
                <td>{{ m.user?.name || '-' }}</td>
              </tr>
              <tr v-if="!movements.length">
                <td colspan="7" class="t-caption" style="text-align:center;">Belum ada riwayat mutasi stok.</td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>

      <div v-else class="card">
        <div class="table-wrap">
          <table>
            <thead>
              <tr><th>Nomor</th><th>Tanggal</th><th>Kategori</th><th>Jumlah Item</th><th>Catatan</th><th>Petugas</th></tr>
            </thead>
            <tbody>
              <tr v-for="o in opnames" :key="o.id">
                <td class="fw-800 tabular">{{ o.number }}</td>
                <td class="tabular">{{ formatDateTime(o.completed_at) }}</td>
                <td>{{ o.category?.name || 'Semua Kategori' }}</td>
                <td class="tabular">{{ o.items_count }} item</td>
                <td>{{ o.note || '-' }}</td>
                <td>{{ o.user?.name || '-' }}</td>
              </tr>
              <tr v-if="!opnames.length">
                <td colspan="6" class="t-caption" style="text-align:center;">Belum ada riwayat opname.</td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>
    </div>

    <!-- ADJUST MODAL -->
    <div v-if="adjustModalOpen" class="modal-backdrop" role="dialog" aria-modal="true" @click.self="adjustModalOpen = false">
      <div class="modal modal-sm">
        <div class="modal-header">
          <div class="t-title">Penyesuaian Stok</div>
          <button type="button" class="modal-close" @click="adjustModalOpen = false">&times;</button>
        </div>
        <form @submit.prevent="submitAdjust">
          <div class="modal-body">
            <div class="form-field">
              <label class="form-label">Produk *</label>
              <select v-model="adjustForm.product_id" class="form-select" required>
                <option v-for="p in products" :key="p.id" :value="p.id">{{ p.name }} (Stok: {{ p.stock }})</option>
              </select>
            </div>
            <div class="form-field">
              <label class="form-label">Perubahan Qty (+ tambah / - kurang) *</label>
              <input v-model.number="adjustForm.qty" type="number" class="form-input tabular" required />
            </div>
            <div class="form-field">
              <label class="form-label">Alasan *</label>
              <input v-model="adjustForm.note" class="form-input" required placeholder="Mis. barang rusak / bonus supplier" />
            </div>
          </div>
          <div class="modal-footer">
            <button type="button" class="btn-pill btn-outline" @click="adjustModalOpen = false">Batal</button>
            <button type="submit" class="btn-pill btn-primary">Simpan</button>
          </div>
        </form>
      </div>
    </div>

    <!-- OPNAME MODAL -->
    <div v-if="opnameModalOpen" class="modal-backdrop" role="dialog" aria-modal="true" @click.self="opnameModalOpen = false">
      <div class="modal modal-lg">
        <div class="modal-header">
          <div class="t-title">Stok Opname per Kategori</div>
          <button type="button" class="modal-close" @click="opnameModalOpen = false">&times;</button>
        </div>
        <div class="modal-body">
          <div class="grid-2">
            <div class="form-field">
              <label class="form-label">Filter Kategori</label>
              <select v-model="opnameCategoryId" class="form-select" @change="loadOpnameProducts">
                <option :value="null">Semua Kategori</option>
                <option v-for="c in categories" :key="c.id" :value="c.id">{{ c.name }}</option>
              </select>
            </div>
            <div class="form-field">
              <label class="form-label">Catatan Opname</label>
              <input v-model="opnameNote" class="form-input" placeholder="Mis. Opname mingguan" />
            </div>
          </div>

          <div class="table-wrap" style="max-height:340px;overflow-y:auto;">
            <table>
              <thead>
                <tr><th>Produk</th><th>Stok Sistem</th><th>Stok Fisik</th><th>Selisih</th></tr>
              </thead>
              <tbody>
                <tr v-for="row in opnameRows" :key="row.product_id">
                  <td class="fw-600">{{ row.name }}</td>
                  <td class="tabular">{{ row.system_stock }}</td>
                  <td>
                    <input v-model.number="row.actual_stock" type="number" min="0" class="form-input tabular" style="width:100px;height:36px;" />
                  </td>
                  <td class="tabular fw-800" :style="{ color: row.actual_stock - row.system_stock === 0 ? 'var(--muted)' : 'var(--danger)' }">
                    {{ row.actual_stock - row.system_stock }}
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn-pill btn-outline" @click="opnameModalOpen = false">Batal</button>
          <button type="button" class="btn-pill btn-primary" :disabled="!opnameRows.length" @click="submitOpname">Simpan Opname</button>
        </div>
      </div>
    </div>
  </AppLayout>
</template>

<script setup>
import { onMounted, reactive, ref } from 'vue';
import AppLayout from '../components/AppLayout.vue';
import { api } from '../lib/api';
import { formatDateTime } from '../lib/format';
import { useToastStore } from '../stores/toast';

const toast = useToastStore();
const tab = ref('movements');
const movements = ref([]);
const opnames = ref([]);
const categories = ref([]);
const products = ref([]);

const adjustModalOpen = ref(false);
const adjustForm = reactive({ product_id: null, qty: 0, note: '' });

const opnameModalOpen = ref(false);
const opnameCategoryId = ref(null);
const opnameNote = ref('');
const opnameRows = ref([]);

async function loadMovements() {
  const res = await api.get('/stock/movements?per_page=50');
  movements.value = res.data || [];
}

async function loadOpnames() {
  const res = await api.get('/stock/opnames?per_page=50');
  opnames.value = res.data || [];
}

async function loadOpnameProducts() {
  const q = opnameCategoryId.value ? `?category_id=${opnameCategoryId.value}&per_page=50` : '?per_page=50';
  const res = await api.get(`/products${q}`);
  opnameRows.value = (res.data || []).map((p) => ({
    product_id: p.id,
    name: p.name,
    system_stock: p.stock,
    actual_stock: p.stock,
  }));
}

function openOpnameModal() {
  opnameNote.value = '';
  loadOpnameProducts();
  opnameModalOpen.value = true;
}

async function submitAdjust() {
  try {
    await api.post('/stock/adjust', adjustForm);
    toast.success('Penyesuaian stok tersimpan.');
    adjustModalOpen.value = false;
    loadMovements();
  } catch (e) {
    toast.error(e.message);
  }
}

async function submitOpname() {
  try {
    await api.post('/stock/opnames', {
      category_id: opnameCategoryId.value,
      note: opnameNote.value || null,
      items: opnameRows.value.map((r) => ({ product_id: r.product_id, actual_stock: Number(r.actual_stock) || 0 })),
    });
    toast.success('Stok opname berhasil disimpan.');
    opnameModalOpen.value = false;
    loadMovements();
    loadOpnames();
  } catch (e) {
    toast.error(e.message);
  }
}

onMounted(async () => {
  const [catRes, prodRes] = await Promise.all([
    api.get('/categories'),
    api.get('/products?per_page=50'),
    loadMovements(),
  ]);
  categories.value = catRes.data || [];
  products.value = prodRes.data || [];
  adjustForm.product_id = products.value[0]?.id || null;
});
</script>
