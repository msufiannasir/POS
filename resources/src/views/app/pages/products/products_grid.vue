<template>
  <div class="main-content">
    <breadcumb :page="'Quick Products Entry'" :folder="'Products'" />

    <div class="card">
      <div class="card-body">
        <!-- Toolbar -->
        <div class="pg-toolbar">
          <div class="pg-title"><i class="i-File-Horizontal-Text"></i> Products</div>
          <!-- (1) search existing products — loads matching ones into the grid to edit -->
          <input class="form-control form-control-sm pg-search" v-model="search" @input="onSearch"
            placeholder="Search products by name or code…" />
          <div class="pg-opts">
            <!-- (2) add a blank row at the TOP for a new product -->
            <button type="button" class="btn btn-sm btn-primary pg-addbtn" @click="addRowTop"><i class="i-Add"></i> Add product</button>
            <!-- (2b) define custom spec attributes (extra columns: Warranty, Material, …) -->
            <button type="button" class="btn btn-sm btn-outline-secondary pg-addbtn" @click="openAttrs" title="Add custom attribute columns (e.g. Warranty, Material)"><i class="i-Pen-5"></i> Attributes</button>
            <!-- (2c) Excel export (all/filtered products, every field) + import wizard (CSV/XLSX/XLS) -->
            <button type="button" class="btn btn-sm btn-outline-success pg-addbtn" :disabled="exporting" @click="exportExcel" title="Download all products (matching the current search) as an Excel file"><i class="i-File-Excel"></i> {{ exporting ? 'Exporting…' : 'Export Excel' }}</button>
            <button type="button" class="btn btn-sm btn-outline-info pg-addbtn" @click="openImport" title="Import products from an Excel / CSV file"><i class="i-Upload"></i> Import Excel</button>
            <label>Mode
              <select v-model="mode" class="form-control form-control-sm">
                <option value="upsert">Create or update (by code)</option>
                <option value="create">Create new only</option>
              </select>
            </label>
            <label>Stock warehouse
              <select v-model="warehouseId" @change="reloadProducts" class="form-control form-control-sm">
                <option v-for="w in warehouses" :key="w.id" :value="w.id">{{ w.name }}</option>
              </select>
            </label>
          </div>
        </div>
        <p class="text-muted small mb-2">
          Existing products load below (edit to update them). <strong>Add product</strong> inserts a new row at the top;
          you can also <strong>paste a block from Excel</strong>. Category is created if new; Unit must already exist.
        </p>

        <!-- Grid -->
        <div class="table-responsive pg-wrap" @paste="onPaste">
          <table class="table table-sm pg-grid">
            <thead>
              <tr>
                <th class="pg-rownum">#</th>
                <th v-for="c in cols" :key="c.field" :style="{ minWidth: c.w }">{{ c.label }}</th>
                <th v-for="a in attrDefs" :key="'ah_' + a" style="min-width:120px;" class="pg-attr-th">{{ a }}</th>
                <th>Variants</th>
                <th></th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="(r, ri) in rows" :key="r._key" :class="{ 'pg-err': r._status === 'error', 'pg-ok': r._status === 'create' || r._status === 'update', 'pg-existing': r._existing }">
                <td class="pg-rownum">
                  <span :title="r._existing ? 'Existing product (edit to update)' : 'New product'">{{ r._existing ? '•' : (ri + 1) }}</span>
                  <i v-if="r._msg" class="i-Information pg-info" :title="r._msg"></i>
                </td>
                <td v-for="c in cols" :key="c.field" :data-col="c.field">
                  <!-- Read-only computed columns (Final Cost / Final Price) — update live. -->
                  <span v-if="c.type === 'calc'" class="pg-calc">{{ calcCell(r, c.field) }}</span>
                  <input v-else-if="c.type !== 'list'" :type="c.type" :inputmode="c.type === 'number' ? 'decimal' : 'text'"
                    class="pg-cell" :placeholder="c.ph || ''" v-model="r[c.field]" @input="markDirty(r)"
                    @keydown="onKey($event, ri, c.field)" :ref="'cell_' + ri + '_' + c.field" />
                  <!-- Dropdown cells (Category / Brand / Unit / %-PKR) → a real select that always lists
                       EVERY option (so you can pick/change to any), keeping the row's current value. -->
                  <select v-else class="pg-cell pg-sel" v-model="r[c.field]" @change="markDirty(r)"
                    @keydown="onKey($event, ri, c.field)" :ref="'cell_' + ri + '_' + c.field">
                    <option value="">{{ c.ph || '—' }}</option>
                    <option v-if="r[c.field] && !optionsFor(c).includes(r[c.field])" :value="r[c.field]">{{ r[c.field] }}</option>
                    <option v-for="o in optionsFor(c)" :key="o" :value="o">{{ o }}</option>
                  </select>
                </td>
                <!-- Custom spec attribute values (one cell per shop-defined attribute). -->
                <td v-for="a in attrDefs" :key="'ac_' + a">
                  <input class="pg-cell" v-model="r.attributes[a]" @input="markDirty(r)" :placeholder="a" />
                </td>
                <td class="text-center">
                  <!-- New rows: variants. Existing rows: a per-row Update (saves just this product). -->
                  <button v-if="!r._existing" type="button" class="btn btn-xs btn-outline-primary" @click="openVariants(r)">
                    {{ (r.variants && r.variants.length) ? (r.variants.length + ' ▾') : '+ add' }}
                  </button>
                  <button v-else type="button" class="btn btn-xs" :class="r._dirty ? 'btn-success' : 'btn-outline-success'"
                    :disabled="r._saving" @click="updateRow(r)">
                    {{ r._saving ? '…' : 'Update' }}
                  </button>
                </td>
                <td class="text-center">
                  <button v-if="!r._existing" type="button" class="btn btn-xs btn-outline-danger" @click="removeRow(ri)" title="Remove row"><i class="i-Close"></i></button>
                </td>
              </tr>
            </tbody>
          </table>
        </div>

        <datalist :id="'pg_cats'"><option v-for="n in catList" :key="n" :value="n" /></datalist>
        <datalist :id="'pg_brands'"><option v-for="n in brandList" :key="n" :value="n" /></datalist>
        <datalist :id="'pg_units'"><option v-for="n in unitList" :key="n" :value="n" /></datalist>
        <datalist :id="'pg_disctype'"><option value="percent" /><option value="amount" /></datalist>

        <div class="pg-foot">
          <div>
            <button type="button" class="btn btn-sm btn-outline-secondary" @click="addRows(10)">+ Add 10 rows</button>
            <span v-if="summary" class="pg-summary">
              {{ summary.create }} new · {{ summary.update }} update · {{ summary.skip }} skip ·
              <span :class="{ 'text-danger': summary.error }">{{ summary.error }} error</span>
            </span>
          </div>
          <div>
            <button type="button" class="btn btn-outline-primary mr-2" :disabled="busy || !filledRows.length" @click="run(true)">
              {{ busy === 'check' ? 'Checking…' : 'Check (preview)' }}
            </button>
            <button type="button" class="btn btn-primary" :disabled="busy || !filledRows.length" @click="run(false)">
              {{ busy === 'save' ? 'Saving…' : ('Save ' + filledRows.length + ' product' + (filledRows.length === 1 ? '' : 's')) }}
            </button>
          </div>
        </div>
      </div>
    </div>

    <!-- Variant sub-grid -->
    <b-modal id="pg_variants" size="lg" :title="'Variants of ' + (varRow ? (varRow.name || 'this product') : '')" hide-footer centered>
      <p class="text-muted small">Each variant becomes its own sellable item. Paste from Excel works here too.</p>
      <div class="table-responsive" @paste="onVarPaste">
        <table class="table table-sm pg-grid">
          <thead><tr><th>Variant *</th><th>Cost</th><th>Price</th><th>Code</th><th>Stock</th><th></th></tr></thead>
          <tbody>
            <tr v-for="(v, vi) in varRows" :key="vi">
              <td><input class="pg-cell" v-model="v.name" :ref="'v_' + vi + '_name'" @keydown="onVarKey($event, vi, 'name')" /></td>
              <td><input class="pg-cell" type="number" inputmode="decimal" v-model="v.cost" :ref="'v_' + vi + '_cost'" @keydown="onVarKey($event, vi, 'cost')" /></td>
              <td><input class="pg-cell" type="number" inputmode="decimal" v-model="v.price" :ref="'v_' + vi + '_price'" @keydown="onVarKey($event, vi, 'price')" /></td>
              <td><input class="pg-cell" v-model="v.code" placeholder="auto" :ref="'v_' + vi + '_code'" @keydown="onVarKey($event, vi, 'code')" /></td>
              <td><input class="pg-cell" type="number" inputmode="numeric" v-model="v.qty" :ref="'v_' + vi + '_qty'" @keydown="onVarKey($event, vi, 'qty')" /></td>
              <td class="text-center"><button class="btn btn-xs btn-outline-danger" @click="varRows.splice(vi, 1)"><i class="i-Close"></i></button></td>
            </tr>
          </tbody>
        </table>
      </div>
      <div class="text-right">
        <button class="btn btn-sm btn-outline-secondary mr-2" @click="addVarRows(3)">+ Add rows</button>
        <button class="btn btn-sm btn-primary" @click="saveVariants">Done</button>
      </div>
    </b-modal>

    <!-- Custom spec attributes manager: define the extra columns (Warranty, Material, …). -->
    <b-modal id="pg_attrs" title="Custom product attributes" centered @ok="saveAttrs" ok-title="Save attributes" :ok-disabled="attrSaving">
      <p class="text-muted small">
        Add your own spec fields (e.g. <em>Warranty</em>, <em>Material</em>, <em>Voltage</em>). Each becomes an extra
        column in this grid and a field on the product — you fill the value per product. These show on the product's detail page.
      </p>
      <div v-for="(n, i) in attrEdit" :key="'ae_' + i" class="pg-attr-row">
        <input class="form-control form-control-sm" v-model="attrEdit[i]" placeholder="Attribute name (e.g. Warranty)" maxlength="60" />
        <button type="button" class="btn btn-xs btn-outline-danger" @click="attrEdit.splice(i, 1)" title="Remove"><i class="i-Close"></i></button>
      </div>
      <button type="button" class="btn btn-sm btn-outline-secondary mt-2" @click="attrEdit.push('')"><i class="i-Add"></i> Add attribute</button>
      <p class="text-muted small mt-2 mb-0">Removing an attribute hides its column; existing values on products are kept.</p>
    </b-modal>

    <!-- Excel Import wizard: Upload → Map columns → Preview (dry-run) → Results. -->
    <b-modal id="pg_import" size="xl" :title="importTitle" hide-footer centered no-close-on-backdrop @hidden="resetImport">
      <!-- STEP 1 — upload a file -->
      <div v-if="imp.step === 'upload'">
        <p class="text-muted small mb-2">
          Upload a <strong>.xlsx</strong>, <strong>.xls</strong> or <strong>.csv</strong> file. Not sure of the format?
          <a href="#" @click.prevent="downloadTemplate">Download the sample template</a> — it has every column (and your custom attributes) with one example row.
        </p>
        <div class="pg-imp-drop">
          <input ref="impFile" type="file" accept=".xlsx,.xls,.csv" class="form-control" @change="onImportFile" />
          <p class="text-muted small mt-2 mb-0">Tip: export your products first, edit in Excel, then import back — codes match so edits update existing products.</p>
        </div>
        <div v-if="imp.busy" class="pg-imp-busy">Reading the file…</div>
        <div v-if="imp.error" class="alert alert-danger py-2 px-3 mt-2 mb-0">{{ imp.error }}</div>
      </div>

      <!-- STEP 2 — map columns + options -->
      <div v-else-if="imp.step === 'map'">
        <p class="text-muted small mb-2">
          Detected <strong>{{ imp.rowCount }}</strong> row(s). Tell us what each column is (we guessed from the headers).
          Columns set to <em>— ignore —</em> are skipped.
        </p>
        <div class="table-responsive pg-imp-maptbl">
          <table class="table table-sm">
            <thead><tr><th>Column in your file</th><th>Example value</th><th>Import as…</th></tr></thead>
            <tbody>
              <tr v-for="(h, i) in imp.headers" :key="'mh' + i">
                <td class="pg-imp-hcol">{{ h || ('Column ' + (i + 1)) }}</td>
                <td class="text-muted small">{{ (imp.sample[0] && imp.sample[0][i] != null) ? String(imp.sample[0][i]) : '' }}</td>
                <td>
                  <select class="form-control form-control-sm" :value="columnTarget(i)" @change="setColumnTarget(i, $event.target.value)">
                    <option value="">— ignore —</option>
                    <optgroup label="Product fields">
                      <option v-for="f in imp.fields" :key="'f' + f" :value="f">{{ fieldLabel(f) }}</option>
                    </optgroup>
                    <optgroup v-if="imp.attributes.length" label="Custom attributes">
                      <option v-for="a in imp.attributes" :key="'a' + a" :value="'attr:' + a">{{ a }}</option>
                    </optgroup>
                  </select>
                </td>
              </tr>
            </tbody>
          </table>
        </div>

        <div class="pg-imp-opts">
          <label>If the product exists
            <select v-model="imp.options.mode" class="form-control form-control-sm">
              <option value="upsert">Create new or update existing</option>
              <option value="create">Only create new (skip existing)</option>
              <option value="update">Only update existing (skip new)</option>
            </select>
          </label>
          <label>Match products by
            <select v-model="imp.options.match_key" class="form-control form-control-sm">
              <option value="code">Code / SKU</option>
              <option value="barcode">Barcode</option>
            </select>
          </label>
          <label>Stock in warehouse
            <select v-model="imp.options.warehouse_id" class="form-control form-control-sm">
              <option v-for="w in warehouses" :key="w.id" :value="w.id">{{ w.name }}</option>
            </select>
          </label>
          <label>Stock value
            <select v-model="imp.options.stock_mode" class="form-control form-control-sm">
              <option value="set">Set to the sheet value</option>
              <option value="add">Add to current stock</option>
              <option value="ignore">Don't change stock</option>
            </select>
          </label>
          <label>Default quantity (blank rows)
            <input type="number" min="0" v-model="imp.options.default_stock" class="form-control form-control-sm"
                   placeholder="e.g. 10000" title="Rows that leave the quantity blank get this amount. Clear to leave them with no stock." />
          </label>
          <label class="pg-imp-check">
            <input type="checkbox" v-model="imp.options.create_missing_masters" /> Create missing categories / brands
          </label>
        </div>
        <div v-if="imp.error" class="alert alert-danger py-2 px-3 mt-2 mb-0">{{ imp.error }}</div>
        <div class="text-right mt-3">
          <button class="btn btn-sm btn-outline-secondary mr-2" @click="imp.step = 'upload'">Back</button>
          <button class="btn btn-sm btn-primary" :disabled="imp.busy || !hasNameAndCodeMapped" @click="doPreview">
            {{ imp.busy ? 'Checking…' : 'Preview' }}
          </button>
        </div>
        <p v-if="!hasNameAndCodeMapped" class="text-danger small mt-2 mb-0">Map at least <strong>Name</strong> and <strong>Code</strong> (or Barcode) to continue.</p>
      </div>

      <!-- STEP 3 — preview (dry-run) -->
      <div v-else-if="imp.step === 'preview'">
        <div class="pg-imp-cards">
          <div class="pg-imp-card"><b>{{ imp.preview.summary.total }}</b><span>Total rows</span></div>
          <div class="pg-imp-card is-new"><b>{{ imp.preview.summary.create }}</b><span>New</span></div>
          <div class="pg-imp-card is-upd"><b>{{ imp.preview.summary.update }}</b><span>Update</span></div>
          <div class="pg-imp-card is-skip"><b>{{ imp.preview.summary.skip }}</b><span>Skip</span></div>
          <div class="pg-imp-card is-err"><b>{{ imp.preview.summary.error }}</b><span>Error</span></div>
        </div>
        <p class="text-muted small mb-2">
          Valid rows (New / Update) will import. Skipped &amp; error rows won't — fix them in your Excel file and re-upload.
        </p>
        <div class="table-responsive pg-imp-rows">
          <table class="table table-sm">
            <thead><tr><th>Row</th><th>Status</th><th>Code</th><th>Name</th><th>Message</th></tr></thead>
            <tbody>
              <tr v-for="(r, i) in imp.preview.rows" :key="'pv' + i" :class="'pg-imp-' + r.status">
                <td>{{ r.line }}</td>
                <td><span class="pg-imp-badge" :class="'pg-imp-b-' + r.status">{{ r.status }}</span></td>
                <td>{{ r.code }}</td>
                <td>{{ r.name }}</td>
                <td class="small">{{ (r.messages || []).join('; ') }}</td>
              </tr>
            </tbody>
          </table>
        </div>
        <div v-if="imp.error" class="alert alert-danger py-2 px-3 mt-2 mb-0">{{ imp.error }}</div>
        <div class="text-right mt-3">
          <button class="btn btn-sm btn-outline-secondary mr-2" @click="imp.step = 'map'">Back</button>
          <button class="btn btn-sm btn-primary" :disabled="imp.busy || !(imp.preview.summary.create + imp.preview.summary.update)" @click="doCommit">
            {{ imp.busy ? 'Importing…' : ('Import ' + (imp.preview.summary.create + imp.preview.summary.update) + ' valid row(s)') }}
          </button>
        </div>
      </div>

      <!-- STEP 4 — results -->
      <div v-else-if="imp.step === 'result'">
        <div class="pg-imp-cards">
          <div class="pg-imp-card is-new"><b>{{ imp.result.summary.create }}</b><span>Created</span></div>
          <div class="pg-imp-card is-upd"><b>{{ imp.result.summary.update }}</b><span>Updated</span></div>
          <div class="pg-imp-card is-skip"><b>{{ imp.result.summary.skip }}</b><span>Skipped</span></div>
          <div class="pg-imp-card is-err"><b>{{ imp.result.summary.error }}</b><span>Failed</span></div>
        </div>
        <div v-if="imp.result.summary.skip || imp.result.summary.error" class="table-responsive pg-imp-rows">
          <table class="table table-sm">
            <thead><tr><th>Row</th><th>Status</th><th>Code</th><th>Name</th><th>Message</th></tr></thead>
            <tbody>
              <tr v-for="(r, i) in problemRows" :key="'rs' + i" :class="'pg-imp-' + r.status">
                <td>{{ r.line }}</td>
                <td><span class="pg-imp-badge" :class="'pg-imp-b-' + r.status">{{ r.status }}</span></td>
                <td>{{ r.code }}</td>
                <td>{{ r.name }}</td>
                <td class="small">{{ (r.messages || []).join('; ') }}</td>
              </tr>
            </tbody>
          </table>
        </div>
        <div class="text-right mt-3">
          <button v-if="imp.result.import_id && (imp.result.summary.skip || imp.result.summary.error)" class="btn btn-sm btn-outline-danger mr-2" :disabled="imp.busy" @click="downloadErrorReport">
            <i class="i-Download"></i> Download error report
          </button>
          <button class="btn btn-sm btn-primary" @click="finishImport">Done</button>
        </div>
      </div>
    </b-modal>
  </div>
</template>

<script>
export default {
  metaInfo: { title: "Quick Products Entry" },
  data() {
    return {
      cols: [
        { field: "name", label: "Name *", type: "text", w: "190px" },
        { field: "code", label: "Code", type: "text", w: "110px", ph: "auto" },
        { field: "cost", label: "Cost", type: "number", w: "80px" },
        { field: "price", label: "Price", type: "number", w: "90px" },
        { field: "category", label: "Category *", type: "list", list: "pg_cats", w: "150px" },
        { field: "brand", label: "Brand", type: "list", list: "pg_brands", w: "130px" },
        { field: "unit", label: "Unit", type: "list", list: "pg_units", w: "90px" },
        { field: "stock", label: "Stock", type: "number", w: "80px" },
        { field: "default_discount", label: "Price Disc", type: "number", w: "80px" },
        { field: "default_discount_type", label: "%/PKR", type: "list", list: "pg_disctype", w: "90px", ph: "percent" },
        { field: "cost_discount", label: "Cost Disc", type: "number", w: "80px" },
        { field: "cost_discount_type", label: "%/PKR", type: "list", list: "pg_disctype", w: "90px", ph: "percent" },
        { field: "final_cost", label: "Final Cost", type: "calc", w: "90px" },
        { field: "final_price", label: "Final Price", type: "calc", w: "90px" },
      ],
      rows: [],
      categories: [], brands: [], units: [], warehouses: [],
      mode: "upsert",
      warehouseId: null,
      busy: false,
      summary: null,
      search: "", searchTimer: null, loading: false,
      _seq: 0,
      varRow: null, varRows: [],
      attrDefs: [],        // shop-defined custom attribute names (extra columns)
      attrEdit: [],        // working copy while the manager modal is open
      attrSaving: false,
      exporting: false,
      // Excel import wizard state (Upload → Map → Preview → Result).
      imp: {
        step: "upload", file: null, fileName: "",
        headers: [], sample: [], rowCount: 0, fields: [], attributes: [],
        mapping: {},
        options: { mode: "upsert", match_key: "code", stock_mode: "set", warehouse_id: null, create_missing_masters: true, default_stock: 10000 },
        busy: false, error: "", preview: null, result: null,
      },
      fieldLabels: {
        name: "Name", code: "Code / SKU", barcode: "Barcode", category: "Category", brand: "Brand",
        unit: "Unit", cost: "Cost", price: "Price", wholesale_price: "Wholesale price", wholesale_qty: "Wholesale qty",
        tax: "Tax %", tax_method: "Tax method", stock: "Stock", stock_alert: "Stock alert", note: "Note", salt: "Salt / Formula",
        default_discount: "Price discount", default_discount_type: "Price discount type", cost_discount: "Cost discount",
        cost_discount_type: "Cost discount type", variants: "Variants",
      },
    };
  },
  computed: {
    colOrder() { return this.cols.filter(c => c.type !== "calc").map(c => c.field); },   // pasteable columns (skip read-only calc)
    catList() { return (this.categories || []).map(c => c.name); },
    brandList() { return (this.brands || []).map(b => b.name); },
    unitList() { return (this.units || []).map(u => u.ShortName || u.name).filter(Boolean); },
    // What Save will act on: NEW rows with content + EXISTING rows the user edited (dirty).
    saveRows() {
      return this.rows.filter(r =>
        (!r._existing && ((r.name || "").trim() || (r.variants && r.variants.length))) ||
        (r._existing && r._dirty)
      );
    },
    filledRows() { return this.saveRows; },
    importTitle() {
      return { upload: "Import products — upload a file", map: "Import products — map columns",
        preview: "Import products — preview", result: "Import products — results" }[this.imp.step] || "Import products";
    },
    // Require Name + a Code (or Barcode) mapping before the file can be previewed.
    hasNameAndCodeMapped() {
      const m = this.imp.mapping || {};
      return m.name != null && (m.code != null || m.barcode != null);
    },
    problemRows() {
      const rows = (this.imp.result && this.imp.result.rows) || [];
      return rows.filter(r => r.status === "skip" || r.status === "error");
    },
  },
  mounted() {
    this.load();
  },
  methods: {
    makeToast(v, m, t) { this.$root.$bvToast.toast(m, { title: t, variant: v, solid: true }); },
    blank() {
      const attributes = {};
      (this.attrDefs || []).forEach(a => { attributes[a] = ""; });
      return { _key: "n" + (++this._seq), _existing: false, id: null, _dirty: false, _saving: false,
        name: "", code: "", cost: "", price: "", category: "", brand: "", unit: "", stock: "",
        default_discount: "", default_discount_type: "", cost_discount: "", cost_discount_type: "",
        variants: [], attributes, _status: "", _msg: "" };
    },
    // Make sure a row's attributes object has a (reactive) key for every defined attribute.
    ensureAttrKeys(row) {
      if (!row.attributes) this.$set(row, "attributes", {});
      (this.attrDefs || []).forEach(a => { if (!(a in row.attributes)) this.$set(row.attributes, a, ""); });
    },
    load() {
      axios.get("products/create").then(({ data }) => {
        this.categories = data.categories || [];
        this.brands = data.brands || [];
        this.units = data.units || [];
        this.warehouses = data.warehouses || [];
        if (this.warehouses.length && !this.warehouseId) this.warehouseId = this.warehouses[0].id;
        // Seed a few blank rows for adding, with a sensible default unit, then load existing products.
        for (let i = 0; i < 3; i++) { const b = this.blank(); if (this.unitList.length) b.unit = this.unitList[0]; this.rows.push(b); }
        this.loadProducts("");
      }).catch(() => this.makeToast("danger", "Could not load categories / units.", "Grid"));
    },
    // Load existing products (matching the search) into the grid as editable rows. Keeps the user's
    // new/unsaved rows at the top; replaces the existing-product rows with the fresh results.
    loadProducts(q) {
      if (!this.warehouseId) return;
      this.loading = true;
      axios.get("products/grid/search", { params: { q: q || "", warehouse_id: this.warehouseId } })
        .then(({ data }) => {
          this.attrDefs = data.attribute_defs || [];
          const existing = (data.rows || []).map(p => {
            const attributes = {};
            this.attrDefs.forEach(a => { attributes[a] = (p.attributes && p.attributes[a] != null) ? String(p.attributes[a]) : ""; });
            return {
              _key: "e" + p.id, _existing: true, id: p.id, _dirty: false, _saving: false,
              name: p.name, code: p.code, cost: p.cost, price: p.price,
              category: p.category, brand: p.brand, unit: p.unit, stock: p.stock,
              default_discount: (p.default_discount || p.default_discount === 0) ? p.default_discount : "",
              default_discount_type: p.default_discount_type || "percent",
              cost_discount: (p.cost_discount || p.cost_discount === 0) ? p.cost_discount : "",
              cost_discount_type: p.cost_discount_type || "percent",
              variants: [], attributes, _status: "", _msg: "",
            };
          });
          const mine = this.rows.filter(r => !r._existing);   // keep new/unsaved rows
          mine.forEach(r => this.ensureAttrKeys(r));
          this.rows = [...mine, ...existing];
        })
        .catch(() => { /* leave the grid as-is on a failed search */ })
        .finally(() => { this.loading = false; });
    },
    onSearch() {
      if (this.searchTimer) clearTimeout(this.searchTimer);
      this.searchTimer = setTimeout(() => this.loadProducts(this.search), 300);
    },
    reloadProducts() { this.loadProducts(this.search); },
    addRowTop() {
      const b = this.blank();
      if (this.unitList.length) b.unit = this.unitList[0];
      this.rows.unshift(b);
      this.$nextTick(() => this.focusCell(0, "name"));
    },
    markDirty(r) { this.clampRowDisc(r); if (r._existing) r._dirty = true; },
    // Keep a row's discounts valid: never negative, percent capped at 100, flat amount capped at the
    // base (cost for cost discount, price for price discount). Blank stays blank (= no discount).
    clampDiscVal(val, type, base) {
      if (val === "" || val == null) return val;
      let v = parseFloat(val);
      if (isNaN(v) || v < 0) v = 0;
      if (type === "amount") { if (v > base) v = base; } else { if (v > 100) v = 100; }
      return v;
    },
    clampRowDisc(r) {
      const price = parseFloat(r.price) || 0, cost = parseFloat(r.cost) || 0;
      const nd = this.clampDiscVal(r.default_discount, r.default_discount_type, price);
      const nc = this.clampDiscVal(r.cost_discount, r.cost_discount_type, cost);
      if (nd !== r.default_discount) this.$set(r, "default_discount", nd);
      if (nc !== r.cost_discount) this.$set(r, "cost_discount", nc);
    },
    // Full option list for a dropdown cell (Category / Brand / Unit / %-PKR), so the select shows ALL.
    optionsFor(c) {
      if (c.list === "pg_cats") return this.catList;
      if (c.list === "pg_brands") return this.brandList;
      if (c.list === "pg_units") return this.unitList;
      if (c.list === "pg_disctype") return ["percent", "amount"];
      return [];
    },
    // Read-only computed cells: Final Cost = cost − cost discount; Final Price = price − price discount.
    calcCell(r, field) {
      const num = (v) => parseFloat(v) || 0;
      const afterDisc = (base, d, type) => Math.max(0, base - ((type === "amount") ? d : base * d / 100));
      if (field === "final_cost")  return afterDisc(num(r.cost),  num(r.cost_discount),    r.cost_discount_type    || "percent").toFixed(2);
      if (field === "final_price") return afterDisc(num(r.price), num(r.default_discount), r.default_discount_type || "percent").toFixed(2);
      return "";
    },
    // Save just ONE existing product (edit a field → Update). Uses the same engine in update mode.
    updateRow(r) {
      if (r._saving) return;
      if (!this.warehouseId) { this.makeToast("warning", "Pick a stock warehouse.", "Update"); return; }
      r._saving = true;
      const payload = {
        name: r.name, code: r.code, category: r.category, brand: r.brand, unit: r.unit,
        cost: r.cost, price: r.price, stock: r.stock, tax_method: "1", variants: "",
        default_discount: r.default_discount, default_discount_type: r.default_discount_type,
        cost_discount: r.cost_discount, cost_discount_type: r.cost_discount_type,
        attributes: r.attributes || {},
      };
      axios.post("products/grid/bulk", {
        rows: [payload],
        options: { mode: "update", warehouse_id: this.warehouseId, stock_mode: "set", create_missing_masters: true },
        dry_run: false,
      }).then(({ data }) => {
        const res = (data.rows && data.rows[0]) || {};
        if (res.status === "update" || res.status === "create") {
          r._dirty = false; r._status = "update"; r._msg = "";
          this.makeToast("success", (r.name || r.code) + " updated.", "Updated");
        } else {
          r._status = "error"; r._msg = (res.messages || []).join("; ");
          this.makeToast("danger", r._msg || "Could not update this product.", "Update");
        }
      }).catch((err) => {
        this.makeToast("danger", (err.response && err.response.data && err.response.data.message) || "Could not update this product.", "Update");
      }).finally(() => { r._saving = false; });
    },
    addRows(n) { for (let i = 0; i < n; i++) { const b = this.blank(); if (this.unitList.length) b.unit = this.unitList[0]; this.rows.unshift(b); } },
    // × on a row: a row with any content asks for confirmation first; an empty row just goes.
    removeRow(i) {
      const r = this.rows[i];
      if (!r) return;
      const hasContent =
        (r.name || "").toString().trim() || (r.code || "").toString().trim() ||
        (r.cost !== "" && r.cost != null) || (r.price !== "" && r.price != null) ||
        (r.category || "").toString().trim() || (r.brand || "").toString().trim() ||
        (r.stock !== "" && r.stock != null) ||
        (r.variants && r.variants.length) ||
        (r.attributes && Object.values(r.attributes).some(v => String(v == null ? "" : v).trim()));
      if (!hasContent) { this.doRemoveRow(i); return; }
      this.$bvModal.msgBoxConfirm("Delete this product row? This can't be undone.", {
        title: "Remove row", okVariant: "danger", okTitle: "Yes, delete", cancelTitle: "Cancel", centered: true,
      }).then(ok => { if (ok) this.doRemoveRow(i); }).catch(() => {});
    },
    doRemoveRow(i) { this.rows.splice(i, 1); if (!this.rows.length) this.rows.push(this.blank()); },
    ensureTrailingRow() {
      const last = this.rows[this.rows.length - 1];
      if (!last || (last.name || "").trim()) this.rows.push(this.blank());
    },
    focusCell(ri, field) {
      this.$nextTick(() => {
        const el = this.$refs["cell_" + ri + "_" + field];
        const node = Array.isArray(el) ? el[0] : el;
        if (node && node.focus) { node.focus(); if (node.select) node.select(); }
      });
    },
    onKey(e, ri, field) {
      if (e.key !== "Enter") return;
      e.preventDefault();
      // Enter walks ACROSS the row cell-by-cell (Name → Code → … → Stock), then drops to the next
      // row's first cell — so you fill the grid like drawing a line, left-to-right, top-to-bottom.
      const order = this.colOrder;                 // ['name','code','cost','price','category','brand','unit','stock']
      const ci = order.indexOf(field);
      if (ci > -1 && ci < order.length - 1) {
        this.focusCell(ri, order[ci + 1]);         // → next cell to the right
        return;
      }
      // End of the row → go to the next row's first cell. If there's no blank row below (or the next
      // row is an existing product), insert a fresh blank row here so new-product entry keeps flowing.
      const next = this.rows[ri + 1];
      if (next && !next._existing) {
        this.focusCell(ri + 1, order[0]);
      } else {
        const b = this.blank();
        if (this.unitList.length) b.unit = this.unitList[0];
        this.rows.splice(ri + 1, 0, b);
        this.focusCell(ri + 1, order[0]);
      }
    },
    // Paste a block copied from Excel into the grid, starting at the focused cell.
    onPaste(e) {
      const text = (e.clipboardData || window.clipboardData).getData("text");
      if (!text || (text.indexOf("\t") === -1 && text.indexOf("\n") === -1)) return;  // single value → default
      const tgt = e.target.closest ? e.target.closest("td") : null;
      const startField = tgt ? tgt.getAttribute("data-col") : "name";
      const tr = e.target.closest ? e.target.closest("tr") : null;
      const startRow = tr ? Array.prototype.indexOf.call(tr.parentNode.children, tr) : 0;
      const startCol = Math.max(0, this.colOrder.indexOf(startField));
      e.preventDefault();
      const lines = text.replace(/\r/g, "").replace(/\n$/, "").split("\n");
      lines.forEach((line, r) => {
        while (this.rows.length <= startRow + r) this.rows.push(this.blank());
        const target = this.rows[startRow + r];
        line.split("\t").forEach((val, c) => {
          const f = this.colOrder[startCol + c];
          if (f) this.$set(target, f, (val || "").trim());
        });
      });
      this.ensureTrailingRow();
    },
    // Serialise a row's variants into the import engine's "name:cost:price:code:qty|..." format.
    variantString(r) {
      if (!r.variants || !r.variants.length) return "";
      return r.variants.filter(v => (v.name || "").trim()).map(v =>
        [v.name, v.cost || 0, v.price || 0, (v.code || ""), (v.qty || 0)].join(":")
      ).join("|");
    },
    payloadRows() {
      return this.filledRows.map(r => ({
        name: r.name, code: r.code, category: r.category, brand: r.brand, unit: r.unit,
        cost: r.cost, price: r.price, stock: r.stock, tax_method: "1",
        default_discount: r.default_discount, default_discount_type: r.default_discount_type,
        cost_discount: r.cost_discount, cost_discount_type: r.cost_discount_type,
        variants: this.variantString(r),
        attributes: r.attributes || {},
      }));
    },
    run(dry) {
      if (!this.filledRows.length) return;
      if (!this.warehouseId) { this.makeToast("warning", "Pick a stock warehouse.", "Grid"); return; }
      this.busy = dry ? "check" : "save";
      axios.post("products/grid/bulk", {
        rows: this.payloadRows(),
        options: { mode: this.mode, warehouse_id: this.warehouseId, stock_mode: "set", create_missing_masters: true },
        dry_run: dry,
      }).then(({ data }) => {
        this.summary = data.summary;
        this.applyResults(data.rows || []);
        if (!dry) {
          const n = (data.summary.create || 0) + (data.summary.update || 0);
          this.makeToast("success", (data.summary.create || 0) + " created, " + (data.summary.update || 0) + " updated." + (data.summary.error ? " " + data.summary.error + " had errors." : ""), "Saved");
          if (!data.summary.error) this.onSavedOk();
        } else if (data.summary.error) {
          this.makeToast("warning", data.summary.error + " row(s) have problems — see the red rows.", "Check");
        } else {
          this.makeToast("success", "All good — ready to Save.", "Check");
        }
      }).catch((err) => {
        this.makeToast("danger", (err.response && err.response.data && err.response.data.message) || "Could not process the rows.", "Grid");
      }).finally(() => { this.busy = false; });
    },
    // Map per-row engine results back onto the filled rows (in order) for inline status.
    applyResults(results) {
      const filled = this.filledRows;
      results.forEach((res, i) => {
        const r = filled[i];
        if (!r) return;
        r._status = res.status;
        r._msg = (res.messages && res.messages.length) ? res.messages.join("; ") : "";
      });
    },
    // After a clean save: drop the new rows (now created), seed a few fresh blanks, and reload the
    // existing products so edits are reflected and newly-created ones appear (clears dirty flags).
    onSavedOk() {
      this.rows = this.rows.filter(r => r._existing);
      for (let i = 0; i < 3; i++) { const b = this.blank(); if (this.unitList.length) b.unit = this.unitList[0]; this.rows.unshift(b); }
      this.summary = null;
      this.loadProducts(this.search);
    },
    // ---- Excel export ----
    downloadBlob(data, filename) {
      const url = window.URL.createObjectURL(new Blob([data]));
      const a = document.createElement("a");
      a.href = url; a.download = filename;
      document.body.appendChild(a); a.click();
      document.body.removeChild(a); window.URL.revokeObjectURL(url);
    },
    exportExcel() {
      if (this.exporting) return;
      this.exporting = true;
      axios.get("products/export", {
        params: { q: this.search || "", warehouse_id: this.warehouseId || "" },
        responseType: "blob",
      }).then(({ data }) => {
        this.downloadBlob(data, "products.xlsx");
        this.makeToast("success", "Products exported.", "Export");
      }).catch(() => {
        this.makeToast("danger", "Could not export products.", "Export");
      }).finally(() => { this.exporting = false; });
    },
    downloadTemplate() {
      axios.get("products/export", {
        params: { template: 1, warehouse_id: this.warehouseId || "" },
        responseType: "blob",
      }).then(({ data }) => {
        this.downloadBlob(data, "products_template.xlsx");
      }).catch(() => {
        this.makeToast("danger", "Could not download the template.", "Import");
      });
    },
    // ---- Excel import wizard ----
    openImport() {
      this.resetImport();
      this.imp.options.warehouse_id = this.warehouseId;
      this.$bvModal.show("pg_import");
    },
    resetImport() {
      this.imp.step = "upload"; this.imp.file = null; this.imp.fileName = "";
      this.imp.headers = []; this.imp.sample = []; this.imp.rowCount = 0;
      this.imp.fields = []; this.imp.attributes = []; this.imp.mapping = {};
      this.imp.busy = false; this.imp.error = ""; this.imp.preview = null; this.imp.result = null;
      if (this.$refs.impFile) this.$refs.impFile.value = "";
    },
    fieldLabel(f) { return this.fieldLabels[f] || f; },
    // FormData common to upload/preview/commit (the wizard re-reads the file each call).
    buildImportForm(extra) {
      const fd = new FormData();
      fd.append("file", this.imp.file);
      if (this.warehouseId) fd.append("warehouse_id", this.imp.options.warehouse_id || this.warehouseId);
      Object.keys(extra || {}).forEach(k => fd.append(k, extra[k]));
      return fd;
    },
    onImportFile(e) {
      const f = (e.target.files || [])[0];
      if (!f) return;
      this.imp.file = f; this.imp.fileName = f.name; this.imp.error = ""; this.imp.busy = true;
      axios.post("products/import/upload", this.buildImportForm())
        .then(({ data }) => {
          if (!data || data.status === false) { this.imp.error = (data && data.msg) || "Could not read the file."; return; }
          this.imp.headers = data.headers || [];
          this.imp.sample = data.sample || [];
          this.imp.rowCount = data.row_count || 0;
          this.imp.fields = data.fields || [];
          this.imp.attributes = data.attributes || [];
          this.imp.mapping = Object.assign({}, data.suggested || {});
          this.imp.step = "map";
        })
        .catch((err) => {
          this.imp.error = (err.response && err.response.data && (err.response.data.msg || err.response.data.message)) || "Could not read the file.";
        })
        .finally(() => { this.imp.busy = false; });
    },
    // Reverse lookup: which target (field or attr:Name) is mapped to column i, '' if none.
    columnTarget(i) {
      const m = this.imp.mapping || {};
      const key = Object.keys(m).find(k => m[k] === i);
      return key || "";
    },
    setColumnTarget(i, target) {
      const m = Object.assign({}, this.imp.mapping);
      // A column maps to one target, and a target maps to one column — clear both sides first.
      Object.keys(m).forEach(k => { if (m[k] === i) delete m[k]; });
      if (target) { delete m[target]; m[target] = i; }
      this.imp.mapping = m;
    },
    importOptionFields(extra) {
      const o = this.imp.options;
      return Object.assign({
        mapping: JSON.stringify(this.imp.mapping),
        mode: o.mode, match_key: o.match_key, stock_mode: o.stock_mode,
        warehouse_id: o.warehouse_id || this.warehouseId,
        create_missing_masters: o.create_missing_masters ? 1 : 0,
        default_stock: (o.default_stock === "" || o.default_stock === null || o.default_stock === undefined) ? "" : o.default_stock,
      }, extra || {});
    },
    doPreview() {
      if (!this.hasNameAndCodeMapped) return;
      this.imp.busy = true; this.imp.error = "";
      axios.post("products/import/preview", this.buildImportForm(this.importOptionFields()))
        .then(({ data }) => {
          if (!data || data.status === false) { this.imp.error = (data && data.msg) || "Preview failed."; return; }
          this.imp.preview = { summary: data.summary, rows: data.rows || [] };
          this.imp.step = "preview";
        })
        .catch((err) => { this.imp.error = (err.response && err.response.data && (err.response.data.msg || err.response.data.message)) || "Preview failed."; })
        .finally(() => { this.imp.busy = false; });
    },
    doCommit() {
      this.imp.busy = true; this.imp.error = "";
      axios.post("products/import/commit", this.buildImportForm(this.importOptionFields()))
        .then(({ data }) => {
          if (!data || data.status === false) { this.imp.error = (data && data.msg) || "Import failed."; return; }
          this.imp.result = { summary: data.summary, rows: data.rows || [], import_id: data.import_id, error_report: data.error_report };
          this.imp.step = "result";
          const n = (data.summary.create || 0) + (data.summary.update || 0);
          this.makeToast("success", (data.summary.create || 0) + " created, " + (data.summary.update || 0) + " updated.", "Imported");
        })
        .catch((err) => { this.imp.error = (err.response && err.response.data && (err.response.data.msg || err.response.data.message)) || "Import failed."; })
        .finally(() => { this.imp.busy = false; });
    },
    downloadErrorReport() {
      if (!this.imp.result || !this.imp.result.import_id) return;
      this.imp.busy = true;
      axios.get("products/import/" + this.imp.result.import_id + "/errors", { responseType: "blob" })
        .then(({ data }) => { this.downloadBlob(data, "import_errors.csv"); })
        .catch(() => { this.makeToast("danger", "Could not download the error report.", "Import"); })
        .finally(() => { this.imp.busy = false; });
    },
    finishImport() {
      this.$bvModal.hide("pg_import");
      // Refresh the grid so imported/updated products appear.
      this.loadProducts(this.search);
    },
    // ---- variants modal ----
    openVariants(r) {
      this.varRow = r;
      this.varRows = (r.variants && r.variants.length) ? r.variants.map(v => Object.assign({}, v)) : [];
      while (this.varRows.length < 3) this.varRows.push({ name: "", cost: "", price: "", code: "", qty: "" });
      this.$bvModal.show("pg_variants");
    },
    addVarRows(n) { for (let i = 0; i < n; i++) this.varRows.push({ name: "", cost: "", price: "", code: "", qty: "" }); },
    saveVariants() {
      if (this.varRow) this.$set(this.varRow, "variants", this.varRows.filter(v => (v.name || "").trim()));
      this.$bvModal.hide("pg_variants");
    },
    // ---- custom attributes manager ----
    openAttrs() {
      this.attrEdit = (this.attrDefs || []).slice();
      if (!this.attrEdit.length) this.attrEdit = [""];
      this.$bvModal.show("pg_attrs");
    },
    saveAttrs(bvEvt) {
      if (bvEvt) bvEvt.preventDefault();
      // Clean: trim, drop blanks, de-dup (case-insensitive), keep order.
      const seen = {}, names = [];
      (this.attrEdit || []).forEach(n => {
        const t = (n || "").trim();
        if (!t) return;
        const k = t.toLowerCase();
        if (seen[k]) return;
        seen[k] = true; names.push(t);
      });
      this.attrSaving = true;
      axios.post("product-attributes", { names, warehouse_id: this.warehouseId })
        .then(({ data }) => {
          this.attrDefs = data.attributes || names;
          this.rows.forEach(r => this.ensureAttrKeys(r));
          this.makeToast("success", "Custom attributes saved.", "Attributes");
          this.$bvModal.hide("pg_attrs");
        })
        .catch((err) => {
          this.makeToast("danger", (err.response && err.response.data && err.response.data.message) || "Could not save attributes.", "Attributes");
        })
        .finally(() => { this.attrSaving = false; });
    },
    focusVar(vi, field) {
      this.$nextTick(() => {
        const el = this.$refs["v_" + vi + "_" + field];
        const n = Array.isArray(el) ? el[0] : el;
        if (n && n.focus) { n.focus(); if (n.select) n.select(); }
      });
    },
    onVarKey(e, vi, field) {
      if (e.key !== "Enter") return;
      e.preventDefault();
      // Enter walks ACROSS the variant row (Variant → Cost → Price → Code → Stock), then drops to the
      // next row's first cell — adding a new blank variant row at the bottom so entry keeps flowing.
      const order = ["name", "cost", "price", "code", "qty"];
      const ci = order.indexOf(field);
      if (ci > -1 && ci < order.length - 1) {
        this.focusVar(vi, order[ci + 1]);     // → next cell to the right
        return;
      }
      if (vi >= this.varRows.length - 1) this.addVarRows(1);   // last cell of last row → add one
      this.focusVar(vi + 1, order[0]);        // → next row, Variant cell
    },
    onVarPaste(e) {
      const text = (e.clipboardData || window.clipboardData).getData("text");
      if (!text || (text.indexOf("\t") === -1 && text.indexOf("\n") === -1)) return;
      e.preventDefault();
      const order = ["name", "cost", "price", "code", "qty"];
      text.replace(/\r/g, "").replace(/\n$/, "").split("\n").forEach((line, r) => {
        while (this.varRows.length <= r) this.varRows.push({ name: "", cost: "", price: "", code: "", qty: "" });
        line.split("\t").forEach((val, c) => { if (order[c]) this.$set(this.varRows[r], order[c], (val || "").trim()); });
      });
    },
  },
};
</script>

<style scoped>
.pg-toolbar { display:flex; align-items:center; gap:16px; flex-wrap:wrap; margin-bottom:8px; }
.pg-title { font-size:18px; font-weight:800; color:#2b3a4b; display:flex; align-items:center; gap:8px; white-space:nowrap; }
.pg-search { flex:1 1 240px; max-width:360px; }
.pg-addbtn { white-space:nowrap; }
.pg-opts { display:flex; gap:14px; margin-left:auto; flex-wrap:wrap; align-items:flex-end; }
.pg-existing .pg-cell { background:rgba(122,92,255,.035); }
.pg-existing .pg-rownum span { color:#7a5cff; font-weight:800; }
.pg-opts label { font-size:12px; color:#8a94a6; display:flex; flex-direction:column; gap:3px; }
.pg-opts select { min-width:150px; }
.pg-wrap { max-height:60vh; overflow:auto; border:1px solid #eef; border-radius:8px; }
.pg-grid th { font-size:11px; text-transform:uppercase; color:#8a94a6; position:sticky; top:0; background:#f6f7fb; z-index:2; white-space:nowrap; }
.pg-grid td { padding:2px; }
.pg-rownum { width:34px; text-align:center; color:#9aa0c7; font-size:12px; }
.pg-cell { width:100%; border:1px solid transparent; border-radius:5px; padding:5px 7px; font-size:13px; background:transparent; }
.pg-cell:focus { border-color:#7a5cff; background:#fff; outline:none; }
.pg-sel { -webkit-appearance:auto; appearance:auto; cursor:pointer; background:#fff; }
.pg-grid tbody tr:hover .pg-cell { background:#fbfbff; }
.pg-err .pg-cell { background:rgba(220,53,69,.07); }
.pg-ok .pg-cell { background:rgba(30,126,52,.06); }
.pg-info { color:#dc3545; margin-left:4px; cursor:help; }
.pg-foot { display:flex; justify-content:space-between; align-items:center; margin-top:12px; flex-wrap:wrap; gap:10px; }
.pg-summary { margin-left:14px; font-size:13px; color:#555; }
.btn-xs { padding:2px 7px; font-size:11px; line-height:1.3; }
.pg-attr-th { color:#7a5cff !important; }
.pg-calc { display:inline-block; width:100%; padding:5px 7px; font-size:13px; font-weight:600; color:#4b2fd6; background:#f3f0ff; border-radius:5px; text-align:right; }
.pg-attr-row { display:flex; align-items:center; gap:8px; margin-bottom:6px; }
.pg-attr-row .form-control { flex:1 1 auto; }

/* ---- Excel import wizard ---- */
.pg-imp-drop { border:1px dashed #cfd6e4; border-radius:8px; padding:16px; background:#fafbff; }
.pg-imp-busy { margin-top:10px; color:#7a5cff; font-weight:600; }
.pg-imp-maptbl { max-height:42vh; overflow:auto; border:1px solid #eef; border-radius:8px; }
.pg-imp-maptbl th { font-size:11px; text-transform:uppercase; color:#8a94a6; position:sticky; top:0; background:#f6f7fb; z-index:2; }
.pg-imp-hcol { font-weight:600; color:#2b3a4b; }
.pg-imp-opts { display:flex; flex-wrap:wrap; gap:14px; margin-top:14px; align-items:flex-end; }
.pg-imp-opts label { font-size:12px; color:#8a94a6; display:flex; flex-direction:column; gap:3px; margin:0; }
.pg-imp-opts select { min-width:190px; }
.pg-imp-check { flex-direction:row !important; align-items:center; gap:6px; color:#2b3a4b !important; font-size:13px !important; }
.pg-imp-cards { display:flex; gap:10px; flex-wrap:wrap; margin-bottom:10px; }
.pg-imp-card { flex:1 1 90px; text-align:center; padding:10px 6px; border-radius:8px; background:#f3f4f8; }
.pg-imp-card b { display:block; font-size:22px; line-height:1; color:#2b3a4b; }
.pg-imp-card span { font-size:11px; text-transform:uppercase; color:#8a94a6; }
.pg-imp-card.is-new { background:rgba(30,126,52,.1); } .pg-imp-card.is-new b { color:#1e7e34; }
.pg-imp-card.is-upd { background:rgba(122,92,255,.1); } .pg-imp-card.is-upd b { color:#4b2fd6; }
.pg-imp-card.is-skip { background:rgba(255,193,7,.14); } .pg-imp-card.is-skip b { color:#b8860b; }
.pg-imp-card.is-err { background:rgba(220,53,69,.1); } .pg-imp-card.is-err b { color:#dc3545; }
.pg-imp-rows { max-height:40vh; overflow:auto; border:1px solid #eef; border-radius:8px; }
.pg-imp-rows th { font-size:11px; text-transform:uppercase; color:#8a94a6; position:sticky; top:0; background:#f6f7fb; z-index:2; }
.pg-imp-error td, .pg-imp-skip td { background:rgba(220,53,69,.05); }
.pg-imp-badge { font-size:10px; font-weight:700; text-transform:uppercase; padding:2px 7px; border-radius:999px; color:#fff; }
.pg-imp-b-create { background:#1e7e34; } .pg-imp-b-update { background:#4b2fd6; }
.pg-imp-b-skip { background:#b8860b; } .pg-imp-b-error { background:#dc3545; }
</style>
