<template>
  <div class="main-content">
    <breadcumb :page="'Custom Domains'" :folder="'Settings'"/>

    <b-card class="wrapper">
      <div class="mb-3">
        <b-button variant="primary" class="btn-rounded" @click="openAdd()">
          <i class="i-Add"></i> Add Custom Domain
        </b-button>
      </div>

      <b-table :items="domains" :fields="fields" responsive show-empty empty-text="No domains yet.">
        <template #cell(type)="d">
          <b-badge :variant="d.item.type === 'subdomain' ? 'info' : 'primary'">{{ d.item.type }}</b-badge>
        </template>
        <template #cell(status)="d">
          <b-badge :variant="d.item.verified_at ? 'success' : 'warning'">
            {{ d.item.verified_at ? 'Verified' : 'Pending' }}
          </b-badge>
          <b-badge class="ml-1" :variant="sslVariant(d.item.ssl_status)">SSL: {{ d.item.ssl_status }}</b-badge>
          <b-badge v-if="d.item.is_primary" class="ml-1" variant="dark">primary</b-badge>
        </template>
        <template #cell(actions)="d">
          <b-button v-if="!d.item.verified_at" size="sm" variant="outline-success" @click="verify(d.item)">Verify</b-button>
        </template>
      </b-table>
    </b-card>

    <!-- Add domain modal -->
    <b-modal hide-footer id="addDomain" title="Add Custom Domain">
      <b-form @submit.prevent="addDomain">
        <label>Domain (e.g. abx.com)</label>
        <b-form-input v-model="newDomain" placeholder="abx.com" required/>
        <b-button type="submit" class="mt-3" variant="primary" :disabled="submitting">Add</b-button>
      </b-form>

      <!-- DNS instructions shown after add -->
      <div v-if="dns" class="mt-4">
        <h6>Create these DNS records at your registrar, then click Verify:</h6>
        <b-table small :items="dnsRows" :fields="['type','host','value']"></b-table>
        <small class="text-muted">DNS can take minutes to a few hours to propagate.</small>
      </div>
    </b-modal>
  </div>
</template>

<script>
import axios from "axios";

export default {
  data() {
    return {
      domains: [],
      newDomain: "",
      submitting: false,
      dns: null,
      fields: [
        { key: "domain", label: "Domain" },
        { key: "type", label: "Type" },
        { key: "status", label: "Status" },
        { key: "actions", label: "" },
      ],
    };
  },
  computed: {
    dnsRows() {
      if (!this.dns) return [];
      return [
        { type: "TXT", host: this.dns.TXT.host, value: this.dns.TXT.value },
        { type: "A", host: this.dns.A.host, value: this.dns.A.value },
      ];
    },
  },
  methods: {
    getDomains() {
      axios.get("company-domains").then(({ data }) => { this.domains = data.domains; });
    },
    openAdd() { this.newDomain = ""; this.dns = null; this.$bvModal.show("addDomain"); },
    addDomain() {
      this.submitting = true;
      axios.post("company-domains", { domain: this.newDomain }).then(({ data }) => {
        this.submitting = false;
        this.dns = data.dns_instructions;
        this.makeToast("success", "Domain added — create the DNS records shown.");
        this.getDomains();
      }).catch((e) => {
        this.submitting = false;
        this.makeToast("danger", e.response?.data?.message || "Add failed");
      });
    },
    verify(item) {
      axios.post(`company-domains/${item.id}/verify`).then(() => {
        this.makeToast("success", `${item.domain} verified`); this.getDomains();
      }).catch((e) => {
        this.makeToast("warning", e.response?.data?.message || "Not verified yet");
      });
    },
    sslVariant(s) { return s === "issued" ? "success" : s === "failed" ? "danger" : "secondary"; },
    makeToast(variant, msg) { this.$bvToast.toast(msg, { variant, solid: true, title: "Domains" }); },
  },
  mounted() { this.getDomains(); },
};
</script>
