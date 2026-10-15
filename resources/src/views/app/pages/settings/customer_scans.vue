<template>
  <div class="main-content">
    <breadcumb :page_title="'Customer Scans'" :folder="'Settings'" />

    <div class="cs-head">
      <div>
        <h1 class="cs-title"><i class="i-QR-Code"></i> Customer Scans</h1>
        <p class="cs-sub">What customers checked on the price-check QR page — last 30 days. Prices only; no personal data.</p>
      </div>
      <button class="btn btn-sm btn-outline-secondary" :disabled="loading" @click="load">
        <i class="i-Reload mr-1"></i> Refresh
      </button>
    </div>

    <div v-if="loading && !loaded" class="cs-empty">Loading…</div>

    <template v-else>
      <!-- Summary cards -->
      <b-row v-if="summary">
        <b-col md="3" sm="6" class="mb-3"><div class="cs-stat"><span class="cs-num">{{ summary.total }}</span><span class="cs-lbl">Checks (30d)</span></div></b-col>
        <b-col md="3" sm="6" class="mb-3"><div class="cs-stat"><span class="cs-num">{{ summary.today }}</span><span class="cs-lbl">Today</span></div></b-col>
        <b-col md="3" sm="6" class="mb-3"><div class="cs-stat"><span class="cs-num">{{ summary.sessions }}</span><span class="cs-lbl">Customers (devices)</span></div></b-col>
        <b-col md="3" sm="6" class="mb-3"><div class="cs-stat"><span class="cs-num cs-warn">{{ summary.not_found }}</span><span class="cs-lbl">Not in stock</span></div></b-col>
      </b-row>

      <b-row>
        <!-- Most-checked products -->
        <b-col lg="6" class="mb-3">
          <b-card no-body>
            <div class="cs-card-head"><strong>Most-checked products</strong></div>
            <div v-if="!top.length" class="cs-empty">No product checks yet.</div>
            <ul v-else class="cs-rows">
              <li v-for="(p, i) in top" :key="'t'+i" class="cs-row">
                <span class="cs-rank">{{ i + 1 }}</span>
                <span class="cs-main"><strong>{{ p.product_name || p.code }}</strong><small class="text-muted"> · {{ p.code }}</small></span>
                <span class="cs-price">{{ money(p.price) }}</span>
                <span class="cs-hits">{{ p.hits }}&times;</span>
              </li>
            </ul>
          </b-card>
        </b-col>

        <!-- Looked for but not stocked -->
        <b-col lg="6" class="mb-3">
          <b-card no-body>
            <div class="cs-card-head"><strong>Looked for, not stocked</strong> <small class="text-muted">— codes customers scanned that you don't carry</small></div>
            <div v-if="!missing.length" class="cs-empty">None — every scanned code was found.</div>
            <ul v-else class="cs-rows">
              <li v-for="(m, i) in missing" :key="'m'+i" class="cs-row">
                <span class="cs-rank cs-rank-warn">{{ i + 1 }}</span>
                <span class="cs-main"><strong>{{ m.code }}</strong></span>
                <span class="cs-hits">{{ m.hits }}&times;</span>
              </li>
            </ul>
          </b-card>
        </b-col>
      </b-row>

      <!-- Recent feed -->
      <b-card no-body class="mt-1">
        <div class="cs-card-head"><strong>Recent checks</strong></div>
        <div v-if="!feed.length" class="cs-empty">No scans yet. Once customers scan the QR and check products, they'll show here.</div>
        <ul v-else class="cs-feed">
          <li v-for="a in feed" :key="a.id" class="cs-frow">
            <span class="cs-type" :class="a.found ? 't-ok' : 't-no'">{{ a.found ? 'price' : 'missing' }}</span>
            <span class="cs-main">
              <strong>{{ a.product_name || a.code }}</strong>
              <small v-if="a.found" class="cs-amt"> · {{ money(a.price) }}</small>
              <small v-else class="text-muted"> · {{ a.code }}</small>
            </span>
            <span class="cs-dev">{{ shortSid(a.session_id) }}</span>
            <span class="cs-when">{{ fmt(a.created_at) }}</span>
          </li>
        </ul>
      </b-card>
    </template>
  </div>
</template>

<script>
export default {
  metaInfo: { title: "Customer Scans" },
  data() {
    return { loading: false, loaded: false, summary: null, top: [], missing: [], feed: [] };
  },
  methods: {
    money(v) { return (parseFloat(v || 0)).toFixed(2); },
    fmt(ts) { if (!ts) return "—"; try { return new Date(ts).toLocaleString(); } catch (e) { return ts; } },
    shortSid(s) { return s ? "#" + String(s).replace(/^cp-/, "").slice(0, 4) : "—"; },
    load() {
      this.loading = true;
      axios.get("my/customer-scans")
        .then(({ data }) => {
          this.summary = (data && data.summary) || null;
          this.top = (data && data.top) || [];
          this.missing = (data && data.missing) || [];
          this.feed = (data && data.feed) || [];
          this.loaded = true;
        })
        .catch(() => { this.$root.$bvToast.toast("Could not load customer scans.", { title: "Customer Scans", variant: "warning", solid: true }); })
        .then(() => { this.loading = false; });
    },
  },
  mounted() { this.load(); },
};
</script>

<style scoped>
.cs-head { display: flex; align-items: flex-start; justify-content: space-between; margin-bottom: 16px; gap: 16px; }
.cs-title { font-size: 22px; font-weight: 800; color: #2b3a4b; display: flex; align-items: center; gap: 10px; margin: 0; }
.cs-sub { color: #8a94a6; font-size: 13px; margin: 4px 0 0; }
.cs-empty { color: #8a94a6; font-size: 14px; padding: 18px 16px; }

.cs-stat { background: #fff; border: 1px solid #eef0f4; border-radius: 12px; padding: 16px; text-align: center; box-shadow: 0 2px 10px rgba(0,0,0,.05); }
.cs-num { display: block; font-size: 26px; font-weight: 800; color: #5b3df5; }
.cs-num.cs-warn { color: #c0392b; }
.cs-lbl { font-size: 12px; color: #8a94a6; }

.cs-card-head { padding: 13px 16px; border-bottom: 1px solid #eef0f4; }
.cs-rows, .cs-feed { list-style: none; margin: 0; padding: 0; }
.cs-row { display: flex; align-items: center; gap: 10px; padding: 10px 16px; border-bottom: 1px solid #f3f4f8; font-size: 13px; }
.cs-row:last-child { border-bottom: 0; }
.cs-rank { flex: 0 0 auto; width: 22px; height: 22px; border-radius: 6px; background: #ede7ff; color: #5b3df5; font-weight: 700; text-align: center; line-height: 22px; font-size: 12px; }
.cs-rank-warn { background: #fde8e8; color: #c0392b; }
.cs-main { flex: 1 1 auto; min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; color: #2b3a4b; }
.cs-price { flex: 0 0 auto; color: #1f8a4c; font-weight: 700; }
.cs-hits { flex: 0 0 auto; color: #5b3df5; font-weight: 700; min-width: 34px; text-align: right; }

.cs-frow { display: flex; align-items: center; gap: 10px; padding: 11px 16px; border-bottom: 1px solid #f3f4f8; font-size: 13px; }
.cs-frow:last-child { border-bottom: 0; }
.cs-type { flex: 0 0 auto; font-size: 11px; font-weight: 700; padding: 3px 9px; border-radius: 6px; white-space: nowrap; }
.cs-type.t-ok { background: #e3f6ec; color: #1f8a4c; }
.cs-type.t-no { background: #fde8e8; color: #c0392b; }
.cs-amt { color: #1f8a4c; font-weight: 700; }
.cs-dev { flex: 0 0 auto; color: #8a94a6; font-size: 12px; }
.cs-when { flex: 0 0 auto; color: #a0a6b3; font-size: 12px; white-space: nowrap; }
@media (max-width: 576px) { .cs-dev { display: none; } }
</style>
