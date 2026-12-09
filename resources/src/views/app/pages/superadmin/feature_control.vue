<template>
  <div class="main-content">
    <breadcumb :page_title="'Feature Control'" :folder="'Super Admin'" />

    <div class="fc-head">
      <div>
        <h1 class="fc-title"><i class="i-Gears"></i> Feature Control</h1>
        <p class="fc-sub">Choose which features each shop can use — turn on what the shop has paid for. A feature that's off is hidden and blocked for that site (and syncs to its desktop app).</p>
      </div>
    </div>

    <div class="fc-card">
      <!-- Site picker -->
      <div class="fc-siterow">
        <label class="fc-sitelabel">Site</label>
        <b-form-select v-model="companyId" :options="companyOptions" @change="loadFeatures" class="fc-siteselect" />
        <div class="fc-topactions" v-if="companyId">
          <button class="btn btn-sm btn-outline-primary" @click="setAll(true)">Enable all</button>
          <button class="btn btn-sm btn-outline-secondary" @click="setAll(false)">Disable all</button>
        </div>
      </div>

      <div v-if="!companyId" class="fc-empty">Select a site to manage its features.</div>
      <div v-else-if="isLoading" class="fc-empty">Loading features…</div>

      <template v-else>
        <!-- Site features -->
        <div class="fc-group" v-if="siteFeatures.length">
          <div class="fc-grouphead">
            <span><i class="i-Monitor-2"></i> Site features</span>
            <span class="fc-groupcount">{{ siteFeatures.filter(f => f.enabled).length }}/{{ siteFeatures.length }} on</span>
          </div>
          <div class="fc-grid">
            <label v-for="f in siteFeatures" :key="f.key" class="fc-item">
              <input type="checkbox" :checked="f.enabled" @change="toggle(f, $event)" />
              <span class="fc-label">{{ f.label }}</span>
            </label>
          </div>
        </div>

        <!-- Mobile / phone features -->
        <div class="fc-group fc-group-mobile" v-if="mobileFeatures.length">
          <div class="fc-grouphead">
            <span><i class="i-Smartphone-4"></i> Mobile / phone features</span>
            <span class="fc-groupcount">{{ mobileFeatures.filter(f => f.enabled).length }}/{{ mobileFeatures.length }} on</span>
          </div>
          <div class="fc-grid">
            <label v-for="f in mobileFeatures" :key="f.key" class="fc-item">
              <input type="checkbox" :checked="f.enabled" @change="toggle(f, $event)" />
              <span class="fc-label">{{ f.label }}</span>
            </label>
          </div>
        </div>

        <div class="fc-footer">
          <span class="text-muted small">{{ enabledCount }} of {{ features.length }} features on for {{ companyName }}</span>
          <button class="btn btn-primary" :disabled="busy" @click="save">
            {{ busy ? 'Saving…' : 'Save features' }}
          </button>
        </div>
      </template>
    </div>
  </div>
</template>

<script>
export default {
  metaInfo: { title: "Feature Control" },
  data() {
    return {
      companies: [],
      companyId: null,
      features: [],
      isLoading: false,
      busy: false,
    };
  },
  computed: {
    companyOptions() {
      return [{ value: null, text: "— Select a site —" }]
        .concat(this.companies.map(c => ({ value: c.id, text: c.name })));
    },
    companyName() {
      const c = this.companies.find(c => c.id === this.companyId);
      return c ? c.name : "";
    },
    enabledCount() { return this.features.filter(f => f.enabled).length; },
    // Split the list into Site vs Mobile groups so the page is easy to scan.
    siteFeatures() { return this.features.filter(f => (f.group || "site") !== "mobile"); },
    mobileFeatures() { return this.features.filter(f => f.group === "mobile"); },
  },
  methods: {
    makeToast(variant, msg, title) { this.$root.$bvToast.toast(msg, { title, variant, solid: true }); },
    toggle(f, e) { f.enabled = e.target.checked; },
    setAll(on) { this.features.forEach(f => { f.enabled = on; }); },
    loadCompanies() {
      axios.get("super-admin/companies").then(({ data }) => {
        this.companies = data.companies || [];
      }).catch(() => this.makeToast("danger", "Could not load sites.", "Failed"));
    },
    loadFeatures() {
      if (!this.companyId) { this.features = []; return; }
      this.isLoading = true;
      axios.get("super-admin/companies/" + this.companyId + "/features").then(({ data }) => {
        this.features = (data && data.features) || [];
      }).catch(() => {
        this.makeToast("danger", "Could not load this site's features.", "Failed");
      }).finally(() => { this.isLoading = false; });
    },
    save() {
      if (!this.companyId) return;
      const disabled = this.features.filter(f => !f.enabled).map(f => f.key);
      this.busy = true;
      axios.put("super-admin/companies/" + this.companyId + "/features", { disabled }).then(() => {
        this.makeToast("success", "Feature access updated for " + this.companyName + ".", "Saved");
      }).catch(() => {
        this.makeToast("danger", "Could not save.", "Failed");
      }).finally(() => { this.busy = false; });
    },
  },
  mounted() { this.loadCompanies(); },
};
</script>

<style scoped>
.fc-head { margin-bottom: 14px; }
.fc-title { font-size: 22px; font-weight: 800; color: #2b3a4b; display: flex; align-items: center; gap: 10px; margin: 0; }
.fc-sub { color: #8a94a6; font-size: 13px; margin: 4px 0 0; max-width: 760px; }
.fc-card { background: #fff; border-radius: 12px; box-shadow: 0 2px 10px rgba(0,0,0,.05); padding: 18px; }
.fc-siterow { display: flex; align-items: center; gap: 12px; flex-wrap: wrap; border-bottom: 1px solid #eef0f4; padding-bottom: 14px; margin-bottom: 14px; }
.fc-sitelabel { font-weight: 700; color: #2b3a4b; margin: 0; }
.fc-siteselect { max-width: 320px; }
.fc-topactions { display: flex; gap: 8px; margin-left: auto; }
.fc-empty { color: #8a94a6; font-size: 14px; padding: 14px 4px; }
.fc-group { margin-bottom: 18px; }
.fc-group-mobile { margin-top: 6px; }
.fc-grouphead { display: flex; align-items: center; justify-content: space-between; font-size: 13px; font-weight: 800; text-transform: uppercase; letter-spacing: .5px; color: #5a4db3; background: #f3f0ff; border-radius: 8px; padding: 8px 12px; margin-bottom: 10px; }
.fc-grouphead i { margin-right: 6px; }
.fc-groupcount { font-size: 11px; font-weight: 700; color: #8a94a6; letter-spacing: 0; text-transform: none; }
.fc-grid { display: grid; grid-template-columns: repeat(2, minmax(0,1fr)); gap: 10px 32px; }
@media (max-width: 700px) { .fc-grid { grid-template-columns: 1fr; } }
.fc-item { display: flex; align-items: center; gap: 10px; padding: 8px 10px; border-radius: 8px; margin: 0; cursor: pointer; }
.fc-item:hover { background: #f6f8fb; }
.fc-item input { width: 17px; height: 17px; }
.fc-label { font-weight: 600; color: #2b3a4b; }
.fc-footer { display: flex; align-items: center; justify-content: space-between; border-top: 1px solid #eef0f4; margin-top: 14px; padding-top: 14px; }
</style>
