<template>
  <div class="main-content">
    <breadcumb :page="'Software Updates'" :folder="'Super Admin'" />

    <div v-if="isLoading" class="loading_page spinner spinner-primary mr-3"></div>

    <b-row v-if="!isLoading">
      <b-col lg="7">
        <b-card class="mb-4">
          <h4 class="mb-1">Publish a Software Update</h4>
          <p class="text-muted mb-4">
            Ships the current application code to all desktop shops as a signed update. Each shop sees an
            <b>“Update available”</b> badge, downloads it, and it applies the next time they reopen the app
            (their data is kept). The version must be <b>higher</b> than the last one.
          </p>

          <b-row class="mb-3">
            <b-col sm="6" class="mb-3 mb-sm-0">
              <div class="border rounded p-3 h-100">
                <div class="text-muted small">Current code version</div>
                <div class="h5 mb-0">{{ info.code_version || "—" }}</div>
              </div>
            </b-col>
            <b-col sm="6">
              <div class="border rounded p-3 h-100">
                <div class="text-muted small">Last published</div>
                <div class="h5 mb-0">{{ info.published_version || "none yet" }}</div>
                <div class="text-muted small" v-if="info.published_at">{{ info.published_at }}</div>
              </div>
            </b-col>
          </b-row>

          <b-form @submit.prevent="publish">
            <b-form-group label="New version" description="Format: X.Y.Z (e.g. 4.0.10). Must be greater than the last published version.">
              <b-form-input
                v-model.trim="version"
                placeholder="4.0.10"
                :state="versionState"
                autocomplete="off"
              />
              <b-form-invalid-feedback :state="versionState">
                Use a semver like 4.0.10 that is higher than {{ info.published_version || info.code_version || "0.0.0" }}.
              </b-form-invalid-feedback>
            </b-form-group>

            <b-form-group label="What's new (optional)" description="Shown to shop owners in the update notification.">
              <b-form-textarea
                v-model="changelog"
                rows="4"
                max-rows="8"
                :placeholder="changelogPlaceholder"
              />
            </b-form-group>

            <b-button type="submit" variant="primary" :disabled="publishing || !versionState">
              <i :class="publishing ? 'i-Repeat-2' : 'i-Upload'" class="mr-1"></i>
              {{ publishing ? "Publishing… (this can take a minute)" : "Publish update" }}
            </b-button>
            <b-button variant="outline-secondary" class="ml-2" :disabled="publishing" @click="load">Refresh</b-button>
          </b-form>

          <b-alert v-if="lastResult" :variant="lastResult.ok ? 'success' : 'danger'" show class="mt-3 mb-0">
            {{ lastResult.message }}
          </b-alert>
        </b-card>
      </b-col>

      <b-col lg="5">
        <b-card class="mb-4">
          <h5 class="mb-3">How it works</h5>
          <ol class="pl-3 mb-0" style="font-size:13px; line-height:1.7">
            <li>Make your code changes and build the app.</li>
            <li>Enter the next <b>version</b> + a short <b>what's new</b>, then click <b>Publish</b>.</li>
            <li>The cloud zips the code and <b>signs</b> it (only the cloud can publish).</li>
            <li>Each desktop shop auto-detects it, downloads, and applies on restart.</li>
          </ol>
          <hr />
          <p class="text-muted small mb-0">
            Published releases are <b>immutable</b> — you can't overwrite a version, only publish a higher one.
            This affects <b>code only</b>; product/price changes already sync to shops automatically.
          </p>
        </b-card>
      </b-col>
    </b-row>
  </div>
</template>

<script>
import axios from "axios";

export default {
  metaInfo: { title: "Software Updates" },
  data() {
    return {
      isLoading: true,
      publishing: false,
      info: { code_version: null, published_version: null, published_at: null, suggested_version: "" },
      version: "",
      changelog: "",
      lastResult: null,
      // Real newline so the placeholder renders two lines (an attribute entity shows literally).
      changelogPlaceholder: "• Faster cloud sync\n• Bug fixes",
    };
  },
  computed: {
    // Valid = semver X.Y.Z AND strictly greater than the higher of (published, code) version.
    versionState() {
      if (!/^\d+\.\d+\.\d+$/.test(this.version)) return false;
      const floor = this.info.published_version || this.info.code_version || "0.0.0";
      return this.cmp(this.version, floor) > 0;
    },
  },
  methods: {
    cmp(a, b) {
      const pa = String(a).split(".").map((n) => parseInt(n, 10) || 0);
      const pb = String(b).split(".").map((n) => parseInt(n, 10) || 0);
      for (let i = 0; i < 3; i++) {
        if ((pa[i] || 0) !== (pb[i] || 0)) return (pa[i] || 0) - (pb[i] || 0);
      }
      return 0;
    },
    load() {
      this.isLoading = true;
      this.lastResult = null;
      axios
        .get("super-admin/code/publish-info")
        .then(({ data }) => {
          this.info = data || this.info;
          // pre-fill the suggested next version if the field is empty
          if (!this.version && this.info.suggested_version) this.version = this.info.suggested_version;
        })
        .catch(() => this.makeToast("danger", "Could not load update info"))
        .finally(() => (this.isLoading = false));
    },
    publish() {
      if (this.publishing || !this.versionState) return;
      this.publishing = true;
      this.lastResult = null;
      axios
        .post("super-admin/code/publish", { version: this.version, changelog: this.changelog })
        .then(({ data }) => {
          this.lastResult = { ok: true, message: (data && data.message) || ("Published " + this.version + ".") };
          this.makeToast("success", this.lastResult.message);
          this.changelog = "";
          this.load();
        })
        .catch((e) => {
          const msg = (e.response && e.response.data && e.response.data.message) || "Publish failed.";
          this.lastResult = { ok: false, message: msg };
          this.makeToast("danger", msg);
        })
        .finally(() => (this.publishing = false));
    },
    makeToast(variant, msg) {
      this.$bvToast.toast(msg, { variant, solid: true, title: "Software Updates" });
    },
  },
  mounted() {
    this.load();
  },
};
</script>
