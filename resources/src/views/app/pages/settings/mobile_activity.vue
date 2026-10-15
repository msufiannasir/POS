<template>
  <div class="main-content">
    <breadcumb :page_title="'Mobile Activity'" :folder="'Settings'" />

    <div class="ma-head">
      <div>
        <h1 class="ma-title"><i class="i-Smartphone"></i> Mobile Activity</h1>
        <p class="ma-sub">What each paired phone has done — products added, sales rung up, and items sent to the till.</p>
      </div>
      <button class="btn btn-sm btn-outline-secondary" :disabled="loading" @click="load">
        <i class="i-Reload mr-1"></i> Refresh
      </button>
    </div>

    <div v-if="loading && !loaded" class="ma-empty">Loading…</div>

    <template v-else>
      <!-- Per-device summary cards -->
      <b-row>
        <b-col v-for="d in devices" :key="d.id" md="4" sm="6" class="mb-3">
          <div class="ma-card" :class="{ 'is-revoked': d.status !== 'active' }">
            <div class="ma-card-top">
              <span class="ma-dev"><i class="i-Smartphone"></i> {{ d.label }}</span>
              <span class="ma-badge" :class="d.status === 'active' ? 'on' : 'off'">{{ d.status === 'active' ? 'active' : 'revoked' }}</span>
            </div>
            <div class="ma-stats">
              <div class="ma-stat"><span class="ma-num">{{ d.products }}</span><span class="ma-lbl">Products</span></div>
              <div class="ma-stat"><span class="ma-num">{{ d.sales }}</span><span class="ma-lbl">Sales</span></div>
              <div class="ma-stat"><span class="ma-num">{{ d.scans }}</span><span class="ma-lbl">To till</span></div>
            </div>
            <div class="ma-card-foot">
              <span>Sold: <strong>{{ money(d.sale_total) }}</strong></span>
              <span class="text-muted">last {{ fmt(d.last_seen_at) }}</span>
            </div>
          </div>
        </b-col>
        <b-col v-if="!devices.length" cols="12"><div class="ma-empty">No phones paired yet.</div></b-col>
      </b-row>

      <!-- Activity feed -->
      <b-card class="mt-2" no-body>
        <div class="ma-feed-head">
          <strong>Recent activity</strong>
          <b-form-select v-model="filterType" :options="typeOptions" size="sm" class="ma-filter" />
        </div>
        <div v-if="!filteredFeed.length" class="ma-empty">No activity yet.</div>
        <ul v-else class="ma-feed">
          <li v-for="a in filteredFeed" :key="a.id" class="ma-row">
            <span class="ma-type" :class="'t-' + a.type">{{ typeLabel(a.type) }}</span>
            <span class="ma-main">
              <strong>{{ a.title }}</strong>
              <small v-if="a.detail" class="text-muted"> · {{ a.detail }}</small>
              <small v-if="a.amount && a.type === 'sale'" class="ma-amt"> · {{ money(a.amount) }}</small>
            </span>
            <span class="ma-dev2">{{ a.device_label }}</span>
            <span class="ma-when">{{ fmt(a.created_at) }}</span>
          </li>
        </ul>
      </b-card>
    </template>
  </div>
</template>

<script>
export default {
  metaInfo: { title: "Mobile Activity" },
  data() {
    return {
      loading: false,
      loaded: false,
      devices: [],
      feed: [],
      filterType: "all",
      typeOptions: [
        { value: "all", text: "All activity" },
        { value: "product_add", text: "Products added" },
        { value: "sale", text: "Sales" },
        { value: "scan_add", text: "Sent to till" },
        { value: "scan_remove", text: "Removed from till" },
      ],
    };
  },
  computed: {
    filteredFeed() {
      if (this.filterType === "all") return this.feed;
      return this.feed.filter(a => a.type === this.filterType);
    },
  },
  methods: {
    money(v) { return (parseFloat(v || 0)).toFixed(2); },
    fmt(ts) { if (!ts) return "—"; try { return new Date(ts).toLocaleString(); } catch (e) { return ts; } },
    typeLabel(t) {
      return { product_add: "Added product", sale: "Sale", scan_add: "Sent to till", scan_remove: "Removed" }[t] || t;
    },
    load() {
      this.loading = true;
      axios.get("my/mobile-activity")
        .then(({ data }) => { this.devices = (data && data.devices) || []; this.feed = (data && data.feed) || []; this.loaded = true; })
        .catch(() => { this.$root.$bvToast.toast("Could not load mobile activity.", { title: "Mobile Activity", variant: "warning", solid: true }); })
        .then(() => { this.loading = false; });
    },
  },
  mounted() { this.load(); },
};
</script>

<style scoped>
.ma-head { display: flex; align-items: flex-start; justify-content: space-between; margin-bottom: 16px; gap: 16px; }
.ma-title { font-size: 22px; font-weight: 800; color: #2b3a4b; display: flex; align-items: center; gap: 10px; margin: 0; }
.ma-sub { color: #8a94a6; font-size: 13px; margin: 4px 0 0; }
.ma-empty { color: #8a94a6; font-size: 14px; padding: 18px 4px; }

.ma-card { background: #fff; border-radius: 12px; box-shadow: 0 2px 10px rgba(0,0,0,.05); padding: 16px; height: 100%; border: 1px solid #eef0f4; }
.ma-card.is-revoked { opacity: .7; }
.ma-card-top { display: flex; align-items: center; justify-content: space-between; margin-bottom: 12px; }
.ma-dev { font-weight: 700; color: #2b3a4b; display: inline-flex; align-items: center; gap: 6px; }
.ma-badge { font-size: 11px; font-weight: 700; padding: 3px 9px; border-radius: 999px; }
.ma-badge.on { background: #e3f6ec; color: #1f8a4c; }
.ma-badge.off { background: #f1f1f4; color: #8a8f9c; }
.ma-stats { display: flex; gap: 8px; }
.ma-stat { flex: 1; text-align: center; background: #f6f8fb; border-radius: 10px; padding: 10px 4px; }
.ma-num { display: block; font-size: 22px; font-weight: 800; color: #5b3df5; }
.ma-lbl { font-size: 11px; color: #8a94a6; }
.ma-card-foot { display: flex; align-items: center; justify-content: space-between; margin-top: 12px; font-size: 12px; color: #4b5563; }

.ma-feed-head { display: flex; align-items: center; justify-content: space-between; padding: 14px 16px; border-bottom: 1px solid #eef0f4; }
.ma-filter { max-width: 200px; }
.ma-feed { list-style: none; margin: 0; padding: 0; }
.ma-row { display: flex; align-items: center; gap: 10px; padding: 11px 16px; border-bottom: 1px solid #f3f4f8; font-size: 13px; }
.ma-row:last-child { border-bottom: 0; }
.ma-type { flex: 0 0 auto; font-size: 11px; font-weight: 700; padding: 3px 9px; border-radius: 6px; white-space: nowrap; }
.ma-type.t-product_add { background: #ede7ff; color: #5b3df5; }
.ma-type.t-sale { background: #e3f6ec; color: #1f8a4c; }
.ma-type.t-scan_add { background: #e4edff; color: #2b5fd0; }
.ma-type.t-scan_remove { background: #fde8e8; color: #c0392b; }
.ma-main { flex: 1 1 auto; min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; color: #2b3a4b; }
.ma-amt { color: #1f8a4c; font-weight: 700; }
.ma-dev2 { flex: 0 0 auto; color: #8a94a6; font-size: 12px; }
.ma-when { flex: 0 0 auto; color: #a0a6b3; font-size: 12px; white-space: nowrap; }
@media (max-width: 576px) { .ma-dev2 { display: none; } }
</style>
