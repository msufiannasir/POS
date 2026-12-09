<template>
  <div class="main-content">
    <breadcumb :page="'Mobile Sale'" :folder="'Sales'" />

    <div class="ms-head">
      <div>
        <h1 class="ms-title"><i class="i-Smartphone-4"></i> Mobile Sale</h1>
        <p class="ms-sub">Sales sent from paired phones ("Sell here") — approve to complete, or reject.</p>
      </div>
      <button class="btn btn-outline-primary btn-sm" @click="load" :disabled="isLoading">
        <i class="i-Reload"></i> Refresh
      </button>
    </div>

    <div class="ms-tabs">
      <button v-for="t in tabs" :key="t.key" :class="{ on: status === t.key }" @click="status = t.key; load()">
        {{ t.label }}<span v-if="t.key === 'pending' && pendingCount" class="ms-badge">{{ pendingCount }}</span>
      </button>
    </div>

    <div v-if="isLoading" class="loading_page spinner spinner-primary mr-3"></div>

    <div v-else>
      <div v-if="!requests.length" class="ms-empty">
        {{ status === 'pending' ? 'No mobile sales waiting for approval.' : 'Nothing here.' }}
      </div>

      <div v-else class="ms-list">
        <div v-for="r in requests" :key="r.id" class="ms-card" :class="'st-' + r.status">
          <div class="ms-card-top">
            <div>
              <span class="ms-phone"><i class="i-Smartphone-4"></i> {{ r.device_label }}</span>
              <small class="ms-time">{{ r.created_at }}</small>
            </div>
            <span class="ms-status" :class="'badge-' + r.status">{{ r.status }}</span>
          </div>

          <table class="ms-items">
            <thead><tr><th>Item</th><th class="text-right">Qty</th><th class="text-right">Price</th><th class="text-right">Line</th></tr></thead>
            <tbody>
              <tr v-for="(it, i) in r.items" :key="i">
                <td><span class="ms-iname">{{ it.name || it.code }}</span><small class="ms-icode">{{ it.code }}</small></td>
                <td class="text-right">{{ fmt(it.qty) }}</td>
                <td class="text-right">{{ cur }} {{ fmt(it.price) }}</td>
                <td class="text-right">{{ cur }} {{ fmt(it.qty * it.price) }}</td>
              </tr>
            </tbody>
          </table>

          <div class="ms-foot">
            <div class="ms-totals">
              <span v-if="r.discount > 0" class="ms-disc">Discount − {{ cur }} {{ fmt(r.discount) }}</span>
              <span class="ms-pay">{{ r.payment }}</span>
              <strong class="ms-grand">{{ cur }} {{ fmt(r.grand_total) }}</strong>
            </div>
            <div v-if="r.status === 'pending'" class="ms-actions">
              <button class="btn btn-sm btn-success" :disabled="busy === r.id" @click="approve(r)">
                <i class="i-Yes"></i> {{ busy === r.id ? 'Approving…' : 'Approve' }}
              </button>
              <button class="btn btn-sm btn-outline-primary" :disabled="busy === r.id" @click="edit(r)">
                <i class="i-Pen-2"></i> Edit
              </button>
              <button class="btn btn-sm btn-outline-danger" :disabled="busy === r.id" @click="reject(r)">
                <i class="i-Close"></i> Reject
              </button>
            </div>
            <div v-else-if="r.status === 'approved'" class="ms-done">
              <i class="i-Check"></i> Sale #{{ r.sale_id }}
            </div>
            <div v-else-if="r.status === 'rejected'" class="ms-rej">
              Rejected<span v-if="r.reject_reason"> — {{ r.reject_reason }}</span>
            </div>
          </div>
        </div>
      </div>
    </div>

    <b-modal id="ms-reject" title="Reject mobile sale" ok-variant="danger" ok-title="Reject" cancel-title="Cancel" centered @ok="doReject">
      <p class="mb-2">Reject this phone sale? Nothing will be sold.</p>
      <b-form-textarea v-model="rejectReason" placeholder="Reason (optional) — shown on the phone" rows="2" max-rows="4"></b-form-textarea>
    </b-modal>

    <b-modal id="ms-edit" title="Edit mobile sale" ok-title="Save changes" cancel-title="Cancel" centered size="lg"
             :ok-disabled="!editItems.length || busyEdit" @ok="saveEdit">
      <p class="ms-edit-note">Adjust quantities, remove items, or change the discount / payment, then Save. Prices stay at your catalog rate.</p>
      <table class="ms-edit-table">
        <thead><tr><th>Item</th><th class="text-center">Qty</th><th class="text-right">Price</th><th class="text-right">Line</th><th></th></tr></thead>
        <tbody>
          <tr v-for="(it, i) in editItems" :key="i">
            <td><strong>{{ it.name || it.code }}</strong><br><small class="text-muted">{{ it.code }}</small></td>
            <td class="text-center"><input type="number" min="1" step="1" class="ms-qty-in" v-model.number="it.qty"></td>
            <td class="text-right">{{ cur }} {{ fmt(it.price) }}</td>
            <td class="text-right">{{ cur }} {{ fmt((it.qty || 0) * it.price) }}</td>
            <td class="text-right"><button type="button" class="ms-x" @click="editItems.splice(i, 1)" title="Remove">&times;</button></td>
          </tr>
          <tr v-if="!editItems.length"><td colspan="5" class="text-center text-muted">No items — add at least one to save.</td></tr>
        </tbody>
      </table>
      <div class="ms-edit-foot">
        <label>Discount ({{ cur }})<input type="number" min="0" step="1" class="ms-small-in" v-model.number="editDiscount"></label>
        <label>Payment
          <select class="ms-small-in" v-model="editPayment">
            <option value="cash">Cash</option><option value="card">Card</option>
            <option value="easypaisa">Easypaisa</option><option value="jazzcash">JazzCash</option>
            <option value="bank">Bank</option><option value="raast">Raast</option>
          </select>
        </label>
        <!-- Payment-proof photo the phone attached (e.g. an Easypaisa/JazzCash screenshot). -->
        <div v-if="editProof" class="ms-edit-proof">
          <span class="ms-proof-label">Payment Proof</span>
          <a :href="editProof" target="_blank" rel="noopener" title="Open full size">
            <img :src="editProof" alt="Payment proof" class="ms-proof-img">
          </a>
        </div>
        <div class="ms-edit-total">Total: <strong>{{ cur }} {{ fmt(editGrand) }}</strong></div>
      </div>
    </b-modal>
  </div>
</template>

<script>
import { mapGetters } from "vuex";

export default {
  metaInfo: { title: "Mobile Sale" },
  data() {
    return {
      isLoading: true,
      busy: null,
      status: "pending",
      requests: [],
      pendingCount: 0,
      rejectTarget: null,
      rejectReason: "",
      editTarget: null,
      editItems: [],
      editDiscount: 0,
      editPayment: "cash",
      editProof: null,
      busyEdit: false,
      tabs: [
        { key: "pending", label: "Pending" },
        { key: "approved", label: "Approved" },
        { key: "rejected", label: "Rejected" },
        { key: "all", label: "All" },
      ],
      _timer: null,
    };
  },
  computed: {
    ...mapGetters(["currentUser"]),
    cur() { return (this.currentUser && this.currentUser.currency) ? this.currentUser.currency : ""; },
    editGrand() {
      const sub = this.editItems.reduce((s, it) => s + (parseFloat(it.qty) || 0) * (parseFloat(it.price) || 0), 0);
      return Math.max(0, sub - (parseFloat(this.editDiscount) || 0));
    },
  },
  mounted() {
    this.load();
    // Light poll so new phone sales appear without a manual refresh.
    this._timer = setInterval(() => { if (this.status === "pending") this.load(true); this.refreshCount(); }, 8000);
  },
  beforeDestroy() {
    if (this._timer) clearInterval(this._timer);
  },
  methods: {
    makeToast(variant, msg, title) {
      this.$root.$bvToast.toast(msg, { title: title, variant: variant, solid: true });
    },
    fmt(n) {
      const v = parseFloat(n) || 0;
      return v.toLocaleString(undefined, { minimumFractionDigits: 0, maximumFractionDigits: 2 });
    },
    load(silent) {
      if (!silent) this.isLoading = true;
      axios.get("mobile-sales", { params: { status: this.status } })
        .then(({ data }) => { this.requests = (data && data.requests) || []; })
        .catch(() => { if (!silent) this.makeToast("danger", "Could not load mobile sales.", "Failed"); })
        .then(() => { this.isLoading = false; this.refreshCount(); });
    },
    refreshCount() {
      axios.get("mobile-sales/pending-count")
        .then(({ data }) => { this.pendingCount = (data && data.count) || 0; })
        .catch(() => {});
    },
    approve(r) {
      this.busy = r.id;
      axios.post("mobile-sales/" + r.id + "/approve")
        .then(({ data }) => {
          this.makeToast("success", "Sale " + (data.ref || "#" + data.sale_id) + " completed.", "Approved");
          this.load(true);
        })
        .catch((err) => {
          const m = (err && err.response && err.response.data && err.response.data.message) || "Could not approve (check stock).";
          this.makeToast("warning", m, "Not approved");
          this.load(true);
        })
        .then(() => { this.busy = null; });
    },
    edit(r) {
      this.editTarget = r;
      this.editItems = (r.items || []).map((it) => ({ code: it.code, name: it.name, price: parseFloat(it.price) || 0, qty: parseFloat(it.qty) || 1 }));
      this.editDiscount = parseFloat(r.discount) || 0;
      this.editPayment = r.payment || "cash";
      this.editProof = r.proof_url || null;
      this.$bvModal.show("ms-edit");
    },
    saveEdit(bvEvt) {
      if (bvEvt) bvEvt.preventDefault();
      const r = this.editTarget;
      if (!r || !this.editItems.length) return;
      this.busyEdit = true;
      axios.put("mobile-sales/" + r.id, {
        items: this.editItems.map((it) => ({ code: it.code, qty: it.qty })),
        discount: this.editDiscount,
        payment_method: this.editPayment,
      })
        .then(() => { this.makeToast("success", "Mobile sale updated.", "Saved"); this.$bvModal.hide("ms-edit"); this.load(true); })
        .catch((err) => {
          const m = (err && err.response && err.response.data && err.response.data.message) || "Could not save changes.";
          this.makeToast("warning", m, "Not saved");
        })
        .then(() => { this.busyEdit = false; });
    },
    reject(r) {
      this.rejectTarget = r;
      this.rejectReason = "";
      this.$bvModal.show("ms-reject");
    },
    doReject() {
      const r = this.rejectTarget;
      if (!r) return;
      this.busy = r.id;
      axios.post("mobile-sales/" + r.id + "/reject", { reason: this.rejectReason })
        .then(() => { this.makeToast("secondary", "Mobile sale rejected.", "Rejected"); this.load(true); })
        .catch(() => this.makeToast("danger", "Could not reject.", "Failed"))
        .then(() => { this.busy = null; this.rejectTarget = null; });
    },
  },
};
</script>

<style scoped>
.ms-head { display: flex; align-items: flex-start; justify-content: space-between; margin-bottom: 10px; }
.ms-title { font-size: 22px; margin: 0; }
.ms-sub { color: #8a93a5; font-size: 13px; margin: 2px 0 0; }
.ms-tabs { display: flex; gap: 8px; margin-bottom: 14px; flex-wrap: wrap; }
.ms-tabs button { border: 1px solid #d6dbe3; background: #fff; color: #5a6475; border-radius: 8px; padding: 6px 14px; font-weight: 600; font-size: 13px; }
.ms-tabs button.on { background: #663df3; color: #fff; border-color: #663df3; }
.ms-badge { background: #ff5b5b; color: #fff; border-radius: 10px; padding: 0 7px; margin-left: 6px; font-size: 11px; }
.ms-empty { text-align: center; color: #8a93a5; padding: 40px 0; }
.ms-list { display: grid; grid-template-columns: repeat(auto-fill, minmax(340px, 1fr)); gap: 14px; }
.ms-card { background: #fff; border: 1px solid #e6e9ef; border-left: 4px solid #663df3; border-radius: 12px; padding: 14px; }
.ms-card.st-approved { border-left-color: #2bb673; opacity: .9; }
.ms-card.st-rejected { border-left-color: #b9bfca; opacity: .75; }
.ms-card-top { display: flex; align-items: center; justify-content: space-between; margin-bottom: 8px; }
.ms-phone { font-weight: 700; }
.ms-time { color: #9aa3b2; margin-left: 8px; font-size: 12px; }
.ms-status { font-size: 11px; font-weight: 700; text-transform: uppercase; padding: 2px 8px; border-radius: 20px; }
.badge-pending { background: #fff0e0; color: #c47a1b; }
.badge-approved { background: #e2f7ec; color: #1f9d5e; }
.badge-rejected { background: #eef0f3; color: #8a93a5; }
.ms-items { width: 100%; font-size: 13px; margin: 6px 0; }
.ms-items th { color: #9aa3b2; font-weight: 600; font-size: 11px; border-bottom: 1px solid #eef0f3; padding: 2px 4px; }
.ms-items td { padding: 4px; border-bottom: 1px solid #f4f6f8; }
.ms-iname { display: block; font-weight: 600; }
.ms-icode { color: #9aa3b2; font-size: 11px; }
.ms-foot { display: flex; align-items: center; justify-content: space-between; margin-top: 8px; flex-wrap: wrap; gap: 8px; }
.ms-totals { display: flex; align-items: center; gap: 10px; }
.ms-disc { color: #c47a1b; font-size: 12px; }
.ms-pay { text-transform: capitalize; background: #eef0f3; color: #5a6475; border-radius: 6px; padding: 2px 8px; font-size: 12px; }
.ms-grand { font-size: 16px; }
.ms-actions { display: flex; gap: 8px; }
.ms-done { color: #1f9d5e; font-weight: 600; }
.ms-rej { color: #8a93a5; font-size: 13px; }
.ms-edit-note { color: #8a93a5; font-size: 13px; margin-bottom: 10px; }
.ms-edit-table { width: 100%; font-size: 14px; }
.ms-edit-table th { color: #9aa3b2; font-weight: 600; font-size: 12px; border-bottom: 1px solid #eef0f3; padding: 4px 6px; }
.ms-edit-table td { padding: 8px 6px; border-bottom: 1px solid #f4f6f8; vertical-align: middle; }
.ms-qty-in { width: 70px; text-align: center; border: 1px solid #d6dbe3; border-radius: 6px; padding: 4px 6px; }
.ms-x { border: 0; background: #ffe9e9; color: #d64545; width: 26px; height: 26px; border-radius: 6px; font-size: 16px; line-height: 1; cursor: pointer; }
.ms-edit-foot { display: flex; align-items: center; gap: 18px; margin-top: 14px; flex-wrap: wrap; }
.ms-edit-foot label { display: flex; flex-direction: column; font-size: 12px; color: #5a6475; font-weight: 600; gap: 3px; margin: 0; }
.ms-small-in { border: 1px solid #d6dbe3; border-radius: 6px; padding: 5px 8px; min-width: 120px; }
.ms-edit-proof { display: flex; flex-direction: column; gap: 3px; }
.ms-proof-label { font-size: 12px; color: #5a6475; font-weight: 600; }
.ms-proof-img { height: 54px; width: auto; max-width: 120px; object-fit: cover; border: 1px solid #d6dbe3; border-radius: 6px; cursor: zoom-in; }
.ms-edit-total { margin-left: auto; font-size: 16px; color: #2a2f45; }
</style>
