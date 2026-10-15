<template>
  <div class="main-content">
    <div class="breadcrumb">
      <h1>Dashboard <small class="text-muted">· Offline</small></h1>
    </div>

    <div class="qs-sync-bar">
      <span class="qs-net-pill" :class="online ? 'on' : 'off'">
        <i class="i-Wifi"></i> {{ online ? "Online" : "Offline" }}
      </span>
      <span class="text-muted ml-3">Activity saved on this device. The full dashboard returns when you're back online.</span>
      <router-link to="/app/offline/pending" class="btn btn-primary btn-rounded ml-auto">
        <i class="i-Data-Upload"></i> Pending Sync
      </router-link>
    </div>

    <!-- Stat cards -->
    <div class="row">
      <div class="col-md-3 col-sm-6 mb-3">
        <b-card class="qs-stat">
          <div class="qs-stat-label">Today's offline sales</div>
          <div class="qs-stat-value">{{ todaySalesCount }}</div>
          <div class="qs-stat-sub">{{ money(todaySalesTotal) }}</div>
        </b-card>
      </div>
      <div class="col-md-3 col-sm-6 mb-3">
        <b-card class="qs-stat">
          <div class="qs-stat-label">Sales waiting to sync</div>
          <div class="qs-stat-value">{{ salesPending.length }}</div>
          <div class="qs-stat-sub">{{ money(salesPendingTotal) }}</div>
        </b-card>
      </div>
      <div class="col-md-3 col-sm-6 mb-3">
        <b-card class="qs-stat">
          <div class="qs-stat-label">Purchases waiting</div>
          <div class="qs-stat-value">{{ purchasesPending.length }}</div>
          <div class="qs-stat-sub">stock-in</div>
        </b-card>
      </div>
      <div class="col-md-3 col-sm-6 mb-3">
        <b-card class="qs-stat">
          <div class="qs-stat-label">Other transactions waiting</div>
          <div class="qs-stat-value">{{ opsPending.length }}</div>
          <div class="qs-stat-sub">returns, expenses, …</div>
        </b-card>
      </div>
    </div>

    <b-card title="What's waiting to sync">
      <p v-if="!totalPending" class="text-muted mb-0">Nothing is waiting — everything saved on this device is synced.</p>
      <ul v-else class="qs-wait-list mb-2">
        <li v-if="salesPending.length">{{ salesPending.length }} sale(s) — {{ money(salesPendingTotal) }}</li>
        <li v-if="purchasesPending.length">{{ purchasesPending.length }} purchase(s)</li>
        <li v-for="(n, e) in opsByEntity" :key="e">{{ n }} {{ entityLabel(e) }}</li>
      </ul>
      <span class="text-muted">Invoice numbers ready for offline sales: <strong>{{ numbersRemaining }}</strong></span>
    </b-card>

    <b-card class="mt-3" title="Quick actions">
      <router-link to="/app/sales/sale" class="btn btn-primary btn-rounded"><i class="i-Shopping-Cart"></i> New Sale</router-link>
      <router-link to="/app/offline/pending" class="btn btn-outline-secondary btn-rounded ml-2">Pending Sync</router-link>
    </b-card>
  </div>
</template>

<script>
import offlineDb from "../../../../offline/offlineDb";
import * as numberPool from "../../../../offline/numberPool";

const ENTITY_LABELS = {
  sale_return: "sale return(s)", purchase_return: "purchase return(s)", quotation: "quotation(s)",
  adjustment: "adjustment(s)", transfer: "transfer(s)", expense: "expense(s)", deposit: "deposit(s)",
  sale_payment: "sale payment(s)", purchase_payment: "purchase payment(s)",
  product: "product(s)", client: "customer(s)", supplier: "supplier(s)",
  category: "category(ies)", brand: "brand(s)", unit: "unit(s)",
};

export default {
  metaInfo: { title: "Dashboard · Offline" },
  data() {
    return { salesPending: [], purchasesPending: [], opsPending: [], salesSynced: [], numbersRemaining: 0 };
  },
  computed: {
    online() { return this.$store.getters["offline/isOnline"]; },
    salesPendingTotal() { return this.salesPending.reduce((s, x) => s + (parseFloat(x.GrandTotal) || 0), 0); },
    totalPending() { return this.salesPending.length + this.purchasesPending.length + this.opsPending.length; },
    opsByEntity() {
      const out = {};
      this.opsPending.forEach((o) => { out[o.entity] = (out[o.entity] || 0) + 1; });
      return out;
    },
    // "Today" = sales saved offline today (pending OR already synced today).
    todaySales() {
      const today = new Date().toDateString();
      const isToday = (ms) => { try { return new Date(ms).toDateString() === today; } catch (e) { return false; } };
      const p = this.salesPending.filter((s) => isToday(s.offline_saved_at));
      const s = this.salesSynced.filter((x) => isToday(x.offline_saved_at || x.synced_at));
      return p.concat(s);
    },
    todaySalesCount() { return this.todaySales.length; },
    todaySalesTotal() { return this.todaySales.reduce((s, x) => s + (parseFloat(x.GrandTotal) || 0), 0); },
  },
  mounted() {
    this.refresh();
    this.$store.dispatch("offline/refreshMeta");
  },
  methods: {
    refresh() {
      offlineDb.getAll("outbox").then((r) => { this.salesPending = r || []; });
      offlineDb.getAll("purchase_outbox").then((r) => { this.purchasesPending = r || []; });
      offlineDb.getAll("op_outbox").then((r) => { this.opsPending = r || []; });
      offlineDb.getAll("synced").then((r) => { this.salesSynced = r || []; });
      numberPool.remaining().then((n) => { this.numbersRemaining = n; }).catch(() => {});
    },
    entityLabel(e) { return ENTITY_LABELS[e] || e; },
    money(v) { return (parseFloat(v) || 0).toFixed(2); },
  },
};
</script>

<style scoped>
.qs-sync-bar { display:flex; align-items:center; background:#fff; border-radius:12px; padding:12px 16px; margin-bottom:16px; box-shadow:0 4px 14px rgba(20,20,43,.05); }
.qs-net-pill { display:inline-flex; align-items:center; gap:6px; padding:5px 12px; border-radius:40px; font-weight:700; font-size:13px; }
.qs-net-pill.on  { background:#e7f8ee; color:#1e9e57; }
.qs-net-pill.off { background:#fff4e5; color:#b25a00; }
.qs-stat { text-align:center; }
.qs-stat-label { color:#6b7280; font-size:13px; }
.qs-stat-value { font-size:32px; font-weight:800; line-height:1.1; margin:4px 0; }
.qs-stat-sub { color:#9ca3af; font-size:12px; }
.qs-wait-list { padding-left:18px; }
.qs-wait-list li { margin-bottom:4px; }
</style>
