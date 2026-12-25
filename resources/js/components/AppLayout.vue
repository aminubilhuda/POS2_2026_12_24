<template>
  <div class="app-shell" :class="{ 'with-order': withOrderPanel, 'sidebar-collapsed': sidebarCollapsed }">
    <!-- MOBILE SIDEBAR BACKDROP -->
    <div v-if="mobileMenuOpen" class="drawer-backdrop" @click="mobileMenuOpen = false"></div>

    <!-- SIDEBAR -->
    <aside class="sidebar" :class="{ 'drawer-open': mobileMenuOpen }" aria-label="Menu utama">
      <div class="brand">
        <div class="brand-logo" aria-hidden="true">
          <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="#052E16" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
            <path d="M4 7h16l-1.5 11a2 2 0 0 1-2 1.75H7.5a2 2 0 0 1-2-1.75L4 7Z"/>
            <path d="M9 7V5a3 3 0 0 1 6 0v2"/>
            <path d="M9 12h6"/>
          </svg>
        </div>
        <div class="brand-text" style="min-width:0;flex:1;">
          <div class="brand-name">{{ auth.storeName }}</div>
          <div class="brand-sub">POS Multi-Kasir</div>
        </div>
        <button
          v-if="mobileMenuOpen"
          type="button"
          class="modal-close"
          style="width:32px;height:32px;font-size:16px;"
          aria-label="Tutup menu"
          @click="mobileMenuOpen = false"
        >
          &times;
        </button>
      </div>

      <nav class="nav-scroll">
        <template v-for="group in visibleGroups" :key="group.label">
          <div class="nav-group-label">{{ group.label }}</div>
          <RouterLink
            v-for="item in group.items"
            :key="item.to"
            :to="item.to"
            class="nav-item"
            active-class="active"
            :title="sidebarCollapsed ? item.label : undefined"
          >
            <svg viewBox="0 0 24 24" aria-hidden="true" v-html="item.svg"></svg>
            <span class="nav-label">{{ item.label }}</span>
          </RouterLink>
        </template>
      </nav>

      <div class="sidebar-footer">
        <div style="display:flex;align-items:center;gap:8px;">
          <span class="nav-dot on"></span>
          <div class="sidebar-footer-text" style="line-height:1.25;">
            <div class="fw-800" style="font-size:12px;color:var(--primary-active-text);">
              {{ terminal.network.allow_lan ? 'Mode Multi-Kasir LAN' : 'Mode Offline Lokal' }}
            </div>
            <div v-if="auth.license?.status === 'demo'" class="t-caption">
              Demo: sisa {{ auth.license.demo_days_remaining }} hari ({{ terminal.quota.active_count }}/{{ terminal.quota.max_terminals }} kasir)
            </div>
            <div v-else class="t-caption">
              Lisensi aktif ({{ terminal.quota.active_count }}/{{ terminal.quota.max_terminals }} kasir)
            </div>
          </div>
        </div>
      </div>
    </aside>

    <!-- MAIN COLUMN WITH CONSISTENT TOP NAVBAR -->
    <main class="main-area">
      <header class="app-navbar" aria-label="Navigasi atas">
        <div class="navbar-left">
          <button
            type="button"
            class="icon-btn"
            :title="sidebarCollapsed ? 'Perluas sidebar' : 'Ciutkan sidebar'"
            aria-label="Toggle sidebar"
            @click="toggleSidebar"
          >
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
              <rect x="3" y="3" width="18" height="18" rx="3"/>
              <path d="M9 3v18"/>
            </svg>
          </button>

          <slot name="navbar-left">
            <div class="nav-breadcrumb">
              <span class="nav-crumb-group">{{ route.meta?.group || 'POS' }}</span>
              <span class="nav-crumb-title">{{ route.meta?.title || auth.storeName }}</span>
            </div>
          </slot>
        </div>

        <div class="navbar-right">
          <slot name="navbar-actions" />

          <RouterLink
            v-if="auth.can('sale.create') && route.name !== 'kasir'"
            to="/kasir"
            class="btn-pill btn-primary"
            style="height:38px;padding:0 14px;font-size:13px;text-decoration:none;"
          >
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round">
              <rect x="3" y="4" width="18" height="12" rx="2"/><path d="M7 20h10"/><path d="M12 16v4"/>
            </svg>
            <span class="nav-hide-phone">Buka Kasir</span>
          </RouterLink>

          <button
            v-if="terminal.currentTerminal"
            type="button"
            class="nav-status-pill"
            :title="`Terminal: ${terminal.currentTerminal.code} · ${terminal.currentTerminal.name} (Klik untuk ganti)`"
            @click="openTerminalModal"
          >
            <span style="color:var(--primary-text);font-weight:800;">{{ terminal.currentTerminal.code }}</span>
            <span class="nav-hide-phone nav-terminal-name">{{ terminal.currentTerminal.name }}</span>
          </button>

          <button
            v-if="auth.can('sale.create')"
            type="button"
            class="nav-status-pill"
            title="Kelola shift kasir"
            @click="openShiftModal"
          >
            <span class="nav-dot" :class="pos.shift ? 'on' : 'off'"></span>
            <span class="nav-hide-phone">{{ pos.shift ? 'Shift Aktif' : 'Buka Shift' }}</span>
          </button>

          <button
            type="button"
            class="nav-user-chip nav-hide-phone"
            style="cursor:pointer;"
            title="Klik untuk ganti kasir / akun cepat"
            @click="openSwitchModal"
          >
            <span class="nav-avatar">{{ initials(auth.user?.name || 'US') }}</span>
            <div class="nav-user-meta">
              <div class="nav-user-name">{{ auth.user?.name }}</div>
              <div class="nav-user-role">{{ auth.roles.join(', ') }} · Ganti</div>
            </div>
          </button>

          <button
            type="button"
            class="icon-btn danger"
            title="Keluar dari akun"
            aria-label="Keluar"
            @click="onLogout"
          >
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
              <path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/>
              <polyline points="16 17 21 12 16 7"/>
              <line x1="21" y1="12" x2="9" y2="12"/>
            </svg>
          </button>
        </div>
      </header>

      <slot />
    </main>

    <slot name="order-panel" />

    <!-- GLOBAL SHIFT MODAL -->
    <ShiftModal
      :open="shiftModalOpen"
      :shift="pos.shift"
      :summary="pos.shiftSummary"
      @close="shiftModalOpen = false"
      @updated="onShiftUpdated"
    />

    <!-- QUICK SWITCH USER MODAL -->
    <div v-if="switchModalOpen" class="modal-backdrop" role="dialog" aria-modal="true" @click.self="switchModalOpen = false">
      <div class="modal modal-sm">
        <div class="modal-header">
          <div>
            <div class="t-title">Ganti Kasir / Akun Cepat</div>
            <div class="t-caption">Pilih akun aktif lalu masukkan password untuk berpindah pengguna.</div>
          </div>
          <button type="button" class="modal-close" aria-label="Tutup" @click="switchModalOpen = false">&times;</button>
        </div>
        <form @submit.prevent="submitSwitchUser">
          <div class="modal-body">
            <div style="display:flex;flex-direction:column;gap:8px;">
              <button
                v-for="u in quickUsers"
                :key="u.id"
                type="button"
                class="btn-pill"
                style="justify-content:space-between;height:46px;border-radius:12px;"
                :class="switchUsername === u.username ? 'btn-soft' : 'btn-outline'"
                @click="switchUsername = u.username"
              >
                <span>{{ u.name }} <span class="t-caption">(@{{ u.username }})</span></span>
                <span class="status-pill status-ok">{{ u.roles.join(', ') }}</span>
              </button>
            </div>
            <div class="form-field">
              <label class="form-label" for="switchPassInput">Password untuk @{{ switchUsername }}</label>
              <input id="switchPassInput" v-model="switchPassword" type="password" class="form-input" required placeholder="Masukkan password..." />
            </div>
          </div>
          <div class="modal-footer">
            <button type="button" class="btn-pill btn-outline" @click="switchModalOpen = false">Batal</button>
            <button type="submit" class="btn-pill btn-primary" :disabled="switching || !switchUsername">
              {{ switching ? 'Memeriksa...' : 'Ganti Akun' }}
            </button>
          </div>
        </form>
      </div>
    </div>

    <!-- TERMINAL & LOCAL PC CONFIG MODAL -->
    <div v-if="terminalModalOpen" class="modal-backdrop" role="dialog" aria-modal="true" @click.self="terminalModalOpen = false">
      <div class="modal modal-sm">
        <div class="modal-header">
          <div>
            <div class="t-title">Terminal &amp; Konfigurasi PC Ini</div>
            <div class="t-caption">Tersimpan lokal khusus di komputer kasir ini (tiap PC bisa beda printer &amp; terminal).</div>
          </div>
          <button type="button" class="modal-close" aria-label="Tutup" @click="terminalModalOpen = false">&times;</button>
        </div>
        <form @submit.prevent="saveTerminalConfig">
          <div class="modal-body">
            <div class="form-field">
              <label class="form-label">Pilih Terminal Kasir</label>
              <select v-model="terminalDraft.terminalId" class="form-select">
                <option v-for="t in terminal.activeTerminals" :key="t.id" :value="t.id">
                  {{ t.code }} · {{ t.name }}{{ t.active_shift ? ` (Shift: ${t.active_shift.cashier_name})` : '' }}
                </option>
              </select>
            </div>

            <div class="form-field">
              <label class="form-label">Metode Cetak Struk PC Ini</label>
              <select v-model="terminalDraft.printMode" class="form-select">
                <option value="server">Via Server / Printer Jaringan LAN (Default)</option>
                <option value="local_agent">Printer USB Lokal PC Ini (TokoKu Print Agent — Tanpa Sharing)</option>
              </select>
              <div style="display:flex;align-items:center;gap:8px;margin-top:6px;flex-wrap:wrap;">
                <span v-if="agentStatus" class="badge badge-primary">
                  Print Agent Aktif ({{ agentStatus.hostname }} · {{ agentStatus.printer_count }} printer)
                </span>
                <span v-else class="badge badge-muted">
                  Print Agent USB tidak terdeteksi di PC ini (127.0.0.1:18789)
                </span>
              </div>
            </div>

            <div class="form-field">
              <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;">
                <label class="form-label" style="margin:0;">Printer Lokal PC Ini (opsional)</label>
                <button
                  v-if="terminalDraft.printMode === 'local_agent'"
                  type="button"
                  class="btn-pill btn-outline btn-sm"
                  :disabled="scanningUsb"
                  @click="scanLocalUsbPrinters"
                >
                  {{ scanningUsb ? 'Memindai...' : 'Pindai Printer USB PC Ini' }}
                </button>
              </div>
              <select
                v-if="terminalDraft.printMode === 'local_agent' && localUsbPrinters.length"
                class="form-select"
                style="margin-top:6px;"
                @change="(e) => { if (e.target.value) terminalDraft.localPrinterName = e.target.value; }"
              >
                <option value="">-- Pilih Printer USB PC Ini ({{ localUsbPrinters.length }}) --</option>
                <option v-for="p in localUsbPrinters" :key="p" :value="p">{{ p }}</option>
              </select>
              <input
                v-model="terminalDraft.localPrinterName"
                class="form-input"
                style="margin-top:6px;"
                :placeholder="terminalDraft.printMode === 'local_agent' ? 'Pilih dari hasil pindai atau kosong = printer default Windows' : 'Kosong = ikut server, atau \\\\PC-KASIR2\\POS-80'"
              />
              <div v-if="terminalDraft.printMode === 'local_agent'" style="display:flex;gap:8px;margin-top:6px;flex-wrap:wrap;">
                <button type="button" class="btn-pill btn-outline btn-sm" @click="runAgentTestPrint">Tes Cetak USB</button>
                <button type="button" class="btn-pill btn-outline btn-sm" @click="runAgentOpenDrawer">Tes Buka Laci USB</button>
              </div>
            </div>

            <div class="form-field">
              <label class="form-label">Lebar Kertas Printer Lokal</label>
              <select v-model="terminalDraft.localPaperWidth" class="form-select">
                <option value="">Ikut Pengaturan Server</option>
                <option value="58">58 mm</option>
                <option value="80">80 mm</option>
              </select>
            </div>

            <div class="form-field">
              <label class="form-label">Alamat Server LAN (khusus PC Kasir Client)</label>
              <input v-model="terminalDraft.serverUrl" class="form-input" placeholder="Kosong = PC ini Server, atau http://192.168.1.10:18780" />
            </div>
          </div>
          <div class="modal-footer">
            <button type="button" class="btn-pill btn-outline" @click="terminalModalOpen = false">Batal</button>
            <button type="submit" class="btn-pill btn-primary">Simpan untuk PC Ini</button>
          </div>
        </form>
      </div>
    </div>
  </div>
</template>

<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import ShiftModal from './ShiftModal.vue';
import { api } from '../lib/api';
import { initials } from '../lib/format';
import {
  checkPrintAgent,
  listLocalUsbPrinters,
  openDrawerViaAgent,
  testPrintViaAgent,
} from '../lib/printAgent';
import { useAuthStore } from '../stores/auth';
import { usePosStore } from '../stores/pos';
import { useTerminalStore } from '../stores/terminal';
import { useToastStore } from '../stores/toast';

defineProps({
  withOrderPanel: { type: Boolean, default: false },
});

const emit = defineEmits(['shift-updated']);

const auth = useAuthStore();
const pos = usePosStore();
const terminal = useTerminalStore();
const toast = useToastStore();
const route = useRoute();
const router = useRouter();

const sidebarCollapsed = ref(localStorage.getItem('pos_sidebar_collapsed') === '1');
const mobileMenuOpen = ref(false);
const shiftModalOpen = ref(false);
const terminalModalOpen = ref(false);
const terminalDraft = reactive({
  terminalId: null,
  localPrinterName: '',
  localPaperWidth: '',
  serverUrl: '',
  printMode: 'server',
  printAgentUrl: 'http://127.0.0.1:18789',
});
const agentStatus = ref(null);
const localUsbPrinters = ref([]);
const scanningUsb = ref(false);
const switchModalOpen = ref(false);
const quickUsers = ref([]);
const switchUsername = ref('');
const switchPassword = ref('');
const switching = ref(false);

function toggleSidebar() {
  if (window.innerWidth <= 1120) {
    mobileMenuOpen.value = !mobileMenuOpen.value;
    return;
  }
  sidebarCollapsed.value = !sidebarCollapsed.value;
  localStorage.setItem('pos_sidebar_collapsed', sidebarCollapsed.value ? '1' : '0');
}

watch(
  () => route.fullPath,
  () => {
    mobileMenuOpen.value = false;
  },
);

const MENU_GROUPS = [
  {
    label: 'Utama',
    items: [
      { to: '/dashboard', label: 'Dashboard', perm: null, svg: '<path d="M3 10.5 12 3l9 7.5"/><path d="M5 9.5V20h14V9.5"/>' },
    ],
  },
  {
    label: 'Transaksi',
    items: [
      { to: '/kasir', label: 'Kasir', perm: 'sale.create', svg: '<rect x="3" y="4" width="18" height="12" rx="2"/><path d="M7 20h10"/><path d="M12 16v4"/>' },
      { to: '/riwayat', label: 'Riwayat', perm: 'sale.view', svg: '<path d="M3 12a9 9 0 1 0 3-6.7L3 8"/><path d="M3 3v5h5"/><path d="M12 7v5l3 2"/>' },
    ],
  },
  {
    label: 'Master',
    items: [
      { to: '/produk', label: 'Produk', perm: 'product.manage', svg: '<path d="M21 8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16Z"/><path d="m3.3 7 8.7 5 8.7-5"/><path d="M12 22V12"/>' },
      { to: '/kategori', label: 'Kategori', perm: 'product.manage', svg: '<path d="M12 2H2v10l9.3 9.3a2 2 0 0 0 2.8 0l7.2-7.2a2 2 0 0 0 0-2.8Z"/><circle cx="7" cy="7" r="1.5"/>' },
      { to: '/pelanggan', label: 'Pelanggan & Piutang', perm: 'customer.manage', svg: '<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/>' },
      { to: '/supplier', label: 'Supplier', perm: 'supplier.manage', svg: '<path d="M10 17h4V5H2v12h3"/><path d="M14 9h4l4 4v4h-3"/><circle cx="7.5" cy="17.5" r="2.5"/><circle cx="17.5" cy="17.5" r="2.5"/>' },
    ],
  },
  {
    label: 'Inventori',
    items: [
      { to: '/stok', label: 'Stok & Opname', perm: 'stock.manage', svg: '<polygon points="12 2 2 7 12 12 22 7 12 2"/><polyline points="2 12 12 17 22 12"/><polyline points="2 17 12 22 22 17"/>' },
      { to: '/pembelian', label: 'Pembelian', perm: 'stock.manage', svg: '<circle cx="8" cy="21" r="1"/><circle cx="19" cy="21" r="1"/><path d="M2.05 2.05h2l2.66 12.42a2 2 0 0 0 2 1.58h9.78a2 2 0 0 0 1.95-1.57l1.65-7.43H5.12"/>' },
    ],
  },
  {
    label: 'Keuangan',
    items: [
      { to: '/pengeluaran', label: 'Pengeluaran', perm: 'expense.manage', svg: '<path d="M21 12V7H5a2 2 0 0 1 0-4h14v4"/><path d="M3 5v14a2 2 0 0 0 2 2h16v-5"/><path d="M18 12a2 2 0 0 0 0 4h4v-4Z"/>' },
      { to: '/laporan', label: 'Laporan', perm: 'report.view', svg: '<path d="M3 3v18h18"/><path d="M18 17V9"/><path d="M13 17V5"/><path d="M8 17v-3"/>' },
    ],
  },
  {
    label: 'Pengaturan',
    items: [
      { to: '/pengaturan', label: 'Pengaturan', perm: 'setting.manage', svg: '<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 1 1-4 0v-.09a1.65 1.65 0 0 0-1-1.51 1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 1 1 0-4h.09a1.65 1.65 0 0 0 1.51-1 1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33h.01A1.65 1.65 0 0 0 10 3.09V3a2 2 0 1 1 4 0v.09a1.65 1.65 0 0 0 1 1.51h.01a1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82v.01a1.65 1.65 0 0 0 1.51 1H21a2 2 0 1 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1Z"/>' },
    ],
  },
];

const visibleGroups = computed(() =>
  MENU_GROUPS.map((g) => ({
    ...g,
    items: g.items.filter((i) => auth.can(i.perm)),
  })).filter((g) => g.items.length > 0),
);

async function fetchShiftSilent() {
  if (!auth.can('sale.create')) return;
  try {
    const res = await api.get('/shifts/current');
    pos.shift = res.shift;
    pos.shiftSummary = res.summary;
  } catch {
    // ignore
  }
}

async function openShiftModal() {
  try {
    await fetchShiftSilent();
    shiftModalOpen.value = true;
  } catch (e) {
    toast.error(e.message);
  }
}

async function onShiftUpdated() {
  await Promise.all([fetchShiftSilent(), terminal.loadTerminals().catch(() => {})]);
  emit('shift-updated');
}

async function openSwitchModal() {
  switchPassword.value = '';
  try {
    const res = await api.get('/auth/users-quick');
    quickUsers.value = res.data || [];
    const other = quickUsers.value.find((u) => u.username !== auth.user?.username);
    switchUsername.value = other?.username || quickUsers.value[0]?.username || '';
    switchModalOpen.value = true;
  } catch (e) {
    toast.error(e.message);
  }
}

async function submitSwitchUser() {
  if (!switchUsername.value || !switchPassword.value) return;
  switching.value = true;
  try {
    await auth.login(switchUsername.value, switchPassword.value);
    pos.clearCart();
    await fetchShiftSilent();
    switchModalOpen.value = false;
    toast.success(`Berpindah ke akun ${auth.user.name} (${auth.roles.join(', ')})`);
    if (route.meta?.perm && !auth.can(route.meta.perm)) {
      router.push('/dashboard');
    } else {
      emit('shift-updated');
    }
  } catch (e) {
    toast.error(e.message);
  } finally {
    switching.value = false;
  }
}

async function openTerminalModal() {
  try {
    await terminal.loadTerminals();
  } catch {
    // ignore
  }
  terminalDraft.terminalId = terminal.currentTerminal?.id || null;
  terminalDraft.localPrinterName = terminal.localPrinterName;
  terminalDraft.localPaperWidth = terminal.localPaperWidth;
  terminalDraft.serverUrl = terminal.serverUrl;
  terminalDraft.printMode = terminal.printMode;
  terminalDraft.printAgentUrl = terminal.printAgentUrl;
  localUsbPrinters.value = [];
  terminalModalOpen.value = true;

  agentStatus.value = await checkPrintAgent();
  if (agentStatus.value) {
    try {
      const res = await listLocalUsbPrinters();
      localUsbPrinters.value = res.data || [];
    } catch {
      // ignore
    }
  }
}

async function scanLocalUsbPrinters() {
  scanningUsb.value = true;
  try {
    agentStatus.value = await checkPrintAgent();
    const res = await listLocalUsbPrinters();
    localUsbPrinters.value = res.data || [];
    if (!localUsbPrinters.value.length) {
      toast.info('Tidak ada printer USB terpasang di Windows PC ini.');
    } else {
      toast.success(`Terdeteksi ${localUsbPrinters.value.length} printer USB lokal.`);
    }
  } catch (e) {
    toast.error(e.message);
  } finally {
    scanningUsb.value = false;
  }
}

async function runAgentTestPrint() {
  try {
    await testPrintViaAgent(terminalDraft.localPrinterName);
    toast.success('Tes cetak dikirim ke printer USB PC ini.');
  } catch (e) {
    toast.error(e.message);
  }
}

async function runAgentOpenDrawer() {
  try {
    await openDrawerViaAgent(terminalDraft.localPrinterName);
    toast.success('Perintah buka laci uang dikirim ke printer USB PC ini.');
  } catch (e) {
    toast.error(e.message);
  }
}

async function saveTerminalConfig() {
  const serverChanged = terminalDraft.serverUrl.trim().replace(/\/+$/, '') !== terminal.serverUrl;
  terminal.selectTerminal(terminalDraft.terminalId);
  terminal.saveLocalMachineConfig(terminalDraft);
  terminalModalOpen.value = false;
  toast.success('Konfigurasi terminal PC ini disimpan.');
  if (serverChanged) {
    window.location.reload();
    return;
  }
  await fetchShiftSilent();
  emit('shift-updated');
}

async function onLogout() {
  await auth.logout();
  router.push('/login');
}

onMounted(async () => {
  try {
    await terminal.loadTerminals();
  } catch {
    // ignore
  }
  await fetchShiftSilent();
});
</script>
