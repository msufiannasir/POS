<template>
  <!-- AI Previous-Bill Scanner (shared). Photograph/upload an old bill → Claude reads it →
       the cashier reviews matched products → confirm emits the chosen rows to the host
       (Quick Sale / POS / Purchases), which adds them through its own normal add path.
       Usage:  <bill-scanner ref="billScanner" :products="products_pos" mode="sale"
                             :currency-sym="currencySym" @confirm="onBillScanned" />
               this.$refs.billScanner.open()  -->
  <b-modal id="bill_scanner_modal" :title="titleText" size="xl" centered hide-footer
           @hidden="onHidden">
    <!-- STEP A — capture / upload -->
    <div v-if="!hasResult" class="bs-capture">
      <div v-if="loading" class="bs-loading">
        <b-spinner small></b-spinner>
        <span>Reading the bill… this can take a few seconds.</span>
      </div>

      <template v-else>
        <div class="bs-intro">
          <i class="i-Camera"></i>
          <p>Take a clear, well-lit photo of the {{ mode === 'purchase' ? 'supplier bill' : 'bill' }},
             or upload an image. The AI will read its line items for you to review.</p>
        </div>
        <div class="bs-capture-actions">
          <button type="button" class="btn btn-primary" @click="openCamera">
            <i class="i-Camera"></i> Take photo
          </button>
          <label class="btn btn-outline-primary mb-0">
            <i class="i-Add"></i> Upload image
            <input type="file" accept="image/*" hidden @change="onFilePick" />
          </label>
        </div>
        <p v-if="errorMsg" class="bs-error">{{ errorMsg }}</p>
      </template>
    </div>

    <!-- STEP B — review + match -->
    <div v-else class="bs-review">
      <div class="bs-review-head">
        <span class="bs-count">{{ matchedCount }} of {{ rows.length }} matched</span>
        <span class="bs-note">
          Prices use your shop's catalog; the bill's price is shown for reference.
        </span>
        <button type="button" class="btn btn-sm btn-outline-secondary" @click="rescan">
          <i class="i-Reload"></i> Scan another
        </button>
      </div>

      <div class="bs-table-wrap">
        <table class="table bs-table">
          <thead>
            <tr>
              <th style="width:34px"></th>
              <th>Bill item</th>
              <th>Match to product</th>
              <th style="width:90px" class="text-right">Qty</th>
              <th style="width:100px" class="text-right">Disc</th>
              <th style="width:110px" class="text-right">Bill price</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="(row, i) in rows" :key="i" :class="rowClass(row)">
              <td class="text-center">
                <input type="checkbox" v-model="row.include" :disabled="!row.selected" />
              </td>
              <td>
                <div class="bs-billname">{{ row.bill.name }}</div>
                <small class="bs-status" :class="'bs-status-' + statusOf(row)">{{ statusLabel(row) }}</small>
              </td>
              <td>
                <select class="form-control form-control-sm" v-model="row.selected">
                  <option :value="null">— Not in inventory (skip) —</option>
                  <option v-for="(c, ci) in row.candidates" :key="ci" :value="c.product">
                    {{ c.product.name }}<template v-if="c.product.code"> · {{ c.product.code }}</template>
                    <template v-if="c.product.qte_sale != null"> (stock {{ c.product.qte_sale }})</template>
                  </option>
                </select>
              </td>
              <td><input type="number" min="0" step="any" class="form-control form-control-sm text-right" v-model.number="row.qty" /></td>
              <td><input type="number" min="0" step="any" class="form-control form-control-sm text-right" v-model.number="row.discount" /></td>
              <td class="text-right bs-ref">{{ currencySym }} {{ fmt(row.bill.unit_price) }}</td>
            </tr>
          </tbody>
        </table>
      </div>

      <div class="bs-review-foot">
        <button type="button" class="btn btn-outline-secondary" @click="hide">Cancel</button>
        <button type="button" class="btn btn-primary" :disabled="matchedCount === 0" @click="confirm">
          Add {{ matchedCount }} item<span v-if="matchedCount !== 1">s</span>
        </button>
      </div>
    </div>

    <camera-capture ref="cam" modal-id="bill_scanner_cam" @captured="onCameraCapture" />
  </b-modal>
</template>

<script>
import axios from "axios";
import CameraCapture from "../views/app/pages/credit/CameraCapture.vue";

// Score thresholds for the auto-match confidence badge.
const CONFIDENT = 72;   // >= this → "Matched"
const MAYBE     = 42;   // >= this → "Check" (ambiguous); below → "Not found"
const MAX_CANDIDATES = 8;

export default {
  name: "BillScanner",
  components: { CameraCapture },
  props: {
    // Host's sellable catalog used for matching (quick_sale.vue: products_pos).
    // Each item should have at least: id, code, barcode, name, qte_sale, product_variant_id.
    products: { type: Array, default: () => [] },
    // 'sale' (Quick Sale / POS) or 'purchase' (supplier bill).
    mode: { type: String, default: "sale" },
    currencySym: { type: String, default: "" },
  },
  data() {
    return {
      loading: false,
      hasResult: false,
      errorMsg: "",
      currency: "",
      rows: [],
      scanId: null,   // id of the kept original-bill attachment (returned by extract)
    };
  },
  computed: {
    titleText() {
      return this.mode === "purchase" ? "Scan supplier bill" : "Scan previous bill";
    },
    matchedCount() {
      return this.rows.filter(r => r.selected && r.include).length;
    },
  },
  methods: {
    open() {
      this.reset();
      this.$bvModal.show("bill_scanner_modal");
    },
    // Seed pre-extracted items (e.g. from the paired phone's Scan Bill) and jump straight to the
    // review step — the AI read already happened on the phone, so there's no photo step here.
    openWith(items, currency, scanId) {
      this.reset();
      this.currency = currency || "";
      this.scanId = scanId || null;
      this.rows = (Array.isArray(items) ? items : []).map(it => this.buildRow(it));
      this.hasResult = true;
      this.$bvModal.show("bill_scanner_modal");
      if (!this.rows.length) {
        this.makeToast("warning", "No line items were found on the scanned bill.", "Scan bill");
      }
    },
    hide() {
      this.$bvModal.hide("bill_scanner_modal");
    },
    reset() {
      this.loading = false;
      this.hasResult = false;
      this.errorMsg = "";
      this.currency = "";
      this.rows = [];
      this.scanId = null;
    },
    // Modal dismissed (confirm, cancel, or backdrop) — clear state + tell the host it closed so a
    // background poll (phone Scan Bill) won't re-open over a review the cashier just finished.
    onHidden() {
      this.reset();
      this.$emit("closed");
    },
    rescan() {
      this.hasResult = false;
      this.errorMsg = "";
      this.rows = [];
    },
    openCamera() {
      this.$refs.cam.open();
    },
    onFilePick(e) {
      const f = (e.target.files || [])[0];
      e.target.value = "";
      if (f) this.process(f);
    },
    onCameraCapture(file) {
      if (file) this.process(file);
    },

    process(file) {
      this.errorMsg = "";
      this.loading = true;
      const fd = new FormData();
      fd.append("image", file);
      axios.post("bill_scanner/extract", fd, { headers: { "Content-Type": "multipart/form-data" } })
        .then(res => {
          const d = res.data || {};
          if (!d.success) {
            this.loading = false;
            this.errorMsg = d.message || "Could not read the bill. Try a clearer photo.";
            return;
          }
          this.currency = d.currency || "";
          this.scanId = d.scan_id || null;   // kept-bill attachment id (link it to the saved record)
          this.rows = (d.items || []).map(it => this.buildRow(it));
          this.loading = false;
          this.hasResult = true;
          if (!this.rows.length) {
            this.makeToast("warning", "No line items were found on this image.", "Bill scanner");
          }
        })
        .catch(err => {
          this.loading = false;
          const msg = (err.response && err.response.data && err.response.data.message)
            || "Could not read the bill. Check your connection and try again.";
          this.errorMsg = msg;
          this.makeToast("danger", msg, "Bill scanner");
        });
    },

    buildRow(item) {
      const candidates = this.candidatesFor(item.name);
      const best = candidates.length ? candidates[0] : null;
      const autoSelect = best && best.score >= MAYBE ? best.product : null;
      return {
        bill: {
          name: item.name,
          qty: this.num(item.qty),
          unit_price: this.num(item.unit_price),
          discount: this.num(item.discount),
          line_total: this.num(item.line_total),
        },
        candidates,
        selected: autoSelect,
        topScore: best ? best.score : 0,
        qty: this.num(item.qty) > 0 ? this.num(item.qty) : 1,
        discount: this.num(item.discount) || 0,
        include: !!autoSelect,
      };
    },

    // ---- matching (client-side, no deps) ----
    candidatesFor(billName) {
      const scored = [];
      for (const p of this.products) {
        const score = this.score(billName, p);
        if (score > 0) scored.push({ product: p, score });
      }
      scored.sort((a, b) => b.score - a.score);
      return scored.slice(0, MAX_CANDIDATES);
    },
    score(billName, p) {
      const bn = this.norm(billName);
      if (!bn) return 0;
      // Exact code/barcode hit on the bill text (rare, but strongest).
      const raw = (billName || "").toLowerCase().trim();
      if (p.code && raw === String(p.code).toLowerCase()) return 100;
      if (p.barcode && raw === String(p.barcode).toLowerCase()) return 100;

      const pn = this.norm(p.name);
      if (!pn) return 0;
      if (pn === bn) return 98;
      if (pn.includes(bn) || bn.includes(pn)) return 82;

      // Token overlap (how much of the bill's words appear in the product name).
      const bt = bn.split(" ").filter(Boolean);
      const pt = new Set(pn.split(" ").filter(Boolean));
      if (!bt.length) return 0;
      let hit = 0;
      for (const t of bt) if (pt.has(t)) hit++;
      return Math.round((hit / bt.length) * 70);
    },
    norm(s) {
      return String(s || "").toLowerCase().replace(/[^a-z0-9 ]/g, " ").replace(/\s+/g, " ").trim();
    },

    // ---- row status badge ----
    statusOf(row) {
      if (!row.selected) return "none";
      return row.topScore >= CONFIDENT ? "match" : "maybe";
    },
    statusLabel(row) {
      const s = this.statusOf(row);
      if (s === "match") return "Matched";
      if (s === "maybe") return "Check match";
      return "Not in inventory";
    },
    rowClass(row) {
      return row.selected && row.include ? "" : "bs-row-off";
    },

    confirm() {
      const chosen = this.rows
        .filter(r => r.selected && r.include)
        .map(r => ({
          product: r.selected,
          qty: this.num(r.qty) > 0 ? this.num(r.qty) : 1,
          discount: this.num(r.discount) || 0,
          bill: r.bill,
        }));
      if (!chosen.length) return;
      this.$emit("confirm", { rows: chosen, currency: this.currency, mode: this.mode, billScanId: this.scanId });
      this.hide();
    },

    // ---- helpers ----
    num(v) {
      if (typeof v === "string") v = v.replace(/[^0-9.\-]/g, "");
      const n = parseFloat(v);
      return isNaN(n) ? 0 : n;
    },
    fmt(v) {
      const n = this.num(v);
      return n.toLocaleString(undefined, { minimumFractionDigits: 0, maximumFractionDigits: 2 });
    },
    makeToast(variant, msg, title) {
      this.$root.$bvToast.toast(msg, { title: title || "Bill scanner", variant, solid: true });
    },
  },
};
</script>

<style scoped>
.bs-capture { display: flex; flex-direction: column; align-items: center; gap: 18px; padding: 20px 8px; }
.bs-intro { text-align: center; color: #6c6f80; display: flex; flex-direction: column; align-items: center; gap: 8px; }
.bs-intro i { font-size: 44px; color: #c9c5e0; }
.bs-intro p { max-width: 440px; margin: 0; }
.bs-capture-actions { display: flex; gap: 12px; flex-wrap: wrap; justify-content: center; }
.bs-loading { display: flex; align-items: center; gap: 10px; color: #6c6f80; padding: 30px 8px; }
.bs-error { color: #dc3545; text-align: center; margin: 0; }

.bs-review-head { display: flex; align-items: center; gap: 14px; flex-wrap: wrap; margin-bottom: 10px; }
.bs-count { font-weight: 600; }
.bs-note { color: #8a8fa3; font-size: 12px; flex: 1 1 auto; }
.bs-table-wrap { max-height: 56vh; overflow: auto; }
.bs-table th { font-size: 12px; color: #8a8fa3; border-top: none; }
.bs-table td { vertical-align: middle; }
.bs-billname { font-weight: 500; }
.bs-ref { color: #8a8fa3; }
.bs-status { font-size: 11px; }
.bs-status-match { color: #28a745; }
.bs-status-maybe { color: #d39e00; }
.bs-status-none { color: #adb5bd; }
.bs-row-off { opacity: 0.55; }
.bs-review-foot { display: flex; justify-content: flex-end; gap: 10px; margin-top: 14px; }
.text-right { text-align: right; }
</style>
