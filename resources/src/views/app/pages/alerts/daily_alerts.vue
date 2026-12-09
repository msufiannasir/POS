<template>
  <div class="main-content">
    <breadcumb :page="'Daily Alerts'" :folder="'Dashboard'" />

    <div class="da-head">
      <div>
        <h1 class="da-title"><i class="i-Bell"></i> Daily Alerts</h1>
        <p class="da-sub">What you need to know today — {{ today }}</p>
      </div>
      <button class="btn btn-outline-primary btn-sm" @click="load" :disabled="isLoading">
        <i class="i-Reload"></i> Refresh
      </button>
    </div>

    <div v-if="isLoading" class="loading_page spinner spinner-primary mr-3"></div>

    <div v-else>

      <!-- Yesterday's sale banner -->
      <div class="da-banner">
        <div class="da-banner-cell">
          <div class="da-banner-label"><i class="i-Calendar"></i> Yesterday's sale <small>({{ yesterday_sale.date }})</small></div>
          <div class="da-banner-amt">{{ cur }} {{ fmt(yesterday_sale.total) }}</div>
          <div class="da-banner-sub">{{ yesterday_sale.bills }} bill{{ yesterday_sale.bills === 1 ? '' : 's' }}</div>
        </div>
        <div class="da-banner-divider"></div>
        <div class="da-banner-cell">
          <div class="da-banner-label">Today so far</div>
          <div class="da-banner-amt da-banner-amt2">{{ cur }} {{ fmt(yesterday_sale.today_total) }}</div>
          <div class="da-banner-sub">{{ yesterday_sale.today_bills }} bill{{ yesterday_sale.today_bills === 1 ? '' : 's' }}</div>
        </div>
      </div>

      <!-- Sales channels & phone activity: where sales came from (site till vs phones) + what the
           phones scanned to the till. Numbers are TODAY, with the last 7 days shown in grey. -->
      <div class="da-channels">
        <div class="da-ch-cell">
          <div class="da-ch-label"><i class="i-Shop"></i> Site bill sales</div>
          <div class="da-ch-amt">{{ cur }} {{ fmt(mobile_activity.site_sales.today.total) }}</div>
          <div class="da-ch-sub">{{ mobile_activity.site_sales.today.count }} bill{{ mobile_activity.site_sales.today.count === 1 ? '' : 's' }} today · {{ mobile_activity.site_sales.week.count }} in 7 days</div>
        </div>
        <div class="da-ch-cell">
          <div class="da-ch-label"><i class="i-Smartphone-4"></i> Mobile “Sell here” sales</div>
          <div class="da-ch-amt da-ch-blue">{{ cur }} {{ fmt(mobile_activity.mobile_sales.today.total) }}</div>
          <div class="da-ch-sub">{{ mobile_activity.mobile_sales.today.count }} sale{{ mobile_activity.mobile_sales.today.count === 1 ? '' : 's' }} today · {{ mobile_activity.mobile_sales.week.count }} in 7 days</div>
        </div>
        <div class="da-ch-cell">
          <div class="da-ch-label"><i class="i-Bar-Code"></i> Scanned from phones</div>
          <div class="da-ch-amt da-ch-amt-sm">{{ mobile_activity.scan_items.today }} item{{ mobile_activity.scan_items.today === 1 ? '' : 's' }} · {{ mobile_activity.scan_bills.today }} bill{{ mobile_activity.scan_bills.today === 1 ? '' : 's' }}</div>
          <div class="da-ch-sub">sent to the till today · 7d: {{ mobile_activity.scan_items.week }} items · {{ mobile_activity.scan_bills.week }} bills</div>
        </div>
        <div class="da-ch-cell">
          <div class="da-ch-label"><i class="i-Receipt-4"></i> All sales (both)</div>
          <div class="da-ch-amt da-ch-grey">{{ cur }} {{ fmt(mobile_activity.total_sales.today.total) }}</div>
          <div class="da-ch-sub">{{ mobile_activity.total_sales.today.count }} bill{{ mobile_activity.total_sales.today.count === 1 ? '' : 's' }} today · {{ mobile_activity.total_sales.week.count }} in 7 days</div>
        </div>
      </div>

      <div class="da-grid">

      <!-- 1. Reorder today -->
      <div class="da-card da-red">
        <div class="da-card-head">
          <span class="da-ico"><i class="i-Shopping-Cart"></i></span>
          <div>
            <div class="da-card-title">Reorder today</div>
            <div class="da-card-sub">At / below reorder level</div>
          </div>
          <div class="da-count">{{ reorder.count }}</div>
        </div>
        <div v-if="reorder.out_count" class="da-pill da-pill-danger">{{ reorder.out_count }} out of stock</div>
        <div v-if="!reorder.items.length" class="da-empty">All items are above their reorder level. ✅</div>
        <div v-else class="da-scroll">
          <table class="da-table">
            <thead><tr><th>Product</th><th class="text-right">On hand</th><th class="text-right">Level</th><th class="text-right">Order</th></tr></thead>
            <tbody>
              <tr v-for="p in reorder.items" :key="p.id">
                <td><span class="da-name">{{ p.name }}</span><small class="da-code">{{ p.code }}</small></td>
                <td class="text-right" :class="{ 'da-zero': p.out }">{{ fmt(p.qte) }}</td>
                <td class="text-right">{{ fmt(p.alert) }}</td>
                <td class="text-right da-strong">{{ p.suggested }}</td>
              </tr>
            </tbody>
          </table>
        </div>
        <div v-if="reorder.count > reorder.items.length" class="da-more">Showing {{ reorder.items.length }} of {{ reorder.count }}.</div>
        <router-link v-if="reorder.count" class="da-link" to="/app/reorder_suggestions">See all / create reorder PO →</router-link>
      </div>

      <!-- 2. Customer dues -->
      <div class="da-card da-amber">
        <div class="da-card-head">
          <span class="da-ico"><i class="i-Wallet"></i></span>
          <div>
            <div class="da-card-title">Customer dues (udhaar)</div>
            <div class="da-card-sub">{{ cur }} {{ fmt(dues.total_due) }} outstanding</div>
          </div>
          <div class="da-count">{{ dues.count }}</div>
        </div>
        <div v-if="!dues.customers.length" class="da-empty">No customer owes you. ✅</div>
        <table v-else class="da-table">
          <thead><tr><th>Customer</th><th class="text-center">Bills</th><th class="text-right">Due</th></tr></thead>
          <tbody>
            <tr v-for="c in dues.customers" :key="c.id">
              <td><span class="da-name">{{ c.name }}</span><small class="da-code">{{ c.phone || '—' }}</small></td>
              <td class="text-center">{{ c.pending_count }}</td>
              <td class="text-right da-strong da-amber-txt">{{ cur }} {{ fmt(c.due) }}</td>
            </tr>
          </tbody>
        </table>
        <router-link v-if="dues.count" class="da-link" to="/app/sales/pending_credit">See all / collect →</router-link>
      </div>

      <!-- 3. Discount outliers -->
      <div class="da-card da-purple">
        <div class="da-card-head">
          <span class="da-ico"><i class="i-Tag"></i></span>
          <div>
            <div class="da-card-title">Big discounts</div>
            <div class="da-card-sub">Over {{ discount_outliers.threshold_pct }}% · last {{ discount_outliers.window_days }} days</div>
          </div>
          <div class="da-count">{{ discount_outliers.count }}</div>
        </div>
        <div v-if="!discount_outliers.sales.length" class="da-empty">No unusually large discounts. ✅</div>
        <table v-else class="da-table">
          <thead><tr><th>Invoice</th><th>By</th><th class="text-right">Disc %</th><th class="text-right">Total</th></tr></thead>
          <tbody>
            <tr v-for="s in discount_outliers.sales" :key="s.id">
              <td><span class="da-name">{{ s.ref }}</span><small class="da-code">{{ s.client }}</small></td>
              <td>{{ s.cashier }}</td>
              <td class="text-right da-strong da-purple-txt">{{ fmt(s.pct) }}%</td>
              <td class="text-right">{{ cur }} {{ fmt(s.grand) }}</td>
            </tr>
          </tbody>
        </table>
      </div>

      <!-- 5. Top profit -->
      <div class="da-card da-green">
        <div class="da-card-head">
          <span class="da-ico"><i class="i-Financial"></i></span>
          <div>
            <div class="da-card-title">Top profit</div>
            <div class="da-card-sub">Last {{ top_profit.window_days }} days · {{ cur }} {{ fmt(top_profit.total_profit) }} total</div>
          </div>
          <div class="da-count">{{ top_profit.count }}</div>
        </div>
        <div v-if="!top_profit.products.length" class="da-empty">No sales yet to measure profit.</div>
        <table v-else class="da-table">
          <thead><tr><th>Product</th><th class="text-right">Sold</th><th class="text-right">Revenue</th><th class="text-right">Profit</th></tr></thead>
          <tbody>
            <tr v-for="p in top_profit.products" :key="p.id">
              <td><span class="da-name">{{ p.name }}</span><small class="da-code">{{ p.code }}</small></td>
              <td class="text-right">{{ fmt(p.qty) }}</td>
              <td class="text-right">{{ cur }} {{ fmt(p.revenue) }}</td>
              <td class="text-right da-strong da-green-txt">{{ cur }} {{ fmt(p.profit) }}</td>
            </tr>
          </tbody>
        </table>
      </div>

      <!-- 6. Unusual returns -->
      <div class="da-card da-red">
        <div class="da-card-head">
          <span class="da-ico"><i class="i-Back"></i></span>
          <div>
            <div class="da-card-title">Returns</div>
            <div class="da-card-sub">Last {{ unusual_returns.window_days }} days · {{ cur }} {{ fmt(unusual_returns.total) }} returned</div>
          </div>
          <div class="da-count">{{ unusual_returns.count }}</div>
        </div>
        <div v-if="!unusual_returns.returns.length" class="da-empty">No returns in this period. ✅</div>
        <table v-else class="da-table">
          <thead><tr><th>Return</th><th>By</th><th class="text-right">Amount</th></tr></thead>
          <tbody>
            <tr v-for="r in unusual_returns.returns" :key="r.id">
              <td><span class="da-name">{{ r.ref }}</span><small class="da-code">{{ r.client }} · {{ r.date ? String(r.date).substring(0,10) : '' }}</small></td>
              <td>{{ r.cashier }}</td>
              <td class="text-right da-strong da-zero">{{ cur }} {{ fmt(r.amount) }}</td>
            </tr>
          </tbody>
        </table>
      </div>

      <!-- 7. Cash mismatch -->
      <div class="da-card da-amber">
        <div class="da-card-head">
          <span class="da-ico"><i class="i-Money-2"></i></span>
          <div>
            <div class="da-card-title">Cash mismatch</div>
            <div class="da-card-sub">Closed drawers · last {{ cash_mismatch.window_days }} days</div>
          </div>
          <div class="da-count">{{ cash_mismatch.count }}</div>
        </div>
        <div v-if="!cash_mismatch.shifts.length" class="da-empty">No cash gaps — drawers balanced. ✅</div>
        <table v-else class="da-table">
          <thead><tr><th>Closed</th><th>By</th><th class="text-right">Expected</th><th class="text-right">Diff</th></tr></thead>
          <tbody>
            <tr v-for="s in cash_mismatch.shifts" :key="s.id">
              <td><span class="da-name">{{ s.closed_at ? String(s.closed_at).substring(0,10) : '' }}</span></td>
              <td>{{ s.cashier }}</td>
              <td class="text-right">{{ cur }} {{ fmt(s.expected) }}</td>
              <td class="text-right da-strong" :class="s.variance < 0 ? 'da-zero' : 'da-amber-txt'">{{ s.variance < 0 ? '−' : '+' }}{{ cur }} {{ fmt(Math.abs(s.variance)) }}</td>
            </tr>
          </tbody>
        </table>
        <router-link class="da-link" to="/app/cash_register">Open / close drawer →</router-link>
      </div>

      <!-- 8. Staff activity -->
      <div class="da-card da-purple">
        <div class="da-card-head">
          <span class="da-ico"><i class="i-Administrator"></i></span>
          <div>
            <div class="da-card-title">Staff activity</div>
            <div class="da-card-sub">{{ staff_activity.count }} important action{{ staff_activity.count === 1 ? '' : 's' }} · last {{ staff_activity.window_days }} days</div>
          </div>
          <div class="da-count">{{ staff_activity.users }}</div>
        </div>
        <div v-if="!staff_activity.by_user.length" class="da-empty">Nothing unusual by staff. ✅</div>
        <table v-else class="da-table">
          <thead><tr><th>Staff member</th><th class="text-center">Actions</th><th>What they did</th></tr></thead>
          <tbody>
            <tr v-for="u in staff_activity.by_user" :key="u.user_id">
              <td><router-link class="da-userlink" :to="{ path: '/app/activity_log', query: { user: u.user_id, uname: u.user } }">{{ u.user }}</router-link></td>
              <td class="text-center da-strong da-purple-txt">{{ u.total }}</td>
              <td class="da-code">{{ u.summary }}</td>
            </tr>
          </tbody>
        </table>
        <router-link class="da-link da-link-purple" to="/app/activity_log">See full activity log →</router-link>
      </div>

      <!-- 8b. Stock changes by staff — who edited a product's quantity (set/add stock).
           Shown only when the backend supplies rows (keeps it hidden until that feature ships). -->
      <div v-if="stock_changes.rows.length" class="da-card da-amber">
        <div class="da-card-head">
          <span class="da-ico"><i class="i-Pen-5"></i></span>
          <div>
            <div class="da-card-title">Stock changes by staff</div>
            <div class="da-card-sub">Who changed a product's quantity · last {{ stock_changes.window_days }} days</div>
          </div>
          <div class="da-count">{{ stock_changes.count }}</div>
        </div>
        <div v-if="!stock_changes.rows.length" class="da-empty">No stock edits by staff. ✅</div>
        <table v-else class="da-table">
          <thead><tr><th>Staff</th><th>Change</th><th class="text-right">Diff</th><th>When</th></tr></thead>
          <tbody>
            <tr v-for="(s, i) in stock_changes.rows" :key="i">
              <td class="da-strong">{{ s.user }}</td>
              <td class="da-code">{{ s.description }}</td>
              <td class="text-right da-strong" :class="(s.delta || 0) < 0 ? 'da-zero' : 'da-amber-txt'">
                {{ (s.delta || 0) < 0 ? '−' : '+' }}{{ fmt(Math.abs(s.delta || 0)) }}
              </td>
              <td class="da-code">{{ whenShort(s.when) }}</td>
            </tr>
          </tbody>
        </table>
        <router-link class="da-link" to="/app/activity_log">See full activity log →</router-link>
      </div>

      <!-- 9. Stock mismatch -->
      <div class="da-card da-red">
        <div class="da-card-head">
          <span class="da-ico"><i class="i-Check-2"></i></span>
          <div>
            <div class="da-card-title">Stock mismatch</div>
            <div class="da-card-sub">Counted vs system · last {{ stock_mismatch.window_days }} days</div>
          </div>
          <div class="da-count">{{ stock_mismatch.count }}</div>
        </div>
        <div v-if="!stock_mismatch.items.length" class="da-empty">No stock differences found. ✅</div>
        <table v-else class="da-table">
          <thead><tr><th>Product</th><th class="text-right">System</th><th class="text-right">Counted</th><th class="text-right">Diff</th></tr></thead>
          <tbody>
            <tr v-for="s in stock_mismatch.items" :key="s.id">
              <td><span class="da-name">{{ s.product }}</span><small class="da-code">{{ s.code }}</small></td>
              <td class="text-right">{{ fmt(s.system) }}</td>
              <td class="text-right">{{ fmt(s.counted) }}</td>
              <td class="text-right da-strong" :class="s.variance < 0 ? 'da-zero' : 'da-amber-txt'">{{ s.variance < 0 ? '−' : '+' }}{{ fmt(Math.abs(s.variance)) }}</td>
            </tr>
          </tbody>
        </table>
        <router-link class="da-link" to="/app/stock_count">Do a physical count →</router-link>
      </div>

      <!-- 4. Slow movers -->
      <div class="da-card da-blue">
        <div class="da-card-head">
          <span class="da-ico"><i class="i-Box-Close"></i></span>
          <div>
            <div class="da-card-title">Slow / dead stock</div>
            <div class="da-card-sub">Not sold in {{ slow_movers.days }} days · {{ cur }} {{ fmt(slow_movers.value) }} tied up</div>
          </div>
          <div class="da-count">{{ slow_movers.count }}</div>
        </div>
        <div v-if="!slow_movers.products.length" class="da-empty">Everything is moving. ✅</div>
        <table v-else class="da-table">
          <thead><tr><th>Product</th><th class="text-right">Qty</th><th>Last sold</th><th class="text-right">Value</th></tr></thead>
          <tbody>
            <tr v-for="p in slow_movers.products" :key="p.id">
              <td><span class="da-name">{{ p.name }}</span><small class="da-code">{{ p.code }}</small></td>
              <td class="text-right">{{ fmt(p.qte) }}</td>
              <td><span v-if="p.last_sold">{{ String(p.last_sold).substring(0,10) }}</span><span v-else class="da-never">never</span></td>
              <td class="text-right da-strong da-blue-txt">{{ cur }} {{ fmt(p.stock_value) }}</td>
            </tr>
          </tbody>
        </table>
      </div>

      </div>
    </div>

    <p class="text-muted small mt-2">Daily Alerts (plane1.md). Next: cash-drawer check &amp; staff-activity log.</p>
  </div>
</template>

<script>
import { mapGetters } from "vuex";

export default {
  metaInfo: { title: "Daily Alerts" },
  data() {
    return {
      isLoading: true,
      yesterday_sale: { date: "", total: 0, bills: 0, today_total: 0, today_bills: 0 },
      reorder: { count: 0, out_count: 0, items: [] },
      dues: { count: 0, total_due: 0, customers: [] },
      top_profit: { count: 0, window_days: 30, total_profit: 0, products: [] },
      discount_outliers: { count: 0, threshold_pct: 15, window_days: 30, sales: [] },
      unusual_returns: { count: 0, window_days: 30, total: 0, returns: [] },
      cash_mismatch: { count: 0, window_days: 7, shortage: 0, shifts: [] },
      staff_activity: { count: 0, users: 0, window_days: 7, by_user: [] },
      stock_changes: { count: 0, window_days: 7, rows: [] },
      stock_mismatch: { count: 0, window_days: 7, items: [] },
      slow_movers: { count: 0, days: 30, value: 0, products: [] },
      mobile_activity: {
        enabled: false,
        scan_items:   { today: 0, week: 0 },
        scan_bills:   { today: 0, week: 0 },
        mobile_sales: { today: { count: 0, total: 0 }, week: { count: 0, total: 0 } },
        site_sales:   { today: { count: 0, total: 0 }, week: { count: 0, total: 0 } },
        total_sales:  { today: { count: 0, total: 0 }, week: { count: 0, total: 0 } },
      },
    };
  },
  computed: {
    ...mapGetters(["currentUser"]),
    cur() { return (this.currentUser && this.currentUser.currency) ? this.currentUser.currency : ""; },
    today() {
      const d = new Date();
      return d.getFullYear() + "-" + String(d.getMonth() + 1).padStart(2, "0") + "-" + String(d.getDate()).padStart(2, "0");
    },
  },
  methods: {
    makeToast(variant, msg, title) {
      this.$root.$bvToast.toast(msg, { title: title, variant: variant, solid: true });
    },
    // Compact number formatter (thousands separators, trims trailing .00).
    fmt(n) {
      const v = parseFloat(n) || 0;
      return v.toLocaleString(undefined, { minimumFractionDigits: 0, maximumFractionDigits: 2 });
    },
    // Short "when" for the stock-changes card (e.g. "Dec 1, 14:30").
    whenShort(s) {
      if (!s) return "";
      const d = new Date(String(s).replace(" ", "T"));
      if (isNaN(d.getTime())) return String(s);
      return d.toLocaleString(undefined, { month: "short", day: "numeric", hour: "2-digit", minute: "2-digit" });
    },
    actLabel(a) {
      const m = { "sale.delete": "Deleted sale", "discount.large": "Big discount", "customer.delete": "Deleted customer" };
      return m[a] || a;
    },
    actBadge(a) {
      if (a === "sale.delete") return "da-b-red";
      if (a === "discount.large") return "da-b-purple";
      if (a === "customer.delete") return "da-b-amber";
      return "da-b-grey";
    },
    load() {
      this.isLoading = true;
      axios.get("alerts/daily").then(r => {
        const d = r.data || {};
        if (d.yesterday_sale) this.yesterday_sale = d.yesterday_sale;
        if (d.reorder) this.reorder = d.reorder;
        if (d.dues) this.dues = d.dues;
        if (d.top_profit) this.top_profit = d.top_profit;
        if (d.discount_outliers) this.discount_outliers = d.discount_outliers;
        if (d.unusual_returns) this.unusual_returns = d.unusual_returns;
        if (d.cash_mismatch) this.cash_mismatch = d.cash_mismatch;
        if (d.staff_activity) this.staff_activity = d.staff_activity;
        if (d.stock_changes) this.stock_changes = d.stock_changes;
        if (d.stock_mismatch) this.stock_mismatch = d.stock_mismatch;
        if (d.slow_movers) this.slow_movers = d.slow_movers;
        if (d.mobile_activity) this.mobile_activity = d.mobile_activity;
      }).catch(() => {
        this.makeToast("danger", "Could not load daily alerts.", "Failed");
      }).finally(() => { this.isLoading = false; });
    },
  },
  mounted() { this.load(); },
};
</script>

<style scoped>
.da-head { display:flex; align-items:flex-start; justify-content:space-between; margin-bottom:18px; }
.da-title { font-size:22px; font-weight:800; color:#2b3a4b; margin:0; display:flex; align-items:center; gap:10px; }
.da-sub { color:#8a94a6; margin:4px 0 0; font-size:13px; }
.da-banner { display:flex; align-items:center; background:linear-gradient(90deg,#2b3a4b,#3a4d63); color:#fff; border-radius:12px; padding:16px 24px; margin-bottom:18px; box-shadow:0 2px 10px rgba(0,0,0,.08); }
.da-banner-cell { flex:1; }
.da-banner-divider { width:1px; align-self:stretch; background:rgba(255,255,255,.18); margin:0 24px; }
.da-banner-label { font-size:12px; text-transform:uppercase; letter-spacing:.5px; color:#c4ccd8; }
.da-banner-label small { text-transform:none; color:#9aa6b6; }
.da-banner-amt { font-size:30px; font-weight:800; line-height:1.1; }
.da-banner-amt2 { color:#7fd8a6; }
.da-banner-sub { font-size:12px; color:#aeb8c6; margin-top:2px; }
.da-channels { display:grid; grid-template-columns:repeat(4, minmax(0,1fr)); gap:14px; margin-bottom:18px; }
@media (max-width: 1100px){ .da-channels { grid-template-columns:repeat(2, minmax(0,1fr)); } }
@media (max-width: 560px){ .da-channels { grid-template-columns:1fr; } }
.da-ch-cell { background:#fff; border-radius:12px; padding:14px 16px; box-shadow:0 2px 10px rgba(0,0,0,.05); border-left:4px solid #3a4d63; }
.da-ch-label { font-size:12px; text-transform:uppercase; letter-spacing:.4px; color:#8a94a6; display:flex; align-items:center; gap:6px; }
.da-ch-amt { font-size:24px; font-weight:800; line-height:1.15; color:#2b3a4b; margin-top:4px; }
.da-ch-amt-sm { font-size:18px; }
.da-ch-blue { color:#2f74d0; }
.da-ch-grey { color:#5a6475; }
.da-ch-sub { font-size:12px; color:#9aa6b6; margin-top:3px; }
.da-grid { display:grid; grid-template-columns:repeat(2, minmax(0,1fr)); gap:18px; }
@media (max-width: 900px){ .da-grid { grid-template-columns:1fr; } }
.da-card { background:#fff; border-radius:12px; padding:18px; box-shadow:0 2px 10px rgba(0,0,0,.05); border-top:4px solid #ccc; }
.da-red { border-top-color:#e53935; }
.da-amber { border-top-color:#f39c12; }
.da-purple { border-top-color:#8e44ad; }
.da-blue { border-top-color:#2a7ade; }
.da-green { border-top-color:#1e9e5a; }
.da-green .da-ico { background:#e3f6ec; color:#1e9e5a; }
.da-green-txt { color:#1e9e5a; }
.da-card-head { display:flex; align-items:center; gap:12px; margin-bottom:12px; }
.da-ico { width:42px; height:42px; border-radius:10px; display:flex; align-items:center; justify-content:center; font-size:20px; background:#f3f5f9; color:#55617a; }
.da-red .da-ico { background:#fde7e6; color:#e53935; }
.da-amber .da-ico { background:#fdf0dc; color:#d98200; }
.da-purple .da-ico { background:#f0e6f6; color:#8e44ad; }
.da-blue .da-ico { background:#e4eefb; color:#2a7ade; }
.da-card-title { font-size:15px; font-weight:800; color:#2b3a4b; }
.da-card-sub { font-size:12px; color:#8a94a6; }
.da-count { margin-left:auto; font-size:30px; font-weight:800; color:#2b3a4b; line-height:1; }
.da-pill { display:inline-block; font-size:11px; font-weight:700; border-radius:20px; padding:2px 10px; margin-bottom:8px; }
.da-pill-danger { background:#fde7e6; color:#e53935; }
.da-empty { text-align:center; color:#6aa84f; padding:18px 0; font-size:13px; }
.da-scroll { max-height:320px; overflow-y:auto; }
.da-scroll thead th { position:sticky; top:0; background:#fff; z-index:1; }
.da-more { margin-top:8px; font-size:12px; color:#9a9aad; text-align:right; }
.da-table { width:100%; font-size:13px; border-collapse:collapse; }
.da-table th { font-size:10px; text-transform:uppercase; color:#9aa3b2; font-weight:700; padding:4px 6px; border-bottom:1px solid #eef0f4; }
.da-table td { padding:6px; border-bottom:1px solid #f4f6f9; vertical-align:middle; }
.da-name { display:block; font-weight:600; color:#2b3a4b; }
.da-code { color:#9aa3b2; font-size:11px; }
.da-strong { font-weight:800; }
.da-zero { color:#e53935; font-weight:800; }
.da-amber-txt { color:#d98200; }
.da-purple-txt { color:#8e44ad; }
.da-blue-txt { color:#2a7ade; }
.da-never { color:#e53935; font-weight:600; }
.da-link { display:inline-block; margin-top:10px; font-size:13px; font-weight:700; color:#d98200; }
.da-link-purple { color:#8e44ad; }
.da-userlink { font-weight:700; color:#8e44ad; text-decoration:underline; text-underline-offset:2px; cursor:pointer; }
.da-userlink:hover { color:#6c3483; }
.da-badge-sm { font-size:10px; font-weight:700; border-radius:20px; padding:1px 8px; color:#fff; white-space:nowrap; }
.da-b-red { background:#e53935; } .da-b-purple { background:#8e44ad; } .da-b-amber { background:#d98200; } .da-b-grey { background:#8a94a6; }
</style>
