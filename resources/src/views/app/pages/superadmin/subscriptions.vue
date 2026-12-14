<template>
  <div class="main-content sp-wrap">
    <breadcumb :page="'Subscriptions'" :folder="'Super Admin'"/>

    <div v-if="isLoading" class="loading_page spinner spinner-primary mr-3"></div>

    <div v-else>
      <div class="sp-header">
        <div>
          <h1 class="sp-title">Subscribers</h1>
          <p class="sp-subtitle">Every shop's plan, renewal date and status.</p>
        </div>
        <div class="sp-search">
          <i class="i-Magnifi-Glass1"></i>
          <input v-model="search" placeholder="Search customer…" />
        </div>
      </div>

      <!-- summary cards -->
      <div class="sp-stats">
        <div v-for="s in stats" :key="s.key" class="sp-stat">
          <div class="sp-stat-label">{{ s.label }}</div>
          <div class="sp-stat-value">{{ s.value }}</div>
        </div>
      </div>

      <!-- filter pills -->
      <div class="sp-filters">
        <button v-for="f in filters" :key="f.key" class="sp-filter"
          :class="{ 'is-on': activeFilter === f.key }" @click="activeFilter = f.key">
          {{ f.label }} <span class="sp-filter-n">{{ countFor(f.key) }}</span>
        </button>
      </div>

      <div class="sp-panel">
        <table class="sp-table">
          <thead>
            <tr>
              <th>Customer</th><th>Plan</th><th>Started</th><th>Renewal on</th>
              <th>Last online</th><th>Status</th><th></th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="row in filtered" :key="row.id">
              <td>
                <div class="sp-cust">
                  <span class="sp-avatar" :style="{ background: avatarColor(row.name) }">{{ initials(row.name) }}</span>
                  <span>
                    <div class="sp-cust-name">{{ row.name }}</div>
                    <div class="sp-cust-email">{{ row.email || '—' }}</div>
                  </span>
                </div>
              </td>
              <td>
                <span class="sp-badge" :class="'sp-plan--' + row.plan">{{ row.plan }}</span>
                <div v-if="row.price_monthly > 0" class="sp-dim">{{ row.currency }} {{ row.price_monthly }}/mo</div>
              </td>
              <td>{{ fmt(row.started) || '—' }}</td>
              <td>{{ fmt(row.renewal_on) || '—' }}</td>
              <td>{{ fmt(row.last_online) || '—' }}</td>
              <td>
                <span class="sp-badge" :class="'sp-state--' + row.state"><span class="sp-dot"></span>{{ row.state }}</span>
                <div v-if="row.days_left !== null" class="sp-dim">
                  {{ row.days_left < 0 ? Math.abs(row.days_left) + 'd overdue' : row.days_left + 'd left' }}
                </div>
              </td>
              <td class="text-right sp-actions">
                <button class="sp-btn" @click="manage(row)" title="Change plan / renew"><i class="i-Repeat-2"></i> Manage plan</button>
                <button v-if="(row.plan || 'basic') !== 'basic'" class="sp-btn sp-btn--danger"
                        @click="cancelPlan(row)" title="Cancel paid plan — downgrade to Basic (free)">Cancel</button>
              </td>
            </tr>
            <tr v-if="!filtered.length"><td colspan="7" class="sp-empty">No subscribers match.</td></tr>
          </tbody>
        </table>
      </div>
    </div>

    <!-- Shared Renew / change plan modal -->
    <renew-plan-modal ref="renewModal" @done="load" />
  </div>
</template>

<script>
import axios from "axios";
import RenewPlanModal from "../../../../components/RenewPlanModal.vue";

export default {
  components: { RenewPlanModal },
  data() {
    return {
      isLoading: true,
      search: "",
      activeFilter: "all",
      subscribers: [],
      filters: [
        { key: "all", label: "All" },
        { key: "active", label: "Active" },
        { key: "trial", label: "Trial" },
        { key: "grace", label: "Grace" },
        { key: "expired", label: "Expired" },
      ],
    };
  },
  computed: {
    stats() {
      const by = (s) => this.subscribers.filter(x => x.state === s).length;
      const mrr = this.subscribers.reduce((t, x) => t + (x.state === 'active' || x.state === 'grace' ? (x.price_monthly || 0) : 0), 0);
      return [
        { key: 'total',   label: 'Total subscribers', value: this.subscribers.length },
        { key: 'active',  label: 'Active',            value: by('active') },
        { key: 'trial',   label: 'Trial',             value: by('trial') },
        { key: 'expired', label: 'Expired',           value: by('expired') },
        { key: 'mrr',     label: 'MRR',               value: 'PKR ' + mrr.toLocaleString() },
      ];
    },
    filtered() {
      const q = this.search.trim().toLowerCase();
      return this.subscribers.filter(s => {
        const okF = this.activeFilter === 'all' || s.state === this.activeFilter;
        const okQ = !q || (s.name || '').toLowerCase().includes(q) || (s.email || '').toLowerCase().includes(q) || (s.plan || '').toLowerCase().includes(q);
        return okF && okQ;
      });
    },
  },
  mounted() { this.load(); },
  methods: {
    load() {
      this.isLoading = true;
      axios.get("super-admin/metrics/subscriptions").then(({ data }) => {
        this.subscribers = data.subscribers || [];
        this.isLoading = false;
      }).catch(() => { this.isLoading = false; });
    },
    countFor(key) { return key === 'all' ? this.subscribers.length : this.subscribers.filter(s => s.state === key).length; },
    fmt(d) { return d ? String(d).slice(0, 10) : ''; },
    initials(n) { return (n || '?').trim().split(/\s+/).map(w => w[0]).slice(0, 2).join('').toUpperCase(); },
    avatarColor(n) {
      const colors = ['#2f6bff', '#7c5cff', '#0ea5a5', '#17a673', '#f59e0b', '#ef4444', '#db2777'];
      let h = 0; for (const c of (n || '')) h = (h + c.charCodeAt(0)) % colors.length;
      return colors[h];
    },
    // Open the shared plan modal to change plan / renew. Renewal date lives in row.renewal_on.
    manage(row) {
      this.$refs.renewModal.open({
        id: row.id,
        name: row.name,
        plan: row.plan,
        endsAt: row.renewal_on,
        currency: row.currency,
      });
    },
    // Cancel a paid plan → downgrade to Basic (free) + clear the renewal date (reversible).
    cancelPlan(row) {
      if (!confirm(`Cancel ${row.name}'s paid plan? It will be downgraded to Basic (free) and keep working on Basic features. You can set a paid plan again anytime.`)) return;
      axios.post(`super-admin/companies/${row.id}/cancel-subscription`).then(() => {
        this.$bvToast.toast(`${row.name} downgraded to Basic (free).`, { variant: 'warning', title: 'Subscription cancelled', solid: true });
        this.load();
      }).catch(e => this.$bvToast.toast((e.response && e.response.data && e.response.data.message) || 'Failed', { variant: 'danger', title: 'Error', solid: true }));
    },
  },
};
</script>

<style scoped>
.sp-wrap { color:#1f2733; }
.sp-header { display:flex; justify-content:space-between; align-items:flex-start; flex-wrap:wrap; gap:12px; margin-bottom:20px; }
.sp-title { font-size:30px; font-weight:700; margin:0; letter-spacing:-.02em; }
.sp-subtitle { color:#8a94a6; margin:4px 0 0; font-size:14px; }
.sp-search { display:flex; align-items:center; gap:8px; background:#fff; border:1px solid #e4e7ee; border-radius:10px; padding:8px 14px; min-width:260px; }
.sp-search i { color:#9aa3b2; }
.sp-search input { border:0; outline:0; width:100%; font-size:14px; background:transparent; }

.sp-stats { display:grid; grid-template-columns:repeat(5,1fr); gap:16px; margin-bottom:18px; }
.sp-stat { background:#fff; border:1px solid #eceef2; border-radius:12px; padding:14px 16px; box-shadow:0 1px 2px rgba(16,24,40,.04); }
.sp-stat-label { font-size:11px; text-transform:uppercase; letter-spacing:.05em; color:#8a94a6; font-weight:600; }
.sp-stat-value { font-size:22px; font-weight:700; margin-top:4px; letter-spacing:-.02em; }

.sp-filters { display:flex; gap:8px; margin-bottom:14px; flex-wrap:wrap; }
.sp-filter { border:1px solid #e4e7ee; background:#fff; border-radius:20px; padding:5px 14px; font-size:13px; font-weight:600; color:#64748b; cursor:pointer; transition:.15s; }
.sp-filter:hover { border-color:#c7d2fe; }
.sp-filter.is-on { background:#2f6bff; border-color:#2f6bff; color:#fff; }
.sp-filter-n { opacity:.7; margin-left:3px; }

.sp-panel { background:#fff; border:1px solid #eceef2; border-radius:14px; box-shadow:0 1px 2px rgba(16,24,40,.04); overflow:hidden; }
.sp-table { width:100%; border-collapse:collapse; }
.sp-table th { text-align:left; font-size:11px; text-transform:uppercase; letter-spacing:.04em; color:#8a94a6; font-weight:600; padding:14px 18px; background:#fafbfc; border-bottom:1px solid #eef1f5; }
.sp-table td { padding:14px 18px; border-bottom:1px solid #f2f4f7; font-size:13px; vertical-align:middle; }
.sp-table tbody tr:hover { background:#fafbff; }
.sp-table tbody tr:last-child td { border-bottom:0; }

.sp-cust { display:flex; align-items:center; gap:10px; }
.sp-avatar { width:34px; height:34px; border-radius:50%; color:#fff; font-size:12px; font-weight:700; display:flex; align-items:center; justify-content:center; flex:none; }
.sp-cust-name { font-weight:600; }
.sp-cust-email { font-size:11px; color:#9aa3b2; }
.sp-dim { font-size:11px; color:#9aa3b2; margin-top:2px; }

.sp-badge { display:inline-flex; align-items:center; gap:5px; font-size:11px; font-weight:700; text-transform:capitalize; padding:3px 10px; border-radius:20px; }
.sp-badge .sp-dot { width:6px; height:6px; border-radius:50%; background:currentColor; }
.sp-plan--basic { background:#eef1f5; color:#64748b; }
.sp-plan--max   { background:#eaf1ff; color:#2f6bff; }
.sp-plan--pro   { background:#f0ecff; color:#7c5cff; }
.sp-state--active  { background:#e7f7f0; color:#17a673; }
.sp-state--trial   { background:#e5f6f6; color:#0ea5a5; }
.sp-state--grace   { background:#fff4e5; color:#d97706; }
.sp-state--expired { background:#fdeaea; color:#ef4444; }
.sp-state--none    { background:#eef1f5; color:#94a3b8; }

.sp-actions { white-space:nowrap; }
.sp-btn { border:1px solid #d9e2ff; background:#eef3ff; color:#2f6bff; font-size:12px; font-weight:600; padding:5px 12px; border-radius:8px; cursor:pointer; transition:.15s; }
.sp-btn:hover { background:#dfe8ff; }
.sp-btn--danger { border-color:#f3b4ae; background:#fdecec; color:#b42318; margin-left:6px; }
.sp-btn--danger:hover { background:#fbdad7; }
.sp-empty { text-align:center; color:#9aa3b2; padding:30px; }

@media (max-width:1100px){ .sp-stats { grid-template-columns:repeat(2,1fr); } }
@media (max-width:760px){
  .sp-header { flex-direction:column; align-items:stretch; }
  .sp-search { min-width:0; }
  .sp-panel { overflow-x:auto; }
  .sp-table { min-width:640px; }
  .sp-actions { white-space:nowrap; }
}
</style>
