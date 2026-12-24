<template>
  <AppLayout>
    <div class="page-scroll">
      <!-- Print-only header -->
      <div class="print-only-header" style="display:none;">
        <div class="t-title">{{ auth.storeName }} — Laporan {{ activeTabLabel }}</div>
        <div class="t-caption">Periode {{ fromDate }} s/d {{ toDate }} · {{ selectedTerminalLabel }}</div>
      </div>

      <!-- Header -->
      <div class="page-header no-print" style="margin-bottom:12px;">
        <div>
          <div class="t-title">Laporan Keuangan &amp; Analitik</div>
          <div class="t-caption">Pantau omzet, laba rugi, produk terlaris, stok, pengeluaran, piutang, dan rekonsiliasi shift lintas kasir.</div>
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap;">
          <button type="button" class="btn-pill btn-pink btn-sm" @click="printReport">
            Cetak / PDF
          </button>
          <button type="button" class="btn-pill btn-primary btn-sm" @click="exportExcel">
            Ekspor Excel (.xlsx)
          </button>
        </div>
      </div>

      <!-- Tabs -->
      <div class="tabs-bar no-print">
        <button
          v-for="t in TABS"
          :key="t.id"
          type="button"
          class="tab-btn"
          :class="{ active: tab === t.id }"
          @click="tab = t.id; loadCurrent()"
        >
          {{ t.label }}
        </button>
      </div>

      <!-- Unified Filter Bar with 1-Click Presets -->
      <div class="report-filter-bar no-print">
        <div class="preset-group">
          <button
            v-for="p in DATE_PRESETS"
            :key="p.id"
            type="button"
            class="preset-chip"
            :class="{ active: activePreset === p.id }"
            @click="applyPreset(p.id)"
          >
            {{ p.label }}
          </button>
        </div>

        <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
          <select
            v-if="supportsTerminalFilter"
            v-model="terminalId"
            class="form-select select-sm"
            style="width:auto;min-width:165px;"
            @change="loadCurrent"
          >
            <option value="">Semua Terminal</option>
            <option v-for="t in terminals" :key="t.id" :value="t.id">{{ t.code }} · {{ t.name }}</option>
          </select>
          <input v-model="fromDate" type="date" class="form-input" style="width:auto;height:36px;font-size:13px;" @change="onManualDate" />
          <span class="t-caption fw-800">s/d</span>
          <input v-model="toDate" type="date" class="form-input" style="width:auto;height:36px;font-size:13px;" @change="onManualDate" />
        </div>
      </div>

      <div v-if="loading" class="kpi-grid">
        <div v-for="i in 4" :key="i" class="skeleton" style="height:112px;"></div>
      </div>

      <!-- ===================== 1. PENJUALAN ===================== -->
      <template v-else-if="tab === 'sales' && report">
        <div class="kpi-grid">
          <div class="kpi-fancy kpi-green">
            <div class="kpi-head">
              <span class="t-caption fw-800">Penjualan Bersih</span>
              <span class="kpi-icon green">Rp</span>
            </div>
            <div class="t-title tabular" style="color:var(--primary-text);">{{ rp(report.summary.net_sales) }}</div>
            <div class="t-caption">Rata-rata <strong>{{ rp(report.summary.avg_transaction) }}</strong> / nota</div>
          </div>

          <div class="kpi-fancy kpi-pink">
            <div class="kpi-head">
              <span class="t-caption fw-800">Total Transaksi</span>
              <span class="kpi-icon pink">#</span>
            </div>
            <div class="t-title tabular">{{ report.summary.transactions_count }} nota</div>
            <div class="t-caption">{{ report.by_terminal?.length || 0 }} terminal aktif bertransaksi</div>
          </div>

          <div class="kpi-fancy kpi-orange">
            <div class="kpi-head">
              <span class="t-caption fw-800">Penjualan Kotor</span>
              <span class="kpi-icon orange">Σ</span>
            </div>
            <div class="t-title tabular">{{ rp(report.summary.gross_sales) }}</div>
            <div class="t-caption">Subtotal sebelum potongan</div>
          </div>

          <div class="kpi-fancy">
            <div class="kpi-head">
              <span class="t-caption fw-800">Diskon &amp; PPN</span>
              <span class="kpi-icon green">%</span>
            </div>
            <div class="t-title tabular" style="color:var(--danger);">- {{ rp(report.summary.total_discount) }}</div>
            <div class="t-caption">PPN terkumpul: <strong>{{ rp(report.summary.total_tax) }}</strong></div>
          </div>
        </div>

        <!-- Daily Bar Chart -->
        <div class="card">
          <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:6px;flex-wrap:wrap;gap:8px;">
            <div>
              <div class="fw-800">Grafik Tren Penjualan Harian</div>
              <div class="t-caption">Perbandingan omzet bersih per hari pada periode terpilih</div>
            </div>
            <span v-if="peakDay" class="status-pill status-ok">
              Puncak: {{ shortDate(peakDay.date) }} ({{ rp(peakDay.total) }})
            </span>
          </div>

          <div v-if="!report.daily?.length" class="t-caption" style="text-align:center;padding:34px 0;">
            Belum ada transaksi penjualan pada periode ini.
          </div>
          <div v-else class="bar-chart-wrap">
            <div
              v-for="d in report.daily"
              :key="d.date"
              class="bar-col"
              :title="`${d.date}: ${rp(d.total)} (${d.transactions} nota)`"
            >
              <span class="bar-val tabular">{{ shortRp(d.total) }}</span>
              <div class="bar-rect" :style="{ height: barHeightPct(d.total) + '%' }"></div>
              <span class="bar-lbl tabular">{{ shortDate(d.date) }}</span>
            </div>
          </div>
        </div>

        <!-- Proportion Breakdowns: Payment Method & Terminal -->
        <div class="grid-2" style="margin-bottom:16px;">
          <div class="card" style="margin:0;">
            <div class="fw-800" style="margin-bottom:12px;">Komposisi Metode Pembayaran</div>
            <div v-if="!report.by_payment_method?.length" class="t-caption" style="text-align:center;padding:18px 0;">Belum ada data.</div>
            <div v-else style="display:flex;flex-direction:column;gap:12px;">
              <div v-for="(m, idx) in report.by_payment_method" :key="m.name">
                <div style="display:flex;justify-content:space-between;align-items:baseline;margin-bottom:4px;">
                  <span class="fw-800">{{ m.name }} <span class="t-caption">({{ m.count }}x)</span></span>
                  <span class="tabular fw-800">
                    {{ rp(m.total) }}
                    <span class="t-caption">· {{ pct(m.total, totalMethodSum) }}%</span>
                  </span>
                </div>
                <div class="progress-track">
                  <div
                    class="progress-fill"
                    :style="{ width: pct(m.total, totalMethodSum) + '%', background: barColor(idx) }"
                  ></div>
                </div>
              </div>
            </div>
          </div>

          <div class="card" style="margin:0;">
            <div class="fw-800" style="margin-bottom:12px;">Kontribusi per Terminal / Kasir</div>
            <div v-if="!report.by_terminal?.length" class="t-caption" style="text-align:center;padding:18px 0;">Belum ada data.</div>
            <div v-else style="display:flex;flex-direction:column;gap:12px;">
              <div v-for="(t, idx) in report.by_terminal" :key="t.terminal">
                <div style="display:flex;justify-content:space-between;align-items:baseline;margin-bottom:4px;">
                  <span class="fw-800">{{ t.terminal }} <span class="t-caption">({{ t.transactions }} nota)</span></span>
                  <span class="tabular fw-800">
                    {{ rp(t.total) }}
                    <span class="t-caption">· {{ pct(t.total, report.summary.net_sales) }}%</span>
                  </span>
                </div>
                <div class="progress-track">
                  <div
                    class="progress-fill"
                    :style="{ width: pct(t.total, report.summary.net_sales) + '%', background: barColor(idx) }"
                  ></div>
                </div>
              </div>
            </div>
          </div>
        </div>

        <!-- Daily Detail Table -->
        <div class="card">
          <div class="fw-800" style="margin-bottom:10px;">Rincian Harian</div>
          <div class="table-wrap">
            <table>
              <thead>
                <tr><th>Tanggal</th><th>Transaksi</th><th>Subtotal</th><th>Diskon</th><th>PPN</th><th>Total Bersih</th></tr>
              </thead>
              <tbody>
                <tr v-for="d in report.daily || []" :key="d.date">
                  <td class="tabular fw-600">{{ d.date }}</td>
                  <td class="tabular">{{ d.transactions }} nota</td>
                  <td class="tabular">{{ rp(d.subtotal) }}</td>
                  <td class="tabular" style="color:var(--danger);">- {{ rp(d.discount) }}</td>
                  <td class="tabular">{{ rp(d.tax) }}</td>
                  <td class="tabular fw-800" style="color:var(--primary-text);">{{ rp(d.total) }}</td>
                </tr>
                <tr v-if="!report.daily?.length">
                  <td colspan="6" class="t-caption" style="text-align:center;">Belum ada data pada periode ini.</td>
                </tr>
              </tbody>
            </table>
          </div>
        </div>
      </template>

      <!-- ===================== 2. LABA RUGI ===================== -->
      <template v-else-if="tab === 'profit-loss' && report">
        <div class="kpi-grid">
          <div class="kpi-fancy kpi-green">
            <div class="t-caption fw-800">Pendapatan Bersih</div>
            <div class="t-title tabular">{{ rp(report.net_revenue) }}</div>
            <div class="t-caption">Setelah potongan retur {{ rp(report.returns_deduction) }}</div>
          </div>
          <div class="kpi-fancy kpi-orange">
            <div class="t-caption fw-800">HPP (Modal Barang)</div>
            <div class="t-title tabular">{{ rp(report.cogs) }}</div>
            <div class="t-caption">{{ pct(report.cogs, report.net_revenue) }}% dari pendapatan</div>
          </div>
          <div class="kpi-fancy kpi-pink">
            <div class="t-caption fw-800">Laba Kotor</div>
            <div class="t-title tabular">{{ rp(report.gross_profit) }}</div>
            <div class="t-caption">Margin kotor: <strong>{{ report.gross_margin_pct }}%</strong></div>
          </div>
          <div class="kpi-fancy" :class="report.net_profit >= 0 ? 'kpi-green' : 'kpi-danger'">
            <div class="t-caption fw-800">Laba Bersih</div>
            <div class="t-title tabular" :style="{ color: report.net_profit >= 0 ? 'var(--primary-text)' : 'var(--danger)' }">
              {{ rp(report.net_profit) }}
            </div>
            <div class="t-caption">Margin bersih: <strong>{{ report.net_margin_pct }}%</strong></div>
          </div>
        </div>

        <!-- Stacked Revenue Allocation Bar -->
        <div class="card">
          <div class="fw-800" style="margin-bottom:8px;">Alokasi Pendapatan Bersih</div>
          <div class="stacked-bar" style="margin-bottom:10px;">
            <div :style="{ width: plBar.cogs + '%', background: 'var(--accent)' }" title="HPP"></div>
            <div :style="{ width: plBar.expenses + '%', background: 'var(--pink)' }" title="Pengeluaran"></div>
            <div :style="{ width: plBar.profit + '%', background: 'var(--primary)' }" title="Laba Bersih"></div>
          </div>
          <div style="display:flex;gap:16px;flex-wrap:wrap;font-size:12px;font-weight:600;">
            <span><span class="nav-dot" style="display:inline-block;background:var(--accent);margin-right:6px;"></span>HPP {{ plBar.cogs }}% ({{ rp(report.cogs) }})</span>
            <span><span class="nav-dot" style="display:inline-block;background:var(--pink);margin-right:6px;"></span>Pengeluaran {{ plBar.expenses }}% ({{ rp(report.expenses) }})</span>
            <span><span class="nav-dot" style="display:inline-block;background:var(--primary);margin-right:6px;"></span>Laba Bersih {{ plBar.profit }}% ({{ rp(Math.max(0, report.net_profit)) }})</span>
          </div>
        </div>

        <!-- Accounting Statement -->
        <div class="card" style="max-width:720px;">
          <div class="fw-800" style="font-size:16px;margin-bottom:10px;">Laporan Laba Rugi Terstruktur</div>
          <div style="display:flex;flex-direction:column;gap:4px;">
            <div class="statement-section">Pendapatan</div>
            <div class="statement-row"><span>Omzet Penjualan Kotor</span><strong class="tabular">{{ rp(report.revenue) }}</strong></div>
            <div class="statement-row"><span>Potongan Retur Barang</span><strong class="tabular" style="color:var(--danger);">- {{ rp(report.returns_deduction) }}</strong></div>
            <div class="statement-row subtotal"><span>Pendapatan Bersih</span><span class="tabular">{{ rp(report.net_revenue) }}</span></div>

            <div class="statement-section">Harga Pokok Penjualan</div>
            <div class="statement-row"><span>HPP (berdasarkan snapshot harga beli saat transaksi)</span><strong class="tabular" style="color:var(--danger);">- {{ rp(report.cogs) }}</strong></div>
            <div class="statement-row subtotal">
              <span>Laba Kotor (Margin {{ report.gross_margin_pct }}%)</span>
              <span class="tabular">{{ rp(report.gross_profit) }}</span>
            </div>

            <div class="statement-section">Beban Operasional</div>
            <div class="statement-row"><span>Total Pengeluaran Operasional</span><strong class="tabular" style="color:var(--danger);">- {{ rp(report.expenses) }}</strong></div>

            <div class="total-box" style="margin-top:10px;">
              <div>
                <div class="fw-800">LABA BERSIH</div>
                <div class="t-caption" style="color:var(--primary-active-text);">Margin bersih {{ report.net_margin_pct }}%</div>
              </div>
              <span class="t-title tabular" :style="{ color: report.net_profit >= 0 ? 'var(--primary-ink)' : 'var(--danger)' }">
                {{ rp(report.net_profit) }}
              </span>
            </div>
          </div>
        </div>
      </template>

      <!-- ===================== 3. PRODUK TERLARIS ===================== -->
      <template v-else-if="tab === 'top-products' && report">
        <div v-if="report.data?.length" class="podium-grid">
          <div
            v-for="(p, idx) in report.data.slice(0, 3)"
            :key="p.product_id"
            class="podium-card"
            :style="{ borderColor: idx === 0 ? 'var(--primary)' : idx === 1 ? 'var(--pink)' : 'var(--accent)' }"
          >
            <div style="display:flex;justify-content:space-between;align-items:center;">
              <span
                class="rank-pill"
                :style="{
                  background: idx === 0 ? 'var(--primary)' : idx === 1 ? 'var(--pink)' : 'var(--accent)',
                  color: idx === 0 ? 'var(--primary-ink)' : idx === 1 ? 'var(--pink-ink)' : 'var(--accent-ink)',
                }"
              >
                #{{ idx + 1 }}
              </span>
              <span class="status-pill status-ok tabular">{{ p.base_qty_sold }} terjual</span>
            </div>
            <div class="fw-800" style="font-size:15px;">{{ p.name }}</div>
            <div class="t-caption tabular">{{ p.barcode }}</div>
            <div style="display:flex;justify-content:space-between;padding-top:8px;border-top:1px solid var(--border);margin-top:auto;">
              <div>
                <div class="t-caption">Omzet</div>
                <div class="fw-800 tabular">{{ rp(p.revenue) }}</div>
              </div>
              <div style="text-align:right;">
                <div class="t-caption">Laba Kotor</div>
                <div class="fw-800 tabular" style="color:var(--primary-text);">{{ rp(p.profit) }}</div>
              </div>
            </div>
          </div>
        </div>

        <div class="card">
          <div class="fw-800" style="margin-bottom:10px;">Peringkat Lengkap Produk Terlaris</div>
          <div class="table-wrap">
            <table>
              <thead>
                <tr><th>#</th><th>Nama Produk</th><th>Barcode</th><th>Terjual</th><th>Kontribusi Omzet</th><th>Omzet</th><th>Laba Kotor</th><th>Margin</th></tr>
              </thead>
              <tbody>
                <tr v-for="(p, idx) in report.data || []" :key="p.product_id">
                  <td class="fw-800 tabular">{{ idx + 1 }}</td>
                  <td class="fw-600">{{ p.name }}</td>
                  <td class="tabular">{{ p.barcode }}</td>
                  <td class="tabular fw-800">{{ p.base_qty_sold }}</td>
                  <td style="min-width:130px;">
                    <div class="progress-track">
                      <div class="progress-fill" :style="{ width: pct(p.revenue, topProductsRevenueSum) + '%', background: barColor(idx) }"></div>
                    </div>
                  </td>
                  <td class="tabular fw-600">{{ rp(p.revenue) }}</td>
                  <td class="tabular fw-800" style="color:var(--primary-text);">{{ rp(p.profit) }}</td>
                  <td class="tabular">{{ pct(p.profit, p.revenue) }}%</td>
                </tr>
                <tr v-if="!report.data?.length">
                  <td colspan="8" class="t-caption" style="text-align:center;padding:20px;">Belum ada penjualan pada periode ini.</td>
                </tr>
              </tbody>
            </table>
          </div>
        </div>
      </template>

      <!-- ===================== 4. STOK ===================== -->
      <template v-else-if="tab === 'stock' && report">
        <div class="kpi-grid">
          <div class="kpi-fancy kpi-green"><div class="t-caption fw-800">Total Produk Aktif</div><div class="t-title tabular">{{ report.summary.total_products }}</div></div>
          <div class="kpi-fancy kpi-danger"><div class="t-caption fw-800">Stok Menipis / Habis</div><div class="t-title tabular" style="color:var(--danger);">{{ report.summary.low_stock_count }}</div></div>
          <div class="kpi-fancy kpi-orange"><div class="t-caption fw-800">Total Unit Stok</div><div class="t-title tabular">{{ report.summary.total_stock_units }}</div></div>
          <div class="kpi-fancy kpi-pink"><div class="t-caption fw-800">Nilai Inventori (HPP)</div><div class="t-title tabular" style="color:var(--primary-text);">{{ rp(report.summary.inventory_valuation) }}</div></div>
        </div>

        <div class="card">
          <div class="no-print" style="display:flex;justify-content:space-between;align-items:center;gap:10px;margin-bottom:12px;flex-wrap:wrap;">
            <div class="preset-group">
              <button type="button" class="preset-chip" :class="{ active: stockFilter === 'all' }" @click="stockFilter = 'all'">Semua</button>
              <button type="button" class="preset-chip" :class="{ active: stockFilter === 'low' }" @click="stockFilter = 'low'">Stok Menipis</button>
              <button type="button" class="preset-chip" :class="{ active: stockFilter === 'out' }" @click="stockFilter = 'out'">Stok Habis</button>
            </div>
            <input v-model="stockSearch" class="form-input" style="max-width:260px;height:36px;" placeholder="Filter nama / barcode..." />
          </div>

          <div class="table-wrap">
            <table>
              <thead>
                <tr><th class="sticky-col">Nama Produk</th><th>Barcode</th><th>Kategori</th><th>HPP</th><th>Stok / Min</th><th>Level</th><th>Nilai Stok</th><th>Status</th></tr>
              </thead>
              <tbody>
                <tr v-for="p in filteredStockRows" :key="p.id">
                  <td class="sticky-col fw-600">{{ p.name }}</td>
                  <td class="tabular">{{ p.barcode }}</td>
                  <td>{{ p.category?.name || '-' }}</td>
                  <td class="tabular">{{ rp(p.cost_price) }}</td>
                  <td class="tabular fw-800">{{ p.stock }} <span class="t-caption">/ {{ p.min_stock }}</span></td>
                  <td style="min-width:95px;">
                    <div class="progress-track">
                      <div
                        class="progress-fill"
                        :style="{
                          width: Math.min(100, p.min_stock > 0 ? Math.round((p.stock / (p.min_stock * 2)) * 100) : (p.stock > 0 ? 100 : 0)) + '%',
                          background: p.stock <= 0 ? 'var(--danger)' : p.stock <= p.min_stock ? 'var(--accent)' : 'var(--primary)',
                        }"
                      ></div>
                    </div>
                  </td>
                  <td class="tabular fw-800">{{ rp(Math.max(0, p.stock) * p.cost_price) }}</td>
                  <td>
                    <span class="status-pill" :class="p.stock <= 0 ? 'status-danger' : p.stock <= p.min_stock ? 'status-warn' : 'status-ok'">
                      {{ p.stock <= 0 ? 'Stok Habis' : p.stock <= p.min_stock ? 'Stok Menipis' : 'Aman' }}
                    </span>
                  </td>
                </tr>
                <tr v-if="!filteredStockRows.length">
                  <td colspan="8" class="t-caption" style="text-align:center;padding:18px;">Tidak ada produk yang cocok.</td>
                </tr>
              </tbody>
            </table>
          </div>
        </div>
      </template>

      <!-- ===================== 5. PENGELUARAN ===================== -->
      <template v-else-if="tab === 'expenses' && report">
        <div class="kpi-grid" style="grid-template-columns:repeat(3,minmax(0,1fr));">
          <div class="kpi-fancy kpi-danger">
            <div class="t-caption fw-800">Total Pengeluaran</div>
            <div class="t-title tabular" style="color:var(--danger);">{{ rp(report.total) }}</div>
            <div class="t-caption">{{ report.count || 0 }} transaksi pengeluaran</div>
          </div>
          <div class="kpi-fancy kpi-orange">
            <div class="t-caption fw-800">Dari Laci Kas Shift</div>
            <div class="t-title tabular">{{ rp(report.from_cash_drawer_total || 0) }}</div>
            <div class="t-caption">Mengurangi kas tunai tutup shift</div>
          </div>
          <div class="kpi-fancy kpi-green">
            <div class="t-caption fw-800">Non-Laci / Kas Toko</div>
            <div class="t-title tabular">{{ rp(report.non_drawer_total || 0) }}</div>
            <div class="t-caption">Tidak memotong laci kasir</div>
          </div>
        </div>

        <div class="card">
          <div class="fw-800" style="margin-bottom:12px;">Komposisi per Kategori</div>
          <div v-if="!report.by_category?.length" class="t-caption" style="text-align:center;padding:16px 0;">Belum ada pengeluaran pada periode ini.</div>
          <div v-else style="display:flex;flex-direction:column;gap:10px;">
            <div v-for="(c, idx) in report.by_category" :key="c.category">
              <div style="display:flex;justify-content:space-between;margin-bottom:4px;">
                <span class="fw-800">{{ c.category }} <span class="t-caption">({{ c.count }}x)</span></span>
                <span class="tabular fw-800">{{ rp(c.total) }} <span class="t-caption">· {{ pct(c.total, report.total) }}%</span></span>
              </div>
              <div class="progress-track">
                <div class="progress-fill" :style="{ width: pct(c.total, report.total) + '%', background: barColor(idx) }"></div>
              </div>
            </div>
          </div>
        </div>

        <div class="card">
          <div class="fw-800" style="margin-bottom:10px;">Rincian Transaksi Pengeluaran</div>
          <div class="table-wrap">
            <table>
              <thead><tr><th>Waktu</th><th>Terminal</th><th>Kategori</th><th>Catatan</th><th>Laci Kas</th><th>Nominal</th><th>User</th></tr></thead>
              <tbody>
                <tr v-for="e in report.data || []" :key="e.id">
                  <td class="tabular">{{ formatDateTime(e.spent_at) }}</td>
                  <td><span class="status-pill status-ok">{{ e.shift?.terminal?.code || 'Utama' }}</span></td>
                  <td><span class="status-pill status-warn">{{ e.category }}</span></td>
                  <td class="fw-600">{{ e.note }}</td>
                  <td>{{ e.from_cash_drawer ? 'Ya' : 'Tidak' }}</td>
                  <td class="tabular fw-800" style="color:var(--danger);">{{ rp(e.amount) }}</td>
                  <td>{{ e.user?.name || '-' }}</td>
                </tr>
                <tr v-if="!report.data?.length"><td colspan="7" class="t-caption" style="text-align:center;">Belum ada pengeluaran.</td></tr>
              </tbody>
            </table>
          </div>
        </div>
      </template>

      <!-- ===================== 6. PIUTANG ===================== -->
      <template v-else-if="tab === 'receivables' && report">
        <div class="kpi-grid" style="grid-template-columns:repeat(3,minmax(0,1fr));">
          <div class="kpi-fancy kpi-orange"><div class="t-caption fw-800">Nota Belum Lunas</div><div class="t-title tabular">{{ report.summary.unpaid_count }} nota</div></div>
          <div class="kpi-fancy kpi-pink"><div class="t-caption fw-800">Total Sisa Piutang</div><div class="t-title tabular">{{ rp(report.summary.total_outstanding) }}</div></div>
          <div class="kpi-fancy kpi-danger">
            <div class="t-caption fw-800">Piutang Jatuh Tempo</div>
            <div class="t-title tabular" style="color:var(--danger);">{{ rp(report.summary.overdue_total) }}</div>
            <div class="t-caption">{{ pct(report.summary.overdue_total, report.summary.total_outstanding) }}% dari total piutang</div>
          </div>
        </div>

        <div class="card">
          <div class="no-print" style="margin-bottom:12px;">
            <div class="preset-group">
              <button type="button" class="preset-chip" :class="{ active: recFilter === 'all' }" @click="recFilter = 'all'">Semua Piutang</button>
              <button type="button" class="preset-chip" :class="{ active: recFilter === 'overdue' }" @click="recFilter = 'overdue'">Lewat Jatuh Tempo</button>
            </div>
          </div>

          <div class="table-wrap">
            <table>
              <thead><tr><th>No Nota</th><th>Pelanggan</th><th>Total Piutang</th><th>Progress Lunas</th><th>Sisa</th><th>Jatuh Tempo</th><th>Status</th></tr></thead>
              <tbody>
                <tr v-for="r in filteredReceivables" :key="r.sale_payment_id">
                  <td class="tabular fw-800">{{ r.sale_number }}</td>
                  <td class="fw-600">{{ r.customer_name }}</td>
                  <td class="tabular">{{ rp(r.amount) }}</td>
                  <td style="min-width:120px;">
                    <div class="t-caption tabular" style="margin-bottom:3px;">{{ pct(r.paid_amount, r.amount) }}% ({{ rp(r.paid_amount) }})</div>
                    <div class="progress-track">
                      <div class="progress-fill" :style="{ width: pct(r.paid_amount, r.amount) + '%', background: 'var(--primary)' }"></div>
                    </div>
                  </td>
                  <td class="tabular fw-800" style="color:var(--danger);">{{ rp(r.remaining) }}</td>
                  <td class="tabular">{{ r.due_date || '-' }}</td>
                  <td><span class="status-pill" :class="r.is_overdue ? 'status-danger' : 'status-warn'">{{ r.is_overdue ? 'Jatuh Tempo' : 'Aktif' }}</span></td>
                </tr>
                <tr v-if="!filteredReceivables.length"><td colspan="7" class="t-caption" style="text-align:center;padding:18px;">Tidak ada piutang belum lunas.</td></tr>
              </tbody>
            </table>
          </div>
        </div>
      </template>

      <!-- ===================== 7. REKAP SHIFT ===================== -->
      <template v-else-if="tab === 'shifts' && report">
        <div class="kpi-grid">
          <div class="kpi-fancy kpi-green"><div class="t-caption fw-800">Total Shift</div><div class="t-title tabular">{{ report.summary.total_shifts }}</div><div class="t-caption">{{ report.summary.open_shifts }} sedang aktif</div></div>
          <div class="kpi-fancy kpi-pink"><div class="t-caption fw-800">Shift Selesai</div><div class="t-title tabular">{{ report.summary.closed_shifts }}</div></div>
          <div class="kpi-fancy" :class="report.summary.total_difference === 0 ? 'kpi-green' : 'kpi-danger'">
            <div class="t-caption fw-800">Akumulasi Selisih Kas</div>
            <div class="t-title tabular" :style="{ color: report.summary.total_difference === 0 ? 'var(--primary-text)' : 'var(--danger)' }">
              {{ rp(report.summary.total_difference) }}
            </div>
          </div>
          <div class="kpi-fancy kpi-orange"><div class="t-caption fw-800">Shift Berselisih</div><div class="t-title tabular">{{ report.summary.mismatched_count }} shift</div></div>
        </div>

        <div class="card">
          <div class="fw-800" style="margin-bottom:10px;">Audit Shift Lintas Terminal</div>
          <div class="table-wrap">
            <table>
              <thead>
                <tr><th>Terminal</th><th>Kasir</th><th>Buka</th><th>Tutup</th><th>Modal Awal</th><th>Ekspektasi</th><th>Fisik Laci</th><th>Selisih</th><th>Status</th></tr>
              </thead>
              <tbody>
                <tr v-for="s in report.data || []" :key="s.id">
                  <td class="fw-800">{{ s.terminal }}</td>
                  <td class="fw-600">{{ s.cashier }}</td>
                  <td class="tabular">{{ formatDateTime(s.opened_at) }}</td>
                  <td class="tabular">{{ s.closed_at ? formatDateTime(s.closed_at) : '—' }}</td>
                  <td class="tabular">{{ rp(s.opening_cash) }}</td>
                  <td class="tabular">{{ s.expected_cash !== null ? rp(s.expected_cash) : '—' }}</td>
                  <td class="tabular">{{ s.closing_cash !== null ? rp(s.closing_cash) : '—' }}</td>
                  <td class="tabular fw-800" :style="{ color: !s.closed_at ? 'var(--muted)' : s.cash_difference === 0 ? 'var(--primary-text)' : 'var(--danger)' }">
                    {{ s.closed_at ? (s.cash_difference === 0 ? 'Rp 0 (Cocok)' : rp(s.cash_difference)) : '—' }}
                  </td>
                  <td>
                    <span class="status-pill" :class="s.status === 'Aktif' ? 'status-warn' : 'status-ok'">{{ s.status }}</span>
                  </td>
                </tr>
                <tr v-if="!report.data?.length"><td colspan="9" class="t-caption" style="text-align:center;padding:18px;">Belum ada data shift pada periode ini.</td></tr>
              </tbody>
            </table>
          </div>
        </div>
      </template>
    </div>
  </AppLayout>
</template>

<script setup>
import { computed, onMounted, ref } from 'vue';
import AppLayout from '../components/AppLayout.vue';
import { api } from '../lib/api';
import { formatDateTime, rp } from '../lib/format';
import { useAuthStore } from '../stores/auth';
import { useToastStore } from '../stores/toast';

const auth = useAuthStore();
const toast = useToastStore();

const TABS = [
  { id: 'sales', label: 'Penjualan' },
  { id: 'profit-loss', label: 'Laba Rugi' },
  { id: 'top-products', label: 'Produk Terlaris' },
  { id: 'stock', label: 'Stok' },
  { id: 'expenses', label: 'Pengeluaran' },
  { id: 'receivables', label: 'Piutang' },
  { id: 'shifts', label: 'Rekap Shift' },
];

const DATE_PRESETS = [
  { id: 'today', label: 'Hari Ini' },
  { id: 'yesterday', label: 'Kemarin' },
  { id: '7d', label: '7 Hari' },
  { id: 'month', label: 'Bulan Ini' },
  { id: 'last_month', label: 'Bulan Lalu' },
];

const isoDate = (d) => d.toISOString().slice(0, 10);
const now = new Date();
const fromDate = ref(isoDate(new Date(now.getFullYear(), now.getMonth(), 1)));
const toDate = ref(isoDate(now));
const activePreset = ref('month');

const tab = ref('sales');
const terminalId = ref('');
const terminals = ref([]);
const loading = ref(true);
const report = ref(null);

// Local sub-filters
const stockFilter = ref('all');
const stockSearch = ref('');
const recFilter = ref('all');

const supportsTerminalFilter = computed(() => ['sales', 'profit-loss', 'top-products', 'expenses', 'shifts'].includes(tab.value));
const activeTabLabel = computed(() => TABS.find((t) => t.id === tab.value)?.label || 'Laporan');
const selectedTerminalLabel = computed(() => {
  if (!terminalId.value) return 'Semua Terminal';
  const t = terminals.value.find((x) => String(x.id) === String(terminalId.value));
  return t ? `${t.code} · ${t.name}` : 'Semua Terminal';
});

const totalMethodSum = computed(() =>
  (report.value?.by_payment_method || []).reduce((acc, m) => acc + (Number(m.total) || 0), 0),
);

const topProductsRevenueSum = computed(() =>
  (report.value?.data || []).reduce((acc, p) => acc + (Number(p.revenue) || 0), 0),
);

const peakDay = computed(() => {
  const days = report.value?.daily || [];
  if (!days.length) return null;
  return days.reduce((best, cur) => (cur.total > best.total ? cur : best), days[0]);
});

const plBar = computed(() => {
  if (!report.value) return { cogs: 0, expenses: 0, profit: 0 };
  const rev = Math.max(1, Number(report.value.net_revenue) || 0);
  const cogs = Math.min(100, Math.round((Math.max(0, report.value.cogs) / rev) * 100));
  const expenses = Math.min(100 - cogs, Math.round((Math.max(0, report.value.expenses) / rev) * 100));
  const profit = Math.max(0, 100 - cogs - expenses);
  return { cogs, expenses, profit };
});

const filteredStockRows = computed(() => {
  const rows = report.value?.data || [];
  const q = stockSearch.value.trim().toLowerCase();
  return rows.filter((p) => {
    if (stockFilter.value === 'low' && !(p.stock > 0 && p.stock <= p.min_stock)) return false;
    if (stockFilter.value === 'out' && p.stock > 0) return false;
    if (q && !p.name.toLowerCase().includes(q) && !p.barcode.includes(q)) return false;
    return true;
  });
});

const filteredReceivables = computed(() => {
  const rows = report.value?.data || [];
  if (recFilter.value === 'overdue') return rows.filter((r) => r.is_overdue);
  return rows;
});

function pct(part, total) {
  const t = Number(total) || 0;
  if (t <= 0) return 0;
  return Math.min(100, Math.round(((Number(part) || 0) / t) * 100));
}

function barColor(idx) {
  return ['var(--primary)', 'var(--pink)', 'var(--accent)', '#15803D'][idx % 4];
}

function barHeightPct(val) {
  const max = peakDay.value?.total || 1;
  return Math.max(8, Math.round(((Number(val) || 0) / max) * 100));
}

function shortDate(str) {
  if (!str) return '-';
  const parts = str.split('-');
  return parts.length === 3 ? `${parts[2]}/${parts[1]}` : str;
}

function shortRp(n) {
  const v = Number(n) || 0;
  if (v >= 1_000_000) return `${(v / 1_000_000).toFixed(1)}jt`;
  if (v >= 1_000) return `${Math.round(v / 1_000)}rb`;
  return String(v);
}

function applyPreset(presetId) {
  activePreset.value = presetId;
  const today = new Date();
  if (presetId === 'today') {
    fromDate.value = isoDate(today);
    toDate.value = isoDate(today);
  } else if (presetId === 'yesterday') {
    const y = new Date(today.getTime() - 86400000);
    fromDate.value = isoDate(y);
    toDate.value = isoDate(y);
  } else if (presetId === '7d') {
    const start = new Date(today.getTime() - 6 * 86400000);
    fromDate.value = isoDate(start);
    toDate.value = isoDate(today);
  } else if (presetId === 'month') {
    fromDate.value = isoDate(new Date(today.getFullYear(), today.getMonth(), 1));
    toDate.value = isoDate(today);
  } else if (presetId === 'last_month') {
    const first = new Date(today.getFullYear(), today.getMonth() - 1, 1);
    const last = new Date(today.getFullYear(), today.getMonth(), 0);
    fromDate.value = isoDate(first);
    toDate.value = isoDate(last);
  }
  loadCurrent();
}

function onManualDate() {
  activePreset.value = '';
  loadCurrent();
}

function buildQuery() {
  let q = `?from=${fromDate.value}&to=${toDate.value}`;
  if (supportsTerminalFilter.value && terminalId.value) {
    q += `&terminal_id=${terminalId.value}`;
  }
  return q;
}

async function loadCurrent() {
  loading.value = true;
  try {
    report.value = await api.get(`/reports/${tab.value}${buildQuery()}`);
  } catch (e) {
    toast.error(e.message);
  } finally {
    loading.value = false;
  }
}

async function exportExcel() {
  try {
    await api.download(
      `/reports/export/${tab.value}${buildQuery()}`,
      `laporan_${tab.value}_${fromDate.value}.xlsx`,
    );
    toast.success('Laporan Excel berhasil diunduh.');
  } catch (e) {
    toast.error(e.message);
  }
}

function printReport() {
  window.print();
}

onMounted(async () => {
  try {
    const tRes = await api.get('/terminals');
    terminals.value = tRes.data || [];
  } catch {
    // ignore
  }
  loadCurrent();
});
</script>

<style scoped>
@media print {
  .print-only-header {
    display: block !important;
    margin-bottom: 14px;
    padding-bottom: 8px;
    border-bottom: 2px solid var(--primary);
  }
}
</style>
