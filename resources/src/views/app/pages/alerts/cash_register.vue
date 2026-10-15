<template>
  <div class="main-content">
    <breadcumb :page="'Cash Register'" :folder="'Dashboard'" />

    <h1 class="cr-title"><i class="i-Cash-register-2"></i> Cash Register</h1>
    <p class="cr-sub">Open your drawer at the start of the shift, count it at the end — the system shows if cash is short or over.</p>

    <div v-if="isLoading" class="loading_page spinner spinner-primary mr-3"></div>

    <div v-else class="cr-wrap">
      <!-- OPEN state: no shift running -> open a drawer -->
      <div v-if="!open" class="cr-card">
        <div class="cr-card-head cr-grey">Drawer is closed</div>
        <div class="cr-body">
          <label class="cr-label">Opening cash (cash in the drawer now)</label>
          <div class="cr-inline">
            <span class="cr-cur">{{ cur }}</span>
            <input type="number" class="form-control cr-input" v-model.number="openingCash" placeholder="0" />
            <button class="btn btn-success" @click="openDrawer" :disabled="busy">Open drawer</button>
          </div>
        </div>
      </div>

      <!-- OPEN shift -> show live totals + close form -->
      <div v-else class="cr-card">
        <div class="cr-card-head cr-green">Drawer open <small>since {{ fmtTime(shift.opened_at) }}</small></div>
        <div class="cr-body">
          <div class="cr-stats">
            <div class="cr-stat"><span>Opening cash</span><strong>{{ cur }} {{ fmt(shift.opening_cash) }}</strong></div>
            <div class="cr-stat"><span>Cash sales this shift</span><strong>{{ cur }} {{ fmt(shift.cash_sales) }}</strong></div>
            <div class="cr-stat cr-stat-hi"><span>Expected in drawer</span><strong>{{ cur }} {{ fmt(shift.expected_cash) }}</strong></div>
          </div>

          <hr />
          <label class="cr-label">Count the drawer and enter the amount</label>
          <div class="cr-inline">
            <span class="cr-cur">{{ cur }}</span>
            <input type="number" class="form-control cr-input" v-model.number="countedCash" placeholder="0" />
          </div>
          <div v-if="countedCash !== '' && countedCash !== null" class="cr-preview" :class="previewClass">
            {{ previewLabel }}: <strong>{{ cur }} {{ fmt(Math.abs(previewVariance)) }}</strong>
          </div>
          <input class="form-control cr-note" v-model="note" placeholder="Note (optional) — reason for difference" />
          <button class="btn btn-danger mt-2" @click="closeDrawer" :disabled="busy || countedCash === '' || countedCash === null">Close drawer</button>
        </div>
      </div>

      <!-- Last close result -->
      <div v-if="result" class="cr-result" :class="result.variance === 0 ? 'cr-ok' : (result.variance < 0 ? 'cr-short' : 'cr-over')">
        <div class="cr-result-title">
          <span v-if="result.variance === 0">✅ Drawer balanced</span>
          <span v-else-if="result.variance < 0">⚠️ Cash short</span>
          <span v-else>⬆️ Cash over</span>
        </div>
        <div class="cr-result-row">Expected {{ cur }} {{ fmt(result.expected_cash) }} · Counted {{ cur }} {{ fmt(result.counted_cash) }} ·
          <strong>{{ result.variance < 0 ? '−' : (result.variance > 0 ? '+' : '') }}{{ cur }} {{ fmt(Math.abs(result.variance)) }}</strong>
        </div>
      </div>

      <!-- History -->
      <div class="cr-card">
        <div class="cr-card-head cr-grey">Recent shifts</div>
        <div class="cr-body">
          <div v-if="!history.length" class="text-muted text-center py-3">No closed shifts yet.</div>
          <table v-else class="table table-sm cr-table">
            <thead><tr><th>Closed</th><th>Cashier</th><th class="text-right">Expected</th><th class="text-right">Counted</th><th class="text-right">Difference</th></tr></thead>
            <tbody>
              <tr v-for="s in history" :key="s.id">
                <td>{{ fmtTime(s.closed_at) }}</td>
                <td>{{ s.cashier || '—' }}</td>
                <td class="text-right">{{ cur }} {{ fmt(s.expected_cash) }}</td>
                <td class="text-right">{{ cur }} {{ fmt(s.counted_cash) }}</td>
                <td class="text-right" :class="s.variance < 0 ? 'cr-short-txt' : (s.variance > 0 ? 'cr-over-txt' : '')">
                  {{ s.variance < 0 ? '−' : (s.variance > 0 ? '+' : '') }}{{ cur }} {{ fmt(Math.abs(s.variance)) }}
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>
    </div>
  </div>
</template>

<script>
import { mapGetters } from "vuex";

export default {
  metaInfo: { title: "Cash Register" },
  data() {
    return {
      isLoading: true,
      busy: false,
      open: false,
      shift: { opened_at: "", opening_cash: 0, cash_sales: 0, expected_cash: 0 },
      openingCash: "",
      countedCash: "",
      note: "",
      result: null,
      history: [],
    };
  },
  computed: {
    ...mapGetters(["currentUser"]),
    cur() { return (this.currentUser && this.currentUser.currency) ? this.currentUser.currency : ""; },
    previewVariance() { return (parseFloat(this.countedCash) || 0) - (parseFloat(this.shift.expected_cash) || 0); },
    previewClass() { return this.previewVariance === 0 ? "cr-ok-txt" : (this.previewVariance < 0 ? "cr-short-txt" : "cr-over-txt"); },
    previewLabel() { return this.previewVariance === 0 ? "Balanced" : (this.previewVariance < 0 ? "Short by" : "Over by"); },
  },
  methods: {
    makeToast(variant, msg, title) {
      this.$root.$bvToast.toast(msg, { title: title, variant: variant, solid: true });
    },
    fmt(n) {
      const v = parseFloat(n) || 0;
      return v.toLocaleString(undefined, { minimumFractionDigits: 0, maximumFractionDigits: 2 });
    },
    fmtTime(t) { return t ? String(t).substring(0, 16).replace("T", " ") : "—"; },
    loadCurrent() {
      this.isLoading = true;
      axios.get("cash_register/current").then(r => {
        this.open = !!r.data.open;
        if (this.open) this.shift = r.data.shift;
      }).catch(() => {}).finally(() => { this.isLoading = false; });
      axios.get("cash_register/history").then(r => { this.history = (r.data && r.data.shifts) ? r.data.shifts : []; }).catch(() => {});
    },
    openDrawer() {
      if (this.openingCash === "" || this.openingCash === null) { this.makeToast("warning", "Enter the opening cash amount.", "Cash register"); return; }
      this.busy = true; this.result = null;
      axios.post("cash_register/open", { opening_cash: parseFloat(this.openingCash) || 0 }).then(() => {
        this.makeToast("success", "Drawer opened.", "Cash register");
        this.openingCash = "";
        this.loadCurrent();
      }).catch(e => {
        this.makeToast("danger", (e.response && e.response.data && e.response.data.message) || "Could not open the drawer.", "Failed");
      }).finally(() => { this.busy = false; });
    },
    closeDrawer() {
      this.busy = true;
      axios.post("cash_register/close", { counted_cash: parseFloat(this.countedCash) || 0, note: this.note }).then(r => {
        this.result = r.data;
        this.countedCash = ""; this.note = "";
        const v = r.data.variance;
        this.makeToast(v === 0 ? "success" : "warning",
          v === 0 ? "Drawer balanced." : ((v < 0 ? "Short" : "Over") + " by " + this.cur + " " + this.fmt(Math.abs(v))),
          "Drawer closed");
        this.loadCurrent();
      }).catch(e => {
        this.makeToast("danger", (e.response && e.response.data && e.response.data.message) || "Could not close the drawer.", "Failed");
      }).finally(() => { this.busy = false; });
    },
  },
  mounted() { this.loadCurrent(); },
};
</script>

<style scoped>
.cr-title { font-size:22px; font-weight:800; color:#2b3a4b; display:flex; align-items:center; gap:10px; margin:0; }
.cr-sub { color:#8a94a6; font-size:13px; margin:4px 0 18px; }
.cr-wrap { max-width:720px; }
.cr-card { background:#fff; border-radius:12px; box-shadow:0 2px 10px rgba(0,0,0,.05); margin-bottom:18px; overflow:hidden; }
.cr-card-head { padding:12px 18px; font-weight:800; color:#fff; font-size:14px; }
.cr-card-head small { font-weight:500; opacity:.85; }
.cr-grey { background:#55617a; }
.cr-green { background:#1e9e5a; }
.cr-body { padding:18px; }
.cr-label { font-size:13px; font-weight:600; color:#55617a; display:block; margin-bottom:6px; }
.cr-inline { display:flex; align-items:center; gap:10px; }
.cr-cur { font-weight:700; color:#55617a; }
.cr-input { max-width:200px; font-size:18px; font-weight:700; }
.cr-stats { display:flex; gap:14px; flex-wrap:wrap; }
.cr-stat { flex:1; min-width:150px; background:#f6f8fb; border-radius:10px; padding:12px 14px; }
.cr-stat span { display:block; font-size:12px; color:#8a94a6; }
.cr-stat strong { font-size:20px; color:#2b3a4b; }
.cr-stat-hi { background:#e4eefb; } .cr-stat-hi strong { color:#2a7ade; }
.cr-preview { margin-top:10px; font-size:15px; }
.cr-note { margin-top:10px; }
.cr-ok-txt { color:#1e9e5a; } .cr-short-txt { color:#e53935; font-weight:700; } .cr-over-txt { color:#d98200; font-weight:700; }
.cr-result { border-radius:12px; padding:16px 18px; margin-bottom:18px; }
.cr-ok { background:#e3f6ec; } .cr-short { background:#fde7e6; } .cr-over { background:#fdf0dc; }
.cr-result-title { font-size:16px; font-weight:800; margin-bottom:4px; }
.cr-table th { font-size:11px; text-transform:uppercase; color:#9aa3b2; }
</style>
