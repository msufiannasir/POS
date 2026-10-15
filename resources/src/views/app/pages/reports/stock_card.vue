<template>
  <div class="main-content">
    <breadcumb :page="'Stock Card'" :folder="'Reports'" />

    <div v-if="isLoading" class="loading_page spinner spinner-primary mr-3"></div>

    <div v-else class="card">
      <div class="card-body">
        <div class="sc-title mb-3"><i class="i-Full-Cart"></i> Stock Card — In / Out Ledger</div>

        <!-- filters -->
        <div class="sc-filters">
          <div class="sc-field sc-grow">
            <label>Product *</label>
            <v-select v-model="productId" :reduce="o => o.value"
              :options="products.map(p => ({ label: (p.code ? p.code + ' — ' : '') + p.name, value: p.id }))"
              placeholder="Pick a product" />
          </div>
          <div class="sc-field">
            <label>Warehouse</label>
            <v-select v-model="warehouseId" :reduce="o => o.value"
              :options="[{label:'All warehouses', value:null}].concat(warehouses.map(w => ({label:w.name, value:w.id})))"
              placeholder="All warehouses" />
          </div>
          <div class="sc-field">
            <label>From</label>
            <input type="date" class="form-control" v-model="from" />
          </div>
          <div class="sc-field">
            <label>To</label>
            <input type="date" class="form-control" v-model="to" />
          </div>
          <div class="sc-field">
            <button class="btn btn-primary" @click="load" :disabled="!productId || loading">
              <i class="i-Magnifi-Glass1"></i> Show
            </button>
          </div>
        </div>

        <div v-if="loading" class="text-muted py-3">Building the stock card…</div>

        <!-- ledger -->
        <template v-if="card && !loading">
          <div class="sc-head">
            <div>
              <div class="sc-prod">{{ card.product.name }} <small class="text-muted">{{ card.product.code }}</small></div>
              <div class="text-muted">{{ card.warehouse }}<span v-if="card.from"> · {{ card.from }} → {{ card.to }}</span><span v-else> · up to {{ card.to }}</span></div>
            </div>
            <div class="sc-totals">
              <span class="sc-chip sc-in">In {{ num(card.total_in) }}</span>
              <span class="sc-chip sc-out">Out {{ num(card.total_out) }}</span>
              <span class="sc-chip sc-bal">Closing {{ num(card.closing) }}</span>
              <span class="sc-chip sc-cur">Current stock {{ num(card.current_qty) }}</span>
              <button class="btn btn-sm btn-outline-success ml-1" @click="exportCsv" title="Export to CSV">
                <i class="i-Download1"></i> CSV
              </button>
            </div>
          </div>

          <div class="table-responsive mt-2">
            <table class="table table-hover table-sm sc-table">
              <thead>
                <tr>
                  <th>Date</th><th>Type</th><th>Ref</th>
                  <th class="text-right">In</th><th class="text-right">Out</th><th class="text-right">Balance</th>
                </tr>
              </thead>
              <tbody>
                <tr class="sc-opening">
                  <td>—</td><td><b>Opening balance</b></td><td>—</td>
                  <td class="text-right">—</td><td class="text-right">—</td>
                  <td class="text-right"><b>{{ num(card.opening) }}</b></td>
                </tr>
                <tr v-for="(r, i) in card.rows" :key="i">
                  <td>{{ r.date }}</td>
                  <td><span class="badge" :class="typeClass(r.type)">{{ r.type }}</span></td>
                  <td>{{ r.ref || '—' }}</td>
                  <td class="text-right sc-ingreen">{{ r.in ? '+' + num(r.in) : '' }}</td>
                  <td class="text-right sc-outred">{{ r.out ? '-' + num(r.out) : '' }}</td>
                  <td class="text-right"><b>{{ num(r.balance) }}</b></td>
                </tr>
                <tr v-if="!card.rows.length" class="sc-opening">
                  <td colspan="6" class="text-center text-muted">No movements in this range — stock unchanged at {{ num(card.opening) }}.</td>
                </tr>
                <tr class="sc-closing">
                  <td colspan="3" class="text-right"><b>Totals / Closing</b></td>
                  <td class="text-right sc-ingreen"><b>+{{ num(card.total_in) }}</b></td>
                  <td class="text-right sc-outred"><b>-{{ num(card.total_out) }}</b></td>
                  <td class="text-right"><b>{{ num(card.closing) }}</b></td>
                </tr>
              </tbody>
            </table>
          </div>
          <small class="text-muted">Opening balance is derived so the ledger reconciles to current stock. Manual "Add/Set stock" corrections are folded into the opening balance.</small>
        </template>

        <div v-if="!card && !loading" class="text-center text-muted py-5">
          Pick a product and press <b>Show</b> to see its stock in/out history.
        </div>
      </div>
    </div>
  </div>
</template>

<script>
import NProgress from "nprogress";

export default {
  metaInfo: { title: "Stock Card" },
  data() {
    return {
      isLoading: true,
      loading: false,
      products: [],
      warehouses: [],
      productId: null,
      warehouseId: null,
      from: "",
      to: "",
      card: null,
    };
  },
  methods: {
    makeToast(variant, msg, title) {
      this.$root.$bvToast.toast(msg, { title, variant, solid: true });
    },
    // Quantities: up to 3 decimals, trailing zeros trimmed, thousands separated.
    num(n) {
      let v = Math.round((parseFloat(n) || 0) * 1000) / 1000;
      let s = v.toString();
      let parts = s.split(".");
      parts[0] = parts[0].replace(/\B(?=(\d{3})+(?!\d))/g, ",");
      return parts.join(".");
    },
    typeClass(t) {
      if (t === "Sale" || t === "Purchase Return" || t === "Transfer Out") return "badge-danger";
      if (t === "Purchase" || t === "Sale Return" || t === "Transfer In") return "badge-success";
      return "badge-info"; // Adjustment
    },
    init() {
      axios.get("report/stock_card_init")
        .then(r => { this.products = r.data.products || []; this.warehouses = r.data.warehouses || []; })
        .catch(() => this.makeToast("danger", "Could not load products/warehouses.", "Failed"))
        .finally(() => { this.isLoading = false; });
    },
    // Build a CSV of the current stock card (opening row → movements → totals) and download it.
    exportCsv() {
      if (!this.card) return;
      const c = this.card;
      const esc = (v) => {
        const s = (v === null || v === undefined) ? "" : String(v);
        return /[",\n]/.test(s) ? '"' + s.replace(/"/g, '""') + '"' : s;
      };
      const rows = [];
      rows.push(["Stock Card", c.product.name + (c.product.code ? " (" + c.product.code + ")" : "")]);
      rows.push(["Warehouse", c.warehouse]);
      rows.push(["Range", (c.from ? c.from + " to " + c.to : "up to " + c.to)]);
      rows.push([]);
      rows.push(["Date", "Type", "Ref", "In", "Out", "Balance"]);
      rows.push(["", "Opening balance", "", "", "", c.opening]);
      (c.rows || []).forEach(r => rows.push([r.date, r.type, r.ref || "", r.in || "", r.out || "", r.balance]));
      rows.push(["", "Totals / Closing", "", c.total_in, c.total_out, c.closing]);
      rows.push(["", "Current stock", "", "", "", c.current_qty]);

      const csv = rows.map(r => r.map(esc).join(",")).join("\r\n");
      const blob = new Blob(["﻿" + csv], { type: "text/csv;charset=utf-8;" });
      const url = URL.createObjectURL(blob);
      const a = document.createElement("a");
      const safe = (c.product.code || c.product.name || "product").toString().replace(/[^\w.-]+/g, "_");
      a.href = url;
      a.download = "stock_card_" + safe + "_" + c.to + ".csv";
      document.body.appendChild(a);
      a.click();
      document.body.removeChild(a);
      URL.revokeObjectURL(url);
    },
    load() {
      if (!this.productId) return;
      this.loading = true;
      NProgress.start();
      const params = { product_id: this.productId };
      if (this.warehouseId) params.warehouse_id = this.warehouseId;
      if (this.from) params.from = this.from;
      if (this.to) params.to = this.to;
      axios.get("report/stock_card", { params })
        .then(r => { this.card = r.data; })
        .catch(() => this.makeToast("danger", "Could not build the stock card.", "Failed"))
        .finally(() => { this.loading = false; NProgress.done(); });
    },
  },
  mounted() {
    this.init();
  },
};
</script>

<style scoped>
.sc-title { font-size:16px; font-weight:700; color:#4b4b63; }
.sc-filters { display:flex; gap:12px; align-items:flex-end; flex-wrap:wrap; }
.sc-field { display:flex; flex-direction:column; gap:4px; min-width:160px; }
.sc-field > label { font-size:11px; font-weight:700; letter-spacing:.3px; color:#8a8fa3; text-transform:uppercase; margin:0; }
.sc-grow { flex:1; min-width:260px; }
.sc-head { display:flex; justify-content:space-between; align-items:flex-start; flex-wrap:wrap; gap:10px; border-top:1px solid #eee; margin-top:16px; padding-top:14px; }
.sc-prod { font-size:16px; font-weight:700; color:#3b3b52; }
.sc-totals { display:flex; gap:8px; flex-wrap:wrap; }
.sc-chip { font-size:13px; font-weight:700; padding:4px 10px; border-radius:20px; }
.sc-in { background:#e6f7ef; color:#17a06b; }
.sc-out { background:#fdece8; color:#e0532f; }
.sc-bal { background:#eef0ff; color:#5b5be0; }
.sc-cur { background:#f1f1f4; color:#4b4b63; }
.sc-table th { font-size:12px; color:#8a8fa3; }
.sc-opening td { background:#fbfaff; }
.sc-closing td { background:#f7f7fb; border-top:2px solid #e3e3ee; }
.sc-ingreen { color:#17a06b; font-weight:600; }
.sc-outred { color:#e0532f; font-weight:600; }
</style>
