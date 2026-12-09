<template>
  <div class="main-content so-wrap">
    <breadcumb :page="'Overview'" :folder="'Super Admin'"/>

    <div v-if="isLoading" class="loading_page spinner spinner-primary mr-3"></div>

    <div v-else>
      <!-- Page header -->
      <div class="so-header">
        <div>
          <h1 class="so-title">Overview</h1>
          <p class="so-subtitle">Your command center — key metrics at a glance.</p>
        </div>
        <b-button variant="outline-primary" size="sm" class="so-refresh" @click="load">
          <i class="i-Reload"></i> Refresh
        </b-button>
      </div>

      <!-- KPI cards -->
      <div class="so-kpis">
        <div v-for="card in kpiCards" :key="card.key" class="so-kpi" :class="'so-kpi--' + card.tone">
          <div class="so-kpi-top">
            <span class="so-kpi-label">{{ card.label }}</span>
            <span class="so-kpi-icon"><i :class="card.icon"></i></span>
          </div>
          <div class="so-kpi-value">{{ card.value }}</div>
          <div class="so-kpi-sub">{{ card.sub }}</div>
        </div>
      </div>

      <!-- Charts row -->
      <b-row class="mt-1">
        <b-col lg="5" class="mb-4">
          <div class="so-panel h-100">
            <div class="so-panel-head">
              <h5>MRR by Plan</h5>
              <span class="so-pill">{{ cards.currency }} {{ (cards.mrr || 0).toLocaleString() }}/mo</span>
            </div>
            <div v-if="mrrByPlanList.length" class="so-plan-list">
              <div v-for="p in mrrByPlanList" :key="p.plan" class="so-plan-row">
                <div class="so-plan-head">
                  <span class="so-dot" :class="'so-dot--' + p.plan"></span>
                  <span class="so-plan-name">{{ p.plan }}</span>
                  <span class="so-plan-amt">{{ cards.currency }} {{ p.value.toLocaleString() }}</span>
                </div>
                <div class="so-track">
                  <div class="so-track-fill" :class="'so-fill--' + p.plan" :style="{ width: pct(p.value, mrrMax) + '%' }"></div>
                </div>
              </div>
            </div>
            <div v-else class="so-empty">
              <div class="so-empty-icon"><i class="i-Money-2"></i></div>
              <div class="so-empty-title">No paid subscriptions yet</div>
              <div class="so-empty-text">MRR is computed from stored plan prices (no payment gateway).</div>
            </div>
          </div>
        </b-col>

        <b-col lg="7" class="mb-4">
          <div class="so-panel h-100">
            <div class="so-panel-head">
              <h5>User Growth</h5>
              <span class="so-muted">last 12 months</span>
            </div>
            <div class="so-chart">
              <div class="so-grid"><span v-for="n in 4" :key="n"></span></div>
              <div class="so-bars">
                <div v-for="m in userGrowth" :key="m.month" class="so-barcol">
                  <div class="so-barval" v-if="m.count">{{ m.count }}</div>
                  <div class="so-bar so-bar--blue" :style="{ height: pct(m.count, userMax) + '%' }"></div>
                  <div class="so-barlbl">{{ m.month.slice(5) }}</div>
                </div>
              </div>
            </div>
          </div>
        </b-col>
      </b-row>

      <b-row>
        <b-col lg="7" class="mb-4">
          <div class="so-panel">
            <div class="so-panel-head">
              <h5>Company Growth</h5>
              <span class="so-muted">last 12 months</span>
            </div>
            <div class="so-chart">
              <div class="so-grid"><span v-for="n in 4" :key="n"></span></div>
              <div class="so-bars">
                <div v-for="m in companyGrowth" :key="m.month" class="so-barcol">
                  <div class="so-barval" v-if="m.count">{{ m.count }}</div>
                  <div class="so-bar so-bar--green" :style="{ height: pct(m.count, companyMax) + '%' }"></div>
                  <div class="so-barlbl">{{ m.month.slice(5) }}</div>
                </div>
              </div>
            </div>
          </div>
        </b-col>

        <b-col lg="5" class="mb-4">
          <div class="so-panel h-100 so-split">
            <h5 class="mb-3">Subscription mix</h5>
            <div v-for="s in subMix" :key="s.key" class="so-mix-row">
              <span class="so-dot" :class="'so-dot--' + s.key"></span>
              <span class="so-mix-label">{{ s.label }}</span>
              <span class="so-mix-count">{{ s.value }}</span>
              <div class="so-track so-track--sm">
                <div class="so-track-fill" :class="'so-fill--' + s.key" :style="{ width: pct(s.value, cards.total_companies || 1) + '%' }"></div>
              </div>
            </div>
          </div>
        </b-col>
      </b-row>
    </div>
  </div>
</template>

<script>
import axios from "axios";

export default {
  data() {
    return {
      isLoading: true,
      cards: {},
      mrrByPlan: {},
      userGrowth: [],
      companyGrowth: [],
      note: "",
    };
  },
  computed: {
    kpiCards() {
      const c = this.cards;
      const money = (v) => (c.currency || 'PKR') + ' ' + (v || 0).toLocaleString();
      return [
        { key: 'active',    tone: 'blue',   icon: 'i-Building',    label: 'Active Companies',  value: c.active_companies,  sub: (c.total_companies || 0) + ' total' },
        { key: 'trial',     tone: 'violet', icon: 'i-Clock-3',     label: 'Trial Companies',    value: c.trial_companies,   sub: 'on trial' },
        { key: 'mrr',       tone: 'green',  icon: 'i-Money-2',     label: 'MRR',                value: money(c.mrr),        sub: (c.paying_companies || 0) + ' paying' },
        { key: 'arpu',      tone: 'teal',   icon: 'i-Financial',   label: 'ARPU',               value: money(c.arpu),       sub: 'per paying shop' },
        { key: 'arr',       tone: 'green',  icon: 'i-Line-Chart',  label: 'ARR',                value: money(c.arr),        sub: 'annual run-rate' },
        { key: 'expired',   tone: 'red',    icon: 'i-Danger',      label: 'Expired',            value: c.expired_companies, sub: 'need renewal' },
        { key: 'suspended', tone: 'slate',  icon: 'i-Lock-2',      label: 'Suspended',          value: c.suspended_companies, sub: 'by admin' },
        { key: 'failed',    tone: 'slate',  icon: 'i-Credit-Card', label: 'Failed Payments',    value: c.failed_payments === null ? '—' : c.failed_payments, sub: 'no gateway' },
      ];
    },
    mrrByPlanList() {
      return Object.keys(this.mrrByPlan || {}).map(k => ({ plan: k, value: this.mrrByPlan[k] }))
        .sort((a, b) => b.value - a.value);
    },
    mrrMax() { return Math.max(1, ...this.mrrByPlanList.map(p => p.value)); },
    userMax() { return Math.max(1, ...this.userGrowth.map(m => m.count)); },
    companyMax() { return Math.max(1, ...this.companyGrowth.map(m => m.count)); },
    subMix() {
      const c = this.cards;
      return [
        { key: 'active',  label: 'Active',    value: c.active_companies || 0 },
        { key: 'trial',   label: 'Trial',     value: c.trial_companies || 0 },
        { key: 'expired', label: 'Expired',   value: c.expired_companies || 0 },
        { key: 'suspended', label: 'Suspended', value: c.suspended_companies || 0 },
      ];
    },
  },
  mounted() { this.load(); },
  methods: {
    load() {
      this.isLoading = true;
      axios.get("super-admin/metrics/overview").then(({ data }) => {
        this.cards = data.cards || {};
        this.mrrByPlan = data.mrr_by_plan || {};
        this.userGrowth = data.user_growth || [];
        this.companyGrowth = data.company_growth || [];
        this.note = data.note || "";
        this.isLoading = false;
      }).catch(() => { this.isLoading = false; });
    },
    pct(v, max) { return max > 0 ? Math.round((v / max) * 100) : 0; },
  },
};
</script>

<style scoped>
.so-wrap { color:#1f2733; }
.so-header { display:flex; justify-content:space-between; align-items:flex-start; margin-bottom:22px; }
.so-title { font-size:30px; font-weight:700; margin:0; letter-spacing:-.02em; }
.so-subtitle { color:#8a94a6; margin:4px 0 0; font-size:14px; }

/* KPI cards */
.so-kpis { display:grid; grid-template-columns:repeat(4,1fr); gap:18px; margin-bottom:8px; }
.so-kpi { background:#fff; border:1px solid #eceef2; border-radius:14px; padding:18px 18px 16px;
  box-shadow:0 1px 2px rgba(16,24,40,.04); transition:transform .15s ease, box-shadow .15s ease; position:relative; overflow:hidden; }
.so-kpi:hover { transform:translateY(-2px); box-shadow:0 8px 24px rgba(16,24,40,.08); }
.so-kpi::before { content:""; position:absolute; left:0; top:0; bottom:0; width:4px; }
.so-kpi--blue::before   { background:#2f6bff; }
.so-kpi--violet::before { background:#7c5cff; }
.so-kpi--green::before  { background:#17a673; }
.so-kpi--teal::before   { background:#0ea5a5; }
.so-kpi--red::before    { background:#ef4444; }
.so-kpi--slate::before  { background:#94a3b8; }
.so-kpi-top { display:flex; justify-content:space-between; align-items:center; }
.so-kpi-label { font-size:11px; letter-spacing:.06em; text-transform:uppercase; color:#8a94a6; font-weight:600; }
.so-kpi-icon { width:34px; height:34px; border-radius:9px; display:flex; align-items:center; justify-content:center; font-size:17px; }
.so-kpi--blue   .so-kpi-icon { background:#eaf1ff; color:#2f6bff; }
.so-kpi--violet .so-kpi-icon { background:#f0ecff; color:#7c5cff; }
.so-kpi--green  .so-kpi-icon { background:#e7f7f0; color:#17a673; }
.so-kpi--teal   .so-kpi-icon { background:#e5f6f6; color:#0ea5a5; }
.so-kpi--red    .so-kpi-icon { background:#fdeaea; color:#ef4444; }
.so-kpi--slate  .so-kpi-icon { background:#eef1f5; color:#64748b; }
.so-kpi-value { font-size:28px; font-weight:700; line-height:1.15; margin:12px 0 2px; letter-spacing:-.02em; }
.so-kpi-sub { font-size:12px; color:#8a94a6; }

/* Panels */
.so-panel { background:#fff; border:1px solid #eceef2; border-radius:14px; padding:20px 22px;
  box-shadow:0 1px 2px rgba(16,24,40,.04); }
.so-panel-head { display:flex; justify-content:space-between; align-items:center; margin-bottom:18px; }
.so-panel-head h5 { margin:0; font-weight:700; font-size:16px; }
.so-muted { color:#9aa3b2; font-size:12px; }
.so-pill { background:#eaf1ff; color:#2f6bff; font-weight:600; font-size:12px; padding:4px 10px; border-radius:20px; }

/* MRR by plan */
.so-plan-row { margin-bottom:16px; }
.so-plan-head { display:flex; align-items:center; margin-bottom:6px; font-size:13px; }
.so-plan-name { text-transform:capitalize; font-weight:600; }
.so-plan-amt { margin-left:auto; font-weight:700; }
.so-track { height:8px; background:#f1f3f7; border-radius:6px; overflow:hidden; }
.so-track--sm { flex:1; margin-left:10px; }
.so-track-fill { height:100%; border-radius:6px; transition:width .4s ease; }
.so-dot { width:10px; height:10px; border-radius:50%; display:inline-block; margin-right:8px; }
.so-dot--basic, .so-fill--basic { background:#94a3b8; } .so-fill--basic{background:#94a3b8;}
.so-dot--max,   .so-fill--max   { background:#2f6bff; }
.so-dot--pro,   .so-fill--pro   { background:#7c5cff; }
.so-dot--active,.so-fill--active { background:#17a673; }
.so-dot--trial, .so-fill--trial { background:#0ea5a5; }
.so-dot--expired,.so-fill--expired { background:#ef4444; }
.so-dot--suspended,.so-fill--suspended { background:#94a3b8; }

/* Empty state */
.so-empty { text-align:center; padding:28px 10px; }
.so-empty-icon { width:52px; height:52px; border-radius:50%; background:#f3f5f9; color:#9aa3b2;
  display:flex; align-items:center; justify-content:center; font-size:24px; margin:0 auto 12px; }
.so-empty-title { font-weight:600; }
.so-empty-text { color:#9aa3b2; font-size:12px; margin-top:4px; }

/* Bar chart */
.so-chart { position:relative; height:200px; }
.so-grid { position:absolute; inset:0 0 22px 0; display:flex; flex-direction:column; justify-content:space-between; }
.so-grid span { border-top:1px dashed #eef1f5; height:0; }
.so-bars { position:absolute; inset:0 0 0 0; display:flex; align-items:flex-end; gap:8px; }
.so-barcol { flex:1; height:100%; display:flex; flex-direction:column; align-items:center; justify-content:flex-end; position:relative; }
.so-bar { width:62%; min-height:3px; border-radius:5px 5px 0 0; transition:height .4s ease; }
.so-bar--blue  { background:linear-gradient(180deg,#5b8bff,#2f6bff); }
.so-bar--green { background:linear-gradient(180deg,#34c58b,#17a673); }
.so-barval { font-size:10px; font-weight:700; color:#475467; margin-bottom:3px; }
.so-barlbl { font-size:10px; color:#9aa3b2; margin-top:6px; }
.so-barcol:hover .so-bar { filter:brightness(1.06); }

/* Subscription mix */
.so-split { display:flex; flex-direction:column; }
.so-mix-row { display:flex; align-items:center; font-size:13px; margin-bottom:14px; }
.so-mix-label { font-weight:600; width:86px; }
.so-mix-count { font-weight:700; width:34px; text-align:right; }

@media (max-width: 1100px){ .so-kpis { grid-template-columns:repeat(2,1fr); } }
@media (max-width: 560px){ .so-kpis { grid-template-columns:1fr; } }
</style>
