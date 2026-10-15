<template>
  <div class="main-content">
    <breadcumb :page="'Physical Count'" :folder="'Products'" />

    <h1 class="sc-title"><i class="i-Check-2"></i> Physical Count</h1>
    <p class="sc-sub">Count your shelves and enter the amounts. The system shows where physical stock and records don't match.</p>

    <!-- Count entry -->
    <div class="sc-card">
      <div class="sc-toolbar">
        <div>
          <label>Warehouse</label>
          <select v-model="warehouseId" @change="loadProducts" class="form-control sc-wh">
            <option v-for="w in warehouses" :key="w.id" :value="w.id">{{ w.name }}</option>
          </select>
        </div>
        <input type="text" class="form-control sc-search" v-model="search" placeholder="Search product by name or code…" />
        <button class="btn btn-success" :disabled="busy || !countedRows.length" @click="save">
          {{ busy ? 'Saving…' : ('Save count (' + countedRows.length + ')') }}
        </button>
      </div>

      <div v-if="loadingProducts" class="loading_page spinner spinner-primary mr-3"></div>
      <table v-else class="table table-sm sc-table">
        <thead>
          <tr><th>Product</th><th class="text-right">System qty</th><th class="text-right" style="width:160px;">Counted</th><th class="text-right">Difference</th></tr>
        </thead>
        <tbody>
          <tr v-for="p in filteredProducts" :key="p.key">
            <td><span class="sc-name">{{ p.name }}</span><small class="sc-code">{{ p.code }}</small></td>
            <td class="text-right">{{ fmt(p.system) }}</td>
            <td class="text-right"><input type="number" class="form-control sc-input" v-model.number="p.counted" placeholder="—" /></td>
            <td class="text-right">
              <span v-if="p.counted !== '' && p.counted !== null" :class="diffClass(p)">{{ diffText(p) }}</span>
              <span v-else class="sc-muted">—</span>
            </td>
          </tr>
          <tr v-if="!filteredProducts.length"><td colspan="4" class="text-center text-muted py-3">No products.</td></tr>
        </tbody>
      </table>
    </div>

    <!-- Recent mismatches -->
    <div class="sc-card">
      <div class="sc-card-head">Recent counts (differences first)</div>
      <div v-if="!recent.length" class="text-center text-muted py-3">No counts recorded yet.</div>
      <table v-else class="table table-sm sc-table">
        <thead><tr><th>When</th><th>Product</th><th>By</th><th class="text-right">System</th><th class="text-right">Counted</th><th class="text-right">Difference</th></tr></thead>
        <tbody>
          <tr v-for="c in recent" :key="c.id">
            <td class="sc-time">{{ fmtTime(c.created_at) }}</td>
            <td><span class="sc-name">{{ c.product }}</span><small class="sc-code">{{ c.code }}</small></td>
            <td>{{ c.user || '—' }}</td>
            <td class="text-right">{{ fmt(c.system_qty) }}</td>
            <td class="text-right">{{ fmt(c.counted_qty) }}</td>
            <td class="text-right" :class="c.variance < 0 ? 'sc-short' : (c.variance > 0 ? 'sc-over' : 'sc-ok')">
              {{ c.variance < 0 ? '−' : (c.variance > 0 ? '+' : '') }}{{ fmt(Math.abs(c.variance)) }}
            </td>
          </tr>
        </tbody>
      </table>
    </div>
  </div>
</template>

<script>
export default {
  metaInfo: { title: "Physical Count" },
  data() {
    return { warehouses: [], warehouseId: "", products: [], loadingProducts: false, busy: false, search: "", recent: [] };
  },
  computed: {
    filteredProducts() {
      const q = (this.search || "").toLowerCase().trim();
      if (!q) return this.products;
      return this.products.filter(p => (p.name && p.name.toLowerCase().includes(q)) || (p.code && String(p.code).toLowerCase().includes(q)));
    },
    countedRows() { return this.products.filter(p => p.counted !== "" && p.counted !== null && p.counted !== undefined); },
  },
  methods: {
    makeToast(variant, msg, title) { this.$root.$bvToast.toast(msg, { title, variant, solid: true }); },
    fmt(n) { const v = parseFloat(n) || 0; return v.toLocaleString(undefined, { minimumFractionDigits: 0, maximumFractionDigits: 2 }); },
    fmtTime(t) { return t ? String(t).substring(0, 16).replace("T", " ") : "—"; },
    diff(p) { return (parseFloat(p.counted) || 0) - (parseFloat(p.system) || 0); },
    diffText(p) { const d = this.diff(p); return (d < 0 ? "−" : (d > 0 ? "+" : "")) + this.fmt(Math.abs(d)); },
    diffClass(p) { const d = this.diff(p); return d < 0 ? "sc-short" : (d > 0 ? "sc-over" : "sc-ok"); },
    loadMeta() {
      axios.get("pos/data_create_pos").then(r => {
        this.warehouses = (r.data && r.data.warehouses) ? r.data.warehouses : [];
        if (this.warehouses.length && !this.warehouseId) { this.warehouseId = this.warehouses[0].id; this.loadProducts(); }
      }).catch(() => {});
      this.loadRecent();
    },
    loadProducts() {
      if (!this.warehouseId) return;
      this.loadingProducts = true;
      axios.get("get_Products_by_warehouse/" + this.warehouseId).then(r => {
        const arr = (r.data && (r.data.products || r.data)) || [];
        this.products = arr.map(p => ({
          key: p.id + "-" + (p.product_variant_id || 0),
          id: p.id,
          product_variant_id: p.product_variant_id || null,
          name: p.name,
          code: p.code,
          system: p.qte,
          counted: "",
        }));
      }).catch(() => { this.makeToast("danger", "Could not load products.", "Failed"); })
        .finally(() => { this.loadingProducts = false; });
    },
    loadRecent() {
      axios.get("stock_count").then(r => { this.recent = (r.data && r.data.counts) ? r.data.counts : []; }).catch(() => {});
    },
    save() {
      const items = this.countedRows.map(p => ({ product_id: p.id, product_variant_id: p.product_variant_id, counted_qty: parseFloat(p.counted) || 0 }));
      this.busy = true;
      axios.post("stock_count", { warehouse_id: this.warehouseId, items }).then(r => {
        this.makeToast("success", "Saved " + (r.data.saved || items.length) + " counts.", "Physical count");
        this.products.forEach(p => { p.counted = ""; });
        this.loadRecent();
      }).catch(() => { this.makeToast("danger", "Could not save the count.", "Failed"); })
        .finally(() => { this.busy = false; });
    },
  },
  mounted() { this.loadMeta(); },
};
</script>

<style scoped>
.sc-title { font-size:22px; font-weight:800; color:#2b3a4b; display:flex; align-items:center; gap:10px; margin:0; }
.sc-sub { color:#8a94a6; font-size:13px; margin:4px 0 16px; }
.sc-card { background:#fff; border-radius:12px; box-shadow:0 2px 10px rgba(0,0,0,.05); padding:14px; margin-bottom:18px; }
.sc-toolbar { display:flex; align-items:flex-end; gap:14px; margin-bottom:12px; flex-wrap:wrap; }
.sc-toolbar label { font-size:12px; color:#55617a; display:block; margin-bottom:4px; }
.sc-wh { width:200px; }
.sc-search { flex:1; min-width:200px; }
.sc-card-head { font-weight:800; color:#2b3a4b; margin-bottom:8px; }
.sc-table th { font-size:11px; text-transform:uppercase; color:#9aa3b2; }
.sc-name { font-weight:600; color:#2b3a4b; }
.sc-code { color:#9aa3b2; font-size:11px; margin-left:6px; }
.sc-input { text-align:right; }
.sc-time { color:#8a94a6; white-space:nowrap; }
.sc-muted { color:#b0b7c2; }
.sc-short { color:#e53935; font-weight:700; }
.sc-over { color:#d98200; font-weight:700; }
.sc-ok { color:#1e9e5a; font-weight:700; }
</style>
