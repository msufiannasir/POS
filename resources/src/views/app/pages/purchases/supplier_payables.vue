<template>
  <div class="main-content">
    <breadcumb :page="'Supplier Payables'" :folder="'Purchases'" />

    <div v-if="isLoading" class="loading_page spinner spinner-primary mr-3"></div>

    <div v-else class="card">
      <div class="card-body">
        <!-- Summary header -->
        <div class="pc-head">
          <div class="pc-title"><i class="i-Receipt"></i> Supplier Payables (Credit Purchases)</div>
          <div class="pc-summary" v-if="dues.length">
            <span>You owe {{ dues.length }} supplier{{ dues.length === 1 ? '' : 's' }}</span>
            <strong>{{ currency }} {{ formatNumber(duesTotal, 2) }}</strong>
          </div>
          <button class="btn btn-sm btn-outline-secondary" @click="load" :disabled="isLoading">
            <i class="i-Reload"></i> Refresh
          </button>
        </div>

        <!-- Search -->
        <div class="pc-search" v-if="dues.length">
          <input type="text" class="form-control" v-model="search" placeholder="Search supplier by name or phone…" />
        </div>

        <!-- Empty state -->
        <div v-if="!dues.length" class="text-center text-muted py-5">
          <i class="i-Checked-User" style="font-size:40px;"></i>
          <p class="mt-2 mb-0">You have no pending balance with any supplier.</p>
        </div>

        <!-- Table -->
        <div v-else class="table-responsive">
          <table class="table table-hover pc-table">
            <thead>
              <tr>
                <th>#</th>
                <th>Supplier</th>
                <th>Phone</th>
                <th class="text-center">Pending bills</th>
                <th>Last credit purchase</th>
                <th class="text-right">Due</th>
                <th class="text-right">Action</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="(s, i) in filteredDues" :key="s.id">
                <td>{{ i + 1 }}</td>
                <td class="pc-name">{{ s.name }}</td>
                <td>{{ s.phone || '—' }}</td>
                <td class="text-center">{{ s.pending_count }}</td>
                <td>{{ s.last_purchase ? s.last_purchase.substring(0, 10) : '—' }}</td>
                <td class="text-right pc-due">{{ currency }} {{ formatNumber(s.due, 2) }}</td>
                <td class="text-right">
                  <router-link class="btn btn-sm btn-outline-primary" to="/app/People/Suppliers">
                    <i class="i-Money-2"></i> Pay due
                  </router-link>
                </td>
              </tr>
              <tr v-if="!filteredDues.length">
                <td colspan="7" class="text-center text-muted py-3">No supplier matches “{{ search }}”.</td>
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
          Figures are the unpaid balance on received purchases. Pay a supplier from
          <router-link to="/app/People/Suppliers">Suppliers → “Pay due”</router-link>.
        </p>
      </div>
    </div>
  </div>
</template>

<script>
import { mapGetters } from "vuex";

export default {
  metaInfo: { title: "Supplier Payables" },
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
      return this.dues.filter(s =>
        (s.name && s.name.toLowerCase().includes(q)) ||
        (s.phone && String(s.phone).toLowerCase().includes(q))
      );
    },
    shownTotal() { return this.filteredDues.reduce((s, c) => s + (parseFloat(c.due) || 0), 0); },
  },
  methods: {
    makeToast(variant, msg, title) {
      this.$root.$bvToast.toast(msg, { title: title, variant: variant, solid: true });
    },
    // Local number formatter (matches the other purchase/sales pages — not a global helper).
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
      axios.get("providers_pending_dues").then(r => {
        this.dues = (r.data && r.data.providers) ? r.data.providers : [];
      }).catch(() => {
        this.makeToast("danger", "Could not load supplier payables.", "Failed");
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
