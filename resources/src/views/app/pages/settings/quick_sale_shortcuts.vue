<template>
  <div class="main-content">
    <breadcumb :page="'Quick Sale Shortcuts'" :folder="'Settings'" />

    <b-card>
      <b-tabs content-class="mt-3">
        <!-- ---------------------------------------------- My Shortcuts -->
        <b-tab title="My Shortcuts" active>
          <p class="text-muted">
            Your personal Quick Sale keys. These override the company setting.
            Use <strong>Reset</strong> to fall back to the company (or system) default.
          </p>
          <div class="table-responsive">
            <table class="table table-hover">
              <thead>
                <tr>
                  <th>Action</th>
                  <th>System default</th>
                  <th>Company</th>
                  <th>Your shortcut</th>
                  <th class="text-right">Actions</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="action in meta.actions" :key="'u_' + action">
                  <td class="align-middle"><strong>{{ meta.labels[action] || action }}</strong></td>
                  <td class="align-middle"><kbd>{{ meta.defaults[action] }}</kbd></td>
                  <td class="align-middle"><kbd>{{ userCompany[action] || meta.defaults[action] }}</kbd></td>
                  <td class="align-middle" style="max-width:180px">
                    <b-form-select v-model="userChoice[action]" :options="meta.allowed_keys" size="sm" />
                  </td>
                  <td class="text-right align-middle">
                    <b-button size="sm" variant="primary" @click="saveUser(action)">Save</b-button>
                    <b-button size="sm" variant="outline-secondary" @click="resetUser(action)"
                      :disabled="!(action in userOverrides)">Reset</b-button>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
          <b-button variant="outline-danger" size="sm" @click="resetUser()">Reset all my shortcuts</b-button>
        </b-tab>

        <!-- ------------------------------------------ Company Shortcuts -->
        <b-tab title="Company Shortcuts" v-if="canManageCompany">
          <p class="text-muted">
            Company-wide defaults for every cashier (unless a user sets their own).
            <strong>Reset</strong> falls back to the system default.
          </p>
          <div class="table-responsive">
            <table class="table table-hover">
              <thead>
                <tr>
                  <th>Action</th>
                  <th>System default</th>
                  <th>Company shortcut</th>
                  <th class="text-right">Actions</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="action in meta.actions" :key="'c_' + action">
                  <td class="align-middle"><strong>{{ meta.labels[action] || action }}</strong></td>
                  <td class="align-middle"><kbd>{{ meta.defaults[action] }}</kbd></td>
                  <td class="align-middle" style="max-width:180px">
                    <b-form-select v-model="companyChoice[action]" :options="meta.allowed_keys" size="sm" />
                  </td>
                  <td class="text-right align-middle">
                    <b-button size="sm" variant="primary" @click="saveCompany(action)">Save</b-button>
                    <b-button size="sm" variant="outline-secondary" @click="resetCompany(action)"
                      :disabled="!(action in companyOverrides)">Reset</b-button>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
          <b-button variant="outline-danger" size="sm" @click="resetCompany()">Reset all company shortcuts</b-button>
        </b-tab>
      </b-tabs>
    </b-card>
  </div>
</template>

<script>
import axios from "axios";
import { mapGetters } from "vuex";

export default {
  metaInfo: { title: "Quick Sale Shortcuts" },
  data() {
    return {
      meta: { actions: [], labels: {}, defaults: {}, allowed_keys: [], reserved_keys: [] },
      // My scope
      userChoice: {},
      userOverrides: {},
      userCompany: {},   // company-effective, shown as the "Company" column
      // Company scope
      companyChoice: {},
      companyOverrides: {},
    };
  },
  computed: {
    ...mapGetters(["currentUserPermissions"]),
    canManageCompany() {
      return Array.isArray(this.currentUserPermissions)
        && this.currentUserPermissions.includes("quick_sale_shortcuts_company");
    },
  },
  methods: {
    toast(variant, msg) { this.$bvToast.toast(msg, { variant, solid: true, title: "Shortcuts" }); },

    loadUser() {
      axios.get("quick_sale/shortcuts/user").then(r => {
        const d = r.data;
        this.meta = d.meta;
        this.userOverrides = d.overrides || {};
        this.userCompany = d.company || {};
        // pre-fill the selects with the effective values
        this.userChoice = Object.assign({}, d.effective);
      });
    },
    loadCompany() {
      if (!this.canManageCompany) return;
      axios.get("quick_sale/shortcuts/company").then(r => {
        const d = r.data;
        this.meta = d.meta;
        this.companyOverrides = d.overrides || {};
        this.companyChoice = Object.assign({}, d.effective);
      });
    },

    saveUser(action) {
      axios.post("quick_sale/shortcuts/user", { action, shortcut: this.userChoice[action] })
        .then(r => { this.toast("success", r.data.message); this.loadUser(); })
        .catch(e => this.toast("danger", (e.response && e.response.data && e.response.data.message) || "Save failed"));
    },
    resetUser(action) {
      axios.post("quick_sale/shortcuts/user/reset", action ? { action } : {})
        .then(r => { this.toast("success", r.data.message); this.loadUser(); })
        .catch(() => this.toast("danger", "Reset failed"));
    },
    saveCompany(action) {
      axios.post("quick_sale/shortcuts/company", { action, shortcut: this.companyChoice[action] })
        .then(r => { this.toast("success", r.data.message); this.loadCompany(); this.loadUser(); })
        .catch(e => this.toast("danger", (e.response && e.response.data && e.response.data.message) || "Save failed"));
    },
    resetCompany(action) {
      axios.post("quick_sale/shortcuts/company/reset", action ? { action } : {})
        .then(r => { this.toast("success", r.data.message); this.loadCompany(); this.loadUser(); })
        .catch(() => this.toast("danger", "Reset failed"));
    },
  },
  mounted() {
    this.loadUser();
    this.loadCompany();
  },
};
</script>
