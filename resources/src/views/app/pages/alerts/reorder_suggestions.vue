<template>
  <div class="main-content">
    <breadcumb :page="'Reorder Suggestions'" :folder="'Products'" />

    <div class="rs-head">
      <div>
        <h1 class="rs-title"><i class="i-Shopping-Cart"></i> Reorder Suggestions</h1>
        <p class="rs-sub">What to restock and how much — based on how fast each item sells.</p>
      </div>
      <div class="rs-cover">
        <label>Cover for</label>
        <select v-model.number="coverDays" @change="load" class="form-control">
          <option :value="7">1 week</option>
          <option :value="14">2 weeks</option>
          <option :value="21">3 weeks</option>
          <option :value="30">1 month</option>
        </select>
      </div>
    </div>

    <div v-if="isLoading" class="loading_page spinner spinner-primary mr-3"></div>

    <div v-else>
      <div v-if="!items.length" class="rs-card text-center text-muted py-5">
        <i class="i-Checked-User" style="font-size:38px;"></i>
        <p class="mt-2 mb-0">Nothing needs reordering right now. ✅</p>
      </div>

      <div v-else class="rs-card">
        <table class="table rs-table">
          <thead>
            <tr>
              <th><input type="checkbox" :checked="allChecked" @change="toggleAll($event)" /></th>
              <th>Product</th>
              <th class="text-right">On hand</th>
              <th class="text-right">Sold (30d)</th>
              <th class="text-right">Days left</th>
              <th class="text-right">Unit cost</th>
              <th class="text-right">Order qty</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="p in items" :key="p.id" :class="{ 'rs-urgent': p.out || (p.days_left !== null && p.days_left <= 3) }">
              <td><input type="checkbox" v-model="p._pick" /></td>
              <td><span class="rs-name">{{ p.name }}</span><small class="rs-code">{{ p.code }}</small></td>
              <td class="text-right" :class="{ 'rs-zero': p.out }">{{ fmt(p.qte) }}</td>
              <td class="text-right">{{ fmt(p.sold_30d) }}</td>
              <td class="text-right">
                <span v-if="p.days_left === null" class="rs-muted">—</span>
                <span v-else :class="{ 'rs-danger': p.days_left <= 3 }">{{ fmt(p.days_left) }}d</span>
              </td>
              <td class="text-right">{{ cur }} {{ fmt(p.cost) }}</td>
              <td class="text-right"><input type="number" class="form-control rs-qty" v-model.number="p._order" min="0" /></td>
            </tr>
          </tbody>
        </table>

        <!-- Create PO bar -->
        <div class="rs-po">
          <div class="rs-po-fields">
            <div>
              <label>Supplier</label>
              <select v-model="providerId" class="form-control">
                <option value="">Choose supplier…</option>
                <option v-for="p in providers" :key="p.id" :value="p.id">{{ p.name }}</option>
              </select>
            </div>
            <div>
              <label>Warehouse</label>
              <select v-model="warehouseId" class="form-control">
                <option v-for="w in warehouses" :key="w.id" :value="w.id">{{ w.name }}</option>
              </select>
            </div>
          </div>
          <div class="rs-po-right">
            <div class="rs-po-total">{{ pickedCount }} item{{ pickedCount === 1 ? '' : 's' }} · {{ cur }} {{ fmt(poTotal) }}</div>
            <button class="btn btn-success" :disabled="busy || !pickedCount || !providerId || !warehouseId" @click="createPO">
              {{ busy ? 'Creating…' : 'Create Purchase Order' }}
            </button>
          </div>
        </div>
      </div>
    </div>

    <p class="text-muted small mt-2">Suggested order ≈ enough to cover your chosen period at the recent sales rate. “Create Purchase Order” makes a draft purchase (pending) — stock is added when you mark it received.</p>
  </div>
</template>

<script>
import { mapGetters } from "vuex";

export default {
  metaInfo: { title: "Reorder Suggestions" },
  data() {
    return { isLoading: true, busy: false, items: [], providers: [], warehouses: [], providerId: "", warehouseId: "", coverDays: 21 };
  },
  computed: {
    ...mapGetters(["currentUser"]),
    cur() { return (this.currentUser && this.currentUser.currency) ? this.currentUser.currency : ""; },
    picked() { return this.items.filter(i => i._pick && (parseFloat(i._order) || 0) > 0); },
    pickedCount() { return this.picked.length; },
    poTotal() { return this.picked.reduce((s, i) => s + (parseFloat(i._order) || 0) * (parseFloat(i.cost) || 0), 0); },
    allChecked() { return this.items.length > 0 && this.items.every(i => i._pick); },
  },
  methods: {
    makeToast(variant, msg, title) { this.$root.$bvToast.toast(msg, { title, variant, solid: true }); },
    fmt(n) { const v = parseFloat(n) || 0; return v.toLocaleString(undefined, { minimumFractionDigits: 0, maximumFractionDigits: 2 }); },
    toggleAll(e) { const v = e.target.checked; this.items.forEach(i => { i._pick = v; }); },
    load() {
      this.isLoading = true;
      axios.get("reorder/suggestions?cover_days=" + this.coverDays).then(r => {
        this.items = ((r.data && r.data.items) || []).map(i => ({ ...i, _pick: true, _order: i.suggested }));
      }).catch(() => { this.makeToast("danger", "Could not load suggestions.", "Failed"); })
        .finally(() => { this.isLoading = false; });
      axios.get("pos/data_create_pos").then(r => {
        this.warehouses = (r.data && r.data.warehouses) ? r.data.warehouses : [];
        if (this.warehouses.length && !this.warehouseId) this.warehouseId = this.warehouses[0].id;
      }).catch(() => {});
      axios.get("providers?page=1&limit=1000&SortField=id&SortType=desc&search=").then(r => {
        this.providers = (r.data && (r.data.providers || r.data.data)) ? (r.data.providers || r.data.data) : [];
      }).catch(() => {});
    },
    createPO() {
      const items = this.picked.map(i => ({ product_id: i.id, quantity: parseFloat(i._order) || 0, cost: parseFloat(i.cost) || 0 }));
      this.busy = true;
      axios.post("reorder/create_purchase", { provider_id: this.providerId, warehouse_id: this.warehouseId, items }).then(() => {
        this.makeToast("success", "Draft purchase order created. Open Purchases to review & receive it.", "Purchase order");
        this.load();
      }).catch(e => {
        this.makeToast("danger", (e.response && e.response.data && e.response.data.message) || "Could not create the purchase order.", "Failed");
      }).finally(() => { this.busy = false; });
    },
  },
  mounted() { this.load(); },
};
</script>

<style scoped>
.rs-head { display:flex; align-items:flex-start; justify-content:space-between; margin-bottom:14px; gap:16px; }
.rs-title { font-size:22px; font-weight:800; color:#2b3a4b; display:flex; align-items:center; gap:10px; margin:0; }
.rs-sub { color:#8a94a6; font-size:13px; margin:4px 0 0; }
.rs-cover { display:flex; align-items:center; gap:8px; }
.rs-cover label { font-size:13px; color:#55617a; margin:0; white-space:nowrap; }
.rs-cover select { width:130px; }
.rs-card { background:#fff; border-radius:12px; box-shadow:0 2px 10px rgba(0,0,0,.05); padding:8px; }
.rs-table th { font-size:11px; text-transform:uppercase; color:#9aa3b2; }
.rs-name { display:block; font-weight:600; color:#2b3a4b; }
.rs-code { color:#9aa3b2; font-size:11px; }
.rs-zero { color:#e53935; font-weight:800; }
.rs-danger { color:#e53935; font-weight:700; }
.rs-muted { color:#b0b7c2; }
.rs-urgent { background:#fff7f6; }
.rs-qty { width:90px; text-align:right; display:inline-block; }
.rs-po { display:flex; align-items:flex-end; justify-content:space-between; gap:16px; border-top:1px solid #eef0f4; padding:14px 8px 8px; flex-wrap:wrap; }
.rs-po-fields { display:flex; gap:14px; }
.rs-po-fields label { font-size:12px; color:#55617a; display:block; margin-bottom:4px; }
.rs-po-fields select { min-width:190px; }
.rs-po-right { display:flex; align-items:center; gap:14px; }
.rs-po-total { font-weight:700; color:#2b3a4b; }
</style>
