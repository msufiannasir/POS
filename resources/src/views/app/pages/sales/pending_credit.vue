<template>
  <div class="main-content">
    <breadcumb :page="'Pending Credit'" :folder="'Sales'" />

    <div v-if="isLoading" class="loading_page spinner spinner-primary mr-3"></div>

    <div v-else class="card">
      <div class="card-body">
        <!-- Summary header -->
        <div class="pc-head">
          <div class="pc-title"><i class="i-Wallet"></i> Pending Credit (Udhaar)</div>
          <div class="pc-summary" v-if="dues.length">
            <span>{{ dues.length }} customer{{ dues.length === 1 ? '' : 's' }} owe you</span>
            <strong>{{ currency }} {{ formatNumber(duesTotal, 2) }}</strong>
          </div>
          <button class="btn btn-sm btn-outline-secondary" @click="load" :disabled="isLoading">
            <i class="i-Reload"></i> Refresh
          </button>
        </div>

        <!-- Search -->
        <div class="pc-search" v-if="dues.length">
          <input type="text" class="form-control" v-model="search" placeholder="Search customer by name or phone…" />
        </div>

        <!-- Empty state -->
        <div v-if="!dues.length" class="text-center text-muted py-5">
          <i class="i-Checked-User" style="font-size:40px;"></i>
          <p class="mt-2 mb-0">No customer has a pending balance.</p>
        </div>

        <!-- Table -->
        <div v-else class="table-responsive">
          <table class="table table-hover pc-table">
            <thead>
              <tr>
                <th>#</th>
                <th>Customer</th>
                <th>Phone</th>
                <th class="text-center">Pending bills</th>
                <th>Last credit sale</th>
                <th class="text-right">Due</th>
                <th class="text-right">Action</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="(c, i) in filteredDues" :key="c.id">
                <td>{{ i + 1 }}</td>
                <td class="pc-name">{{ c.name }}</td>
                <td>{{ c.phone || '—' }}</td>
                <td class="text-center">{{ c.pending_count }}</td>
                <td>{{ c.last_sale ? c.last_sale.substring(0, 10) : '—' }}</td>
                <td class="text-right pc-due">{{ currency }} {{ formatNumber(c.due, 2) }}</td>
                <td class="text-right">
                  <router-link class="btn btn-sm btn-outline-primary" to="/app/People/Customers">
                    <i class="i-Money-2"></i> Pay due
                  </router-link>
                </td>
              </tr>
              <tr v-if="!filteredDues.length">
                <td colspan="7" class="text-center text-muted py-3">No customer matches “{{ search }}”.</td>
              </tr>
            </tbody>
            <tfoot v-if="filteredDues.length">
              <tr>
                <td colspan="5" class="text-right"><strong>Total due (shown)</strong></td>
                <td class="text-right pc-due"><strong>{{ currency }} {{ formatNumber(shownTotal, 2) }}</strong></td>
                <td></td>
              </tr>
            </tfoot>
          </table>
        </div>

        <p class="text-muted small mb-0 mt-2">
          Figures are the unpaid balance on completed credit sales. Collect a payment from
          <router-link to="/app/People/Customers">Customers → “Pay due”</router-link>.
        </p>
      </div>
    </div>
  </div>
</template>

<script>
import { mapGetters } from "vuex";

export default {
  metaInfo: { title: "Pending Credit" },
  data() {
    return {
      isLoading: true,
      dues: [],
      search: "",
    };
  },
  computed: {
    ...mapGetters(["currentUser"]),
    currency() { return (this.currentUser && this.currentUser.currency) ? this.currentUser.currency : ""; },
    duesTotal() { return this.dues.reduce((s, c) => s + (parseFloat(c.due) || 0), 0); },
    filteredDues() {
      const q = (this.search || "").toLowerCase().trim();
      if (!q) return this.dues;
      return this.dues.filter(c =>
        (c.name && c.name.toLowerCase().includes(q)) ||
        (c.phone && String(c.phone).toLowerCase().includes(q))
      );
    },
    shownTotal() { return this.filteredDues.reduce((s, c) => s + (parseFloat(c.due) || 0), 0); },
  },
  methods: {
    makeToast(variant, msg, title) {
      this.$root.$bvToast.toast(msg, { title: title, variant: variant, solid: true });
    },
    // Local number formatter (matches the other sales pages — not a global helper).
    formatNumber(number, dec) {
      const value = (typeof number === "string" ? number : (number || 0).toString()).split(".");
      if (dec <= 0) return value[0];
      let formated = value[1] || "";
      if (formated.length > dec) return `${value[0]}.${formated.substr(0, dec)}`;
      while (formated.length < dec) formated += "0";
      return `${value[0]}.${formated}`;
    },
    load() {
      this.isLoading = true;
      axios.get("clients_pending_dues").then(r => {
        this.dues = (r.data && r.data.clients) ? r.data.clients : [];
      }).catch(() => {
        this.makeToast("danger", "Could not load pending credit.", "Failed");
      }).finally(() => { this.isLoading = false; });
    },
  },
  mounted() {
    this.load();
  },
};
</script>

<style scoped>
.pc-head { display:flex; align-items:center; gap:16px; flex-wrap:wrap; margin-bottom:16px; }
.pc-title { font-size:18px; font-weight:800; color:#2b3a4b; display:flex; align-items:center; gap:8px; }
.pc-summary { display:flex; align-items:center; gap:10px; margin-left:auto; background:rgba(243,156,18,.1); border-radius:8px; padding:8px 14px; font-weight:600; }
.pc-summary strong { font-size:20px; color:#d98200; }
.pc-search { margin-bottom:14px; max-width:360px; }
.pc-table th { font-size:11px; text-transform:uppercase; color:#8a94a6; }
.pc-name { font-weight:600; }
.pc-due { font-weight:800; color:#d98200; font-variant-numeric:tabular-nums; }
</style>
