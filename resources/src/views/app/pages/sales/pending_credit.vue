<template>
  <div class="main-content">
    <breadcumb :page="'Pending Credit'" :folder="'Sales'" />

    <div v-if="isLoading" class="loading_page spinner spinner-primary mr-3"></div>

    <div v-else class="card">
      <div class="card-body">
        <!-- Summary header -->
        <div class="pc-head">
          <div class="pc-title"><i class="i-Wallet"></i> Pending Credit (Udhaar)</div>
          <div class="pc-summary" v-if="dues.length">
            <span>{{ dues.length }} customer{{ dues.length === 1 ? '' : 's' }} owe you</span>
            <strong>{{ currency }} {{ formatNumber(duesTotal, 2) }}</strong>
          </div>
          <button class="btn btn-sm btn-outline-secondary" @click="load" :disabled="isLoading">
            <i class="i-Reload"></i> Refresh
          </button>
        </div>

        <!-- Search -->
        <div class="pc-search" v-if="dues.length">
          <input type="text" class="form-control" v-model="search" placeholder="Search by customer name, phone, or invoice #…" />
        </div>

        <!-- Empty state -->
        <div v-if="!dues.length" class="text-center text-muted py-5">
          <i class="i-Checked-User" style="font-size:40px;"></i>
          <p class="mt-2 mb-0">No customer has a pending balance.</p>
        </div>

        <!-- Table -->
        <div v-else class="table-responsive">
          <table class="table table-hover pc-table">
            <thead>
              <tr>
                <th>#</th>
                <th>Customer</th>
                <th>Phone</th>
                <th class="text-center">Pending bills</th>
                <th>Last credit sale</th>
                <th class="text-right">Due</th>
                <th class="text-right">Action</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="(c, i) in filteredDues" :key="c.id">
                <td>{{ i + 1 }}</td>
                <td class="pc-name"><a href="#" class="pc-name-link" @click.prevent="openBills(c)" title="See this customer's credit bills">{{ c.name }}</a></td>
                <td>{{ c.phone || '—' }}</td>
                <td class="text-center">{{ c.pending_count }}</td>
                <td>{{ c.last_sale ? c.last_sale.substring(0, 10) : '—' }}</td>
                <td class="text-right pc-due">{{ currency }} {{ formatNumber(c.due, 2) }}</td>
                <td class="text-right">
                  <router-link class="btn btn-sm btn-outline-primary" to="/app/People/Customers">
                    <i class="i-Money-2"></i> Pay due
                  </router-link>
                </td>
              </tr>
              <tr v-if="!filteredDues.length">
                <td colspan="7" class="text-center text-muted py-3">No customer matches “{{ search }}”.</td>
              </tr>
            </tbody>
            <tfoot v-if="filteredDues.length">
              <tr>
                <td colspan="5" class="text-right"><strong>Total due (shown)</strong></td>
                <td class="text-right pc-due"><strong>{{ currency }} {{ formatNumber(shownTotal, 2) }}</strong></td>
                <td></td>
              </tr>
            </tfoot>
          </table>
        </div>

        <p class="text-muted small mb-0 mt-2">
          Figures are the unpaid balance on completed credit sales. Collect a payment from
          <router-link to="/app/People/Customers">Customers → “Pay due”</router-link>.
        </p>
      </div>
    </div>

    <!-- Per-customer credit bills: the individual unpaid/partial sales behind this customer's due. -->
    <b-modal id="pc_bills" size="lg" hide-footer centered
             :title="'Credit bills — ' + (billModal.client ? billModal.client.name : '')">
      <div v-if="billModal.loading" class="text-center py-4"><div class="spinner spinner-primary mr-3"></div></div>
      <div v-else>
        <div v-if="!billModal.rows.length" class="text-center text-muted py-4">No pending credit bills for this customer.</div>
        <div v-else>
          <div class="pc-bills-head">
            <span>{{ billModal.rows.length }} pending bill{{ billModal.rows.length === 1 ? '' : 's' }}</span>
            <strong>Total due: {{ currency }} {{ formatNumber(billModal.total, 2) }}</strong>
          </div>
          <div class="table-responsive">
            <table class="table table-sm pc-bills-table">
              <thead>
                <tr><th>Invoice #</th><th>Date</th><th class="text-right">Total</th><th class="text-right">Paid</th><th class="text-right">Due</th><th class="text-center">Status</th><th class="text-right">Action</th></tr>
              </thead>
              <tbody>
                <tr v-for="b in billModal.rows" :key="b.id">
                  <td class="pc-inv">{{ b.Ref }}</td>
                  <td>{{ b.date ? String(b.date).substring(0, 10) : '—' }}</td>
                  <td class="text-right">{{ currency }} {{ formatNumber(b.total, 2) }}</td>
                  <td class="text-right">{{ currency }} {{ formatNumber(b.paid, 2) }}</td>
                  <td class="text-right pc-due">{{ currency }} {{ formatNumber(b.due, 2) }}</td>
                  <td class="text-center"><span class="badge" :class="b.status === 'partial' ? 'badge-warning' : 'badge-danger'">{{ b.status }}</span></td>
                  <td class="text-right"><button class="btn btn-sm btn-outline-success" @click="openPay(b)"><i class="i-Money-2"></i> Pay</button></td>
                </tr>
              </tbody>
              <tfoot>
                <tr><td colspan="4" class="text-right"><strong>Total due</strong></td><td class="text-right pc-due"><strong>{{ currency }} {{ formatNumber(billModal.total, 2) }}</strong></td><td colspan="2"></td></tr>
              </tfoot>
            </table>
          </div>
          <div class="text-right mt-2">
            <button class="btn btn-success" @click="openPayAll" :disabled="!billModal.rows.length">
              <i class="i-Money-2"></i> Pay all — {{ currency }} {{ formatNumber(billModal.total, 2) }}
            </button>
          </div>
        </div>
      </div>
    </b-modal>

    <!-- Collect a payment against ONE specific bill, OR the whole due at once (pay-all). -->
    <b-modal id="pc_pay" size="md" hide-footer centered
             :title="pay.mode === 'all' ? ('Pay all bills — ' + (billModal.client ? billModal.client.name : '')) : ('Pay bill — ' + (pay.Ref || ''))">
      <div class="pc-pay-sum">
        <template v-if="pay.mode === 'all'">
          <div><span>Pending bills</span><strong>{{ billModal.rows.length }}</strong></div>
          <div class="due"><span>Total due</span><strong>{{ currency }} {{ formatNumber(pay.due, 2) }}</strong></div>
        </template>
        <template v-else>
          <div><span>Total</span><strong>{{ currency }} {{ formatNumber(pay.total, 2) }}</strong></div>
          <div><span>Paid</span><strong>{{ currency }} {{ formatNumber(pay.paid, 2) }}</strong></div>
          <div class="due"><span>Due</span><strong>{{ currency }} {{ formatNumber(pay.due, 2) }}</strong></div>
        </template>
      </div>
      <p v-if="pay.mode === 'all'" class="text-muted small">Spreads across the {{ billModal.rows.length }} pending bill{{ billModal.rows.length === 1 ? '' : 's' }}, oldest first.</p>
      <div class="form-group">
        <label>Amount to pay</label>
        <div class="pc-pay-amt">
          <input type="number" min="0" :max="pay.due" step="any" class="form-control" v-model.number="pay.amount" @blur="clampPay" />
          <button type="button" class="btn btn-outline-success" @click="pay.amount = pay.due">Full</button>
        </div>
        <small class="text-muted">Remaining after this payment: {{ currency }} {{ formatNumber(Math.max(0, (pay.due || 0) - (parseFloat(pay.amount) || 0)), 2) }}</small>
      </div>
      <div class="form-row">
        <div class="form-group col-6">
          <label>Method</label>
          <select class="form-control" v-model="pay.method">
            <option value="Cash">Cash</option><option value="bank transfer">Bank transfer</option>
            <option value="easypaisa">Easypaisa</option><option value="jazzcash">JazzCash</option><option value="raast">Raast</option><option value="cheque">Cheque</option>
          </select>
        </div>
        <div class="form-group col-6">
          <label>Account (optional)</label>
          <select class="form-control" v-model="pay.account_id">
            <option value="">— none —</option>
            <option v-for="a in accounts" :key="a.id" :value="a.id">{{ a.account_name }}</option>
          </select>
        </div>
      </div>
      <div class="form-group">
        <label>Note (optional)</label>
        <input type="text" class="form-control" v-model="pay.notes" placeholder="Reference / note" />
      </div>
      <div class="text-right">
        <button class="btn btn-outline-secondary mr-2" @click="$bvModal.hide('pc_pay')" :disabled="pay.saving">Cancel</button>
        <button class="btn btn-success" @click="submitPay" :disabled="pay.saving || !(parseFloat(pay.amount) > 0)">
          {{ pay.saving ? 'Saving…' : 'Record payment' }}
        </button>
      </div>
    </b-modal>
  </div>
</template>

<script>
import { mapGetters } from "vuex";

export default {
  metaInfo: { title: "Pending Credit" },
  data() {
    return {
      isLoading: true,
      dues: [],
      search: "",
      billModal: { loading: false, client: null, rows: [], total: 0 },
      accounts: [],
      pay: { mode: "bill", client_id: null, sale_id: null, Ref: "", total: 0, paid: 0, due: 0, amount: 0, method: "Cash", account_id: "", notes: "", saving: false },
    };
  },
  computed: {
    ...mapGetters(["currentUser"]),
    currency() { return (this.currentUser && this.currentUser.currency) ? this.currentUser.currency : ""; },
    duesTotal() { return this.dues.reduce((s, c) => s + (parseFloat(c.due) || 0), 0); },
    filteredDues() {
      const q = (this.search || "").toLowerCase().trim();
      if (!q) return this.dues;
      return this.dues.filter(c =>
        (c.name && c.name.toLowerCase().includes(q)) ||
        (c.phone && String(c.phone).toLowerCase().includes(q)) ||
        (Array.isArray(c.invoices) && c.invoices.some(inv => String(inv).toLowerCase().includes(q)))
      );
    },
    shownTotal() { return this.filteredDues.reduce((s, c) => s + (parseFloat(c.due) || 0), 0); },
  },
  methods: {
    makeToast(variant, msg, title) {
      this.$root.$bvToast.toast(msg, { title: title, variant: variant, solid: true });
    },
    // Local number formatter (matches the other sales pages — not a global helper).
    formatNumber(number, dec) {
      const value = (typeof number === "string" ? number : (number || 0).toString()).split(".");
      if (dec <= 0) return value[0];
      let formated = value[1] || "";
      if (formated.length > dec) return `${value[0]}.${formated.substr(0, dec)}`;
      while (formated.length < dec) formated += "0";
      return `${value[0]}.${formated}`;
    },
    load() {
      this.isLoading = true;
      axios.get("clients_pending_dues").then(r => {
        this.dues = (r.data && r.data.clients) ? r.data.clients : [];
      }).catch(() => {
        this.makeToast("danger", "Could not load pending credit.", "Failed");
      }).finally(() => { this.isLoading = false; });
    },
    // Show the individual credit bills (unpaid/partial sales) behind one customer's due.
    openBills(c) {
      this.billModal = { loading: true, client: c, rows: [], total: 0 };
      this.$bvModal.show("pc_bills");
      axios.get("clients_pending_sales/" + c.id).then(r => {
        const d = r.data || {};
        this.billModal.rows = d.rows || [];
        this.billModal.total = d.total_due || 0;
        if (d.client) this.billModal.client = d.client;
      }).catch(() => {
        this.makeToast("danger", "Could not load this customer's bills.", "Failed");
        this.$bvModal.hide("pc_bills");
      }).finally(() => { this.billModal.loading = false; });
    },
    loadAccounts() {
      axios.get("accounts", { params: { limit: 1000, page: 1 } }).then(r => {
        const d = r.data;
        this.accounts = Array.isArray(d) ? d : (d && d.accounts ? d.accounts : (d && d.data ? d.data : []));
      }).catch(() => { this.accounts = []; });   // optional — payment works without an account
    },
    // Open the per-bill payment popup (amount defaults to this bill's due).
    openPay(b) {
      this.pay = { mode: "bill", client_id: null, sale_id: b.id, Ref: b.Ref, total: b.total, paid: b.paid, due: b.due, amount: b.due, method: "Cash", account_id: "", notes: "", saving: false };
      this.$bvModal.show("pc_pay");
    },
    // Open the pay-all popup: one payment spread across every pending bill (oldest first).
    openPayAll() {
      const cid = this.billModal.client ? this.billModal.client.id : null;
      if (!cid || !this.billModal.rows.length) return;
      const due = this.billModal.total;
      this.pay = { mode: "all", client_id: cid, sale_id: null, Ref: "", total: due, paid: 0, due: due, amount: due, method: "Cash", account_id: "", notes: "", saving: false };
      this.$bvModal.show("pc_pay");
    },
    clampPay() {
      let a = parseFloat(this.pay.amount);
      if (isNaN(a) || a < 0) a = 0;
      if (a > this.pay.due) a = this.pay.due;
      this.pay.amount = a;
    },
    submitPay() {
      const amt = parseFloat(this.pay.amount) || 0;
      if (amt <= 0) return;
      if (amt > this.pay.due + 0.009) {
        this.makeToast("warning", this.pay.mode === "all" ? "Amount can't exceed the total due." : "Amount can't exceed the bill's due.", "Pay");
        return;
      }
      this.pay.saving = true;
      // Pay-all spreads one payment across every pending bill (oldest first); single-bill posts
      // against that one sale. Both reuse the shop's proven payment endpoints.
      const req = this.pay.mode === "all"
        ? axios.post("clients_pay_due", {
            client_id: this.pay.client_id, amount: amt.toFixed(2),
            Reglement: this.pay.method, account_id: this.pay.account_id || null, notes: this.pay.notes || null,
          })
        : axios.post("payment_sale", {
            sale_id: this.pay.sale_id, date: new Date().toISOString().slice(0, 10),
            montant: amt.toFixed(2), received_amount: amt.toFixed(2), change: "0",
            Reglement: this.pay.method, account_id: this.pay.account_id || null, notes: this.pay.notes || null,
          });
      req.then(() => {
        this.makeToast("success", this.pay.mode === "all" ? "Payment recorded across all bills." : ("Payment recorded for " + this.pay.Ref + "."), "Paid");
        this.$bvModal.hide("pc_pay");
        // Refresh this customer's remaining bills + the main dues list.
        const cid = this.billModal.client ? this.billModal.client.id : null;
        if (cid) {
          axios.get("clients_pending_sales/" + cid).then(r => {
            const d = r.data || {};
            this.billModal.rows = d.rows || [];
            this.billModal.total = d.total_due || 0;
            if (!this.billModal.rows.length) this.$bvModal.hide("pc_bills");
          }).catch(() => {});
        }
        this.load();
      }).catch((err) => {
        const msg = (err && err.response && err.response.data && err.response.data.message) || "Could not record the payment.";
        this.makeToast("danger", msg, "Failed");
      }).finally(() => { this.pay.saving = false; });
    },
  },
  mounted() {
    this.load();
    this.loadAccounts();
  },
};
</script>

<style scoped>
.pc-head { display:flex; align-items:center; gap:16px; flex-wrap:wrap; margin-bottom:16px; }
.pc-title { font-size:18px; font-weight:800; color:#2b3a4b; display:flex; align-items:center; gap:8px; }
.pc-summary { display:flex; align-items:center; gap:10px; margin-left:auto; background:rgba(243,156,18,.1); border-radius:8px; padding:8px 14px; font-weight:600; }
.pc-summary strong { font-size:20px; color:#d98200; }
.pc-search { margin-bottom:14px; max-width:360px; }
.pc-table th { font-size:11px; text-transform:uppercase; color:#8a94a6; }
.pc-name { font-weight:600; }
.pc-name-link { color:#5a2ea6; cursor:pointer; text-decoration:none; }
.pc-name-link:hover { text-decoration:underline; }
.pc-due { font-weight:800; color:#d98200; font-variant-numeric:tabular-nums; }
.pc-bills-head { display:flex; justify-content:space-between; align-items:center; margin-bottom:10px; }
.pc-bills-head strong { color:#d98200; font-size:16px; }
.pc-bills-table th { font-size:11px; text-transform:uppercase; color:#8a94a6; }
.pc-inv { font-weight:600; }
.pc-pay-sum { display:flex; gap:10px; margin-bottom:14px; }
.pc-pay-sum > div { flex:1; text-align:center; background:#f6f7fb; border-radius:8px; padding:8px; }
.pc-pay-sum span { display:block; font-size:11px; text-transform:uppercase; color:#8a94a6; }
.pc-pay-sum strong { font-size:16px; }
.pc-pay-sum .due { background:rgba(243,156,18,.12); }
.pc-pay-sum .due strong { color:#d98200; }
.pc-pay-amt { display:flex; gap:8px; }
</style>
