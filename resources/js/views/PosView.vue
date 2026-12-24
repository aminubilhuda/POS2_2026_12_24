<template>
  <AppLayout :with-order-panel="true">
    <!-- NAVBAR LEFT SLOT: Search / Barcode Scanner -->
    <template #navbar-left>
      <div class="search-wrap" style="max-width:520px;">
        <svg class="search-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
          <circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/>
        </svg>
        <input
          ref="searchRef"
          v-model="searchQuery"
          type="text"
          class="search-input"
          style="height:44px;padding-right:48px;"
          placeholder="Scan barcode / cari produk..."
          autocomplete="off"
          aria-label="Scan barcode atau cari produk"
          @input="onSearchInput"
          @keydown.enter.prevent="onScanEnter"
        />
        <span class="kbd-badge">F2</span>
      </div>
    </template>

    <!-- NAVBAR ACTIONS SLOT: Held Transactions -->
    <template #navbar-actions>
      <button type="button" class="nav-status-pill" @click="heldModalOpen = true">
        <span>Ditahan</span>
        <span
          style="min-width:22px;height:22px;padding:0 6px;border-radius:999px;background:var(--accent);color:var(--accent-ink);font-size:12px;display:inline-grid;place-items:center;"
        >
          {{ pos.heldOrders.length }}
        </span>
      </button>
    </template>

    <!-- PRINTER ERROR ALERT -->
    <div
      v-if="pos.printerError"
      role="alert"
      style="display:flex;align-items:center;justify-content:space-between;gap:12px;padding:10px 18px;background:var(--danger-soft);border-bottom:1px solid #FCA5A5;color:var(--danger);font-weight:600;"
    >
      <span><strong>Printer bermasalah:</strong> {{ pos.printerError }}</span>
      <button type="button" class="btn-pill btn-sm btn-danger" @click="pos.printerError = ''">Tutup</button>
    </div>

    <!-- CATEGORIES STRIP (84px, radius 14px, alternating green / pink / orange) -->
    <section class="categories-section" aria-label="Kategori produk">
      <div class="categories-row">
        <button
          type="button"
          class="cat-card cat-all"
          :class="{ active: activeCategoryId === null }"
          @click="selectCategory(null)"
        >
          <span class="fw-800">Semua</span>
          <span class="t-caption">{{ totalProductsCount }} produk</span>
        </button>

        <button
          v-for="(cat, idx) in categories"
          :key="cat.id"
          type="button"
          class="cat-card"
          :class="[catColorClass(idx), { active: activeCategoryId === cat.id }]"
          @click="selectCategory(cat.id)"
        >
          <span class="fw-800">{{ cat.name }}</span>
          <span style="font-size:12px;font-weight:600;opacity:0.85;">{{ cat.products_count }} item</span>
        </button>
      </div>
    </section>

    <!-- TOOLBAR + SHORTCUTS -->
    <div style="display:flex;align-items:center;justify-content:space-between;padding:4px 18px 10px;flex-shrink:0;">
      <span class="t-caption fw-800">
        Menampilkan {{ products.length }} produk (maks. 50/halaman)
      </span>
      <div class="t-caption fw-600 pos-shortcut-hint" style="display:flex;gap:10px;">
        <span><strong>F2</strong> Cari</span>
        <span><strong>F4</strong> Tahan</span>
        <span><strong>F9</strong> Bayar</span>
        <span><strong>Esc</strong> Tutup</span>
      </div>
    </div>

    <!-- PRODUCT GRID -->
    <section class="products-scroll" aria-label="Daftar produk">
      <div v-if="loadingProducts" class="products-grid">
        <div v-for="i in 8" :key="i" class="product-card">
          <div class="skeleton" style="height:88px;"></div>
          <div class="skeleton" style="height:18px;width:85%;"></div>
          <div class="skeleton" style="height:18px;width:55%;"></div>
          <div class="skeleton" style="height:44px;border-radius:999px;"></div>
        </div>
      </div>

      <div v-else-if="!products.length" class="card" style="text-align:center;padding:36px 20px;">
        <div class="t-title" style="font-size:18px;margin-bottom:6px;">Produk tidak ditemukan</div>
        <div class="t-caption" style="margin-bottom:14px;">Coba kata kunci lain atau scan ulang barcode.</div>
        <button type="button" class="btn-pill btn-soft" @click="resetFilter">Tampilkan Semua</button>
      </div>

      <div v-else class="products-grid">
        <article
          v-for="(p, idx) in products"
          :key="p.id"
          class="product-card"
          :class="{ 'out-of-stock': p.stock <= 0 }"
        >
          <div class="product-tile" :class="`tile-${idx % 3}`">
            <span v-if="p.units?.length > 1" class="tile-tag tl">{{ p.units.length }} satuan</span>
            <span>{{ initials(p.name) }}</span>
            <span class="tile-tag br tabular">{{ p.barcode.slice(-6) }}</span>
          </div>

          <div style="display:flex;flex-direction:column;gap:4px;flex:1;">
            <div class="fw-800" style="line-height:1.3;min-height:36px;">{{ p.name }}</div>
            <div class="fw-800 tabular" style="font-size:16px;color:var(--primary-text);">
              {{ rp(defaultUnit(p)?.sell_price || 0) }}
              <span class="t-caption">/{{ defaultUnit(p)?.name || 'pcs' }}</span>
            </div>
            <div
              class="t-caption"
              :style="{ color: p.stock <= p.min_stock ? 'var(--danger)' : 'var(--muted)', fontWeight: p.stock <= p.min_stock ? 800 : 600 }"
            >
              <template v-if="p.stock <= 0">Stok habis (0)</template>
              <template v-else-if="p.stock <= p.min_stock">Stok menipis ({{ p.stock }})</template>
              <template v-else>Stok: {{ p.stock }}</template>
            </div>
          </div>

          <button
            type="button"
            class="btn-pill"
            :class="p.stock <= 0 ? 'btn-outline' : 'btn-soft'"
            :disabled="p.stock <= 0"
            @click="onAddProduct(p)"
          >
            {{ p.stock <= 0 ? 'Habis' : '+ Tambah' }}
          </button>
        </article>
      </div>
    </section>

    <!-- MOBILE / TABLET STICKY BOTTOM CART BAR (<= 900px) -->
    <div class="mobile-cart-bar">
      <div style="min-width:0;">
        <div class="t-caption fw-800">{{ pos.totals.totalQty }} item di keranjang</div>
        <div class="t-title tabular" style="font-size:18px;color:var(--primary-text);">{{ rp(pos.totals.total) }}</div>
      </div>
      <div style="display:flex;gap:8px;flex-shrink:0;">
        <button type="button" class="btn-pill btn-soft btn-sm" style="height:42px;padding:0 14px;" @click="cartDrawerOpen = true">
          Pesanan
        </button>
        <button type="button" class="btn-pill btn-primary btn-sm" style="height:42px;padding:0 16px;" :disabled="!pos.cart.length" @click="openPayModal">
          Bayar
        </button>
      </div>
    </div>

    <!-- RIGHT ORDER PANEL (340px desktop / slide-over drawer <= 900px) -->
    <template #order-panel>
      <div v-if="cartDrawerOpen" class="drawer-backdrop" style="z-index:1340;" @click="cartDrawerOpen = false"></div>
      <aside class="order-panel" :class="{ 'cart-open': cartDrawerOpen }" aria-label="Panel pesanan">
        <div class="order-header">
          <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;">
            <div>
              <div class="t-title" style="font-size:18px;">Pesanan Aktif</div>
              <div class="t-caption">{{ pos.heldSaleId ? 'Melanjutkan transaksi ditahan' : 'Transaksi baru' }}</div>
            </div>
            <div style="display:flex;align-items:center;gap:6px;">
              <button
                type="button"
                class="btn-pill btn-sm btn-danger-soft"
                :disabled="!pos.cart.length"
                @click="pos.clearCart()"
              >
                Kosongkan
              </button>
              <button
                type="button"
                class="modal-close mobile-only"
                style="width:34px;height:34px;"
                aria-label="Tutup panel pesanan"
                @click="cartDrawerOpen = false"
              >
                &times;
              </button>
            </div>
          </div>

          <select v-model="pos.customerId" class="form-select select-sm" aria-label="Pilih pelanggan">
            <option :value="null">Pelanggan Umum</option>
            <option v-for="c in customers" :key="c.id" :value="c.id">
              {{ c.name }} {{ c.credit_limit > 0 ? `(Batas: ${rp(c.credit_limit)})` : '' }}
            </option>
          </select>
        </div>

        <div class="order-items-scroll">
          <div v-if="!pos.cart.length" style="margin:auto;text-align:center;padding:24px 12px;color:var(--muted);">
            <div class="fw-800" style="color:var(--text);margin-bottom:4px;">Keranjang masih kosong</div>
            <div class="t-caption">Scan barcode atau pilih produk untuk mulai transaksi.</div>
          </div>

          <div v-for="(line, idx) in pos.cart" :key="`${line.product.id}-${line.unitId}-${idx}`" class="order-item">
            <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:8px;">
              <div class="fw-800" style="line-height:1.25;">{{ line.product.name }}</div>
              <button type="button" class="t-caption fw-800" style="color:var(--danger);" @click="pos.removeLine(idx)">
                Hapus
              </button>
            </div>

            <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;">
              <div class="qty-control">
                <button type="button" class="qty-btn" aria-label="Kurangi" @click="pos.updateQty(idx, -1)">−</button>
                <span class="qty-val tabular">{{ line.qty }}</span>
                <button type="button" class="qty-btn" aria-label="Tambah" @click="pos.updateQty(idx, 1)">+</button>
              </div>

              <select
                v-if="line.product.units?.length > 1"
                v-model="line.unitId"
                class="form-select select-pill"
                style="width:auto;"
                aria-label="Pilih satuan"
              >
                <option v-for="u in line.product.units" :key="u.id" :value="u.id">
                  {{ u.name }} ({{ rp(u.sell_price) }})
                </option>
              </select>
              <span v-else class="t-caption fw-600">{{ lineUnit(line)?.name || 'pcs' }}</span>
            </div>

            <div style="display:flex;justify-content:space-between;align-items:center;font-size:12px;color:var(--muted);gap:6px;">
              <span class="tabular">{{ line.qty }} × {{ rp(lineUnit(line)?.sell_price || 0) }}</span>
              <span class="fw-800 tabular" style="font-size:14px;color:var(--text);">
                {{ rp(Math.max(0, (lineUnit(line)?.sell_price || 0) * line.qty - (line.discount || 0))) }}
              </span>
            </div>

            <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;padding-top:4px;border-top:1px dashed var(--border);">
              <span class="t-caption" style="font-size:11px;">Diskon item (Rp)</span>
              <input
                v-model.number="line.discount"
                type="number"
                min="0"
                step="500"
                class="form-input tabular"
                style="width:104px;height:28px;font-size:12px;padding:0 8px;text-align:right;"
                aria-label="Diskon item"
              />
            </div>
          </div>
        </div>

        <div class="order-footer">
          <div style="display:flex;flex-direction:column;gap:6px;font-size:13px;color:var(--muted);">
            <div style="display:flex;justify-content:space-between;">
              <span>Subtotal ({{ pos.totals.totalQty }} item)</span>
              <strong class="tabular" style="color:var(--text);">{{ rp(pos.totals.subtotal) }}</strong>
            </div>

            <div style="display:flex;justify-content:space-between;align-items:center;">
              <span>
                Diskon Nota
                <button
                  type="button"
                  style="color:var(--primary-text);font-weight:800;font-size:12px;text-decoration:underline;margin-left:4px;"
                  @click="openDiscountModal"
                >
                  Ubah
                </button>
              </span>
              <strong class="tabular" style="color:var(--text);">- {{ rp(pos.totals.discount) }}</strong>
            </div>

            <div style="display:flex;justify-content:space-between;align-items:center;">
              <label style="display:inline-flex;align-items:center;gap:6px;cursor:pointer;">
                <input v-model="pos.taxEnabled" type="checkbox" style="accent-color:var(--primary);width:15px;height:15px;" />
                <span>PPN {{ pos.taxRate }}%</span>
              </label>
              <strong class="tabular" style="color:var(--text);">{{ rp(pos.totals.tax) }}</strong>
            </div>

            <div v-if="pos.totals.rounding !== 0" style="display:flex;justify-content:space-between;">
              <span>Pembulatan</span>
              <strong class="tabular" style="color:var(--text);">{{ rp(pos.totals.rounding) }}</strong>
            </div>
          </div>

          <div class="total-box">
            <span class="fw-800">TOTAL</span>
            <span class="t-title tabular">{{ rp(pos.totals.total) }}</span>
          </div>

          <div style="display:grid;grid-template-columns:1fr 1fr;gap:8px;">
            <button type="button" class="btn-pill btn-accent" :disabled="!pos.cart.length || holding" @click="doHold">
              Tahan (F4)
            </button>
            <button type="button" class="btn-pill btn-pink" :disabled="!pos.lastReceipt" @click="receiptModalOpen = true">
              Cetak
            </button>
          </div>
          <button type="button" class="btn-pill btn-primary btn-lg" :disabled="!pos.cart.length" @click="openPayModal">
            Bayar (F9)
          </button>
        </div>
      </aside>
    </template>

    <!-- PAYMENT MODAL (F9) -->
    <div v-if="payModalOpen" class="modal-backdrop" role="dialog" aria-modal="true" @click.self="payModalOpen = false">
      <div class="modal">
        <div class="modal-header">
          <div>
            <div class="t-title">Pembayaran</div>
            <div class="t-caption">Pilih metode tunggal atau tambahkan split payment</div>
          </div>
          <button type="button" class="modal-close" aria-label="Tutup" @click="payModalOpen = false">&times;</button>
        </div>

        <div class="modal-body">
          <div class="grid-3">
            <div class="card" style="margin:0;padding:12px;background:var(--surface);">
              <div class="t-caption fw-600">Total Tagihan</div>
              <div class="t-title tabular">{{ rp(pos.totals.total) }}</div>
            </div>
            <div class="card" style="margin:0;padding:12px;background:var(--surface);">
              <div class="t-caption fw-600">Sisa Tagihan</div>
              <div class="t-title tabular" style="color:var(--danger);">{{ rp(payRemaining) }}</div>
            </div>
            <div class="card" style="margin:0;padding:12px;background:var(--primary-soft);border-color:var(--primary);">
              <div class="t-caption fw-800" style="color:var(--primary-active-text);">Kembalian</div>
              <div class="t-title tabular" style="font-size:24px;color:var(--primary-ink);">{{ rp(payChange) }}</div>
            </div>
          </div>

          <div>
            <div class="form-label" style="margin-bottom:6px;">Metode Pembayaran</div>
            <div style="display:flex;flex-wrap:wrap;gap:8px;">
              <button
                v-for="m in pos.paymentMethods"
                :key="m.id"
                type="button"
                class="btn-pill btn-sm"
                :class="selectedMethodId === m.id ? 'btn-primary' : 'btn-outline'"
                @click="selectedMethodId = m.id"
              >
                {{ m.name }}
              </button>
            </div>
          </div>

          <div v-if="selectedMethod?.type === 'qris' || selectedMethod?.type === 'transfer'" class="card" style="margin:0;padding:10px 12px;background:var(--surface);">
            <div class="t-caption fw-600">Konfirmasi manual oleh kasir setelah dana {{ selectedMethod.name }} diterima.</div>
            <input v-model="payReference" class="form-input" style="margin-top:8px;height:38px;" placeholder="Nomor referensi / catatan (opsional)" />
          </div>

          <div v-if="selectedMethod?.type === 'credit'" class="card" style="margin:0;padding:10px 12px;background:#FFF7ED;border-color:#FDBA74;">
            <div v-if="!pos.customerId" class="fw-800" style="color:var(--danger);">
              Piutang wajib memilih pelanggan terlebih dahulu di panel pesanan!
            </div>
            <div v-else style="display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap;">
              <span class="t-caption fw-800" style="color:var(--accent-ink);">Jatuh tempo piutang:</span>
              <input v-model="payDueDate" type="date" class="form-input" style="width:auto;height:36px;" />
            </div>
          </div>

          <div style="display:grid;grid-template-columns:1fr auto;gap:10px;align-items:end;">
            <div class="form-field">
              <label class="form-label" for="payAmountField">Nominal Dibayar (Rp)</label>
              <input
                id="payAmountField"
                ref="payAmountRef"
                v-model.number="payAmount"
                type="number"
                min="0"
                step="500"
                class="form-input form-input-lg tabular"
              />
            </div>
            <button type="button" class="btn-pill btn-outline" style="height:48px;" @click="addSplitPayment">
              + Tambah Split
            </button>
          </div>

          <div style="display:flex;flex-wrap:wrap;gap:8px;">
            <button type="button" class="btn-pill btn-sm btn-soft" @click="payAmount = remainBeforeCurrent">
              Uang Pas ({{ rp(remainBeforeCurrent) }})
            </button>
            <button v-for="nom in [20000, 50000, 100000, 200000]" :key="nom" type="button" class="btn-pill btn-sm btn-outline" @click="payAmount = nom">
              {{ rp(nom) }}
            </button>
          </div>

          <div v-if="splitPayments.length">
            <div class="form-label" style="margin-bottom:6px;">Pembayaran Ditambahkan (Split)</div>
            <div style="display:flex;flex-direction:column;gap:6px;">
              <div
                v-for="(sp, i) in splitPayments"
                :key="i"
                style="display:flex;justify-content:space-between;align-items:center;padding:8px 12px;border-radius:10px;background:var(--surface);border:1px solid var(--border);"
              >
                <span class="fw-600">{{ sp.methodName }}</span>
                <div style="display:flex;align-items:center;gap:12px;">
                  <strong class="tabular">{{ rp(sp.amount) }}</strong>
                  <button type="button" class="t-caption fw-800" style="color:var(--danger);" @click="splitPayments.splice(i, 1)">Hapus</button>
                </div>
              </div>
            </div>
          </div>
        </div>

        <div class="modal-footer">
          <button type="button" class="btn-pill btn-outline" @click="payModalOpen = false">Batal (Esc)</button>
          <button type="button" class="btn-pill btn-primary" :disabled="submittingPay" @click="confirmPayment">
            {{ submittingPay ? 'Menyimpan...' : 'Selesai & Struk' }}
          </button>
        </div>
      </div>
    </div>

    <!-- HELD ORDERS MODAL -->
    <div v-if="heldModalOpen" class="modal-backdrop" role="dialog" aria-modal="true" @click.self="heldModalOpen = false">
      <div class="modal modal-sm">
        <div class="modal-header">
          <div class="t-title">Transaksi Ditahan</div>
          <button type="button" class="modal-close" aria-label="Tutup" @click="heldModalOpen = false">&times;</button>
        </div>
        <div class="modal-body">
          <div v-if="!pos.heldOrders.length" class="t-caption" style="text-align:center;padding:20px 0;">
            Tidak ada transaksi ditahan.
          </div>
          <div v-for="h in pos.heldOrders" :key="h.id" class="order-item">
            <div style="display:flex;justify-content:space-between;">
              <div>
                <div class="fw-800">
                  {{ h.number }}
                  <span v-if="h.terminal" class="status-pill status-ok" style="margin-left:4px;">{{ h.terminal.code }}</span>
                  · {{ h.customer?.name || 'Pelanggan Umum' }}
                </div>
                <div class="t-caption">{{ h.items?.length || 0 }} item · {{ rp(h.total) }}</div>
              </div>
              <button type="button" class="t-caption fw-800" style="color:var(--danger);" @click="deleteHeld(h.id)">Hapus</button>
            </div>
            <button type="button" class="btn-pill btn-soft btn-sm" @click="resumeHeld(h)">Lanjutkan</button>
          </div>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn-pill btn-outline" @click="heldModalOpen = false">Tutup</button>
        </div>
      </div>
    </div>

    <!-- DISCOUNT MODAL -->
    <div v-if="discountModalOpen" class="modal-backdrop" role="dialog" aria-modal="true" @click.self="discountModalOpen = false">
      <div class="modal modal-sm">
        <div class="modal-header">
          <div class="t-title">Diskon Nota</div>
          <button type="button" class="modal-close" aria-label="Tutup" @click="discountModalOpen = false">&times;</button>
        </div>
        <div class="modal-body">
          <div class="form-field">
            <label class="form-label">Nominal Diskon (Rp)</label>
            <input v-model.number="discountDraft" type="number" min="0" step="500" class="form-input form-input-lg tabular" />
          </div>
          <div style="display:flex;gap:8px;flex-wrap:wrap;">
            <button v-for="d in [0, 2000, 5000, 10000]" :key="d" type="button" class="btn-pill btn-sm btn-outline" @click="discountDraft = d">
              {{ rp(d) }}
            </button>
          </div>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn-pill btn-outline" @click="discountModalOpen = false">Batal</button>
          <button type="button" class="btn-pill btn-primary" @click="applyDiscount">Terapkan</button>
        </div>
      </div>
    </div>

    <!-- SHIFT MODAL -->
    <ShiftModal
      :open="shiftModalOpen"
      :shift="pos.shift"
      :summary="pos.shiftSummary"
      @close="shiftModalOpen = false"
      @updated="pos.loadPosContext()"
    />

    <!-- RECEIPT MODAL -->
    <ReceiptModal
      :open="receiptModalOpen"
      :receipt="pos.lastReceipt?.receipt"
      :sale-id="pos.lastReceipt?.saleId"
      @close="receiptModalOpen = false"
      @printer-error="(msg) => (pos.printerError = msg)"
    />
  </AppLayout>
</template>

<script setup>
import { computed, nextTick, onMounted, onUnmounted, ref } from 'vue';
import AppLayout from '../components/AppLayout.vue';
import ReceiptModal from '../components/ReceiptModal.vue';
import ShiftModal from '../components/ShiftModal.vue';
import { api } from '../lib/api';
import { initials, rp } from '../lib/format';
import { useAuthStore } from '../stores/auth';
import { usePosStore } from '../stores/pos';
import { useTerminalStore } from '../stores/terminal';
import { useToastStore } from '../stores/toast';

const auth = useAuthStore();
const pos = usePosStore();
const terminal = useTerminalStore();
const toast = useToastStore();

const searchRef = ref(null);
const payAmountRef = ref(null);

const searchQuery = ref('');
const activeCategoryId = ref(null);
const categories = ref([]);
const products = ref([]);
const customers = ref([]);
const totalProductsCount = ref(0);
const loadingProducts = ref(true);

const payModalOpen = ref(false);
const heldModalOpen = ref(false);
const shiftModalOpen = ref(false);
const receiptModalOpen = ref(false);
const discountModalOpen = ref(false);
const cartDrawerOpen = ref(false);

const discountDraft = ref(0);
const holding = ref(false);

// Payment state
const selectedMethodId = ref(null);
const payAmount = ref(0);
const payReference = ref('');
const payDueDate = ref(new Date(Date.now() + 14 * 86400000).toISOString().slice(0, 10));
const splitPayments = ref([]);
const submittingPay = ref(false);

let searchTimer = null;
let syncInterval = null;

const selectedMethod = computed(() => pos.paymentMethods.find((m) => m.id === selectedMethodId.value));
const splitPaid = computed(() => splitPayments.value.reduce((a, b) => a + b.amount, 0));
const remainBeforeCurrent = computed(() => Math.max(0, pos.totals.total - splitPaid.value));
const effectivePaid = computed(() => splitPaid.value + Math.max(0, Number(payAmount.value) || 0));
const payRemaining = computed(() => Math.max(0, pos.totals.total - effectivePaid.value));
const payChange = computed(() => Math.max(0, effectivePaid.value - pos.totals.total));

function catColorClass(idx) {
  return ['cat-green', 'cat-pink', 'cat-orange'][idx % 3];
}

function defaultUnit(product) {
  return product.units?.find((u) => u.is_default) || product.units?.[0];
}

function lineUnit(line) {
  return line.product.units?.find((u) => u.id === line.unitId) || line.product.units?.[0];
}

async function fetchProducts() {
  loadingProducts.value = true;
  try {
    const params = new URLSearchParams({ only_active: '1', per_page: '50' });
    if (activeCategoryId.value) params.set('category_id', String(activeCategoryId.value));
    if (searchQuery.value.trim()) params.set('search', searchQuery.value.trim());
    const res = await api.get(`/products?${params.toString()}`);
    products.value = res.data || [];
    if (!activeCategoryId.value && !searchQuery.value.trim()) {
      totalProductsCount.value = res.total ?? products.value.length;
    }
  } catch (e) {
    toast.error(e.message);
  } finally {
    loadingProducts.value = false;
  }
}

function onSearchInput() {
  clearTimeout(searchTimer);
  searchTimer = setTimeout(fetchProducts, 160);
}

async function onScanEnter() {
  const code = searchQuery.value.trim();
  if (!code) return;
  try {
    const res = await api.get(`/products/scan/${encodeURIComponent(code)}`);
    const product = res.data;
    if (product.stock <= 0) {
      toast.error(`Stok "${product.name}" sedang habis.`);
    } else {
      onAddProduct(product, res.matched_unit_id);
      searchQuery.value = '';
      fetchProducts();
    }
  } catch {
    if (products.value.length === 1 && products.value[0].stock > 0) {
      onAddProduct(products.value[0]);
      searchQuery.value = '';
      fetchProducts();
    } else {
      toast.error(`Barcode "${code}" tidak ditemukan.`);
      nextTick(() => {
        searchRef.value?.focus();
        searchRef.value?.select();
      });
    }
  }
}

function selectCategory(catId) {
  activeCategoryId.value = catId;
  fetchProducts();
}

function resetFilter() {
  searchQuery.value = '';
  activeCategoryId.value = null;
  fetchProducts();
  nextTick(() => searchRef.value?.focus());
}

function onAddProduct(product, unitId = null) {
  if (!pos.shift) {
    toast.error('Buka shift terlebih dahulu sebelum transaksi.');
    openShiftModal();
    return;
  }
  pos.addProduct(product, unitId);
}

function openDiscountModal() {
  discountDraft.value = pos.orderDiscount;
  discountModalOpen.value = true;
}

function applyDiscount() {
  pos.orderDiscount = Math.max(0, Number(discountDraft.value) || 0);
  discountModalOpen.value = false;
}

async function openShiftModal() {
  try {
    await pos.loadPosContext();
    shiftModalOpen.value = true;
  } catch (e) {
    toast.error(e.message);
  }
}

async function doHold() {
  if (!pos.cart.length) return;
  holding.value = true;
  try {
    await api.post('/sales/hold', {
      customer_id: pos.customerId,
      discount: pos.orderDiscount,
      tax_enabled: pos.taxEnabled,
      tax_rate: pos.taxRate,
      items: pos.cart.map((l) => ({
        product_id: l.product.id,
        product_unit_id: l.unitId,
        qty: l.qty,
        discount: l.discount || 0,
      })),
    });
    pos.clearCart();
    await pos.loadPosContext();
    toast.success('Transaksi ditahan.');
  } catch (e) {
    toast.error(e.message);
  } finally {
    holding.value = false;
  }
}

function resumeHeld(h) {
  pos.loadHeldOrder(h);
  heldModalOpen.value = false;
  toast.success(`Transaksi ${h.number} dilanjutkan.`);
}

async function deleteHeld(id) {
  try {
    await api.del(`/sales/${id}/held`);
    await pos.loadPosContext();
    toast.info('Transaksi ditahan dihapus.');
  } catch (e) {
    toast.error(e.message);
  }
}

function openPayModal() {
  if (!pos.shift) {
    toast.error('Buka shift terlebih dahulu.');
    openShiftModal();
    return;
  }
  if (!pos.cart.length) return;
  splitPayments.value = [];
  payReference.value = '';
  const cashMethod = pos.paymentMethods.find((m) => m.type === 'cash') || pos.paymentMethods[0];
  selectedMethodId.value = cashMethod?.id || null;
  payAmount.value = pos.totals.total;
  payModalOpen.value = true;
  nextTick(() => {
    payAmountRef.value?.focus();
    payAmountRef.value?.select();
  });
}

function addSplitPayment() {
  const val = Math.max(0, Number(payAmount.value) || 0);
  if (!selectedMethod.value || val <= 0) {
    toast.error('Pilih metode dan masukkan nominal > 0.');
    return;
  }
  splitPayments.value.push({
    payment_method_id: selectedMethod.value.id,
    methodName: selectedMethod.value.name,
    amount: val,
    reference: payReference.value || null,
    due_date: selectedMethod.value.type === 'credit' ? payDueDate.value : null,
  });
  payReference.value = '';
  payAmount.value = Math.max(0, pos.totals.total - splitPaid.value);
}

async function confirmPayment() {
  const payments = splitPayments.value.map((sp) => ({
    payment_method_id: sp.payment_method_id,
    amount: sp.amount,
    reference: sp.reference,
    due_date: sp.due_date,
  }));

  const currentVal = Math.max(0, Number(payAmount.value) || 0);
  if (currentVal > 0 && selectedMethod.value) {
    payments.push({
      payment_method_id: selectedMethod.value.id,
      amount: currentVal,
      reference: payReference.value || null,
      due_date: selectedMethod.value.type === 'credit' ? payDueDate.value : null,
    });
  }

  submittingPay.value = true;
  try {
    const res = await api.post('/sales', {
      terminal_id: terminal.currentTerminal?.id || null,
      paper_width: terminal.localPaperWidth ? Number(terminal.localPaperWidth) : null,
      customer_id: pos.customerId,
      held_sale_id: pos.heldSaleId,
      discount: pos.orderDiscount,
      tax_enabled: pos.taxEnabled,
      tax_rate: pos.taxRate,
      rounding_mode: pos.roundingMode,
      items: pos.cart.map((l) => ({
        product_id: l.product.id,
        product_unit_id: l.unitId,
        qty: l.qty,
        discount: l.discount || 0,
      })),
      payments,
    });

    pos.lastReceipt = { saleId: res.data.id, receipt: res.receipt };
    pos.clearCart();
    payModalOpen.value = false;
    cartDrawerOpen.value = false;
    receiptModalOpen.value = true;
    toast.success(`Transaksi ${res.data.number} tersimpan. Kembalian ${rp(res.data.change_amount)}.`);

    await Promise.all([fetchProducts(), pos.loadPosContext()]);
  } catch (e) {
    toast.error(e.message);
  } finally {
    submittingPay.value = false;
  }
}

function onKeydown(e) {
  if (e.key === 'Escape') {
    payModalOpen.value = false;
    heldModalOpen.value = false;
    shiftModalOpen.value = false;
    receiptModalOpen.value = false;
    discountModalOpen.value = false;
    cartDrawerOpen.value = false;
    nextTick(() => searchRef.value?.focus());
  } else if (e.key === 'F2') {
    e.preventDefault();
    searchRef.value?.focus();
    searchRef.value?.select();
  } else if (e.key === 'F4') {
    e.preventDefault();
    if (pos.cart.length && !payModalOpen.value) doHold();
  } else if (e.key === 'F9') {
    e.preventDefault();
    if (pos.cart.length && !payModalOpen.value) openPayModal();
  }
}

async function syncLiveStock() {
  if (!products.value.length) return;
  try {
    const ids = products.value.map((p) => p.id).join(',');
    const res = await api.get(`/pos/sync?product_ids=${ids}&all_terminals=1`);
    if (res?.stocks) {
      for (const p of products.value) {
        if (Object.prototype.hasOwnProperty.call(res.stocks, p.id)) {
          p.stock = Number(res.stocks[p.id]);
        }
      }
    }
    if (typeof res?.online_terminals === 'number') {
      terminal.onlineTerminals = res.online_terminals;
    }
    if (typeof res?.held_count === 'number' && res.held_count !== pos.heldOrders.length) {
      const heldRes = await api.get('/sales/held');
      pos.heldOrders = heldRes.data || [];
    }
  } catch {
    // silent background poll
  }
}

onMounted(async () => {
  window.addEventListener('keydown', onKeydown);
  try {
    const [catRes, custRes] = await Promise.all([
      api.get('/categories'),
      auth.can('customer.manage') ? api.get('/customers?per_page=50') : Promise.resolve({ data: [] }),
      pos.loadPosContext(),
      fetchProducts(),
    ]);
    categories.value = catRes.data || [];
    customers.value = custRes.data || [];
  } catch (e) {
    toast.error(e.message);
  }
  syncInterval = setInterval(syncLiveStock, 8000);
  nextTick(() => searchRef.value?.focus());
});

onUnmounted(() => {
  window.removeEventListener('keydown', onKeydown);
  if (syncInterval) clearInterval(syncInterval);
});
</script>
