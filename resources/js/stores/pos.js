import { defineStore } from 'pinia';
import { api } from '../lib/api';

export const usePosStore = defineStore('pos', {
  state: () => ({
    cart: [], // [{ product, unitId, qty, discount }]
    customerId: null,
    heldSaleId: null,
    orderDiscount: 0,
    taxEnabled: false,
    taxRate: 11,
    roundingMode: 'none',
    shift: null,
    shiftSummary: null,
    paymentMethods: [],
    heldOrders: [],
    lastReceipt: null,
    printerError: '',
  }),

  getters: {
    totals(state) {
      let subtotal = 0;
      let totalQty = 0;

      for (const line of state.cart) {
        const unit = line.product.units?.find((u) => u.id === line.unitId) || line.product.units?.[0];
        const price = unit ? unit.sell_price : 0;
        const gross = price * line.qty;
        const disc = Math.min(gross, Math.max(0, Number(line.discount) || 0));
        subtotal += gross - disc;
        totalQty += line.qty;
      }

      const discount = Math.min(subtotal, Math.max(0, Number(state.orderDiscount) || 0));
      const afterDiscount = Math.max(0, subtotal - discount);
      const tax = state.taxEnabled ? Math.round(afterDiscount * (state.taxRate / 100)) : 0;
      const preRound = afterDiscount + tax;

      const stepMap = { nearest_100: 100, nearest_500: 500, nearest_1000: 1000 };
      const step = stepMap[state.roundingMode] || 0;
      const total = step > 0 ? Math.round(preRound / step) * step : preRound;
      const rounding = total - preRound;

      return { subtotal, totalQty, discount, tax, rounding, total };
    },
  },

  actions: {
    async loadPosContext() {
      const [shiftRes, pmRes, heldRes, cfgRes] = await Promise.all([
        api.get('/shifts/current'),
        api.get('/payment-methods?only_active=1'),
        api.get('/sales/held'),
        api.get('/pos/config'),
      ]);
      this.shift = shiftRes.shift;
      this.shiftSummary = shiftRes.summary;
      this.paymentMethods = pmRes.data || [];
      this.heldOrders = heldRes.data || [];

      if (cfgRes?.data) {
        this.taxRate = Number(cfgRes.data.tax_rate ?? 11);
        this.roundingMode = cfgRes.data.rounding_mode || 'none';
        if (!this.heldSaleId && this.cart.length === 0) {
          this.taxEnabled = Boolean(cfgRes.data.tax_enabled);
        }
      }
    },

    addProduct(product, preferredUnitId = null) {
      const unit = preferredUnitId
        ? product.units?.find((u) => u.id === preferredUnitId)
        : (product.units?.find((u) => u.is_default) || product.units?.[0]);
      if (!unit) return;

      const existing = this.cart.find((c) => c.product.id === product.id && c.unitId === unit.id);
      if (existing) {
        existing.qty += 1;
      } else {
        this.cart.push({
          product,
          unitId: unit.id,
          qty: 1,
          discount: 0,
        });
      }
    },

    updateQty(index, delta) {
      const line = this.cart[index];
      if (!line) return;
      line.qty += delta;
      if (line.qty <= 0) {
        this.cart.splice(index, 1);
      }
    },

    removeLine(index) {
      this.cart.splice(index, 1);
    },

    clearCart() {
      this.cart = [];
      this.customerId = null;
      this.heldSaleId = null;
      this.orderDiscount = 0;
    },

    loadHeldOrder(held) {
      this.cart = (held.items || []).map((it) => {
        const units = it.product?.units || [];
        const unit = units.find((u) => u.name === it.unit_name) || units[0];
        return {
          product: it.product,
          unitId: unit?.id || null,
          qty: it.qty,
          discount: it.discount || 0,
        };
      });
      this.customerId = held.customer_id || null;
      this.orderDiscount = held.discount || 0;
      this.taxEnabled = Number(held.tax_rate || 0) > 0;
      if (this.taxEnabled) {
        this.taxRate = Number(held.tax_rate);
      }
      this.heldSaleId = held.id;
    },
  },
});
