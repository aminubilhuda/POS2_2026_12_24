<template>
  <AppLayout>
    <div class="page-scroll">
      <div class="page-header">
        <div>
          <div class="t-title">Pembelian Barang</div>
          <div class="t-caption">Setiap pembelian otomatis menambah stok dan memperbarui harga beli (HPP).</div>
        </div>
        <button type="button" class="btn-pill btn-primary" @click="openCreate">+ Catat Pembelian</button>
      </div>

      <div class="card">
        <div class="table-wrap">
          <table>
            <thead>
              <tr><th>No. PO</th><th>Tanggal</th><th>Supplier</th><th>No. Faktur</th><th>Item</th><th>Total</th><th>Petugas</th></tr>
            </thead>
            <tbody>
              <tr v-for="p in purchases" :key="p.id">
                <td class="fw-800 tabular">{{ p.number }}</td>
                <td class="tabular">{{ formatDateTime(p.purchased_at) }}</td>
                <td class="fw-600">{{ p.supplier?.name || '-' }}</td>
                <td>{{ p.invoice_number || '-' }}</td>
                <td class="tabular">{{ p.items_count }} item</td>
                <td class="tabular fw-800">{{ rp(p.total) }}</td>
                <td>{{ p.user?.name || '-' }}</td>
              </tr>
              <tr v-if="!purchases.length">
                <td colspan="7" class="t-caption" style="text-align:center;">Belum ada transaksi pembelian.</td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>
    </div>

    <div v-if="modalOpen" class="modal-backdrop" role="dialog" aria-modal="true" @click.self="modalOpen = false">
      <div class="modal modal-lg">
        <div class="modal-header">
          <div class="t-title">Catat Pembelian Baru</div>
          <button type="button" class="modal-close" @click="modalOpen = false">&times;</button>
        </div>
        <form @submit.prevent="submitPurchase">
          <div class="modal-body">
            <div class="grid-2">
              <div class="form-field">
                <label class="form-label">Supplier *</label>
                <select v-model="form.supplier_id" class="form-select" required>
                  <option v-for="s in suppliers" :key="s.id" :value="s.id">{{ s.name }}</option>
                </select>
              </div>
              <div class="form-field">
                <label class="form-label">No. Faktur Supplier</label>
                <input v-model="form.invoice_number" class="form-input" placeholder="INV-..." />
              </div>
            </div>

            <div>
              <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px;">
                <span class="form-label">Item Pembelian *</span>
                <button type="button" class="btn-pill btn-sm btn-soft" @click="addLine">+ Tambah Baris</button>
              </div>
              <div class="grid-purchase-row grid-col-headers" style="margin-bottom:4px;">
                <span class="t-caption fw-800">Produk</span>
                <span class="t-caption fw-800">Satuan</span>
                <span class="t-caption fw-800">Qty</span>
                <span class="t-caption fw-800">Isi</span>
                <span class="t-caption fw-800">Harga Beli</span>
                <span></span>
              </div>
              <div v-for="(it, idx) in form.items" :key="idx" class="grid-purchase-row" style="margin-bottom:8px;">
                <select v-model="it.product_id" class="form-select" required>
                  <option v-for="p in products" :key="p.id" :value="p.id">{{ p.name }}</option>
                </select>
                <input v-model="it.unit_name" class="form-input" placeholder="pcs" required />
                <input v-model.number="it.qty" type="number" min="1" class="form-input tabular" placeholder="1" required />
                <input v-model.number="it.qty_per_unit" type="number" min="1" class="form-input tabular" placeholder="1" required />
                <input v-model.number="it.cost" type="number" min="0" class="form-input tabular" placeholder="0" required />
                <button type="button" class="t-caption fw-800" style="color:var(--danger);" :disabled="form.items.length <= 1" @click="form.items.splice(idx, 1)">
                  Hapus
                </button>
              </div>
            </div>

            <div class="total-box">
              <span class="fw-800">Total Pembelian</span>
              <span class="t-title tabular">{{ rp(totalPurchase) }}</span>
            </div>
          </div>
          <div class="modal-footer">
            <button type="button" class="btn-pill btn-outline" @click="modalOpen = false">Batal</button>
            <button type="submit" class="btn-pill btn-primary">Simpan Pembelian</button>
          </div>
        </form>
      </div>
    </div>
  </AppLayout>
</template>

<script setup>
import { computed, onMounted, reactive, ref } from 'vue';
import AppLayout from '../components/AppLayout.vue';
import { api } from '../lib/api';
import { formatDateTime, rp } from '../lib/format';
import { useToastStore } from '../stores/toast';

const toast = useToastStore();
const purchases = ref([]);
const suppliers = ref([]);
const products = ref([]);
const modalOpen = ref(false);

const form = reactive({
  supplier_id: null,
  invoice_number: '',
  items: [],
});

const totalPurchase = computed(() =>
  form.items.reduce((acc, it) => acc + (Number(it.qty) || 0) * (Number(it.cost) || 0), 0),
);

function addLine() {
  const first = products.value[0];
  form.items.push({
    product_id: first?.id || null,
    unit_name: 'pcs',
    qty: 1,
    qty_per_unit: 1,
    cost: first?.cost_price || 0,
  });
}

function openCreate() {
  form.supplier_id = suppliers.value[0]?.id || null;
  form.invoice_number = '';
  form.items = [];
  addLine();
  modalOpen.value = true;
}

async function load() {
  const res = await api.get('/purchases?per_page=50');
  purchases.value = res.data || [];
}

async function submitPurchase() {
  try {
    await api.post('/purchases', form);
    toast.success('Pembelian tersimpan dan stok bertambah.');
    modalOpen.value = false;
    load();
  } catch (e) {
    toast.error(e.message);
  }
}

onMounted(async () => {
  const [supRes, prodRes] = await Promise.all([
    api.get('/suppliers?per_page=50'),
    api.get('/products?per_page=50'),
    load(),
  ]);
  suppliers.value = supRes.data || [];
  products.value = prodRes.data || [];
});
</script>
