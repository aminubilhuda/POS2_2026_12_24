<template>
  <AppLayout>
    <div class="page-scroll">
      <div class="page-header">
        <div>
          <div class="t-title">Pelanggan &amp; Piutang</div>
          <div class="t-caption">Kelola daftar pelanggan, batas kredit, dan pelunasan piutang.</div>
        </div>
        <button type="button" class="btn-pill btn-primary" @click="openCustomerModal()">+ Tambah Pelanggan</button>
      </div>

      <div class="tabs-bar">
        <button type="button" class="tab-btn" :class="{ active: tab === 'customers' }" @click="tab = 'customers'">Daftar Pelanggan</button>
        <button type="button" class="tab-btn" :class="{ active: tab === 'receivables' }" @click="tab = 'receivables'; loadReceivables()">Piutang Belum Lunas</button>
      </div>

      <div v-if="tab === 'customers'" class="card">
        <div class="table-wrap">
          <table>
            <thead>
              <tr><th>Nama</th><th>Telepon</th><th>Batas Piutang</th><th>Sisa Piutang</th><th>Aksi</th></tr>
            </thead>
            <tbody>
              <tr v-for="c in customers" :key="c.id">
                <td class="fw-600">{{ c.name }}</td>
                <td>{{ c.phone || '-' }}</td>
                <td class="tabular">{{ rp(c.credit_limit) }}</td>
                <td class="tabular fw-800" :style="{ color: c.outstanding_debt > 0 ? 'var(--danger)' : 'var(--primary-text)' }">
                  {{ rp(c.outstanding_debt) }}
                </td>
                <td style="display:flex;gap:10px;">
                  <button type="button" class="t-caption fw-800" style="color:var(--primary-text);" @click="openCustomerModal(c)">Ubah</button>
                  <button type="button" class="t-caption fw-800" style="color:var(--danger);" @click="deleteCustomer(c)">Hapus</button>
                </td>
              </tr>
              <tr v-if="!customers.length">
                <td colspan="5" class="t-caption" style="text-align:center;">Belum ada data pelanggan.</td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>

      <div v-else class="card">
        <div class="table-wrap">
          <table>
            <thead>
              <tr><th>No. Nota</th><th>Pelanggan</th><th>Total Piutang</th><th>Terbayar</th><th>Sisa</th><th>Jatuh Tempo</th><th>Aksi</th></tr>
            </thead>
            <tbody>
              <tr v-for="r in receivables" :key="r.id">
                <td class="fw-800 tabular">{{ r.sale?.number }}</td>
                <td class="fw-600">{{ r.sale?.customer?.name || '-' }}</td>
                <td class="tabular">{{ rp(r.amount) }}</td>
                <td class="tabular">{{ rp(r.paid_amount) }}</td>
                <td class="tabular fw-800" style="color:var(--danger);">{{ rp(r.remaining_amount) }}</td>
                <td class="tabular">
                  <span class="status-pill" :class="r.is_overdue ? 'status-danger' : 'status-warn'">
                    {{ formatDate(r.due_date) }} {{ r.is_overdue ? '(Terlambat)' : '' }}
                  </span>
                </td>
                <td>
                  <button type="button" class="btn-pill btn-sm btn-primary" @click="openPayReceivable(r)">Bayar</button>
                </td>
              </tr>
              <tr v-if="!receivables.length">
                <td colspan="7" class="t-caption" style="text-align:center;">Tidak ada piutang belum lunas.</td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>
    </div>

    <!-- CUSTOMER MODAL -->
    <div v-if="custModalOpen" class="modal-backdrop" role="dialog" aria-modal="true" @click.self="custModalOpen = false">
      <div class="modal modal-sm">
        <div class="modal-header">
          <div class="t-title">{{ editingCustId ? 'Ubah Pelanggan' : 'Tambah Pelanggan' }}</div>
          <button type="button" class="modal-close" @click="custModalOpen = false">&times;</button>
        </div>
        <form @submit.prevent="saveCustomer">
          <div class="modal-body">
            <div class="form-field">
              <label class="form-label">Nama Pelanggan *</label>
              <input v-model="custForm.name" class="form-input" required />
            </div>
            <div class="form-field">
              <label class="form-label">Telepon</label>
              <input v-model="custForm.phone" class="form-input" />
            </div>
            <div class="form-field">
              <label class="form-label">Alamat</label>
              <input v-model="custForm.address" class="form-input" />
            </div>
            <div v-if="auth.can('product.manage') || auth.can('setting.manage')" class="form-field">
              <label class="form-label">Batas Kredit / Piutang (Rp)</label>
              <input v-model.number="custForm.credit_limit" type="number" min="0" step="10000" class="form-input tabular" />
            </div>
          </div>
          <div class="modal-footer">
            <button type="button" class="btn-pill btn-outline" @click="custModalOpen = false">Batal</button>
            <button type="submit" class="btn-pill btn-primary">Simpan</button>
          </div>
        </form>
      </div>
    </div>

    <!-- PAY RECEIVABLE MODAL -->
    <div v-if="payRecModalOpen && activeRec" class="modal-backdrop" role="dialog" aria-modal="true" @click.self="payRecModalOpen = false">
      <div class="modal modal-sm">
        <div class="modal-header">
          <div class="t-title">Bayar Piutang</div>
          <button type="button" class="modal-close" @click="payRecModalOpen = false">&times;</button>
        </div>
        <form @submit.prevent="submitPayReceivable">
          <div class="modal-body">
            <div class="t-caption">
              Nota <strong>{{ activeRec.sale?.number }}</strong> · Sisa: <strong style="color:var(--danger)">{{ rp(activeRec.remaining_amount) }}</strong>
            </div>
            <div class="form-field">
              <label class="form-label">Metode Pembayaran</label>
              <select v-model="payRecForm.payment_method_id" class="form-select" required>
                <option v-for="m in nonCreditMethods" :key="m.id" :value="m.id">{{ m.name }}</option>
              </select>
            </div>
            <div class="form-field">
              <label class="form-label">Nominal Bayar (Rp)</label>
              <input v-model.number="payRecForm.amount" type="number" min="1" :max="activeRec.remaining_amount" class="form-input form-input-lg tabular" required />
            </div>
            <div class="form-field">
              <label class="form-label">Catatan</label>
              <input v-model="payRecForm.note" class="form-input" placeholder="Cicilan / pelunasan" />
            </div>
          </div>
          <div class="modal-footer">
            <button type="button" class="btn-pill btn-outline" @click="payRecModalOpen = false">Batal</button>
            <button type="submit" class="btn-pill btn-primary">Simpan Pembayaran</button>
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
import { formatDate, rp } from '../lib/format';
import { useAuthStore } from '../stores/auth';
import { useToastStore } from '../stores/toast';

const auth = useAuthStore();
const toast = useToastStore();

const tab = ref('customers');
const customers = ref([]);
const receivables = ref([]);
const paymentMethods = ref([]);

const custModalOpen = ref(false);
const editingCustId = ref(null);
const custForm = reactive({ name: '', phone: '', address: '', credit_limit: 0 });

const payRecModalOpen = ref(false);
const activeRec = ref(null);
const payRecForm = reactive({ payment_method_id: null, amount: 0, note: '' });

const nonCreditMethods = computed(() => paymentMethods.value.filter((m) => m.type !== 'credit'));

async function loadCustomers() {
  const res = await api.get('/customers?per_page=50');
  customers.value = res.data || [];
}

async function loadReceivables() {
  const res = await api.get('/receivables?only_unpaid=1&per_page=50');
  receivables.value = res.data || [];
}

function openCustomerModal(c = null) {
  editingCustId.value = c?.id || null;
  Object.assign(custForm, {
    name: c?.name || '',
    phone: c?.phone || '',
    address: c?.address || '',
    credit_limit: c?.credit_limit || 0,
  });
  custModalOpen.value = true;
}

async function saveCustomer() {
  try {
    if (editingCustId.value) {
      await api.put(`/customers/${editingCustId.value}`, custForm);
      toast.success('Pelanggan diperbarui.');
    } else {
      await api.post('/customers', custForm);
      toast.success('Pelanggan ditambahkan.');
    }
    custModalOpen.value = false;
    loadCustomers();
  } catch (e) {
    toast.error(e.message);
  }
}

async function deleteCustomer(c) {
  if (!window.confirm(`Hapus pelanggan "${c.name}"?`)) return;
  try {
    await api.del(`/customers/${c.id}`);
    toast.info('Pelanggan dihapus.');
    loadCustomers();
  } catch (e) {
    toast.error(e.message);
  }
}

function openPayReceivable(r) {
  activeRec.value = r;
  payRecForm.payment_method_id = nonCreditMethods.value[0]?.id || null;
  payRecForm.amount = r.remaining_amount;
  payRecForm.note = '';
  payRecModalOpen.value = true;
}

async function submitPayReceivable() {
  try {
    await api.post(`/receivables/${activeRec.value.id}/pay`, payRecForm);
    toast.success('Pembayaran piutang dicatat.');
    payRecModalOpen.value = false;
    loadReceivables();
    loadCustomers();
  } catch (e) {
    toast.error(e.message);
  }
}

onMounted(async () => {
  const pm = await api.get('/payment-methods?only_active=1');
  paymentMethods.value = pm.data || [];
  loadCustomers();
});
</script>
