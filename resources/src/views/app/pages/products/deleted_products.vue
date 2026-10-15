<template>
  <div class="main-content">
    <breadcumb :page="'Deleted Products'" :folder="'Products'" />

    <div class="ds-head">
      <div>
        <h1 class="ds-title"><i class="i-Trash"></i> Deleted Products</h1>
        <p class="ds-sub">Products deleted in the last 30 days. You can restore one — its stock and variants come back.</p>
      </div>
      <button class="btn btn-outline-primary btn-sm" @click="load" :disabled="isLoading"><i class="i-Reload"></i> Refresh</button>
    </div>

    <div v-if="isLoading" class="loading_page spinner spinner-primary mr-3"></div>

    <div v-else class="ds-card">
      <div v-if="!products.length" class="text-center text-muted py-5">
        <i class="i-Trash" style="font-size:38px;"></i>
        <p class="mt-2 mb-0">No deleted products in the last 30 days.</p>
      </div>
      <table v-else class="table table-hover ds-table">
        <thead>
          <tr><th>Product</th><th>Code</th><th class="text-right">Stock</th><th>Deleted on</th><th>Deleted by</th><th class="text-right">Action</th></tr>
        </thead>
        <tbody>
          <tr v-for="p in products" :key="p.id">
            <td class="ds-ref">{{ p.name }}</td>
            <td>{{ p.code || '—' }}</td>
            <td class="text-right ds-amt">{{ fmt(p.stock) }}</td>
            <td class="ds-time">{{ fmtTime(p.deleted_at) }}</td>
            <td>{{ p.deleted_by || '—' }}</td>
            <td class="text-right">
              <button class="btn btn-sm btn-success" :disabled="busyId === p.id" @click="confirmRestore(p)">
                <i class="i-Reload"></i> {{ busyId === p.id ? 'Restoring…' : 'Restore' }}
              </button>
            </td>
          </tr>
        </tbody>
      </table>
    </div>

    <p class="text-muted small mt-2">Restoring brings the product back with its stock and variants, and is written to the Activity Log.</p>

    <!-- Confirm restore -->
    <b-modal id="dpr_confirm" title="Restore this product?" centered @ok="doRestore" ok-title="Yes, restore" ok-variant="success">
      <p v-if="pending" class="mb-0">
        Restore product <strong>{{ pending.name }}</strong><span v-if="pending.code"> ({{ pending.code }})</span>?
        <br><small class="text-muted">The product comes back in your list with its stock and variants.</small>
      </p>
    </b-modal>
  </div>
</template>

<script>
export default {
  metaInfo: { title: "Deleted Products" },
  data() {
    return { isLoading: true, products: [], busyId: null, pending: null };
  },
  methods: {
    makeToast(variant, msg, title) { this.$root.$bvToast.toast(msg, { title, variant, solid: true }); },
    fmt(n) { const v = parseFloat(n) || 0; return v.toLocaleString(undefined, { minimumFractionDigits: 0, maximumFractionDigits: 2 }); },
    fmtTime(t) { return t ? String(t).substring(0, 16).replace("T", " ") : "—"; },
    load() {
      this.isLoading = true;
      axios.get("products/deleted").then(r => { this.products = (r.data && r.data.products) ? r.data.products : []; })
        .catch(() => { this.makeToast("danger", "Could not load deleted products.", "Failed"); })
        .finally(() => { this.isLoading = false; });
    },
    confirmRestore(p) { this.pending = p; this.$bvModal.show("dpr_confirm"); },
    doRestore() {
      const p = this.pending;
      if (!p) return;
      this.busyId = p.id;
      axios.post("products/" + p.id + "/restore").then(() => {
        this.makeToast("success", "Product " + p.name + " restored.", "Restored");
        this.load();
      }).catch(e => {
        this.makeToast("danger", (e.response && e.response.data && e.response.data.message) || "Could not restore the product.", "Failed");
      }).finally(() => { this.busyId = null; this.pending = null; });
    },
  },
  mounted() { this.load(); },
};
</script>

<style scoped>
.ds-head { display:flex; align-items:flex-start; justify-content:space-between; margin-bottom:14px; }
.ds-title { font-size:22px; font-weight:800; color:#2b3a4b; display:flex; align-items:center; gap:10px; margin:0; }
.ds-sub { color:#8a94a6; font-size:13px; margin:4px 0 0; }
.ds-card { background:#fff; border-radius:12px; box-shadow:0 2px 10px rgba(0,0,0,.05); padding:8px 4px; }
.ds-table th { font-size:11px; text-transform:uppercase; color:#9aa3b2; }
.ds-ref { font-weight:600; color:#2b3a4b; }
.ds-amt { font-weight:700; }
.ds-time { color:#8a94a6; white-space:nowrap; }
</style>
