<template>
  <!-- Shared super-admin "Renew / change plan" modal. Open with this.$refs.x.open({id,name,plan,endsAt}).
       Emits 'done' after a successful renew so the parent can reload its list. -->
  <b-modal hide-footer hide-header size="lg" :id="modalId"
           modal-class="ss-renew-modal" body-class="ss-renew-body">
    <div class="rp-head">
      <button type="button" class="rp-x" @click="$bvModal.hide(modalId)" title="Close">&times;</button>
      <div class="rp-ic"><i class="i-Repeat-2"></i></div>
      <div>
        <div class="rp-title">Renew / change plan</div>
        <div class="rp-sub" v-if="target">
          {{ target.name }} &nbsp;·&nbsp; Current plan: <strong>{{ target.plan || 'basic' }}</strong>
          <span v-if="target.endsAt">&nbsp;·&nbsp; expires {{ fmtDate(target.endsAt) }}</span>
        </div>
      </div>
    </div>

    <div class="rp-step"><b>1.</b> Choose the plan for this site</div>
    <div class="rp-plans">
      <div v-for="p in plans" :key="p.key" class="rp-plan" :class="{ sel: renewPlan === p.key }" @click="renewPlan = p.key">
        <div v-if="target && (target.plan || 'basic') === p.key" class="rp-cur">CURRENT</div>
        <div v-else-if="p.key === 'max'" class="rp-ribbon">POPULAR</div>
        <div class="rp-phead">
          <span class="rp-radio"><i v-if="renewPlan === p.key" class="i-Yes"></i></span>
          <div>
            <div class="rp-pname">{{ p.name }}</div>
            <div class="rp-pprice">{{ planPriceLabel(p) }}</div>
          </div>
        </div>
        <div class="rp-specs" v-if="planSpecs[p.key]">
          <span class="rp-chip">{{ planSpecs[p.key].seats }}</span>
          <span class="rp-chip">{{ planSpecs[p.key].storage }}</span>
          <span class="rp-chip">{{ planSpecs[p.key].backup }}</span>
        </div>
        <ul class="rp-feat">
          <li v-for="(f,i) in p.included" :key="'i'+i" class="ok"><i class="i-Yes"></i>{{ f }}</li>
          <li v-for="(f,i) in p.excluded" :key="'x'+i" class="no"><i class="i-Close"></i>{{ f }}</li>
        </ul>
      </div>
    </div>

    <div class="rp-step"><b>2.</b> Subscription time</div>
    <label class="rp-extend">
      <input type="checkbox" v-model="extend" />
      <span><strong>Also extend the subscription</strong> — add more time. Leave this off to just change the plan &amp; features and keep the current expiry date (no day stacking).</span>
    </label>

    <div v-if="extend" class="rp-period">
      <div v-for="m in [1,3,6,12]" :key="m" class="rp-per" :class="{ sel: renewMonths === m }" @click="renewMonths = m">
        {{ m }} month<span v-if="m > 1">s</span>
      </div>
    </div>

    <div class="rp-summary">
      <i class="i-Calendar-4"></i>
      <div v-if="extend">
        Renew <strong>{{ renewPlanName }}</strong> for <strong>{{ renewMonths }} month<span v-if="renewMonths > 1">s</span></strong>
        <span v-if="renewExpiryPreview">&nbsp;·&nbsp; new expiry <strong>{{ renewExpiryPreview }}</strong></span>
      </div>
      <div v-else>
        Change plan to <strong>{{ renewPlanName }}</strong> &nbsp;·&nbsp; subscription expiry unchanged<span v-if="target && target.endsAt"> (<strong>{{ fmtDate(target.endsAt) }}</strong>)</span>
      </div>
    </div>
    <div class="rp-total">
      <span>{{ extend ? ('Total for ' + renewMonths + ' month' + (renewMonths > 1 ? 's' : '')) : 'Monthly price' }}</span>
      <strong>{{ totalDisplay }}</strong>
    </div>
    <div class="rp-warn" v-if="target && renewPlan !== (target.plan || 'basic')">
      <i class="i-Danger"></i>
      <div>This sets the site's features to <strong>exactly the {{ renewPlanName }} plan</strong> — features in the plan turn <strong>on</strong>, anything not in it turns <strong>off</strong>. You can fine-tune later in <strong>Feature Control</strong>.</div>
    </div>

    <div class="rp-foot">
      <b-button variant="outline-secondary" @click="$bvModal.hide(modalId)" :disabled="renewBusy">Cancel</b-button>
      <b-button variant="primary" :disabled="renewBusy || !renewPlan" @click="confirmRenew">
        <i :class="renewBusy ? 'i-Loading' : 'i-Yes'" class="mr-1"></i>{{ renewBusy ? 'Applying…' : (extend ? 'Apply plan & renew' : 'Apply plan change') }}
      </b-button>
    </div>
  </b-modal>
</template>

<script>
import axios from "axios";

export default {
  name: "RenewPlanModal",
  data() {
    return {
      modalId: "renewPlanModal",
      target: null,      // { id, name, plan, endsAt }
      renewPlan: "",
      renewMonths: 1,
      extend: false,     // OFF = change plan/features only (keep expiry); ON = add months
      renewBusy: false,
      // Display mirror of config/plans.php (the backend maps the chosen key to features).
      // Monthly price per plan in each currency. PLACEHOLDERS — set the real numbers here.
      plans: [
        { key: "basic", name: "Basic", priceMonthly: { PKR: 0, USD: 0 },
          included: ["Full offline POS (desktop .exe)", "All core POS features", "Version update on request", "Local backups — manual only"],
          excluded: ["Automatic daily backup", "Cloud backups", "Mobile selling", "AI features"] },
        { key: "max", name: "Max", priceMonthly: { PKR: 3000, USD: 10 },
          included: ["Always on the latest version", "Mobile selling — 1 salesperson", "Mobile product create / update + photos", "Mobile invoice sharing (text)", "Automatic daily backup saved on your PC", "Cloud backups kept 1 month"],
          excluded: ["AI features"] },
        { key: "pro", name: "Pro", priceMonthly: { PKR: 6000, USD: 20 },
          included: ["Desktop app + cloud, both active", "Two-way sync (offline + cloud)", "Multi-device mobile selling", "Mobile PDF invoice sharing", "Upload old bill pictures (AI reads them)", "Payment-proof attachments", "Automatic daily backup saved on your PC", "Cloud backups kept 1 week"],
          excluded: [] },
      ],
      planSpecs: {
        basic: { seats: "1 user", storage: "5 GB", backup: "Manual backup" },
        max: { seats: "3 users", storage: "20 GB", backup: "Daily + cloud 1mo" },
        pro: { seats: "10 users", storage: "100 GB", backup: "Daily + cloud 1wk" },
      },
    };
  },
  computed: {
    renewPlanName() {
      const p = this.plans.find((x) => x.key === this.renewPlan);
      return p ? p.name : (this.renewPlan || "");
    },
    // Preview new expiry = max(today, current end) + chosen months (matches the backend).
    renewExpiryPreview() {
      if (!this.target) return "";
      const cur = this.target.endsAt ? new Date(this.target.endsAt) : null;
      const now = new Date();
      const base = cur && cur > now ? new Date(cur.getTime()) : now;
      const d = new Date(base.getTime());
      d.setMonth(d.getMonth() + (this.renewMonths || 1));
      return d.toISOString().slice(0, 10);
    },
    // Which currency to price in — the shop's ($/USD → USD, otherwise PKR).
    priceCur() {
      const c = this.target && this.target.currency;
      return c === "$" || c === "USD" ? "USD" : "PKR";
    },
    // Monthly price of the selected plan in the shop's currency.
    selectedMonthly() {
      const p = this.plans.find((x) => x.key === this.renewPlan);
      return p ? (p.priceMonthly[this.priceCur] || 0) : 0;
    },
    // Grand total: when extending, monthly × months; otherwise just the monthly price.
    totalDisplay() {
      const months = this.extend ? (this.renewMonths || 1) : 1;
      return this.fmtMoney(this.selectedMonthly * months);
    },
  },
  methods: {
    fmtDate(d) { return d ? String(d).slice(0, 10) : ""; },
    // Format an amount in the shop's currency ($ before, PKR label before).
    fmtMoney(amount) {
      const n = Number(amount) || 0;
      return this.priceCur === "USD" ? "$" + n.toLocaleString() : "PKR " + n.toLocaleString();
    },
    // Per-card price label ("Free" or "PKR 3,000 / mo").
    planPriceLabel(plan) {
      const p = plan.priceMonthly ? (plan.priceMonthly[this.priceCur] || 0) : 0;
      return p > 0 ? this.fmtMoney(p) + " / mo" : "Free";
    },
    // Called by the parent via ref: open({ id, name, plan, endsAt, currency }).
    open(target) {
      this.target = target || null;
      this.renewPlan = (target && target.plan) || "basic";
      this.renewMonths = 1;
      this.extend = false;   // default: just change the plan, don't touch the expiry
      this.renewBusy = false;
      this.$bvModal.show(this.modalId);
    },
    confirmRenew() {
      if (!this.target || !this.renewPlan || this.renewBusy) return;
      const t = this.target;
      this.renewBusy = true;
      axios.post(`super-admin/companies/${t.id}/renew`, { plan: this.renewPlan, months: this.renewMonths, extend: this.extend })
        .then(({ data }) => {
          const msg = this.extend
            ? `${t.name} renewed (${this.renewPlanName}) until ${data.subscription.ends_at}`
            : `${t.name} changed to ${this.renewPlanName} — expiry unchanged`;
          this.$bvToast.toast(msg, { variant: "success", title: "Plan updated", solid: true });
          this.$bvModal.hide(this.modalId);
          this.$emit("done", { id: t.id, subscription: data.subscription });
        })
        .catch((e) => this.$bvToast.toast(
          (e.response && e.response.data && e.response.data.message) || "Could not update the plan.",
          { variant: "danger", title: "Error", solid: true }))
        .then(() => { this.renewBusy = false; });
    },
  },
};
</script>

<!-- NON-scoped: b-modal renders at <body>, outside component DOM. Prefixed with .ss-renew-modal. -->
<style>
.ss-renew-modal .modal-content { border:none; border-radius:18px; overflow:hidden; box-shadow:0 24px 60px rgba(17,24,39,.22); }
.ss-renew-body { padding:0 24px 20px; }
.ss-renew-modal .rp-head { display:flex; align-items:flex-start; gap:14px; margin:0 -24px 18px; padding:22px 24px;
  background:linear-gradient(120deg,#1e1b4b 0%,#4c1d95 55%,#6d28d9 100%); color:#fff; position:relative; }
.ss-renew-modal .rp-ic { width:46px; height:46px; border-radius:12px; background:rgba(255,255,255,.16);
  display:flex; align-items:center; justify-content:center; font-size:22px; flex:0 0 auto; }
.ss-renew-modal .rp-title { font-size:19px; font-weight:800; line-height:1.2; }
.ss-renew-modal .rp-sub { font-size:12.5px; color:rgba(255,255,255,.82); margin-top:4px; }
.ss-renew-modal .rp-sub strong { color:#fff; text-transform:capitalize; }
.ss-renew-modal .rp-x { position:absolute; top:14px; right:16px; width:30px; height:30px; border:none; border-radius:8px;
  background:rgba(255,255,255,.14); color:#fff; font-size:18px; line-height:1; cursor:pointer; transition:.15s; }
.ss-renew-modal .rp-x:hover { background:rgba(255,255,255,.28); }
.ss-renew-modal .rp-step { font-size:12px; font-weight:800; letter-spacing:.04em; text-transform:uppercase;
  color:#94a3b8; margin:0 0 12px; }
.ss-renew-modal .rp-step b { color:#7c5cff; }

.ss-renew-modal .rp-plans { display:grid; grid-template-columns:repeat(3,1fr); gap:12px; margin-bottom:22px; }
.ss-renew-modal .rp-plan { position:relative; border:1.5px solid #e6e9ee; border-radius:12px; padding:14px;
  cursor:pointer; transition:.15s; background:#fff; }
.ss-renew-modal .rp-plan:hover { border-color:#c3b7ff; box-shadow:0 4px 14px rgba(102,60,245,.08); }
.ss-renew-modal .rp-plan.sel { border-color:#7c5cff; box-shadow:0 6px 18px rgba(102,60,245,.16); }
.ss-renew-modal .rp-ribbon { position:absolute; top:-10px; right:12px; background:#2f6bff; color:#fff;
  font-size:10px; font-weight:800; letter-spacing:.4px; padding:2px 10px; border-radius:20px; }
.ss-renew-modal .rp-cur { position:absolute; top:-10px; left:12px; background:#111827; color:#fff;
  font-size:10px; font-weight:700; letter-spacing:.4px; padding:2px 10px; border-radius:20px; }
.ss-renew-modal .rp-phead { display:flex; align-items:center; gap:10px; margin-bottom:4px; }
.ss-renew-modal .rp-radio { width:20px; height:20px; border-radius:50%; border:2px solid #cdd4dd; flex:0 0 auto;
  display:inline-flex; align-items:center; justify-content:center; color:#7c5cff; font-size:12px; }
.ss-renew-modal .rp-plan.sel .rp-radio { border-color:#7c5cff; }
.ss-renew-modal .rp-pname { font-weight:800; font-size:17px; color:#2a2f36; line-height:1.1; }
.ss-renew-modal .rp-pprice { font-size:12.5px; font-weight:700; color:#1e9e57; margin-top:2px; }
.ss-renew-modal .rp-specs { display:flex; gap:6px; flex-wrap:wrap; margin:10px 0 9px; }
.ss-renew-modal .rp-chip { font-size:10.5px; font-weight:700; background:#f1f3f8; color:#4b5563;
  border-radius:20px; padding:2px 8px; }
.ss-renew-modal .rp-feat { list-style:none; padding:0; margin:0; }
.ss-renew-modal .rp-feat li { display:flex; align-items:flex-start; gap:7px; font-size:11.5px; line-height:1.55; margin-bottom:3px; }
.ss-renew-modal .rp-feat li i { font-size:12px; margin-top:1px; flex:0 0 auto; }
.ss-renew-modal .rp-feat li.ok { color:#3a4149; } .ss-renew-modal .rp-feat li.ok i { color:#1e9e57; }
.ss-renew-modal .rp-feat li.no { color:#aeb4bc; text-decoration:line-through; } .ss-renew-modal .rp-feat li.no i { color:#d99; }

.ss-renew-modal .rp-extend { display:flex; gap:10px; align-items:flex-start; margin:0 0 14px; padding:11px 14px;
  background:#f6f9ff; border:1px solid #dbe6ff; border-radius:10px; font-size:12.5px; color:#3a4149; cursor:pointer; }
.ss-renew-modal .rp-extend input { margin-top:2px; width:16px; height:16px; flex:0 0 auto; cursor:pointer; }
.ss-renew-modal .rp-extend strong { color:#2a2f36; }
.ss-renew-modal .rp-period { display:flex; gap:8px; flex-wrap:wrap; margin-bottom:16px; }
.ss-renew-modal .rp-per { border:1.5px solid #e6e9ee; border-radius:10px; padding:9px 18px; font-size:13px;
  font-weight:700; color:#4b5563; cursor:pointer; background:#fff; transition:.15s; }
.ss-renew-modal .rp-per:hover { border-color:#c3b7ff; }
.ss-renew-modal .rp-per.sel { border-color:#7c5cff; background:#f3f1fb; color:#7c5cff; }

.ss-renew-modal .rp-summary { display:flex; align-items:center; gap:10px; background:#f6f9ff; border:1px solid #dbe6ff;
  border-radius:10px; padding:12px 14px; font-size:13px; color:#334155; margin-bottom:12px; }
.ss-renew-modal .rp-summary i { font-size:18px; color:#2f6bff; }
.ss-renew-modal .rp-summary strong { color:#2a2f36; }
.ss-renew-modal .rp-total { display:flex; align-items:center; justify-content:space-between; gap:10px;
  padding:12px 16px; margin-bottom:12px; background:#f3f1fb; border:1px solid #e2ddf5; border-radius:10px;
  font-size:14px; font-weight:600; color:#4b4760; }
.ss-renew-modal .rp-total strong { font-size:20px; font-weight:800; color:#5331d6; }
.ss-renew-modal .rp-warn { display:flex; gap:9px; background:#fff8ec; border:1px solid #ffe3b0; border-radius:10px;
  padding:11px 14px; font-size:12.5px; color:#7a5b16; margin-bottom:4px; }
.ss-renew-modal .rp-warn i { font-size:15px; color:#d99500; flex:0 0 auto; }
.ss-renew-modal .rp-warn strong { color:#5c460f; }

.ss-renew-modal .rp-foot { display:flex; justify-content:flex-end; gap:10px; margin:16px -24px -20px;
  padding:14px 24px; border-top:1px solid #f0f1f4; }

@media (max-width:680px){ .ss-renew-modal .rp-plans { grid-template-columns:1fr; } }
</style>
