<template>
  <div v-if="open" class="modal-backdrop" role="dialog" aria-modal="true" @click.self="handleClose">
    <div class="modal" :style="{ maxWidth: zReport ? '480px' : '460px' }">
      <div class="modal-header">
        <div class="t-title">
          {{ zReport ? 'Laporan Tutup Shift (Z-Report)' : (shift ? 'Tutup Shift' : 'Buka Shift Kasir') }}
        </div>
        <button type="button" class="modal-close" aria-label="Tutup" @click="handleClose">&times;</button>
      </div>

      <div class="modal-body">
        <!-- Z-REPORT PREVIEW AFTER CLOSING SHIFT -->
        <template v-if="zReport">
          <div
            v-if="autoBackup?.triggered"
            class="card"
            style="margin:0;padding:10px 12px;"
            :style="autoBackup.success ? 'background:var(--primary-soft);border-color:var(--primary);color:var(--primary-ink);' : 'background:#FFF7ED;border-color:#FDBA74;color:var(--accent-ink);'"
          >
            <strong>{{ autoBackup.success ? 'Backup Otomatis Berhasil:' : 'Info Backup Otomatis:' }}</strong>
            {{ autoBackup.message }}
          </div>
          <div v-if="printError" class="card" style="margin:0;padding:10px 12px;background:var(--danger-soft);border-color:#FCA5A5;color:var(--danger);">
            <strong>Gagal cetak:</strong> {{ printError }}
          </div>
          <pre class="receipt-paper">{{ zReport.text }}</pre>
        </template>

        <!-- CLOSE SHIFT FORM -->
        <template v-else-if="shift && summary">
          <div class="card" style="margin:0;background:var(--surface);">
            <div style="display:flex;flex-direction:column;gap:6px;font-size:13px;">
              <div style="display:flex;justify-content:space-between;">
                <span class="t-caption">Modal Awal</span>
                <strong class="tabular">{{ rp(summary.opening_cash) }}</strong>
              </div>
              <div v-for="m in summary.by_payment_method" :key="m.name" style="display:flex;justify-content:space-between;">
                <span class="t-caption">{{ m.name }} ({{ m.count }}x)</span>
                <strong class="tabular">{{ rp(m.total) }}</strong>
              </div>
              <div v-if="summary.cash_receivables > 0" style="display:flex;justify-content:space-between;">
                <span class="t-caption">Pelunasan Piutang Tunai</span>
                <strong class="tabular">+ {{ rp(summary.cash_receivables) }}</strong>
              </div>
              <div v-if="summary.cash_refunds > 0" style="display:flex;justify-content:space-between;">
                <span class="t-caption">Retur / Void Tunai</span>
                <strong class="tabular" style="color:var(--danger)">- {{ rp(summary.cash_refunds) }}</strong>
              </div>
              <div v-if="summary.cash_expenses > 0" style="display:flex;justify-content:space-between;">
                <span class="t-caption">Pengeluaran Kas Laci</span>
                <strong class="tabular" style="color:var(--danger)">- {{ rp(summary.cash_expenses) }}</strong>
              </div>
              <div style="display:flex;justify-content:space-between;padding-top:8px;border-top:1px solid var(--border);">
                <span class="fw-800">Ekspektasi Tunai di Laci</span>
                <strong class="tabular" style="color:var(--primary-text);">{{ rp(summary.expected_cash) }}</strong>
              </div>
            </div>
          </div>

          <div class="form-field">
            <label class="form-label" for="closingCashInput">Hitung Uang Tunai di Laci (Rp)</label>
            <input id="closingCashInput" v-model.number="closingCash" type="number" min="0" step="500" class="form-input form-input-lg tabular" />
            <div class="t-caption fw-800" :style="{ color: cashDiff === 0 ? 'var(--primary-text)' : 'var(--danger)' }">
              Selisih: {{ cashDiff === 0 ? 'Rp 0 (Cocok)' : (cashDiff > 0 ? `+ ${rp(cashDiff)}` : rp(cashDiff)) }}
            </div>
          </div>

          <div class="form-field">
            <label class="form-label">Catatan (opsional)</label>
            <input v-model="note" type="text" class="form-input" placeholder="Mis. serah terima shift sore" />
          </div>
        </template>

        <!-- OPEN SHIFT FORM -->
        <template v-else>
          <div class="t-caption">
            Masukkan modal awal kas tunai di laci
            <strong v-if="terminal.currentTerminal">({{ terminal.currentTerminal.code }} · {{ terminal.currentTerminal.name }})</strong>
            sebelum mulai transaksi.
          </div>
          <div class="form-field">
            <label class="form-label" for="openingCashInput">Modal Awal Laci (Rp)</label>
            <input id="openingCashInput" v-model.number="openingCash" type="number" min="0" step="10000" class="form-input form-input-lg tabular" />
          </div>
          <div class="form-field">
            <label class="form-label">Catatan (opsional)</label>
            <input v-model="note" type="text" class="form-input" placeholder="Shift pagi" />
          </div>
        </template>
      </div>

      <div class="modal-footer">
        <template v-if="zReport">
          <button type="button" class="btn-pill btn-outline" @click="handleClose">Tutup</button>
          <button type="button" class="btn-pill btn-pink" :disabled="printing" @click="printZReport">
            {{ printing ? 'Mencetak...' : 'Cetak Z-Report' }}
          </button>
        </template>
        <template v-else>
          <button type="button" class="btn-pill btn-outline" @click="handleClose">Batal</button>
          <button v-if="shift" type="button" class="btn-pill btn-danger" :disabled="saving" @click="submitClose">
            {{ saving ? 'Menyimpan...' : 'Tutup Shift' }}
          </button>
          <button v-else type="button" class="btn-pill btn-primary" :disabled="saving" @click="submitOpen">
            {{ saving ? 'Membuka...' : 'Buka Shift' }}
          </button>
        </template>
      </div>
    </div>
  </div>
</template>

<script setup>
import { computed, ref, watch } from 'vue';
import { api } from '../lib/api';
import { rp } from '../lib/format';
import { printRawViaAgent } from '../lib/printAgent';
import { useTerminalStore } from '../stores/terminal';
import { useToastStore } from '../stores/toast';

const props = defineProps({
  open: Boolean,
  shift: Object,
  summary: Object,
});

const emit = defineEmits(['close', 'updated']);
const terminal = useTerminalStore();
const toast = useToastStore();

const openingCash = ref(500000);
const closingCash = ref(0);
const note = ref('');
const saving = ref(false);
const printing = ref(false);
const printError = ref('');
const zReport = ref(null);
const closedShiftId = ref(null);
const autoBackup = ref(null);

watch(
  () => [props.open, props.summary],
  () => {
    if (props.open) {
      if (props.summary && !zReport.value) {
        closingCash.value = props.summary.expected_cash || 0;
      }
      printError.value = '';
    } else {
      zReport.value = null;
      closedShiftId.value = null;
      autoBackup.value = null;
      note.value = '';
    }
  },
);

const cashDiff = computed(() => (Number(closingCash.value) || 0) - (props.summary?.expected_cash || 0));

function handleClose() {
  zReport.value = null;
  autoBackup.value = null;
  emit('close');
}

async function submitOpen() {
  saving.value = true;
  try {
    await api.post('/shifts/open', {
      opening_cash: Math.max(0, Number(openingCash.value) || 0),
      terminal_id: terminal.currentTerminal?.id || null,
      note: note.value || null,
    });
    toast.success('Shift berhasil dibuka.');
    emit('updated');
    emit('close');
  } catch (e) {
    toast.error(e.message);
  } finally {
    saving.value = false;
  }
}

async function submitClose() {
  saving.value = true;
  try {
    const res = await api.post('/shifts/close', {
      closing_cash: Math.max(0, Number(closingCash.value) || 0),
      note: note.value || null,
    });
    toast.success('Shift berhasil ditutup.');
    zReport.value = res.z_report || null;
    closedShiftId.value = res.shift?.id || null;
    autoBackup.value = res.auto_backup || null;
    emit('updated');
    if (!zReport.value) {
      emit('close');
    }
  } catch (e) {
    toast.error(e.message);
  } finally {
    saving.value = false;
  }
}

async function printZReport() {
  if (!closedShiftId.value) return;
  printing.value = true;
  printError.value = '';
  try {
    if (terminal.printMode === 'local_agent' && zReport.value?.escpos_base64) {
      await printRawViaAgent(zReport.value.escpos_base64, terminal.localPrinterName);
      toast.success('Laporan tutup shift dikirim ke printer USB lokal PC ini.');
      return;
    }

    await api.post(`/shifts/${closedShiftId.value}/print`, {
      printer_name: terminal.localPrinterName || null,
    });
    toast.success('Laporan tutup shift dikirim ke printer.');
  } catch (e) {
    printError.value = e.message;
    toast.error(e.message);
  } finally {
    printing.value = false;
  }
}
</script>
