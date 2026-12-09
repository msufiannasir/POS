<template>
  <div class="main-content">
    <breadcumb :page="'Update prices'" :folder="'Products'" />

    <div class="card">
      <div class="card-body">
        <div class="up-title"><i class="i-Money-2"></i> Update prices from a file</div>
        <p class="text-muted small">
          Upload an Excel/CSV with a <strong>Code</strong> column and a <strong>Price</strong> column
          (optionally <em>Wholesale</em> and <em>Cost</em>). You'll preview old vs new before anything changes. Stock is never touched.
        </p>

        <!-- Step 1 — upload -->
        <div class="up-upload">
          <input ref="file" type="file" accept=".csv,.xlsx,.xls" class="form-control-file" @change="onFile" />
          <button class="btn btn-sm btn-outline-primary" :disabled="busy || !file" @click="preview">
            {{ busy === 'preview' ? 'Reading…' : 'Preview' }}
          </button>
        </div>

        <!-- Step 2 — preview -->
        <div v-if="rows.length" class="mt-3">
          <div class="up-summary">
            <span>{{ summary.found }} matched</span>
            <span v-if="summary.missing" class="text-danger">· {{ summary.missing }} not found</span>
            <span>· {{ summary.changed }} price change(s)</span>
          </div>
          <div class="table-responsive up-wrap">
            <table class="table table-sm up-table">
              <thead>
                <tr><th>Code</th><th>Product</th><th class="text-right">Old price</th><th class="text-right">New price</th>
                  <th class="text-right">Old W.sale</th><th class="text-right">New W.sale</th><th class="text-center">Status</th></tr>
              </thead>
              <tbody>
                <tr v-for="(r, i) in rows" :key="i" :class="{ 'up-missing': !r.found }">
                  <td>{{ r.code }}</td>
                  <td>{{ r.name || '—' }}</td>
                  <td class="text-right">{{ r.old_price != null ? money(r.old_price) : '—' }}</td>
                  <td class="text-right up-new" :class="{ changed: r.found && r.new_price != null && Math.abs(r.new_price - r.old_price) > 0.001 }">
                    {{ r.new_price != null ? money(r.new_price) : '—' }}
                  </td>
                  <td class="text-right">{{ r.old_wholesale != null ? money(r.old_wholesale) : '—' }}</td>
                  <td class="text-right">{{ r.new_wholesale != null ? money(r.new_wholesale) : '—' }}</td>
                  <td class="text-center">
                    <span v-if="!r.found" class="badge badge-danger">not found</span>
                    <span v-else class="badge badge-success">will update</span>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
          <div class="up-foot">
            <span class="text-muted small">Only matched rows are applied. Stock is untouched.</span>
            <button class="btn btn-primary" :disabled="busy || !applyCount" @click="apply">
              {{ busy === 'apply' ? 'Applying…' : ('Apply ' + applyCount + ' price update(s)') }}
            </button>
          </div>
        </div>
      </div>
    </div>
  </div>
</template>

<script>
export default {
  metaInfo: { title: "Update prices" },
  data() {
    return {
      file: null,
      rows: [],
      summary: { total: 0, found: 0, missing: 0, changed: 0 },
      warehouses: [], warehouseId: null,
      busy: false,
    };
  },
  computed: {
    applyCount() { return this.rows.filter(r => r.found).length; },
  },
  mounted() {
    // We need a warehouse only to bind the tenant server-side (stock is ignored on apply).
    axios.get("products/create").then(({ data }) => {
      this.warehouses = data.warehouses || [];
      if (this.warehouses.length) this.warehouseId = this.warehouses[0].id;
    }).catch(() => {});
  },
  methods: {
    makeToast(v, m, t) { this.$root.$bvToast.toast(m, { title: t, variant: v, solid: true }); },
    money(n) { const x = parseFloat(n) || 0; return x.toFixed(2); },
    onFile(e) { this.file = (e.target.files && e.target.files[0]) || null; this.rows = []; },
    preview() {
      if (!this.file) return;
      this.busy = "preview";
      const fd = new FormData();
      fd.append("file", this.file);
      if (this.warehouseId) fd.append("warehouse_id", this.warehouseId);
      axios.post("products/prices/preview", fd, { headers: { "Content-Type": "multipart/form-data" } })
        .then(({ data }) => {
          this.rows = data.rows || [];
          this.summary = data.summary || this.summary;
          if (!this.rows.length) this.makeToast("warning", "No rows found in the file.", "Update prices");
        })
        .catch((err) => this.makeToast("danger", (err.response && err.response.data && (err.response.data.msg || err.response.data.message)) || "Could not read the file.", "Update prices"))
        .finally(() => { this.busy = false; });
    },
    apply() {
      const rows = this.rows.filter(r => r.found).map(r => {
        const o = { code: r.code, price: r.new_price };
        if (r.new_wholesale != null) o.wholesale_price = r.new_wholesale;
        if (r.new_cost != null) o.cost = r.new_cost;
        return o;
      });
      if (!rows.length) return;
      this.busy = "apply";
      // Dedicated price-only apply (updates just price/wholesale/cost on matched products; stock + all
      // else untouched). A price file has no name/category, so it can't go through the create engine.
      axios.post("products/prices/apply", {
        rows,
        warehouse_id: this.warehouseId,
      }).then(({ data }) => {
        const s = data.summary || {};
        this.makeToast("success", (s.updated || 0) + " price(s) updated." + (s.missing ? " " + s.missing + " not found." : ""), "Done");
        this.rows = []; this.file = null; if (this.$refs.file) this.$refs.file.value = "";
      }).catch((err) => this.makeToast("danger", (err.response && err.response.data && err.response.data.message) || "Could not apply the updates.", "Update prices"))
        .finally(() => { this.busy = false; });
    },
  },
};
</script>

<style scoped>
.up-title { font-size:18px; font-weight:800; color:#2b3a4b; display:flex; align-items:center; gap:8px; margin-bottom:6px; }
.up-upload { display:flex; align-items:center; gap:12px; flex-wrap:wrap; }
.up-summary { font-size:13px; font-weight:600; margin-bottom:8px; }
.up-wrap { max-height:58vh; overflow:auto; border:1px solid #eef; border-radius:8px; }
.up-table th { font-size:11px; text-transform:uppercase; color:#8a94a6; position:sticky; top:0; background:#f6f7fb; }
.up-missing td { opacity:.6; }
.up-new.changed { font-weight:800; color:#1e7e34; }
.up-foot { display:flex; justify-content:space-between; align-items:center; margin-top:12px; gap:10px; flex-wrap:wrap; }
</style>
