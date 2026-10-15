<template>
  <div class="main-content">
    <breadcumb :page="'Shop Audit'" :folder="'Reports'" />

    <div v-if="isLoading" class="loading_page spinner spinner-primary mr-3"></div>

    <div v-else>
      <!-- ============ NEW AUDIT ============ -->
      <div class="card mb-4">
        <div class="card-body">
          <div class="sa-head">
            <div class="sa-title"><i class="i-Clipboard-3"></i> Run a Shop Audit</div>
            <div class="sa-controls">
              <label>Period (days)
                <input type="number" min="1" class="sa-in" v-model.number="form.period_days" />
              </label>
              <label>Big discount ≥ (%)
                <input type="number" min="1" class="sa-in" v-model.number="form.discount_threshold" />
              </label>
              <label>Slow stock after (days)
                <input type="number" min="1" class="sa-in" v-model.number="form.slow_days" />
              </label>
              <button class="btn btn-primary btn-sm" @click="gather" :disabled="gathering">
                <i class="i-Reload"></i> {{ metrics ? 'Recalculate' : 'Gather data' }}
              </button>
            </div>
          </div>

          <div v-if="gathering" class="text-muted py-3">Gathering shop data…</div>

          <template v-if="metrics && !gathering">
            <!-- metric cards -->
            <div class="sa-cards">
              <div class="sa-card"><span class="sa-k">Customer dues</span><span class="sa-v" :class="{bad: metrics.customer_dues>0}">{{ currency }} {{ money(metrics.customer_dues) }}</span></div>
              <div class="sa-card"><span class="sa-k">Supplier payables</span><span class="sa-v" :class="{bad: metrics.supplier_payables>0}">{{ currency }} {{ money(metrics.supplier_payables) }}</span></div>
              <div class="sa-card"><span class="sa-k">Big discounts ({{ form.discount_threshold }}%+)</span><span class="sa-v" :class="{bad: metrics.big_discount_count>0}">{{ metrics.big_discount_count }} bills · {{ currency }} {{ money(metrics.big_discount_total) }}</span></div>
              <div class="sa-card"><span class="sa-k">Low stock items</span><span class="sa-v" :class="{bad: metrics.low_stock_count>0}">{{ metrics.low_stock_count }}</span></div>
              <div class="sa-card"><span class="sa-k">Slow / dead stock</span><span class="sa-v" :class="{bad: metrics.slow_stock_count>0}">{{ metrics.slow_stock_count }}</span></div>
              <div class="sa-card"><span class="sa-k">Staff actions (period)</span><span class="sa-v">{{ metrics.staff_actions_count }}<span v-if="metrics.sensitive_actions>0" class="badge badge-warning ml-1">{{ metrics.sensitive_actions }} flagged</span></span></div>
              <div class="sa-card"><span class="sa-k">Sales in period</span><span class="sa-v">{{ currency }} {{ money(metrics.sales_total) }}</span></div>
              <div class="sa-card"><span class="sa-k">Expected cash (last shift)</span><span class="sa-v">{{ metrics.expected_cash === null ? '—' : currency + ' ' + money(metrics.expected_cash) }}</span></div>
            </div>

            <!-- cash count + notes -->
            <div class="row mt-3">
              <div class="col-md-4">
                <div class="form-group">
                  <label>Counted cash in drawer</label>
                  <input type="number" class="form-control" v-model.number="form.counted_cash" placeholder="Count the drawer and enter the amount" />
                  <small v-if="cashDiffPreview !== null"
                         :class="Math.abs(cashDiffPreview) < 1 ? 'text-success' : 'text-danger'">
                    {{ cashDiffPreview === 0 ? 'Balanced' : (cashDiffPreview > 0 ? 'Over by ' : 'Short by ') + currency + ' ' + money(Math.abs(cashDiffPreview)) }}
                  </small>
                  <small v-else class="text-muted">Needs a closed cash shift to compare against.</small>
                </div>
              </div>
              <div class="col-md-8">
                <div class="form-group">
                  <label>Notes</label>
                  <textarea rows="2" class="form-control" v-model="form.notes" placeholder="Anything you noticed during the audit…"></textarea>
                </div>
              </div>
            </div>

            <button class="btn btn-success" @click="save" :disabled="saving">
              <i class="i-Yes"></i> Save Audit
            </button>
          </template>
        </div>
      </div>

      <!-- ============ SAVED AUDITS ============ -->
      <div class="card">
        <div class="card-body">
          <div class="sa-title mb-2"><i class="i-File-Clipboard-File--Text"></i> Saved Audits</div>
          <div v-if="!audits.length" class="text-center text-muted py-4">No audits saved yet. Run your first one above.</div>
          <div v-else class="table-responsive">
            <table class="table table-hover table-sm">
              <thead>
                <tr>
                  <th>Ref</th><th>Date</th><th>By</th><th>Score</th><th>Status</th>
                  <th class="text-right">Dues</th><th class="text-right">Payables</th>
                  <th class="text-center">Low</th><th class="text-center">Slow</th><th class="text-right">Cash diff</th>
                  <th></th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="a in audits" :key="a.id">
                  <td>{{ a.ref }}</td>
                  <td>{{ a.audit_date }}</td>
                  <td>{{ a.by }}</td>
                  <td><span class="sa-score" :class="scoreClass(a.score)">{{ a.score }}</span></td>
                  <td><span class="badge" :class="a.status === 'ok' ? 'badge-success' : 'badge-warning'">{{ a.status === 'ok' ? 'OK' : 'Attention' }}</span></td>
                  <td class="text-right">{{ currency }} {{ money(a.customer_dues) }}</td>
                  <td class="text-right">{{ currency }} {{ money(a.supplier_payables) }}</td>
                  <td class="text-center">{{ a.low_stock_count }}</td>
                  <td class="text-center">{{ a.slow_stock_count }}</td>
                  <td class="text-right">{{ a.cash_diff === null ? '—' : currency + ' ' + money(a.cash_diff) }}</td>
                  <td class="text-right">
                    <a class="btn btn-xs btn-outline-primary" @click="view(a.id)" title="View">View</a>
                    <a class="btn btn-xs btn-outline-danger" @click="remove(a.id)" title="Delete">Delete</a>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
        </div>
      </div>

      <!-- ============ VIEW MODAL ============ -->
      <b-modal v-model="showView" size="lg" :title="viewed ? ('Audit ' + viewed.ref) : 'Audit'" hide-footer>
        <div v-if="viewed">
          <div class="d-flex align-items-center mb-3">
            <span class="sa-score sa-score-lg" :class="scoreClass(viewed.score)">{{ viewed.score }}</span>
            <div class="ml-3">
              <div><strong>{{ viewed.status === 'ok' ? 'Healthy' : 'Needs attention' }}</strong></div>
              <div class="text-muted">{{ viewed.audit_date }} · by {{ viewed.by }} · last {{ viewed.period_days }} days</div>
            </div>
          </div>
          <ul class="sa-detail">
            <li>Customer dues: <b>{{ currency }} {{ money(viewed.customer_dues) }}</b></li>
            <li>Supplier payables: <b>{{ currency }} {{ money(viewed.supplier_payables) }}</b></li>
            <li>Big discounts: <b>{{ viewed.big_discount_count }}</b> bills ({{ currency }} {{ money(viewed.big_discount_total) }})</li>
            <li>Low stock items: <b>{{ viewed.low_stock_count }}</b></li>
            <li>Slow / dead stock: <b>{{ viewed.slow_stock_count }}</b></li>
            <li>Staff actions: <b>{{ viewed.staff_actions_count }}</b></li>
            <li>Cash: counted <b>{{ viewed.counted_cash === null ? '—' : currency + ' ' + money(viewed.counted_cash) }}</b>, expected <b>{{ viewed.expected_cash === null ? '—' : currency + ' ' + money(viewed.expected_cash) }}</b>, diff <b>{{ viewed.cash_diff === null ? '—' : currency + ' ' + money(viewed.cash_diff) }}</b></li>
          </ul>
          <div v-if="viewed.data && viewed.data.flags && viewed.data.flags.length" class="mb-2">
            <span class="badge badge-pill badge-light mr-1" v-for="f in viewed.data.flags" :key="f">⚠ {{ flagLabel(f) }}</span>
          </div>
          <div v-if="viewed.notes" class="alert alert-light"><strong>Notes:</strong> {{ viewed.notes }}</div>
        </div>
      </b-modal>
    </div>
  </div>
</template>

<script>
import { mapGetters } from "vuex";
import NProgress from "nprogress";

export default {
  metaInfo: { title: "Shop Audit" },
  data() {
    return {
      isLoading: true,
      gathering: false,
      saving: false,
      metrics: null,
      audits: [],
      form: { period_days: 30, discount_threshold: 20, slow_days: 30, counted_cash: null, notes: "" },
      showView: false,
      viewed: null,
    };
  },
  computed: {
    ...mapGetters(["currentUser"]),
    currency() { return (this.currentUser && this.currentUser.currency) ? this.currentUser.currency : ""; },
    // Live cash difference preview = counted − expected (needs a shift to compare).
    cashDiffPreview() {
      if (!this.metrics || this.metrics.expected_cash === null) return null;
      if (this.form.counted_cash === null || this.form.counted_cash === "") return null;
      return Math.round(((parseFloat(this.form.counted_cash) || 0) - (parseFloat(this.metrics.expected_cash) || 0)) * 100) / 100;
    },
  },
  methods: {
    makeToast(variant, msg, title) {
      this.$root.$bvToast.toast(msg, { title, variant, solid: true });
    },
    money(n) {
      const v = (parseFloat(n) || 0).toFixed(2).split(".");
      return v[0].replace(/\B(?=(\d{3})+(?!\d))/g, ",") + "." + v[1];
    },
    scoreClass(s) { return s >= 80 ? "sa-green" : (s >= 60 ? "sa-amber" : "sa-red"); },
    flagLabel(f) {
      const m = {
        cash_mismatch: "Cash mismatch", big_discounts: "Big discounts", slow_stock: "Slow/dead stock",
        low_stock: "Low stock", customer_dues: "Customer dues", supplier_payables: "Supplier payables",
        sensitive_activity: "Flagged staff activity",
      };
      return m[f] || f;
    },
    params() {
      return { period_days: this.form.period_days || 30, discount_threshold: this.form.discount_threshold || 20, slow_days: this.form.slow_days || 30 };
    },
    gather() {
      this.gathering = true;
      axios.get("shop_audit/prepare", { params: this.params() })
        .then(r => { this.metrics = r.data.metrics; })
        .catch(() => this.makeToast("danger", "Could not gather shop data.", "Failed"))
        .finally(() => { this.gathering = false; });
    },
    save() {
      this.saving = true;
      NProgress.start();
      const payload = Object.assign({}, this.params(), {
        counted_cash: (this.form.counted_cash === "" ? null : this.form.counted_cash),
        notes: this.form.notes || "",
      });
      axios.post("shop_audit", payload)
        .then(r => {
          this.makeToast("success", "Audit saved — score " + r.data.score + "/100 (" + (r.data.status === "ok" ? "OK" : "Attention") + ").", "Saved");
          this.form.counted_cash = null; this.form.notes = "";
          this.loadList();
        })
        .catch(() => this.makeToast("danger", "Could not save the audit.", "Failed"))
        .finally(() => { this.saving = false; NProgress.done(); });
    },
    loadList() {
      axios.get("shop_audit")
        .then(r => { this.audits = r.data.audits || []; })
        .catch(() => {})
        .finally(() => { this.isLoading = false; });
    },
    view(id) {
      axios.get("shop_audit/" + id)
        .then(r => { this.viewed = r.data.audit; this.showView = true; })
        .catch(() => this.makeToast("danger", "Could not open the audit.", "Failed"));
    },
    remove(id) {
      if (!confirm("Delete this saved audit?")) return;
      axios.delete("shop_audit/" + id)
        .then(() => { this.makeToast("success", "Audit deleted.", "Deleted"); this.loadList(); })
        .catch(() => this.makeToast("danger", "Could not delete.", "Failed"));
    },
  },
  mounted() {
    this.loadList();
  },
};
</script>

<style scoped>
.sa-head { display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:12px; }
.sa-title { font-size:16px; font-weight:700; color:#4b4b63; }
.sa-controls { display:flex; gap:12px; align-items:flex-end; flex-wrap:wrap; }
.sa-controls label { font-size:12px; color:#8a8fa3; display:flex; flex-direction:column; gap:3px; margin:0; }
.sa-in { width:90px; border:1px solid #d5d0ee; border-radius:6px; padding:5px 8px; }
.sa-cards { display:grid; grid-template-columns:repeat(auto-fill, minmax(200px, 1fr)); gap:12px; margin-top:6px; }
.sa-card { border:1px solid #ececf4; border-radius:10px; padding:10px 14px; background:#fbfaff; display:flex; flex-direction:column; gap:4px; }
.sa-k { font-size:11px; letter-spacing:.3px; color:#8a8fa3; font-weight:700; text-transform:uppercase; }
.sa-v { font-size:16px; font-weight:700; color:#3b3b52; }
.sa-v.bad { color:#e0532f; }
.sa-score { display:inline-block; min-width:34px; text-align:center; padding:2px 8px; border-radius:20px; font-weight:800; color:#fff; }
.sa-score-lg { min-width:52px; font-size:22px; padding:8px 12px; }
.sa-green { background:#17a06b; }
.sa-amber { background:#f0a132; }
.sa-red { background:#e0532f; }
.sa-detail { list-style:none; padding:0; }
.sa-detail li { padding:5px 0; border-bottom:1px dashed #eee; }
.btn-xs { padding:2px 8px; font-size:11px; margin-left:4px; }
</style>
