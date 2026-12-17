<template>
  <div class="main-content pm-wrap">
    <breadcumb :page="'Plans'" :folder="'Super Admin'"/>

    <div v-if="isLoading" class="loading_page spinner spinner-primary mr-3"></div>

    <div v-else>
      <div class="pm-head">
        <div>
          <h1 class="pm-title">Subscription Plans</h1>
          <p class="pm-sub">Create and edit the plans shops can be put on. Changes show up in Add&nbsp;Site and Renew&nbsp;/&nbsp;change&nbsp;plan — and re-apply to shops already on the plan.</p>
        </div>
        <b-button variant="primary" @click="openCreate"><i class="i-Add"></i> New plan</b-button>
      </div>

      <div class="pm-grid">
        <div v-for="p in plans" :key="p.id" class="pm-card">
          <div v-if="p.is_popular" class="pm-ribbon">POPULAR</div>
          <div class="pm-name">{{ p.name }}</div>
          <div class="pm-price">{{ priceLabel(p) }}</div>
          <div class="pm-chips">
            <span class="pm-chip">{{ p.seat_limit }} user{{ p.seat_limit > 1 ? 's' : '' }}</span>
            <span class="pm-chip">{{ p.storage_gb }} GB</span>
            <span class="pm-chip">{{ backupLabel(p.backup_mode) }}</span>
          </div>
          <div class="pm-feat">
            <span v-if="p.all_features"><i class="i-Yes"></i> All current &amp; future features</span>
            <span v-else>{{ p.features.length }} of {{ featureCatalog.length }} features enabled</span>
          </div>
          <div class="pm-onplan">{{ p.shops_on_plan }} shop{{ p.shops_on_plan === 1 ? '' : 's' }} on this plan</div>
          <div class="pm-cact">
            <b-button size="sm" variant="outline-primary" @click="openEdit(p)">Edit</b-button>
            <b-button v-if="p.key !== 'basic'" size="sm" class="pm-del" @click="removePlan(p)">Delete</b-button>
          </div>
        </div>

        <div class="pm-card pm-add" @click="openCreate"><i class="i-Add"></i> Add a new plan</div>
      </div>
    </div>

    <!-- Create / edit plan -->
    <b-modal hide-footer size="lg" id="planEdit" :title="form.id ? ('Edit plan — ' + form.name) : 'New plan'">
      <b-form @submit.prevent="save">
        <b-row>
          <b-col md="6" class="mb-2"><label>Plan name *</label><b-form-input v-model="form.name" required/></b-col>
          <b-col md="6" class="mb-2"><label>Key (internal id)</label>
            <b-form-input v-model="form.key" :readonly="!!form.id" :placeholder="form.id ? '' : 'auto from name'"
              @input="form.key = (form.key || '').toLowerCase().replace(/[^a-z0-9_-]/g,'')"/>
            <small class="text-muted">Lowercase, used in the database. Cannot change after create.</small>
          </b-col>
          <b-col md="4" class="mb-2"><label>Billing</label>
            <b-form-select v-model="form.billing_period" :options="billingOptions"/>
            <small class="text-muted">Yearly: type the per-year price — it auto-converts to a monthly rate.</small>
          </b-col>
          <b-col md="4" class="mb-2">
            <label>{{ form.billing_period === 'yearly' ? 'Price / year — PKR' : 'Price / month — PKR' }}</label>
            <b-form-input type="number" min="0" v-model.number="form.priceAmount"/>
            <small v-if="form.billing_period === 'yearly'" class="text-muted">= PKR {{ monthlyEquivalent('pkr').toLocaleString() }} / month</small>
          </b-col>
          <b-col md="4" class="mb-2">
            <label>{{ form.billing_period === 'yearly' ? 'Price / year — USD ($)' : 'Price / month — USD ($)' }}</label>
            <b-form-input type="number" min="0" v-model.number="form.priceAmountUsd"/>
            <small v-if="form.billing_period === 'yearly'" class="text-muted">= ${{ monthlyEquivalent('usd').toLocaleString() }} / month</small>
          </b-col>
          <b-col md="4" class="mb-2"><label>Max users (seats)</label><b-form-input type="number" min="1" v-model.number="form.seat_limit"/></b-col>
          <b-col md="4" class="mb-2"><label>Storage (GB)</label><b-form-input type="number" min="1" v-model.number="form.storage_gb"/></b-col>
          <b-col md="4" class="mb-2"><label>Backup</label>
            <b-form-select v-model="form.backup_mode" :options="backupOptions"/>
          </b-col>
          <b-col md="6" class="mb-2"><label>Price label (optional)</label>
            <b-form-input v-model="form.price_label" placeholder="e.g. Free / Popular"/>
          </b-col>
          <b-col md="6" class="mb-2 d-flex align-items-end">
            <b-form-checkbox v-model="form.is_popular" switch class="mr-3">Mark "Popular"</b-form-checkbox>
          </b-col>
        </b-row>

        <div class="pm-feat-head">
          <strong>Features this plan unlocks</strong>
          <b-form-checkbox v-model="form.all_features" switch>Unlock ALL features (current &amp; future)</b-form-checkbox>
        </div>
        <div v-if="!form.all_features" class="pm-feat-grid">
          <label v-for="f in featureCatalog" :key="f.key" class="pm-feat-item">
            <input type="checkbox" :value="f.key" v-model="form.features"> {{ f.label }}
          </label>
        </div>
        <div v-else class="text-muted small mb-2 pm-allnote">This plan includes every feature in the catalogue, automatically.</div>

        <div class="text-right mt-3">
          <b-button variant="secondary" class="mr-2" @click="$bvModal.hide('planEdit')">Cancel</b-button>
          <b-button variant="primary" :disabled="saving || !form.name" @click="save">{{ saving ? 'Saving…' : 'Save plan' }}</b-button>
        </div>
      </b-form>
    </b-modal>
  </div>
</template>

<script>
import axios from "axios";

export default {
  data() {
    return {
      isLoading: true,
      saving: false,
      plans: [],
      featureCatalog: [],
      backupModes: [],
      billingOptions: [
        { value: "monthly", text: "Monthly" },
        { value: "yearly", text: "Yearly" },
      ],
      form: this.blankForm(),
    };
  },
  computed: {
    backupOptions() { return this.backupModes.map(b => ({ value: b.value, text: b.label })); },
  },
  mounted() { this.load(); },
  methods: {
    blankForm() {
      return { id: null, key: "", name: "", tagline: "", price_label: "", price_monthly: 0, price_monthly_usd: 0,
        billing_period: "monthly", priceAmount: 0, priceAmountUsd: 0,
        currency: "PKR", seat_limit: 1, storage_gb: 5, backup_mode: "local_manual", cloud_retention_days: null,
        all_features: false, features: [], included: [], excluded: [], is_popular: false };
    },
    // The per-month value we store (price_monthly is ALWAYS the normalized monthly rate, so MRR/ARR
    // dashboards stay correct). Yearly input is divided by 12; monthly input is used as-is.
    monthlyEquivalent(which) {
      const amt = Number(which === "usd" ? this.form.priceAmountUsd : this.form.priceAmount) || 0;
      return this.form.billing_period === "yearly" ? Math.round(amt / 12) : amt;
    },
    load() {
      this.isLoading = true;
      axios.get("super-admin/plans").then(({ data }) => {
        this.plans = data.plans || [];
        this.featureCatalog = data.feature_catalog || [];
        this.backupModes = data.backup_modes || [];
        this.isLoading = false;
      }).catch(() => { this.isLoading = false; });
    },
    priceLabel(p) {
      if (!p.price_monthly && !p.price_monthly_usd) return p.price_label || "Free";
      const pk = p.price_monthly ? "PKR " + Number(p.price_monthly).toLocaleString() : "";
      const us = p.price_monthly_usd ? "$" + Number(p.price_monthly_usd).toLocaleString() : "";
      return [pk, us].filter(Boolean).join(" · ") + " / mo";
    },
    backupLabel(mode) {
      const b = this.backupModes.find(x => x.value === mode);
      return b ? b.label.replace("Manual local backups only", "Manual backup").replace("Daily local backup + cloud", "Daily + cloud") : mode;
    },
    openCreate() { this.form = this.blankForm(); this.$bvModal.show("planEdit"); },
    openEdit(p) {
      const billing = p.billing_period === "yearly" ? "yearly" : "monthly";
      const mult = billing === "yearly" ? 12 : 1;   // show the per-year amount when billed yearly
      this.form = {
        id: p.id, key: p.key, name: p.name, tagline: p.tagline || "", price_label: p.price_label || "",
        billing_period: billing,
        priceAmount: (p.price_monthly || 0) * mult,
        priceAmountUsd: (p.price_monthly_usd || 0) * mult,
        price_monthly: p.price_monthly || 0, price_monthly_usd: p.price_monthly_usd || 0, currency: p.currency || "PKR",
        seat_limit: p.seat_limit || 1, storage_gb: p.storage_gb || 5, backup_mode: p.backup_mode || "local_manual",
        cloud_retention_days: p.cloud_retention_days, all_features: !!p.all_features,
        features: [...(p.features || [])], included: [...(p.included || [])], excluded: [...(p.excluded || [])],
        is_popular: !!p.is_popular,
      };
      this.$bvModal.show("planEdit");
    },
    save() {
      if (this.saving || !this.form.name) return;
      this.saving = true;
      // Normalize the entered price to a monthly rate (yearly ÷ 12) before saving, and record the
      // billing period. price_monthly / price_monthly_usd always hold the per-month value.
      const payload = { ...this.form,
        price_monthly: this.monthlyEquivalent("pkr"),
        price_monthly_usd: this.monthlyEquivalent("usd"),
        billing_period: this.form.billing_period === "yearly" ? "yearly" : "monthly",
      };
      const req = this.form.id
        ? axios.put(`super-admin/plans/${this.form.id}`, payload)
        : axios.post("super-admin/plans", payload);
      req.then(({ data }) => {
        this.saving = false;
        this.$bvModal.hide("planEdit");
        this.$bvToast.toast(data.message || "Saved", { variant: "success", solid: true, title: "Plans" });
        this.load();
      }).catch(e => {
        this.saving = false;
        this.$bvToast.toast((e.response && e.response.data && e.response.data.message) || "Could not save the plan.",
          { variant: "danger", solid: true, title: "Plans" });
      });
    },
    removePlan(p) {
      if (!confirm(`Delete the "${p.name}" plan? This cannot be undone.`)) return;
      axios.delete(`super-admin/plans/${p.id}`).then(({ data }) => {
        this.$bvToast.toast(data.message || "Deleted", { variant: "warning", solid: true, title: "Plans" });
        this.load();
      }).catch(e => this.$bvToast.toast((e.response && e.response.data && e.response.data.message) || "Could not delete.",
        { variant: "danger", solid: true, title: "Plans" }));
    },
  },
};
</script>

<style scoped>
.pm-wrap { color:#2b2b3a; }
.pm-head { display:flex; justify-content:space-between; align-items:flex-start; flex-wrap:wrap; gap:12px; margin-bottom:22px; }
.pm-title { font-size:28px; font-weight:800; margin:0; }
.pm-sub { color:#8a8aa0; font-size:14px; margin-top:4px; max-width:640px; }
.pm-grid { display:grid; grid-template-columns:repeat(auto-fill,minmax(270px,1fr)); gap:16px; }
.pm-card { background:#fff; border:1px solid #ededf3; border-radius:16px; padding:18px; position:relative; }
.pm-card.pm-add { display:flex; align-items:center; justify-content:center; gap:8px; border:2px dashed #d8d2f3; color:#7c5cff; font-weight:700; cursor:pointer; min-height:200px; }
.pm-ribbon { position:absolute; top:-10px; right:14px; background:#2f6bff; color:#fff; font-size:10px; font-weight:800; padding:3px 10px; border-radius:20px; }
.pm-name { font-size:20px; font-weight:800; }
.pm-price { font-size:14px; font-weight:800; color:#1e9e57; margin-top:2px; }
.pm-chips { display:flex; gap:6px; flex-wrap:wrap; margin:10px 0; }
.pm-chip { font-size:11px; font-weight:700; background:#f1f3f8; color:#4b5563; border-radius:20px; padding:2px 9px; }
.pm-feat { font-size:12.5px; color:#55606e; margin-bottom:10px; }
.pm-feat i { color:#1e9e57; }
.pm-onplan { font-size:11.5px; color:#9aa3b2; margin-bottom:12px; }
.pm-cact { display:flex; gap:8px; }
.pm-del { border-color:#f3b4ae !important; background:#fdecec !important; color:#b42318 !important; }
.pm-card label { font-size:12px; font-weight:600; color:#64748b; margin-bottom:4px; }
.pm-feat-head { display:flex; justify-content:space-between; align-items:center; gap:12px; margin:8px 0 10px; }
.pm-feat-grid { border:1px solid #ededf3; border-radius:10px; padding:12px; max-height:240px; overflow:auto;
  display:grid; grid-template-columns:repeat(auto-fill,minmax(190px,1fr)); gap:5px 16px; margin-bottom:8px; }
.pm-feat-item { font-size:12.5px; display:flex; align-items:center; gap:7px; color:#3a4149; margin:0; cursor:pointer; }
.pm-allnote { padding:12px; background:#f3faf5; border:1px solid #cdecd8; border-radius:10px; }
</style>
