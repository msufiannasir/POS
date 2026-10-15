<template>
  <div class="main-content">
    <breadcumb :page="title" :folder="folder" />

    <div class="ch-head">
      <div>
        <h1 class="ch-title"><i class="i-Money-2"></i> {{ title }}</h1>
        <p class="ch-sub">{{ sub }}</p>
      </div>
      <button class="btn btn-outline-primary btn-sm" @click="load" :disabled="isLoading"><i class="i-Reload"></i> Refresh</button>
    </div>

    <div v-if="isLoading" class="loading_page spinner spinner-primary mr-3"></div>

    <div v-else class="ch-card">
      <div v-if="!rows.length" class="text-center text-muted py-5">
        <i class="i-Money-2" style="font-size:38px;"></i>
        <p class="mt-2 mb-0">No {{ kind==='sale' ? 'credit sales' : 'credit purchases' }} with an outstanding balance.</p>
      </div>

      <table v-else class="table ch-table">
        <thead>
          <tr>
            <th style="width:28px;"></th><th>Ref</th><th>{{ partyLabel }}</th><th>Date</th>
            <th class="text-right">Total</th><th class="text-right">Paid</th><th class="text-right">Remaining</th>
            <th class="text-center">Proofs</th>
            <th v-if="canDelete" class="text-center">Delete</th>
          </tr>
        </thead>
        <tbody>
          <template v-for="r in rows">
            <tr :key="r.id" class="ch-row" @click="toggle(r.id)">
              <td><span class="ch-caret">{{ open===r.id ? '▾' : '▸' }}</span></td>
              <td class="ch-ref">{{ r.Ref }}</td>
              <td>
                <span>{{ r.party }}</span>
                <button type="button" class="ch-dl" @click.stop="downloadPdf(r)" title="Download invoice PDF (then attach it in WhatsApp)"><i class="i-Download"></i></button>
                <button v-if="r.phone && $featureOn('whatsapp_invoice')" type="button" class="ch-wa" @click.stop="sendWhatsApp(r)" title="Send WhatsApp reminder"><i class="fa fa-whatsapp"></i></button>
                <div v-if="r.phone" class="ch-phone">{{ r.phone }}</div>
              </td>
              <td class="ch-time">{{ fmtDate(r.date) }}</td>
              <td class="text-right">{{ cur }} {{ fmt(r.total) }}</td>
              <td class="text-right ch-paid">{{ cur }} {{ fmt(r.paid) }}</td>
              <td class="text-right ch-due">{{ cur }} {{ fmt(r.due) }}</td>
              <td class="text-center"><span class="ch-badge" :class="{ 'ch-badge-0': !r.attachments.length }">{{ r.attachments.length }}</span></td>
              <td v-if="canDelete" class="text-center"><button type="button" class="ch-del" @click.stop="askDelete(r)" :disabled="deletingId===r.id" title="Delete this credit transaction"><i class="i-Trash"></i></button></td>
            </tr>
            <tr v-if="open===r.id" :key="r.id + '-d'" class="ch-detail-row">
              <td :colspan="canDelete ? 9 : 8">
                <div class="ch-detail">
                  <div class="ch-col">
                    <h6 class="ch-h6">Payment timeline</h6>
                    <table class="table table-sm ch-pay">
                      <thead><tr><th>Date</th><th class="text-right">Amount</th><th>Method</th><th>By</th><th>Proof</th></tr></thead>
                      <tbody>
                        <tr v-for="(p,i) in r.payments" :key="p.id || i">
                          <td>{{ fmtDate(p.date) }}</td>
                          <td class="text-right">{{ cur }} {{ fmt(p.amount) }}</td>
                          <td>{{ p.method || '—' }}<span v-if="p.account" class="text-muted"> · {{ p.account }}</span></td>
                          <td>{{ p.user || '—' }}</td>
                          <td>
                            <credit-proofs v-if="p.id" :type="paymentType" :ref-id="p.id" :attachments="p.attachments || []"
                              :show-invoice="false" :show-receipt="true" :compact="true" @changed="list => (p.attachments = list)" />
                          </td>
                        </tr>
                        <tr v-if="!r.payments.length"><td colspan="5" class="text-muted">No payments recorded yet.</td></tr>
                      </tbody>
                    </table>
                    <div class="ch-remaining">Remaining <strong>{{ cur }} {{ fmt(r.due) }}</strong> of {{ cur }} {{ fmt(r.total) }}</div>
                  </div>
                  <div class="ch-col">
                    <h6 class="ch-h6">Proof images</h6>
                    <credit-proofs :type="kind" :ref-id="r.id" :attachments="r.attachments" @changed="list => (r.attachments = list)" />
                  </div>
                </div>
              </td>
            </tr>
          </template>
        </tbody>
      </table>
    </div>
    <p class="text-muted small mt-2">Figures are the unpaid balance on {{ kind==='sale' ? 'completed credit sales' : 'received credit purchases' }}. Attach a photo (signed slip, etc.) as proof of the agreed balance.</p>
  </div>
</template>

<script>
import { mapGetters } from "vuex";
import CreditProofs from "./CreditProofs.vue";
import { openWhatsApp } from "../../../../utils/whatsapp";

export default {
  components: { CreditProofs },
  props: { kind: { type: String, default: "sale" } },   // 'sale' | 'purchase'
  data() {
    return { isLoading: true, rows: [], open: null, deletingId: null };
  },
  computed: {
    ...mapGetters(["currentUser", "enabledFeatures", "currentUserPermissions"]),
    cur() { return (this.currentUser && this.currentUser.currency) ? this.currentUser.currency : ""; },
    // Delete shows only if the Feature Access toggle is on AND the user has the delete permission.
    canDelete() {
      return this.featureOn("credit_delete") && this.has(this.kind === "sale" ? "Sales_delete" : "Purchases_delete");
    },
    title() { return this.kind === "sale" ? "Credit Sales History" : "Credit Purchases History"; },
    folder() { return this.kind === "sale" ? "Sales" : "Purchases"; },
    partyLabel() { return this.kind === "sale" ? "Customer" : "Supplier"; },
    sub() {
      return this.kind === "sale"
        ? "Completed credit sales where the customer still owes — with payment history and proof images."
        : "Received credit purchases you still owe the supplier — with payment history and proof images.";
    },
    endpoint() { return this.kind === "sale" ? "credit/sales_history" : "credit/purchases_history"; },
    paymentType() { return this.kind === "sale" ? "sale_payment" : "purchase_payment"; },
  },
  watch: { kind() { this.load(); } },
  metaInfo() { return { title: this.title }; },
  methods: {
    makeToast(v, m, t) { this.$root.$bvToast.toast(m, { title: t, variant: v, solid: true }); },
    fmt(n) { const v = parseFloat(n) || 0; return v.toLocaleString(undefined, { minimumFractionDigits: 0, maximumFractionDigits: 2 }); },
    fmtDate(t) { return t ? String(t).substring(0, 10) : "—"; },
    toggle(id) { this.open = this.open === id ? null : id; },
    featureOn(key) { const f = this.enabledFeatures; return !f || f.includes(key); },
    has(perm) { return !!(this.currentUserPermissions && this.currentUserPermissions.includes(perm)); },
    // Send a free WhatsApp due-reminder (wa.me) to this customer/supplier.
    sendWhatsApp(r) {
      axios.post("credit/whatsapp", { type: this.kind, ref_id: r.id }).then(resp => {
        if (resp.data && resp.data.success) {
          const ok = openWhatsApp(resp.data.phone, resp.data.message);
          if (!ok) this.makeToast("warning", "No valid phone number.", "WhatsApp");
        } else {
          this.makeToast("warning", (resp.data && resp.data.message) || "No phone number on file.", "WhatsApp");
        }
      }).catch(e => {
        this.makeToast("warning", (e.response && e.response.data && e.response.data.message) || "Could not open WhatsApp.", "WhatsApp");
      });
    },
    // Download the invoice/quotation PDF at runtime (NOT stored on the server). The cashier then
    // attaches this file in WhatsApp — the message itself is text-only.
    downloadPdf(r) {
      const route = (this.kind === "sale" ? "sale_pdf/" : "purchase_pdf/") + r.id;
      const label = (this.kind === "sale" ? "Sale-" : "Purchase-") + (r.Ref || r.id) + ".pdf";
      axios.get(route, { responseType: "blob" }).then(response => {
        const url = window.URL.createObjectURL(new Blob([response.data]));
        const link = document.createElement("a");
        link.href = url;
        link.setAttribute("download", label);
        document.body.appendChild(link);
        link.click();
        link.remove();
        window.URL.revokeObjectURL(url);
      }).catch(() => {
        this.makeToast("warning", "Could not download the PDF.", "Invoice");
      });
    },
    askDelete(r) {
      const noun = this.kind === "sale" ? "sale" : "purchase";
      this.$bvModal.msgBoxConfirm(
        "Delete " + noun + " " + r.Ref + " (" + this.cur + " " + this.fmt(r.total) + ")? It will move to the " +
        (this.kind === "sale" ? "Deleted Sales" : "Deleted Purchases") + " recycle bin and can be restored.",
        { title: "Delete credit " + noun + "?", okVariant: "danger", okTitle: "Delete", cancelTitle: "Cancel", centered: true }
      ).then(ok => { if (ok) this.doDelete(r); });
    },
    doDelete(r) {
      this.deletingId = r.id;
      const url = (this.kind === "sale" ? "sales/" : "purchases/") + r.id;
      axios.delete(url).then(resp => {
        if (resp.data && resp.data.success === false) {
          this.makeToast("warning", resp.data.message || "Could not delete (a return may exist).", "Not deleted");
          return;
        }
        this.rows = this.rows.filter(x => x.id !== r.id);
        if (this.open === r.id) this.open = null;
        this.makeToast("success", (this.kind === "sale" ? "Sale " : "Purchase ") + r.Ref + " moved to recycle bin.", "Deleted");
      }).catch(e => {
        this.makeToast("danger", (e.response && e.response.data && e.response.data.message) || "Could not delete.", "Failed");
      }).finally(() => { this.deletingId = null; });
    },
    load() {
      this.isLoading = true;
      this.open = null;
      axios.get(this.endpoint)
        .then(r => { this.rows = (r.data && r.data.rows) ? r.data.rows : []; })
        .catch(() => this.makeToast("danger", "Could not load credit history.", "Failed"))
        .finally(() => { this.isLoading = false; });
    },
  },
  mounted() { this.load(); },
};
</script>

<style scoped>
.ch-head { display:flex; align-items:flex-start; justify-content:space-between; margin-bottom:14px; }
.ch-title { font-size:22px; font-weight:800; color:#2b3a4b; display:flex; align-items:center; gap:10px; margin:0; }
.ch-sub { color:#8a94a6; font-size:13px; margin:4px 0 0; }
.ch-card { background:#fff; border-radius:12px; box-shadow:0 2px 10px rgba(0,0,0,.05); padding:8px 4px; }
.ch-table th { font-size:11px; text-transform:uppercase; color:#9aa3b2; }
.ch-row { cursor:pointer; }
.ch-row:hover { background:rgba(124,77,255,.04); }
.ch-caret { color:#7c4dff; font-size:12px; }
.ch-ref { font-weight:600; color:#2b3a4b; }
.ch-phone { font-size:11px; color:#9aa3b2; }
.ch-wa { border:none; background:rgba(37,211,102,.12); color:#25d366; width:24px; height:24px; border-radius:6px; margin-left:8px; cursor:pointer; line-height:1; vertical-align:middle; }
.ch-wa:hover { background:rgba(37,211,102,.22); }
.ch-dl { border:none; background:rgba(99,110,250,.12); color:#636efa; width:24px; height:24px; border-radius:6px; margin-left:8px; cursor:pointer; line-height:1; vertical-align:middle; }
.ch-dl:hover { background:rgba(99,110,250,.22); }
.ch-time { color:#8a94a6; white-space:nowrap; }
.ch-paid { color:#1f9d55; font-weight:600; }
.ch-due { color:#e5484d; font-weight:700; }
.ch-badge { display:inline-block; min-width:22px; padding:1px 7px; border-radius:10px; background:rgba(124,77,255,.14); color:#7c4dff; font-weight:700; font-size:12px; }
.ch-badge-0 { background:#f0f1f4; color:#b0b7c2; }
.ch-del { border:none; background:rgba(229,72,77,.1); color:#e5484d; width:28px; height:28px; border-radius:7px; cursor:pointer; line-height:1; }
.ch-del:hover { background:rgba(229,72,77,.2); }
.ch-del:disabled { opacity:.5; cursor:default; }
.ch-detail-row > td { background:#faf9ff; }
.ch-detail { display:flex; flex-wrap:wrap; gap:26px; padding:10px 14px; }
.ch-col { flex:1 1 300px; min-width:280px; }
.ch-h6 { font-size:12px; text-transform:uppercase; color:#7c4dff; font-weight:700; margin-bottom:8px; }
.ch-pay th { font-size:10px; }
.ch-remaining { font-size:13px; color:#2b3a4b; margin-top:4px; }
.ch-remaining strong { color:#e5484d; }
</style>
