<template>
  <div class="main-content">
    <div class="breadcrumb">
      <h1>Offline / Pending Sync</h1>
    </div>

    <div class="qs-sync-bar">
      <span class="qs-net-pill" :class="online ? 'on' : 'off'">
        <i class="i-Wifi"></i> {{ online ? "Online" : "Offline" }}
      </span>
      <span v-if="lastSyncText" class="text-muted ml-3">Last sync: {{ lastSyncText }}</span>
      <span class="text-muted ml-3">Invoice numbers ready: <strong>{{ numbersRemaining }}</strong></span>
      <button class="btn btn-primary btn-rounded ml-auto"
        :disabled="!online || syncing || !hasAnyPending" @click="doSync">
        <i class="i-Data-Upload"></i> {{ syncing ? "Syncing…" : "Sync Now" }}
      </button>
    </div>

    <b-alert v-if="syncBlockedMsg" show variant="danger" class="mb-3">
      <strong>⚠ Sync blocked:</strong> {{ syncBlockedMsg }}
    </b-alert>

    <b-alert v-if="opsDead.length" show variant="danger" class="mb-3">
      <strong>⚠ {{ opsDead.length }} offline {{ opsDead.length === 1 ? 'change' : 'changes' }} could not be saved to the database.</strong>
      Common causes are a <strong>Product Code that already exists</strong> or <strong>offline mode being disabled for your company</strong> —
      each row's <em>Reason</em> shows what happened. Review them under <em>“Rejected — could not be saved”</em> below, then delete them (or fix the cause and re-enter).
    </b-alert>

    <b-card class="mb-3" title="Waiting to upload">
      <p v-if="!pending.length" class="text-muted mb-0">Nothing is waiting — all sales on this device are synced.</p>
      <div v-else class="table-responsive">
        <table class="table table-sm">
          <thead>
            <tr><th>Provisional #</th><th>Saved</th><th class="text-right">Amount</th><th>Status</th><th></th></tr>
          </thead>
          <tbody>
            <tr v-for="s in pending" :key="s.client_uuid">
              <td>{{ s.provisional_ref }}</td>
              <td>{{ fmt(s.offline_saved_at) }}</td>
              <td class="text-right">{{ money(s.GrandTotal) }}</td>
              <td><span class="badge badge-warning">Waiting</span></td>
              <td class="text-right">
                <b-dropdown size="sm" variant="link" toggle-class="p-0 text-decoration-none" no-caret right>
                  <template #button-content><span class="qs-dots">⋮</span></template>
                  <b-dropdown-item @click="printInvoice(s)">🖨 Print Invoice</b-dropdown-item>
                  <b-dropdown-item @click="openDetail(s)">👁 Sale Detail</b-dropdown-item>
                  <b-dropdown-item @click="deletePending(s)" variant="danger">🗑 Delete Sale</b-dropdown-item>
                </b-dropdown>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </b-card>

    <b-card title="Recently synced">
      <p v-if="!synced.length" class="text-muted mb-0">Nothing has synced from this device yet.</p>
      <div v-else class="table-responsive">
        <div class="d-flex justify-content-end mb-2">
          <button class="btn btn-sm btn-outline-secondary" @click="clearSyncedHistory">Clear history</button>
        </div>
        <table class="table table-sm">
          <thead>
            <tr><th>Provisional #</th><th>Invoice #</th><th>Synced</th><th class="text-right">Amount</th><th>Result</th><th></th></tr>
          </thead>
          <tbody>
            <tr v-for="s in synced" :key="s.client_uuid">
              <td>{{ s.provisional_ref }}</td>
              <td><strong>{{ s.Ref }}</strong></td>
              <td>{{ fmt(s.synced_at) }}</td>
              <td class="text-right">{{ money(s.GrandTotal) }}</td>
              <td>
                <span v-if="s.stock_conflict" class="badge badge-danger" :title="s.stock_conflict">⚠ Stock conflict</span>
                <span v-else class="badge badge-success">OK</span>
              </td>
              <td class="text-right">
                <button class="btn btn-sm btn-outline-secondary" @click="deleteSynced(s)"
                  title="Remove from this list (the sale stays saved in the system)"><i class="i-Close"></i></button>
              </td>
            </tr>
          </tbody>
        </table>
        <p v-if="anyConflict" class="text-danger mt-2" style="font-size:13px;">
          ⚠ Some synced sales oversold stock (sold offline while stock was low). Hover a "Stock conflict" badge for details, then adjust inventory.
        </p>
      </div>
    </b-card>

    <!-- Offline purchases (stock-in) -->
    <b-card class="mb-3" title="Offline purchases (stock-in)">
      <p v-if="!purchasePending.length && !purchaseSynced.length" class="text-muted mb-0">No offline purchases on this device.</p>
      <div v-if="purchasePending.length" class="table-responsive mb-3">
        <h6 class="text-muted">Waiting to upload</h6>
        <table class="table table-sm">
          <thead><tr><th>Ref</th><th>Saved</th><th class="text-right">Amount</th><th>Status</th></tr></thead>
          <tbody>
            <tr v-for="p in purchasePending" :key="p.client_uuid">
              <td>{{ p.provisional_ref }}</td>
              <td>{{ fmt(p.purchase_saved_at) }}</td>
              <td class="text-right">{{ money(p.GrandTotal) }}</td>
              <td><span class="badge badge-warning">Waiting</span></td>
            </tr>
          </tbody>
        </table>
      </div>
      <div v-if="purchaseSynced.length" class="table-responsive">
        <h6 class="text-muted">Recently synced</h6>
        <table class="table table-sm">
          <thead><tr><th>Ref</th><th>Purchase #</th><th>Synced</th><th class="text-right">Amount</th></tr></thead>
          <tbody>
            <tr v-for="p in purchaseSynced" :key="p.client_uuid">
              <td>{{ p.provisional_ref }}</td>
              <td><strong>{{ p.Ref }}</strong></td>
              <td>{{ fmt(p.synced_at) }}</td>
              <td class="text-right">{{ money(p.GrandTotal) }}</td>
            </tr>
          </tbody>
        </table>
      </div>
    </b-card>

    <!-- Generic offline transactions: returns, quotations, expenses, deposits, adjustments,
         transfers, payments — anything queued via the generic op framework. -->
    <b-card class="mb-3" title="Other offline transactions">
      <p v-if="!opsPending.length && !opsSynced.length" class="text-muted mb-0">No other offline transactions on this device.</p>
      <div v-if="opsPending.length" class="table-responsive mb-3">
        <h6 class="text-muted">Waiting to upload</h6>
        <table class="table table-sm">
          <thead><tr><th>Type</th><th>Saved</th><th>Status</th><th></th></tr></thead>
          <tbody>
            <tr v-for="o in opsPending" :key="o.client_uuid">
              <td>{{ entityLabel(o.entity) }}</td>
              <td>{{ fmt(o.created_at) }}</td>
              <td>
                <span v-if="o.status === 'error'" class="badge badge-danger" :title="o.last_error">⚠ Error</span>
                <span v-else class="badge badge-warning">Waiting</span>
              </td>
              <td class="text-right">
                <button class="btn btn-sm btn-outline-secondary" @click="deleteOp(o)"
                  title="Discard this un-uploaded transaction"><i class="i-Close"></i></button>
              </td>
            </tr>
          </tbody>
        </table>
        <p v-if="anyOpError" class="text-danger mt-2" style="font-size:13px;">
          ⚠ Some transactions failed to sync — hover the "Error" badge for the reason. They retry automatically; fix the cause or discard them.
        </p>
      </div>
      <div v-if="opsSynced.length" class="table-responsive">
        <h6 class="text-muted">Recently synced</h6>
        <table class="table table-sm">
          <thead><tr><th>Type</th><th>Synced</th><th>Result</th></tr></thead>
          <tbody>
            <tr v-for="o in opsSynced" :key="o.client_uuid">
              <td>{{ entityLabel(o.entity) }}</td>
              <td>{{ fmt(o.synced_at) }}</td>
              <td><span class="badge badge-success">OK</span></td>
            </tr>
          </tbody>
        </table>
      </div>
    </b-card>

    <!-- Rejected offline changes (dead-letter): the server permanently refused these (e.g. a
         product Code that already exists), so they CANNOT be added to the database. Shown with the
         reason so the user can review and delete them. -->
    <b-card v-if="opsDead.length" class="mb-3" title="Rejected — could not be saved">
      <p class="text-muted">
        These offline changes were refused by the server and <strong>cannot be added to the database</strong>.
        Common reasons are a duplicate <strong>Product Code</strong> or <strong>offline mode being disabled for your company</strong> —
        see each row's <em>Reason</em>. Delete them here (or fix the cause and re-create).
      </p>
      <div class="d-flex justify-content-end mb-2">
        <button class="btn btn-sm btn-outline-danger" @click="clearAllDead">Delete all rejected</button>
      </div>
      <div class="table-responsive">
        <table class="table table-sm">
          <thead>
            <tr><th>Type</th><th>Details</th><th>Saved</th><th>Reason</th><th></th></tr>
          </thead>
          <tbody>
            <tr v-for="o in opsDead" :key="o.client_uuid">
              <td>{{ entityLabel(o.entity) }}</td>
              <td>{{ opDetails(o) }}</td>
              <td>{{ fmt(o.created_at) }}</td>
              <td><span class="text-danger">{{ o.last_error || 'Rejected by the server.' }}</span></td>
              <td class="text-right">
                <button class="btn btn-sm btn-outline-danger" @click="deleteDeadOp(o)" title="Delete this rejected change">🗑 Delete</button>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </b-card>

    <!-- Sale detail popup (offline sale, read from the device) -->
    <b-modal id="offline_detail" :title="detailSale ? ('Sale ' + detailSale.provisional_ref) : 'Sale'" hide-footer>
      <div v-if="detailSale">
        <p class="mb-1"><strong>Invoice #:</strong> {{ detailSale.provisional_ref }}</p>
        <p class="mb-1"><strong>Date:</strong> {{ fmt(detailSale.offline_saved_at) }}</p>
        <p class="mb-2"><strong>Customer:</strong> {{ detailSale.customer_name || 'Walk-in Customer' }}
          <template v-if="detailSale.customer_phone"> · {{ detailSale.customer_phone }}</template></p>
        <div class="table-responsive">
          <table class="table table-sm">
            <thead><tr><th>Item</th><th class="text-center">Qty</th><th class="text-right">Price</th><th class="text-right">Total</th></tr></thead>
            <tbody>
              <tr v-for="(d, i) in (detailSale.details || [])" :key="i">
                <td>{{ d.name || ('Product #' + d.product_id) }}</td>
                <td class="text-center">{{ d.quantity }}</td>
                <td class="text-right">{{ money(d.Unit_price) }}</td>
                <td class="text-right">{{ money(d.subtotal) }}</td>
              </tr>
            </tbody>
          </table>
        </div>
        <div class="text-right mb-2"><strong>Grand Total: {{ money(detailSale.GrandTotal) }}</strong></div>
        <button class="btn btn-primary btn-sm" @click="printInvoice(detailSale)">🖨 Print Invoice</button>
      </div>
    </b-modal>

    <!-- Off-screen render of the SHARED invoice component; $htmlToPaper prints this by id. -->
    <div id="print_Invoice_offline" style="position:fixed; left:-10000px; top:0; width:800px;">
      <invoice-pos :sale="printSale" :details="printDetails" :currency="printCurrency" :company="invCompany" />
    </div>
  </div>
</template>

<script>
// Offline mode — Phase 6 (staff visibility): lists sales queued on this device and
// those already uploaded, with a manual "Sync Now" and after-sync stock-conflict flags.
import offlineDb from "../../../../offline/offlineDb";
import * as syncEngine from "../../../../offline/syncEngine";
import * as opSyncEngine from "../../../../offline/opSyncEngine";
import * as numberPool from "../../../../offline/numberPool";
import InvoicePos from "../sales/InvoicePOS.vue";

const ENTITY_LABELS = {
  sale_return: "Sale Return",
  purchase_return: "Purchase Return",
  quotation: "Quotation",
  adjustment: "Adjustment",
  transfer: "Transfer",
  expense: "Expense",
  deposit: "Deposit",
  sale_payment: "Sale Payment",
  purchase_payment: "Purchase Payment",
  product: "Product",
  client: "Customer",
  supplier: "Supplier",
  category: "Category",
  brand: "Brand",
  unit: "Unit",
};

export default {
  metaInfo: { title: "Offline / Pending Sync" },
  components: { InvoicePos },
  data() {
    return { pending: [], synced: [], numbersRemaining: 0, detailSale: null, printSale: {}, printDetails: [], purchasePending: [], purchaseSynced: [], opsPending: [], opsSynced: [], opsDead: [] };
  },
  computed: {
    // Per-tenant branding for the offline invoice print (from the cached user).
    invCompany() {
      const u = this.$store.getters.currentUser || {};
      return { name: u.company_name, address: u.company_address, phone: u.company_phone, logo: u.logo, subtitle: u.footer };
    },
    online() { return this.$store.getters["offline/isOnline"]; },
    syncing() { return this.$store.getters["offline/offlineSyncing"]; },
    lastSyncText() {
      const t = this.$store.getters["offline/offlineLastSyncAt"];
      return t ? this.fmt(t) : "";
    },
    syncBlockedMsg() { return this.$store.getters["offline/offlineSyncBlockedMsg"]; },
    anyConflict() { return this.synced.some((s) => s.stock_conflict); },
    anyOpError() { return this.opsPending.some((o) => o.status === "error"); },
    hasAnyPending() { return this.pending.length || this.purchasePending.length || this.opsPending.length; },
    syncCompletedAt() { return this.$store.getters["offline/offlineSyncCompletedAt"]; },
    printCurrency() {
      const u = this.$store.getters.currentUser;
      return u && u.currency ? u.currency : "";
    },
  },
  watch: {
    // Auto-refresh the tables whenever an auto/manual sync uploads sales.
    syncCompletedAt() { this.refresh(); },
  },
  mounted() {
    this.refresh();
    this.$store.dispatch("offline/refreshMeta");
  },
  methods: {
    refresh() {
      offlineDb.getAll("outbox").then((r) => {
        this.pending = (r || []).sort((a, b) => (b.offline_saved_at || 0) - (a.offline_saved_at || 0));
      });
      offlineDb.getAll("synced").then((r) => {
        this.synced = (r || []).sort((a, b) => (b.synced_at || 0) - (a.synced_at || 0)).slice(0, 100);
      });
      numberPool.remaining().then((n) => { this.numbersRemaining = n; });
      offlineDb.getAll("purchase_outbox").then((r) => {
        this.purchasePending = (r || []).sort((a, b) => (b.purchase_saved_at || 0) - (a.purchase_saved_at || 0));
      });
      offlineDb.getAll("purchase_synced").then((r) => {
        this.purchaseSynced = (r || []).sort((a, b) => (b.synced_at || 0) - (a.synced_at || 0)).slice(0, 100);
      });
      offlineDb.getAll("op_outbox").then((r) => {
        this.opsPending = (r || []).sort((a, b) => (b.created_at || 0) - (a.created_at || 0));
      });
      offlineDb.getAll("op_synced").then((r) => {
        this.opsSynced = (r || []).sort((a, b) => (b.synced_at || 0) - (a.synced_at || 0)).slice(0, 100);
      });
      offlineDb.getAll("op_dead").then((r) => {
        this.opsDead = (r || []).sort((a, b) => (b.dead_at || 0) - (a.dead_at || 0));
      });
    },
    doSync() {
      // Drain BOTH the sales/purchases queues and the generic op queue.
      opSyncEngine.syncNowOps();
      syncEngine.syncNow().then(() => {
        this.refresh();
        this.$store.dispatch("offline/refreshPending");
      });
    },
    entityLabel(e) {
      return ENTITY_LABELS[e] || e;
    },
    // Human-readable detail for a rejected op — for products, show name + code so the user can
    // see exactly which code clashed. Falls back to whatever the payload carries.
    opDetails(o) {
      const p = (o && o.payload) || {};
      if (o && o.entity === "product") {
        const name = p.name || "(unnamed product)";
        return p.code ? name + " — code " + p.code : name;
      }
      return p.name || p.Ref || p.code || "—";
    },
    // Delete ONE rejected (dead-letter) offline change. It never reached the server, so this just
    // clears it from this device.
    deleteDeadOp(o) {
      this.$bvModal
        .msgBoxConfirm(
          "Delete this rejected " + this.entityLabel(o.entity) + "? It could not be saved to the database (" +
            (o.last_error || "rejected by the server") + "), so this removes it from this device.",
          { title: "Delete rejected change", okTitle: "Delete", okVariant: "danger", cancelTitle: "Keep" }
        )
        .then((ok) => {
          if (!ok) return;
          offlineDb.delete("op_dead", o.client_uuid).then(() => this.refresh());
        });
    },
    // Delete ALL rejected changes at once.
    clearAllDead() {
      this.$bvModal
        .msgBoxConfirm(
          "Delete ALL " + this.opsDead.length + " rejected offline changes? None of them could be saved to the database, so this only clears them from this device.",
          { title: "Delete all rejected", okTitle: "Delete all", okVariant: "danger", cancelTitle: "Cancel" }
        )
        .then((ok) => {
          if (ok) offlineDb.clear("op_dead").then(() => this.refresh());
        });
    },
    // Discard an un-uploaded generic transaction (destructive → confirm first).
    deleteOp(o) {
      this.$bvModal
        .msgBoxConfirm(
          "Delete this un-uploaded " + this.entityLabel(o.entity) + "? It has NOT reached the server yet, so this permanently discards it.",
          { title: "Discard offline transaction", okTitle: "Delete", okVariant: "danger", cancelTitle: "Keep" }
        )
        .then((ok) => {
          if (!ok) return;
          offlineDb.delete("op_outbox", o.client_uuid).then(() => {
            this.refresh();
            this.$store.dispatch("offline/refreshPending");
          });
        });
    },
    // Discard a sale that has NOT uploaded yet (destructive → confirm first).
    deletePending(s) {
      this.$bvModal
        .msgBoxConfirm(
          "Delete this un-uploaded sale (" + s.provisional_ref + ", " + this.money(s.GrandTotal) +
            ")? It has NOT reached the server yet, so this permanently discards it.",
          { title: "Discard offline sale", okTitle: "Delete", okVariant: "danger", cancelTitle: "Keep" }
        )
        .then((ok) => {
          if (!ok) return;
          offlineDb.delete("outbox", s.client_uuid).then(() => {
            this.refresh();
            this.$store.dispatch("offline/refreshPending");
          });
        });
    },
    // Remove a synced row from THIS local list only — the sale stays saved on the server.
    deleteSynced(s) {
      offlineDb.delete("synced", s.client_uuid).then(() => this.refresh());
    },
    // Show the offline sale's items (read from the device).
    openDetail(s) {
      this.detailSale = s;
      this.$bvModal.show("offline_detail");
    },
    // Print an offline sale using the SAME shared invoice component + stylesheets as the
    // online invoice, so the printout is identical. pos_print.css / master.css are cached
    // by the service worker, so this works with no internet.
    printInvoice(s) {
      this.printSale = {
        Ref: s.provisional_ref,
        date: this.fmt(s.offline_saved_at),
        customer_name: s.customer_name || "Walk-in Customer",
        customer_address: s.customer_address || "",
        customer_phone: s.customer_phone || "",
        note: s.note || "",
        discount_percentage: parseFloat(s.discount_percentage) || 0,
        discount: parseFloat(s.discount) || 0,
        TaxNet: parseFloat(s.TaxNet) || 0,
        tax_rate: parseFloat(s.tax_rate) || 0,
        shipping: parseFloat(s.shipping) || 0,
        GrandTotal: parseFloat(s.GrandTotal) || 0,
        paid_amount: parseFloat(s.GrandTotal) || 0, // offline = cash, paid in full
        due: 0,
      };
      this.printDetails = (s.details || []).map((d) => ({
        name: d.name,
        description_of_work: d.description_of_work || "",
        quantity: parseFloat(d.quantity) || 0,
        unit_sale: d.unitSale || "",
        price: parseFloat(d.Unit_price) || 0,
        total: parseFloat(d.subtotal) || 0,
        discount: parseFloat(d.discount) || 0,
        discount_method: d.discount_Method,
        DiscountNet: parseFloat(d.DiscountNet) || 0,
        is_imei: false,
        imei_number: d.imei_number || null,
        product_type: d.product_type || "",
      }));
      this.$nextTick(() => {
        try {
          this.$htmlToPaper("print_Invoice_offline", {
            styles: ["/css/pos_print.css", "/css/master.css"],
            autoClose: false,
          });
        } catch (e) {
          this.makeToast && this.makeToast("warning", "Could not open the print view.", "Print");
        }
      });
    },
    clearSyncedHistory() {
      this.$bvModal
        .msgBoxConfirm(
          "Clear the synced-history list on this device? The sales stay in the system — this only clears this local log.",
          { title: "Clear history", okTitle: "Clear", okVariant: "warning", cancelTitle: "Cancel" }
        )
        .then((ok) => {
          if (ok) offlineDb.clear("synced").then(() => this.refresh());
        });
    },
    fmt(ms) {
      if (!ms) return "—";
      try {
        return new Date(ms).toLocaleString();
      } catch (e) {
        return "—";
      }
    },
    money(v) {
      return (parseFloat(v) || 0).toFixed(2);
    },
  },
};
</script>

<style scoped>
.qs-sync-bar { display:flex; align-items:center; background:#fff; border-radius:12px; padding:12px 16px; margin-bottom:16px; box-shadow:0 4px 14px rgba(20,20,43,.05); }
.qs-net-pill { display:inline-flex; align-items:center; gap:6px; padding:5px 12px; border-radius:40px; font-weight:700; font-size:13px; }
.qs-net-pill.on  { background:#e7f8ee; color:#1e9e57; }
.qs-net-pill.off { background:#fff4e5; color:#b25a00; }
.qs-dots { font-size:20px; line-height:1; color:#6b7280; padding:0 8px; }
</style>
