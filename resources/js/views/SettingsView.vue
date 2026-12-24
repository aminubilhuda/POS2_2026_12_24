<template>
  <AppLayout>
    <div class="page-scroll">
      <div class="page-header">
        <div>
          <div class="t-title">Pengaturan Aplikasi</div>
          <div class="t-caption">Identitas toko, user &amp; role, metode pembayaran, struk/printer, backup, dan lisensi.</div>
        </div>
      </div>

      <div class="tabs-bar">
        <button v-for="t in TABS" :key="t.id" type="button" class="tab-btn" :class="{ active: tab === t.id }" @click="tab = t.id">
          {{ t.label }}
        </button>
      </div>

      <!-- TOKO & PAJAK -->
      <form v-if="tab === 'store'" class="card" style="max-width:620px;display:flex;flex-direction:column;gap:12px;" @submit.prevent="saveSettings">
        <div class="form-field"><label class="form-label">Nama Toko</label><input v-model="settings.store_name" class="form-input" /></div>
        <div class="form-field"><label class="form-label">Alamat</label><input v-model="settings.store_address" class="form-input" /></div>
        <div class="form-field"><label class="form-label">Telepon</label><input v-model="settings.store_phone" class="form-input" /></div>
        <div class="grid-3">
          <div class="form-field">
            <label class="form-label">PPN Default</label>
            <select v-model="settings.tax_enabled" class="form-select"><option value="0">Mati</option><option value="1">Aktif</option></select>
          </div>
          <div class="form-field">
            <label class="form-label">Tarif PPN (%)</label>
            <input v-model="settings.tax_rate" type="number" step="0.5" class="form-input" />
          </div>
          <div class="form-field">
            <label class="form-label">Pembulatan</label>
            <select v-model="settings.rounding_mode" class="form-select">
              <option value="none">Tidak ada</option>
              <option value="nearest_100">Ke Rp 100</option>
              <option value="nearest_500">Ke Rp 500</option>
              <option value="nearest_1000">Ke Rp 1.000</option>
            </select>
          </div>
        </div>
        <div><button type="submit" class="btn-pill btn-primary">Simpan Pengaturan</button></div>
      </form>

      <!-- USER -->
      <div v-else-if="tab === 'users'" class="card">
        <form class="grid-user-form" @submit.prevent="createUser">
          <input v-model="newUser.name" class="form-input" placeholder="Nama lengkap" required />
          <input v-model="newUser.username" class="form-input" placeholder="Username" required />
          <input v-model="newUser.password" type="password" class="form-input" placeholder="Password (min 6)" required minlength="6" />
          <select v-model="newUser.role" class="form-select">
            <option value="Owner">Owner</option>
            <option value="Admin">Admin</option>
            <option value="Kasir">Kasir</option>
            <option value="Gudang">Gudang</option>
          </select>
          <button type="submit" class="btn-pill btn-primary">+ User</button>
        </form>
        <div class="table-wrap">
          <table>
            <thead><tr><th>Nama</th><th>Username</th><th>Role</th><th>Status</th><th>Aksi</th></tr></thead>
            <tbody>
              <tr v-for="u in users" :key="u.id">
                <td class="fw-600">{{ u.name }}</td>
                <td class="tabular">{{ u.username }}</td>
                <td>{{ u.roles.join(', ') }}</td>
                <td><span class="status-pill" :class="u.is_active ? 'status-ok' : 'status-danger'">{{ u.is_active ? 'Aktif' : 'Nonaktif' }}</span></td>
                <td>
                  <button type="button" class="t-caption fw-800" style="color:var(--primary-text);" @click="toggleUser(u)">
                    {{ u.is_active ? 'Nonaktifkan' : 'Aktifkan' }}
                  </button>
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>

      <!-- TERMINAL / MULTI-KASIR -->
      <div v-else-if="tab === 'terminals'" class="card">
        <div class="card" style="background:var(--surface);margin-bottom:14px;display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;">
          <div>
            <div class="fw-800">
              Kuota Lisensi Terminal: {{ terminalQuota.active_count }} / {{ terminalQuota.max_terminals }} aktif
            </div>
            <div class="t-caption">
              Mode Jaringan: <strong>{{ terminalNetwork.allow_lan ? 'Multi-Kasir LAN Aktif' : 'Lokal 1 PC (aktifkan POS_ALLOW_LAN=true di .env untuk LAN)' }}</strong> · Database: <strong>{{ terminalNetwork.db_driver }}</strong>
            </div>
          </div>
          <span class="status-pill" :class="terminalNetwork.db_driver === 'sqlite' ? 'status-warn' : 'status-ok'">
            {{ terminalNetwork.db_driver === 'sqlite' ? 'SQLite (disarankan MariaDB untuk >1 PC)' : 'Siap Multi-Kasir LAN' }}
          </span>
        </div>

        <form class="grid-3" style="margin-bottom:14px;align-items:end;" @submit.prevent="createTerminal">
          <div class="form-field">
            <label class="form-label">Kode Terminal *</label>
            <input v-model="newTerminal.code" class="form-input" placeholder="K2 / K3" required maxlength="16" style="text-transform:uppercase;" />
          </div>
          <div class="form-field">
            <label class="form-label">Nama Terminal *</label>
            <input v-model="newTerminal.name" class="form-input" placeholder="Kasir 2 (Pintu Utara)" required />
          </div>
          <button type="submit" class="btn-pill btn-primary">+ Tambah Terminal</button>
        </form>

        <div class="table-wrap">
          <table>
            <thead><tr><th>Kode</th><th>Nama Terminal</th><th>Status</th><th>Koneksi</th><th>Shift Aktif</th><th>Aksi</th></tr></thead>
            <tbody>
              <tr v-for="t in terminalsList" :key="t.id">
                <td class="fw-800 tabular">{{ t.code }}</td>
                <td class="fw-600">{{ t.name }}</td>
                <td><span class="status-pill" :class="t.is_active ? 'status-ok' : 'status-danger'">{{ t.is_active ? 'Aktif' : 'Nonaktif' }}</span></td>
                <td><span class="status-pill" :class="t.is_online ? 'status-ok' : 'status-warn'">{{ t.is_online ? 'Online' : 'Idle' }}</span></td>
                <td>{{ t.active_shift ? t.active_shift.cashier_name : '—' }}</td>
                <td style="display:flex;gap:10px;">
                  <button type="button" class="t-caption fw-800" style="color:var(--primary-text);" @click="toggleTerminal(t)">
                    {{ t.is_active ? 'Nonaktifkan' : 'Aktifkan' }}
                  </button>
                  <button type="button" class="t-caption fw-800" style="color:var(--danger);" @click="deleteTerminal(t)">Hapus</button>
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>

      <!-- PEMBAYARAN -->
      <div v-else-if="tab === 'payments'" class="card">
        <div class="table-wrap">
          <table>
            <thead><tr><th>Nama Metode</th><th>Tipe</th><th>Status</th><th>Aksi</th></tr></thead>
            <tbody>
              <tr v-for="m in paymentMethods" :key="m.id">
                <td class="fw-600">{{ m.name }}</td>
                <td>{{ m.type }}</td>
                <td><span class="status-pill" :class="m.is_active ? 'status-ok' : 'status-danger'">{{ m.is_active ? 'Aktif' : 'Nonaktif' }}</span></td>
                <td>
                  <button type="button" class="t-caption fw-800" style="color:var(--primary-text);" @click="toggleMethod(m)">
                    {{ m.is_active ? 'Matikan' : 'Aktifkan' }}
                  </button>
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>

      <!-- STRUK & PRINTER -->
      <form v-else-if="tab === 'printer'" class="card" style="max-width:660px;display:flex;flex-direction:column;gap:14px;" @submit.prevent="saveSettings">
        <div class="form-field">
          <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;">
            <label class="form-label">Deteksi Printer Terpasang</label>
            <button type="button" class="btn-pill btn-sm btn-soft" :disabled="scanningPrinters" @click="detectPrinters">
              {{ scanningPrinters ? 'Memindai...' : 'Pindai Printer Lokal' }}
            </button>
          </div>
          <select v-if="detectedPrinters.length" class="form-select" @change="(e) => { if (e.target.value) settings.printer_name = e.target.value; }">
            <option value="">-- Pilih dari printer terdeteksi ({{ detectedPrinters.length }}) --</option>
            <option v-for="pr in detectedPrinters" :key="pr" :value="pr">{{ pr }}</option>
          </select>
        </div>

        <div class="form-field">
          <label class="form-label">Nama / Path Printer ESC/POS</label>
          <input v-model="settings.printer_name" class="form-input" placeholder="\\localhost\POS-80 atau tcp://192.168.1.50:9100" />
        </div>

        <div class="grid-3">
          <div class="form-field">
            <label class="form-label">Lebar Kertas</label>
            <select v-model="settings.printer_paper_width" class="form-select"><option value="58">58 mm</option><option value="80">80 mm</option></select>
          </div>
          <div class="form-field">
            <label class="form-label">Auto Cut</label>
            <select v-model="settings.printer_auto_cut" class="form-select"><option value="1">Aktif</option><option value="0">Mati</option></select>
          </div>
          <div class="form-field">
            <label class="form-label">Buka Laci Otomatis</label>
            <select v-model="settings.printer_open_drawer" class="form-select"><option value="1">Aktif</option><option value="0">Mati</option></select>
          </div>
        </div>

        <div class="form-field">
          <label class="form-label">Logo Struk (PNG/JPG/WebP, maks 1 MB — otomatis dikonversi bitmap ESC/POS)</label>
          <div style="display:flex;align-items:center;gap:12px;flex-wrap:wrap;">
            <img
              v-if="settings.receipt_logo"
              :src="settings.receipt_logo"
              alt="Logo struk"
              style="max-height:54px;max-width:140px;object-fit:contain;border:1px solid var(--border);border-radius:10px;padding:4px;background:#fff;"
            />
            <input type="file" accept="image/png,image/jpeg,image/webp" @change="uploadLogo" />
            <button v-if="settings.receipt_logo" type="button" class="btn-pill btn-sm btn-danger-soft" @click="clearLogo">Hapus Logo</button>
          </div>
        </div>

        <div class="form-field"><label class="form-label">Catatan Kaki Struk</label><textarea v-model="settings.receipt_footer" class="form-textarea"></textarea></div>
        <div style="display:flex;gap:10px;flex-wrap:wrap;">
          <button type="submit" class="btn-pill btn-primary">Simpan Printer</button>
          <button type="button" class="btn-pill btn-outline" @click="testOpenDrawer">Tes Buka Laci Uang</button>
        </div>
      </form>

      <!-- BACKUP & RESTORE -->
      <div v-else-if="tab === 'backup'" class="card">
        <div style="display:flex;gap:10px;align-items:end;margin-bottom:12px;flex-wrap:wrap;">
          <div class="form-field" style="flex:1;min-width:260px;">
            <label class="form-label">Folder Tujuan Backup (Flashdisk / Drive Lain)</label>
            <input v-model="settings.backup_path" class="form-input" />
          </div>
          <div class="form-field" style="min-width:220px;">
            <label class="form-label">Backup Otomatis Saat Tutup Shift</label>
            <select v-model="settings.auto_backup_on_close_shift" class="form-select">
              <option value="1">Aktif (Disarankan)</option>
              <option value="0">Mati</option>
            </select>
          </div>
          <button type="button" class="btn-pill btn-outline" @click="saveSettings">Simpan Pengaturan</button>
          <button type="button" class="btn-pill btn-primary" @click="createBackup">Backup Sekarang</button>
        </div>

        <div class="table-wrap">
          <table>
            <thead><tr><th>Berkas Backup</th><th>Ukuran</th><th>Waktu</th><th>Aksi</th></tr></thead>
            <tbody>
              <tr v-for="b in backups" :key="b.path">
                <td class="fw-600 tabular">{{ b.filename }}</td>
                <td class="tabular">{{ Math.round(b.size_bytes / 1024) }} KB</td>
                <td class="tabular">{{ formatDateTime(b.modified_at) }}</td>
                <td>
                  <button type="button" class="t-caption fw-800" style="color:var(--danger);" @click="restoreBackup(b.path)">Restore</button>
                </td>
              </tr>
              <tr v-if="!backups.length">
                <td colspan="4" class="t-caption" style="text-align:center;">Belum ada berkas backup.</td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>

      <!-- LISENSI -->
      <div v-else-if="tab === 'license'" class="card" style="max-width:620px;display:flex;flex-direction:column;gap:12px;">
        <div>
          <div class="t-caption fw-800">ID Perangkat</div>
          <div class="t-title tabular" style="color:var(--primary-text);">{{ license?.device_id }}</div>
          <div class="t-caption">Status: <strong>{{ license?.status }}</strong> <span v-if="license?.demo_days_remaining">(sisa {{ license.demo_days_remaining }} hari demo)</span></div>
        </div>
        <div class="form-field">
          <label class="form-label">Kode Aktivasi Ed25519</label>
          <textarea v-model="activationCode" class="form-textarea" placeholder="Tempel kode aktivasi bertanda tangan Ed25519..."></textarea>
        </div>
        <div style="display:flex;gap:10px;flex-wrap:wrap;">
          <button type="button" class="btn-pill btn-primary" @click="activateLicense">Aktifkan Lisensi</button>
          <button v-if="license?.status === 'active'" type="button" class="btn-pill btn-danger-soft" @click="transferLicense">
            Lepas / Pindah Perangkat
          </button>
        </div>
        <div v-if="transferReceipt" class="card" style="margin:0;background:var(--primary-soft);">
          <div class="fw-800">Bukti Pindah Perangkat:</div>
          <div class="tabular fw-800">{{ transferReceipt }}</div>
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
import { useAuthStore } from '../stores/auth';
import { useTerminalStore } from '../stores/terminal';
import { useToastStore } from '../stores/toast';

const auth = useAuthStore();
const terminalStore = useTerminalStore();
const toast = useToastStore();

const TABS = [
  { id: 'store', label: 'Toko & Pajak' },
  { id: 'terminals', label: 'Terminal / Kasir' },
  { id: 'users', label: 'User & Role' },
  { id: 'payments', label: 'Pembayaran' },
  { id: 'printer', label: 'Struk & Printer' },
  { id: 'backup', label: 'Backup & Restore' },
  { id: 'license', label: 'Lisensi' },
];

const tab = ref('store');
const settings = reactive({});
const users = ref([]);
const paymentMethods = ref([]);
const backups = ref([]);
const license = ref(null);
const activationCode = ref('');
const transferReceipt = ref('');
const detectedPrinters = ref([]);
const scanningPrinters = ref(false);
const newUser = reactive({ name: '', username: '', password: '', role: 'Kasir' });
const terminalsList = ref([]);
const terminalQuota = reactive({ active_count: 1, max_terminals: 3 });
const terminalNetwork = reactive({ allow_lan: false, db_driver: 'sqlite' });
const newTerminal = reactive({ code: '', name: '' });

async function loadTerminals() {
  const res = await api.get('/terminals');
  terminalsList.value = res.data || [];
  if (res.quota) Object.assign(terminalQuota, res.quota);
  if (res.network) Object.assign(terminalNetwork, res.network);
}

async function createTerminal() {
  try {
    await api.post('/terminals', { code: newTerminal.code.trim().toUpperCase(), name: newTerminal.name.trim() });
    newTerminal.code = '';
    newTerminal.name = '';
    toast.success('Terminal kasir ditambahkan.');
    await loadTerminals();
  } catch (e) {
    toast.error(e.message);
  }
}

async function toggleTerminal(t) {
  try {
    await api.put(`/terminals/${t.id}`, { is_active: !t.is_active });
    toast.info('Status terminal diperbarui.');
    await loadTerminals();
  } catch (e) {
    toast.error(e.message);
  }
}

async function deleteTerminal(t) {
  if (!window.confirm(`Hapus terminal "${t.name}"?`)) return;
  try {
    await api.del(`/terminals/${t.id}`);
    toast.info('Terminal dihapus.');
    await loadTerminals();
  } catch (e) {
    toast.error(e.message);
  }
}

async function loadAll() {
  const [setRes, userRes, pmRes, bkpRes, licRes] = await Promise.all([
    api.get('/settings'),
    api.get('/users'),
    api.get('/payment-methods'),
    api.get('/backups'),
    api.get('/license/status'),
    loadTerminals(),
  ]);
  Object.assign(settings, setRes.data || {});
  users.value = userRes.data || [];
  paymentMethods.value = pmRes.data || [];
  backups.value = bkpRes.data || [];
  license.value = licRes;
}

async function saveSettings() {
  try {
    const res = await api.put('/settings', settings);
    Object.assign(settings, res.data || {});
    if (settings.store_name) auth.storeName = settings.store_name;
    toast.success('Pengaturan tersimpan.');
  } catch (e) {
    toast.error(e.message);
  }
}

async function createUser() {
  try {
    await api.post('/users', newUser);
    Object.assign(newUser, { name: '', username: '', password: '', role: 'Kasir' });
    toast.success('User ditambahkan.');
    const res = await api.get('/users');
    users.value = res.data || [];
  } catch (e) {
    toast.error(e.message);
  }
}

async function toggleUser(u) {
  try {
    await api.put(`/users/${u.id}`, { is_active: !u.is_active });
    const res = await api.get('/users');
    users.value = res.data || [];
    toast.info('Status user diperbarui.');
  } catch (e) {
    toast.error(e.message);
  }
}

async function toggleMethod(m) {
  try {
    await api.put(`/payment-methods/${m.id}`, { is_active: !m.is_active });
    const res = await api.get('/payment-methods');
    paymentMethods.value = res.data || [];
    toast.info('Metode pembayaran diperbarui.');
  } catch (e) {
    toast.error(e.message);
  }
}

async function testOpenDrawer() {
  try {
    await api.post('/printer/open-drawer', {});
    toast.success('Perintah buka laci uang dikirim.');
  } catch (e) {
    toast.error(e.message);
  }
}

async function detectPrinters() {
  scanningPrinters.value = true;
  try {
    const res = await api.get('/printer/list');
    detectedPrinters.value = res.data || [];
    if (!detectedPrinters.value.length) {
      toast.info('Tidak ada printer lokal terdeteksi. Anda tetap bisa isi path manual atau tcp://.');
    } else {
      toast.success(`Ditemukan ${detectedPrinters.value.length} printer lokal.`);
    }
  } catch (e) {
    toast.error(e.message);
  } finally {
    scanningPrinters.value = false;
  }
}

async function uploadLogo(e) {
  const file = e.target.files?.[0];
  if (!file) return;
  try {
    const fd = new FormData();
    fd.append('logo', file);
    const res = await api.post('/settings/logo', fd);
    settings.receipt_logo = res.receipt_logo;
    toast.success('Logo struk berhasil diunggah.');
  } catch (err) {
    toast.error(err.message);
  }
}

async function clearLogo() {
  settings.receipt_logo = '';
  await saveSettings();
}

async function createBackup() {
  try {
    const res = await api.post('/backups', { path: settings.backup_path || null });
    toast.success(`Backup dibuat: ${res.data.filename}`);
    const b = await api.get('/backups');
    backups.value = b.data || [];
  } catch (e) {
    toast.error(e.message);
  }
}

async function restoreBackup(path) {
  if (!window.confirm('Pulihkan database dari backup ini? Backup pengaman akan dibuat otomatis terlebih dahulu.')) return;
  try {
    await api.post('/backups/restore', { path });
    toast.success('Database berhasil dipulihkan.');
  } catch (e) {
    toast.error(e.message);
  }
}

async function activateLicense() {
  try {
    const res = await api.post('/license/activate', { activation_code: activationCode.value.trim() });
    license.value = res.license;
    await Promise.all([auth.refreshLicense(), loadTerminals(), terminalStore.loadTerminals()]);
    toast.success('Lisensi aktif!');
  } catch (e) {
    toast.error(e.message);
  }
}

async function transferLicense() {
  if (!window.confirm('Nonaktifkan lisensi di perangkat ini untuk dipindahkan ke perangkat lain?')) return;
  try {
    const res = await api.post('/license/transfer', {});
    transferReceipt.value = res.transfer.transfer_receipt;
    license.value = await auth.refreshLicense();
    await Promise.all([loadTerminals(), terminalStore.loadTerminals()]);
    toast.info('Lisensi dilepas untuk pindah perangkat.');
  } catch (e) {
    toast.error(e.message);
  }
}

onMounted(loadAll);
</script>
