<template>
  <div class="main-content">
    <breadcumb :page="'Feature Access'" :folder="'Settings'" />

    <div class="fa-head">
      <div>
        <h1 class="fa-title"><i class="i-Gears"></i> Feature Access</h1>
        <p class="fa-sub">Turn sections ON or OFF for your shop. A section that's off is hidden from the menu for everyone here.</p>
      </div>
      <div class="fa-actions-top">
        <button class="btn btn-sm btn-outline-secondary" @click="setAll(true)">Enable all</button>
        <button class="btn btn-sm btn-outline-secondary" @click="setAll(false)">Disable all</button>
      </div>
    </div>

    <div v-if="isLoading" class="loading_page spinner spinner-primary mr-3"></div>

    <div v-else class="fa-card">
      <div class="fa-grid">
        <label v-for="f in features" :key="f.key" class="fa-item" :class="{ 'fa-locked': f.locked }">
          <input type="checkbox" :checked="f.enabled" :disabled="f.locked" @change="toggle(f, $event)" />
          <span class="fa-label">{{ f.label }}</span>
          <span v-if="f.locked" class="fa-lock" title="Turned off by your provider — contact them to enable"><i class="i-Lock"></i> locked</span>
        </label>
      </div>

      <div class="fa-footer">
        <span class="text-muted small">{{ enabledCount }} of {{ features.length }} sections on{{ lockedCount ? (' · ' + lockedCount + ' locked by provider') : '' }}</span>
        <button class="btn btn-primary" :disabled="busy" @click="save">{{ busy ? 'Saving…' : 'Save changes' }}</button>
      </div>
    </div>

    <p class="text-muted small mt-2">Changes apply after a quick reload. Locked sections were turned off by your provider and can't be enabled here.</p>
  </div>
</template>

<script>
export default {
  metaInfo: { title: "Feature Access" },
  data() {
    return { isLoading: true, busy: false, features: [] };
  },
  computed: {
    enabledCount() { return this.features.filter(f => f.enabled).length; },
    lockedCount() { return this.features.filter(f => f.locked).length; },
  },
  methods: {
    makeToast(variant, msg, title) { this.$root.$bvToast.toast(msg, { title, variant, solid: true }); },
    toggle(f, e) { if (!f.locked) f.enabled = e.target.checked; },
    setAll(on) { this.features.forEach(f => { if (!f.locked) f.enabled = on; }); },
    load() {
      this.isLoading = true;
      axios.get("my/features").then(r => {
        this.features = (r.data && r.data.features) ? r.data.features : [];
      }).catch(e => {
        const m = (e.response && e.response.data && e.response.data.message) || "Could not load feature access.";
        this.makeToast("danger", m, "Failed");
      }).finally(() => { this.isLoading = false; });
    },
    save() {
      const disabled = this.features.filter(f => !f.locked && !f.enabled).map(f => f.key);
      this.busy = true;
      axios.put("my/features", { disabled }).then(() => {
        this.makeToast("success", "Saved. Reloading to apply…", "Feature access");
        setTimeout(() => window.location.reload(), 900);
      }).catch(e => {
        const m = (e.response && e.response.data && e.response.data.message) || "Could not save.";
        this.makeToast("danger", m, "Failed");
        this.busy = false;
      });
    },
  },
  mounted() { this.load(); },
};
</script>

<style scoped>
.fa-head { display:flex; align-items:flex-start; justify-content:space-between; margin-bottom:14px; gap:16px; }
.fa-title { font-size:22px; font-weight:800; color:#2b3a4b; display:flex; align-items:center; gap:10px; margin:0; }
.fa-sub { color:#8a94a6; font-size:13px; margin:4px 0 0; }
.fa-actions-top { display:flex; gap:8px; }
.fa-card { background:#fff; border-radius:12px; box-shadow:0 2px 10px rgba(0,0,0,.05); padding:18px; }
.fa-grid { display:grid; grid-template-columns:repeat(2, minmax(0,1fr)); gap:10px 32px; }
@media (max-width:700px){ .fa-grid { grid-template-columns:1fr; } }
.fa-item { display:flex; align-items:center; gap:10px; padding:8px 10px; border-radius:8px; margin:0; cursor:pointer; }
.fa-item:hover { background:#f6f8fb; }
.fa-item input { width:17px; height:17px; }
.fa-label { font-weight:600; color:#2b3a4b; }
.fa-locked { opacity:.6; cursor:not-allowed; }
.fa-lock { margin-left:auto; font-size:11px; color:#d98200; font-weight:700; }
.fa-footer { display:flex; align-items:center; justify-content:space-between; border-top:1px solid #eef0f4; margin-top:14px; padding-top:14px; }
</style>
