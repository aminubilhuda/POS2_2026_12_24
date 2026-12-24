import { defineStore } from 'pinia';

let seq = 1;

export const useToastStore = defineStore('toast', {
  state: () => ({
    items: [],
  }),

  actions: {
    show(message, type = 'info', duration = 3000) {
      const id = seq++;
      this.items.push({ id, message, type });
      setTimeout(() => {
        this.items = this.items.filter((t) => t.id !== id);
      }, duration);
    },
    success(msg) {
      this.show(msg, 'success');
    },
    error(msg) {
      this.show(msg, 'error', 4200);
    },
    info(msg) {
      this.show(msg, 'info');
    },
  },
});
