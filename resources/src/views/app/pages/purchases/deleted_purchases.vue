<template>
  <div class="main-content">
    <breadcumb :page="'Deleted Purchases'" :folder="'Purchases'" />

    <div class="ds-head">
      <div>
        <h1 class="ds-title"><i class="i-Trash"></i> Deleted Purchases</h1>
        <p class="ds-sub">Purchases deleted in the last 30 days. You can restore one — its items, stock and payment come back.</p>
      </div>
      <button class="btn btn-outline-primary btn-sm" @click="load" :disabled="isLoading"><i class="i-Reload"></i> Refresh</button>
    </div>

    <div v-if="isLoading" class="loading_page spinner spinner-primary mr-3"></div>

    <div v-else class="ds-card">
      <div v-if="!sales.length" class="text-center text-muted py-5">
        <i class="i-Trash" style="font-size:38px;"></i>
        <p class="mt-2 mb-0">No deleted purchases in the last 30 days.</p>
      </div>
      <table v-else class="table table-hover ds-table">
        <thead>
          <tr><th>Ref</th><th>Supplier</th><th class="text-right">Amount</th><th>Deleted on</th><th>Deleted by</th><th class="text-right">Action</th></tr>
        </thead>
        <tbody>
          <tr v-for="s in sales" :key="s.id">
            <td class="ds-ref">{{ s.Ref }}</td>
            <td>{{ s.client || '—' }}</td>
            <td class="text-right ds-amt">{{ cur }} {{ fmt(s.GrandTotal) }}</td>
            <td class="ds-time">{{ fmtTime(s.deleted_at) }}</td>
            <td>{{ s.deleted_by || s.cashier || '—' }}</td>
            <td class="text-right">
              <button v-if="s.restorable" class="btn btn-sm btn-success" :disabled="busyId === s.id" @click="confirmRestore(s)">
                <i class="i-Reload"></i> {{ busyId === s.id ? 'Restoring…' : 'Restore' }}
              </button>
              <span v-else class="ds-cant" title="Deleted before restore was available — items can't be recovered">Can't restore</span>
            </td>
          </tr>
        </tbody>
      </table>
    </div>

    <p class="text-muted small mt-2">Only purchases deleted after this feature was added can be restored. Restoring re-applies stock and payment, and is written to the Activity Log.</p>

    <!-- Confirm restore -->
    <b-modal id="dp_confirm" title="Restore this purchase?" centered @ok="doRestore" ok-title="Yes, restore" ok-variant="success">
      <p v-if="pending" class="mb-0">
        Restore purchase <strong>{{ pending.Ref }}</strong> ({{ cur }} {{ fmt(pending.GrandTotal) }})?
        <br><small class="text-muted">The purchase comes back and its items are added to stock again.</small>
      </p>
    </b-modal>
  </div>
</template>

<script>
import { mapGetters } from "vuex";

export default {
  metaInfo: { title: "Deleted Purchases" },
  data() {
    return { isLoading: true, sales: [], busyId: null, pending: null };
  },
  computed: {
    ...mapGetters(["currentUser"]),
    cur() { return (this.currentUser && this.currentUser.currency) ? this.currentUser.currency : ""; },
  },
  methods: {
    makeToast(variant, msg, title) { this.$root.$bvToast.toast(msg, { title, variant, solid: true }); },
    fmt(n) { const v = parseFloat(n) || 0; return v.toLocaleString(undefined, { minimumFractionDigits: 0, maximumFractionDigits: 2 }); },
    fmtTime(t) { return t ? String(t).substring(0, 16).replace("T", " ") : "—"; },
    load() {
      this.isLoading = true;
      axios.get("purchases/deleted").then(r => { this.sales = (r.data && r.data.sales) ? r.data.sales : []; })
        .catch(() => { this.makeToast("danger", "Could not load deleted purchases.", "Failed"); })
        .finally(() => { this.isLoading = false; });
    },
    confirmRestore(s) { this.pending = s; this.$bvModal.show("dp_confirm"); },
    doRestore() {
      const s = this.pending;
      if (!s) return;
      this.busyId = s.id;
      axios.post("purchases/" + s.id + "/restore").then(() => {
        this.makeToast("success", "Purchase " + s.Ref + " restored.", "Restored");
        this.load();
      }).catch(e => {
        this.makeToast("danger", (e.response && e.response.data && e.response.data.message) || "Could not restore the purchase.", "Failed");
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
.ds-cant { color:#b0b7c2; font-size:12px; font-style:italic; }
</style>
