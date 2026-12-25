import { defineStore } from 'pinia';
import { api } from '../lib/api';

export const useTerminalStore = defineStore('terminal', {
  state: () => ({
    terminals: [],
    terminalId: Number(localStorage.getItem('pos_terminal_id')) || null,
    serverUrl: localStorage.getItem('pos_server_url') || '',
    localPrinterName: localStorage.getItem('pos_local_printer_name') || '',
    localPaperWidth: localStorage.getItem('pos_local_paper_width') || '',
    printMode: localStorage.getItem('pos_print_mode') || 'server',
    printAgentUrl: localStorage.getItem('pos_print_agent_url') || 'http://127.0.0.1:18789',
    quota: { active_count: 1, max_terminals: 3, remaining: 2 },
    network: { allow_lan: false, db_driver: 'sqlite' },
    onlineTerminals: 1,
  }),

  getters: {
    activeTerminals: (state) => state.terminals.filter((t) => t.is_active),
    currentTerminal(state) {
      return (
        state.terminals.find((t) => t.id === state.terminalId) ||
        state.terminals.find((t) => t.is_active) ||
        state.terminals[0] ||
        null
      );
    },
  },

  actions: {
    async loadTerminals() {
      const res = await api.get('/terminals');
      this.terminals = res.data || [];
      if (res.quota) this.quota = res.quota;
      if (res.network) this.network = res.network;

      const validSelected = this.terminals.find((t) => t.id === this.terminalId && t.is_active);
      if (!validSelected) {
        const firstActive = this.terminals.find((t) => t.is_active) || this.terminals[0];
        if (firstActive) {
          this.selectTerminal(firstActive.id);
        }
      }
    },

    selectTerminal(id) {
      this.terminalId = Number(id) || null;
      if (this.terminalId) {
        localStorage.setItem('pos_terminal_id', String(this.terminalId));
      } else {
        localStorage.removeItem('pos_terminal_id');
      }
    },

    saveLocalMachineConfig({ serverUrl, localPrinterName, localPaperWidth, printMode, printAgentUrl }) {
      const cleanUrl = (serverUrl || '').trim().replace(/\/+$/, '');
      this.serverUrl = cleanUrl;
      this.localPrinterName = (localPrinterName || '').trim();
      this.localPaperWidth = localPaperWidth || '';
      this.printMode = printMode === 'local_agent' ? 'local_agent' : 'server';
      const cleanAgent = (printAgentUrl || 'http://127.0.0.1:18789').trim().replace(/\/+$/, '');
      this.printAgentUrl = cleanAgent || 'http://127.0.0.1:18789';

      if (cleanUrl) localStorage.setItem('pos_server_url', cleanUrl);
      else localStorage.removeItem('pos_server_url');

      if (this.localPrinterName) localStorage.setItem('pos_local_printer_name', this.localPrinterName);
      else localStorage.removeItem('pos_local_printer_name');

      if (this.localPaperWidth) localStorage.setItem('pos_local_paper_width', this.localPaperWidth);
      else localStorage.removeItem('pos_local_paper_width');

      localStorage.setItem('pos_print_mode', this.printMode);
      localStorage.setItem('pos_print_agent_url', this.printAgentUrl);
    },
  },
});
