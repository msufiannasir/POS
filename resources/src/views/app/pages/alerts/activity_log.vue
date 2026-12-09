<template>
  <div class="main-content">
    <breadcumb :page="'Activity Log'" :folder="'Dashboard'" />

    <div class="al-head">
      <div>
        <h1 class="al-title"><i class="i-Shield"></i> Activity Log</h1>
        <p class="al-sub">Who did what — deleted bills, big discounts, customer deletes, and more.</p>
      </div>
      <button class="btn btn-outline-primary btn-sm" @click="load" :disabled="isLoading"><i class="i-Reload"></i> Refresh</button>
    </div>

    <div class="al-filters">
      <!-- Staff filter: pick a staff member to see ALL their activity. -->
      <label class="al-check" style="font-weight:600;color:#2b3a4b;">Staff
        <select v-model="userId" @change="onStaffSelect" class="form-control al-select" style="min-width:180px;">
          <option value="">All staff</option>
          <option v-for="s in staff" :key="s.id" :value="String(s.id)">{{ s.name }}</option>
        </select>
      </label>
      <span v-if="userId && !staffHas(userId)" class="al-userchip">
        <i class="i-Administrator"></i> <strong>{{ userName || ('User #' + userId) }}</strong>
        <a href="#" class="al-clear" @click.prevent="clearUser">✕ all staff</a>
      </span>
      <label class="al-check"><input type="checkbox" v-model="onlySensitive" @change="load" /> Only important actions</label>
      <select v-model="action" @change="load" class="form-control al-select">
        <option value="">All actions</option>
        <option value="sale.delete">Deleted a sale</option>
        <option value="sale.restore">Restored a sale</option>
        <option value="purchase.delete">Deleted a purchase</option>
        <option value="stock.change">Stock change</option>
        <option value="product.delete">Deleted a product</option>
        <option value="discount.large">Large discount</option>
        <option value="customer.delete">Deleted a customer</option>
      </select>
    </div>

    <div v-if="isLoading" class="loading_page spinner spinner-primary mr-3"></div>

    <div v-else class="al-card">
      <div v-if="!logs.length" class="text-center text-muted py-5">
        <i class="i-Shield" style="font-size:38px;"></i>
        <p class="mt-2 mb-0">No activity recorded yet.</p>
      </div>
      <table v-else class="table table-hover al-table">
        <thead>
          <tr><th>When</th><th>Who</th><th>Action</th><th>Details</th></tr>
        </thead>
        <tbody>
          <tr v-for="e in logs" :key="e.id" :class="{ 'al-row-hot': e.sensitive }">
            <td class="al-time">{{ fmtTime(e.created_at) }}</td>
            <td class="al-user">{{ e.user || '—' }}</td>
            <td>
              <span class="al-badge" :class="badgeClass(e.action)">{{ actionLabel(e.action) }}</span>
              <i v-if="e.sensitive" class="i-Danger al-flag" title="Important action"></i>
            </td>
            <td class="al-desc">{{ e.description }}</td>
          </tr>
        </tbody>
      </table>
    </div>

    <p class="text-muted small mt-2">Prototype — records sale deletes, large discounts, and customer deletes. More actions can be added.</p>
  </div>
</template>

<script>
export default {
  metaInfo: { title: "Activity Log" },
  data() {
    return { isLoading: true, logs: [], staff: [], onlySensitive: false, action: "", userId: "", userName: "" };
  },
  methods: {
    makeToast(variant, msg, title) { this.$root.$bvToast.toast(msg, { title, variant, solid: true }); },
    fmtTime(t) { return t ? String(t).substring(0, 16).replace("T", " ") : "—"; },
    actionLabel(a) {
      const m = {
        "sale.delete": "Deleted sale", "sale.restore": "Restored sale", "discount.large": "Large discount",
        "customer.delete": "Deleted customer", "product.delete": "Deleted product", "stock.change": "Stock change",
        "product.add_stock": "Added stock", "ai.command": "Voice command",
        "purchase.delete": "Deleted purchase", "purchase.restore": "Restored purchase", "product.restore": "Restored product",
      };
      return m[a] || a;
    },
    badgeClass(a) {
      if (a === "sale.delete" || a === "product.delete" || a === "purchase.delete") return "al-b-red";
      if (a === "discount.large") return "al-b-purple";
      if (a === "customer.delete") return "al-b-amber";
      if (a === "stock.change" || a === "product.add_stock") return "al-b-green";
      return "al-b-grey";
    },
    staffHas(id) { return (this.staff || []).some(s => String(s.id) === String(id)); },
    onStaffSelect() {
      const s = (this.staff || []).find(x => String(x.id) === String(this.userId));
      this.userName = s ? s.name : "";
      // Keep the URL clean when choosing from the dropdown (vs arriving via a staff-card link).
      if (this.$route.query.user) this.$router.replace({ path: "/app/activity_log" }).catch(() => {});
      this.load();
    },
    load() {
      this.isLoading = true;
      const params = {};
      if (this.onlySensitive) params.sensitive = 1;
      if (this.action) params.action = this.action;
      if (this.userId) params.user_id = this.userId;
      axios.get("activity_logs", { params }).then(r => {
        this.logs = (r.data && r.data.logs) ? r.data.logs : [];
        if (r.data && r.data.staff) this.staff = r.data.staff;
      }).catch(() => {
        this.makeToast("danger", "Could not load the activity log.", "Failed");
      }).finally(() => { this.isLoading = false; });
    },
    // Read the ?user=&uname= filter from the URL (set when a staff row is clicked).
    applyRouteFilter() {
      this.userId = this.$route.query.user || "";
      this.userName = this.$route.query.uname || "";
    },
    clearUser() {
      this.userId = "";
      this.userName = "";
      if (this.$route.query.user) this.$router.replace({ path: "/app/activity_log" });
      this.load();
    },
  },
  watch: {
    "$route.query.user": function () { this.applyRouteFilter(); this.load(); },
  },
  mounted() { this.applyRouteFilter(); this.load(); },
};
</script>

<style scoped>
.al-head { display:flex; align-items:flex-start; justify-content:space-between; margin-bottom:14px; }
.al-title { font-size:22px; font-weight:800; color:#2b3a4b; display:flex; align-items:center; gap:10px; margin:0; }
.al-sub { color:#8a94a6; font-size:13px; margin:4px 0 0; }
.al-filters { display:flex; align-items:center; gap:16px; margin-bottom:14px; flex-wrap:wrap; }
.al-userchip { background:#f0e6f6; color:#6c3483; border-radius:20px; padding:5px 14px; font-size:13px; display:inline-flex; align-items:center; gap:6px; }
.al-clear { color:#8e44ad; font-weight:700; margin-left:8px; text-decoration:underline; }
.al-check { font-size:13px; color:#55617a; display:flex; align-items:center; gap:6px; margin:0; }
.al-select { max-width:220px; }
.al-card { background:#fff; border-radius:12px; box-shadow:0 2px 10px rgba(0,0,0,.05); padding:8px 4px; }
.al-table th { font-size:11px; text-transform:uppercase; color:#9aa3b2; }
.al-time { color:#8a94a6; white-space:nowrap; }
.al-user { font-weight:600; color:#2b3a4b; }
.al-desc { color:#55617a; }
.al-row-hot { background:#fffaf4; }
.al-badge { font-size:11px; font-weight:700; border-radius:20px; padding:2px 10px; color:#fff; }
.al-b-red { background:#e53935; } .al-b-purple { background:#8e44ad; } .al-b-amber { background:#d98200; } .al-b-grey { background:#8a94a6; } .al-b-green { background:#27ae60; }
.al-flag { color:#e53935; margin-left:6px; }
</style>
