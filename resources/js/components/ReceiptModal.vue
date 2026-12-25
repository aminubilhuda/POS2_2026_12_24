<template>
  <div v-if="open && receipt" class="modal-backdrop" role="dialog" aria-modal="true" @click.self="$emit('close')">
    <div class="modal" style="max-width:480px;">
      <div class="modal-header">
        <div>
          <div class="t-title">Struk ({{ receipt.paper_width_mm }} mm)</div>
          <div class="t-caption tabular">{{ receipt.sale_number }}</div>
        </div>
        <button type="button" class="modal-close" aria-label="Tutup" @click="$emit('close')">&times;</button>
      </div>
      <div class="modal-body">
        <div v-if="printError" class="card" style="margin:0;background:var(--danger-soft);border-color:#FCA5A5;color:var(--danger);padding:10px 12px;">
          <strong>Gagal cetak:</strong> {{ printError }}
        </div>
        <div class="receipt-paper">
          <div v-if="receipt.store?.logo" style="text-align:center;margin-bottom:8px;">
            <img :src="receipt.store.logo" alt="Logo toko" style="max-width:140px;max-height:64px;object-fit:contain;" />
          </div>
          <div>{{ receipt.text }}</div>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn-pill btn-outline" @click="$emit('close')">Tutup (Esc)</button>
        <button type="button" class="btn-pill btn-outline" @click="printBrowser">Cetak Browser</button>
        <button type="button" class="btn-pill btn-pink" :disabled="printing" @click="doPrint">
          {{ printing ? 'Mencetak...' : (terminal.printMode === 'local_agent' ? 'Cetak USB Lokal' : 'Cetak ESC/POS') }}
        </button>
      </div>
    </div>
  </div>
</template>

<script setup>
import { ref } from 'vue';
import { api } from '../lib/api';
import { printRawViaAgent } from '../lib/printAgent';
import { useTerminalStore } from '../stores/terminal';
import { useToastStore } from '../stores/toast';

const props = defineProps({
  open: Boolean,
  receipt: Object,
  saleId: Number,
});

const emit = defineEmits(['close', 'printer-error']);
const terminal = useTerminalStore();
const toast = useToastStore();
const printing = ref(false);
const printError = ref('');

function printBrowser() {
  window.print();
}

async function doPrint() {
  printError.value = '';
  if (!props.saleId && !props.receipt?.escpos_base64) {
    window.print();
    return;
  }
  printing.value = true;
  try {
    if (terminal.printMode === 'local_agent') {
      let escposBase64 = props.receipt?.escpos_base64 || '';
      const targetWidth = terminal.localPaperWidth ? Number(terminal.localPaperWidth) : null;
      if (props.saleId && (!escposBase64 || (targetWidth && props.receipt?.paper_width_mm !== targetWidth))) {
        const q = targetWidth ? `?paper_width=${targetWidth}` : '';
        const res = await api.get(`/sales/${props.saleId}/receipt${q}`);
        escposBase64 = res.data?.escpos_base64 || '';
      }
      await printRawViaAgent(escposBase64, terminal.localPrinterName);
      toast.success('Struk dikirim ke printer USB lokal PC ini.');
      emit('printer-error', '');
      emit('close');
      return;
    }

    await api.post(`/sales/${props.saleId}/print`, {
      printer_name: terminal.localPrinterName || null,
      paper_width: terminal.localPaperWidth ? Number(terminal.localPaperWidth) : null,
    });
    toast.success('Struk dikirim ke printer thermal.');
    emit('printer-error', '');
    emit('close');
  } catch (e) {
    printError.value = e.message;
    emit('printer-error', e.message);
    toast.error(e.message);
  } finally {
    printing.value = false;
  }
}
</script>
