<template>
  <!-- Slim, chromeless phone scanner (mobile companion).
       Phase 1: standalone shell. Phase 2 (this): QR pairing/login + self-auth with a Bearer token.
       Phase 3 will push each scan into the laptop's open bill. -->
  <div class="scan-wrap">
    <!-- Top bar -->
    <header class="scan-top">
      <div class="scan-brand">
        <img src="/images/logo.png" alt="" class="scan-logo" />
        <span>Techsols POS <small>Scanner</small></span>
      </div>
      <span class="scan-badge" :class="'is-' + channel">{{ channelLabel }}</span>
    </header>

    <!-- Status line -->
    <div v-if="!paired" class="scan-note">
      <strong>Connect this phone.</strong> Scan the shop's QR code (Sites → Connect a phone) to log in,
      or paste the pairing code below.
      <span v-if="pairError" class="scan-err">{{ pairError }}</span>
    </div>
    <div v-else class="scan-note is-ok">
      <div class="scan-row1">
        <span>Linked to <strong>{{ shopName || 'this shop' }}</strong></span>
        <a class="scan-unpair" @click="unpair">Unpair</a>
      </div>
      <div class="mode-tabs">
        <button type="button" :class="{ on: mode === 'till' }" @click="setMode('till')">Send to till</button>
        <button type="button" :class="{ on: mode === 'sell' }" @click="setMode('sell')">Sell here</button>
        <button type="button" :class="{ on: mode === 'product' }" @click="setMode('product')">Add product</button>
      </div>
      <div class="scan-hint">
        <template v-if="mode === 'till'">
          <template v-if="tillOpen">Items drop into the bill open on the till.</template>
          <template v-else>No bill open on the till yet — open Quick Sale there.</template>
        </template>
        <template v-else-if="mode === 'sell'">Ring up a quick cash sale on this phone.</template>
        <template v-else>Scan a product barcode to add it to the catalogue.</template>
      </div>
      <span v-if="sendError && mode === 'till'" class="scan-err">{{ sendError }}</span>
    </div>

    <!-- Camera viewfinder (shared: pairs when unpaired, scans products when paired) -->
    <section class="scan-cam" :class="{ compact: compactCam }" v-show="!productFormOpen">
      <div id="scan-reader" ref="reader" class="scan-reader"></div>
      <div v-if="pairing" class="scan-cam-overlay">Connecting…</div>
      <div v-else-if="camError" class="scan-cam-error">
        <p>{{ camError }}</p>
        <button class="btn-lg" @click="startCamera">Enable camera</button>
      </div>
      <button v-else-if="!camOn" class="scan-cam-start btn-lg" @click="startCamera">Start camera</button>
    </section>

    <!-- Manual entry: pairing code when unpaired, product code when paired -->
    <section class="scan-manual" v-show="!productFormOpen">
      <input
        ref="manual"
        v-model="manualCode"
        class="scan-input"
        type="text"
        :inputmode="paired ? 'numeric' : 'text'"
        autocomplete="off"
        :placeholder="paired ? 'Type or scan a code' : 'Paste pairing code'"
        @keydown.enter.prevent="onManual"
      />
      <button class="btn-lg btn-primary" :disabled="!manualCode.trim() || pairing" @click="onManual">
        {{ paired ? 'Add' : 'Connect' }}
      </button>
    </section>

    <!-- Till mode: sent log -->
    <section v-if="paired && mode === 'till'" class="scan-list">
      <div class="scan-list-head">
        <span>Sent to till ({{ totalItems }})</span>
        <button v-if="items.length" class="btn-link" :disabled="removing" @click="clearTill">Clear</button>
      </div>
      <p v-if="!items.length" class="scan-empty">Point the camera at a barcode, or type a code above.</p>
      <ul v-else class="scan-items">
        <li v-for="(it, i) in items" :key="it.key" class="scan-item" :class="{ 'is-new': i === 0 }">
          <span class="scan-code">
            <strong>{{ it.name || it.code }}</strong>
            <small v-if="it.name" class="scan-line-sub">{{ it.code }}</small>
          </span>
          <span class="scan-sent">&times;{{ it.qty }} sent</span>
          <button class="scan-rm" :disabled="removing" @click="removeFromTill(it)" title="Remove one from the till">&times;</button>
        </li>
      </ul>
    </section>

    <!-- Add-product mode: scan a barcode → quick form → create the product -->
    <section v-else-if="paired && mode === 'product'" class="scan-list" :class="{ 'is-form': prodForm.open }">
      <!-- Quick add form (opens after scanning a NEW barcode) -->
      <div v-if="prodForm.open" class="prod-form">
        <div class="prod-form-head">New product <span class="prod-code">{{ prodForm.code }}</span></div>
        <label class="prod-lbl">Name <span class="req">*</span></label>
        <input ref="prodName" v-model="prodForm.name" class="scan-input" placeholder="Product name" @keydown.enter.prevent="focusProdPrice" />
        <label class="prod-lbl">Sale price <span class="req">*</span></label>
        <input ref="prodPrice" v-model.number="prodForm.price" class="scan-input" type="number" inputmode="decimal" placeholder="0.00" @keydown.enter.prevent="saveProduct" />
        <details class="prod-more">
          <summary>More (optional)</summary>
          <label class="prod-lbl">Cost</label>
          <input v-model.number="prodForm.cost" class="scan-input" type="number" inputmode="decimal" placeholder="0.00" />
          <label class="prod-lbl">Category</label>
          <select v-model="prodForm.category_id" class="scan-input">
            <option v-for="c in prodRef.categories" :key="c.id" :value="c.id">{{ c.name }}</option>
          </select>
          <label class="prod-lbl">Brand</label>
          <select v-model="prodForm.brand_id" class="scan-input">
            <option :value="null">— none —</option>
            <option v-for="b in prodRef.brands" :key="b.id" :value="b.id">{{ b.name }}</option>
          </select>
          <label class="prod-lbl">Unit</label>
          <select v-model="prodForm.unit_id" class="scan-input">
            <option v-for="u in prodRef.units" :key="u.id" :value="u.id">{{ u.name }}</option>
          </select>
        </details>
        <span v-if="prodError" class="scan-err">{{ prodError }}</span>
        <div class="prod-form-actions">
          <button class="btn-lg" @click="cancelProduct">Cancel</button>
          <button class="btn-lg btn-primary" :disabled="prodSaving || !prodForm.name || prodForm.price === '' || prodForm.price == null" @click="saveProduct">
            {{ prodSaving ? 'Saving…' : 'Save product' }}
          </button>
        </div>
      </div>

      <!-- Idle: prompt to scan + the "already in catalogue" notice + the added list -->
      <template v-else>
        <div v-if="prodExisting" class="scan-ok-banner" style="background:#244a7a;">
          Already in catalogue: <strong>{{ prodExisting }}</strong>
          <a @click="prodExisting = ''">OK</a>
        </div>
        <div class="scan-list-head">
          <span>Added ({{ productsAdded.length }})</span>
          <button v-if="productsAdded.length" class="btn-link" @click="productsAdded = []">Clear</button>
        </div>
        <p v-if="!productsAdded.length" class="scan-empty">Scan a product's barcode (or type it) to add it.</p>
        <ul v-else class="scan-items">
          <li v-for="(p, i) in productsAdded" :key="p.key" class="scan-item" :class="{ 'is-new': i === 0 }">
            <span class="scan-code"><strong>{{ p.name }}</strong><small class="scan-line-sub">{{ p.code }} · {{ money(p.price) }}</small></span>
            <span class="scan-sent">added</span>
          </li>
        </ul>
      </template>
    </section>

    <!-- Sell mode: on-phone cart → complete a cash sale -->
    <section v-else-if="paired && mode === 'sell'" class="scan-list">
      <div v-if="lastSale" class="scan-ok-banner">
        &check; Sale {{ lastSale.ref }} — {{ lastSale.total }} completed.
        <a @click="lastSale = null">New sale</a>
      </div>
      <div class="scan-list-head">
        <span>Cart ({{ cartCount }})</span>
        <button v-if="cart.length" class="btn-link" @click="cart = []">Clear</button>
      </div>
      <p v-if="!cart.length" class="scan-empty">Scan or type a product code to add it.</p>
      <ul v-else class="scan-items">
        <li v-for="(it, i) in cart" :key="it.key" class="scan-item" :class="{ 'is-new': i === 0 }">
          <span class="scan-code">
            <strong>{{ it.name || it.code }}</strong>
            <small class="scan-line-sub">{{ money(it.price) }} &times; {{ it.qty }} = {{ money(it.price * it.qty) }}</small>
          </span>
          <span class="scan-qty">
            <button class="qty-btn" @click="cartBump(it, -1)">&minus;</button>
            <span class="qty-val">{{ it.qty }}</span>
            <button class="qty-btn" @click="cartBump(it, 1)">+</button>
          </span>
        </li>
      </ul>
      <div v-if="cart.length" class="sell-foot">
        <div class="sell-total"><span>Total</span><strong>{{ money(cartTotal) }}</strong></div>
        <button class="btn-lg btn-primary sell-complete" :disabled="selling" @click="completeSale">
          {{ selling ? 'Completing…' : 'Complete sale (cash)' }}
        </button>
      </div>
      <span v-if="sellError" class="scan-err">{{ sellError }}</span>
    </section>
  </div>
</template>

<script>
// Camera scanning uses the html5-qrcode library already loaded globally from
// /assets_setup/js/qrcode.js (window.Html5Qrcode). We drive the lower-level API so scanning is
// CONTINUOUS and one camera serves both roles: it reads the shop PAIRING QR when unpaired, and
// product BARCODES once paired.
const STORE_KEY = "elite_mobile";          // { token, company:{id,name} }
const DEVICE_KEY = "elite_mobile_device";  // stable per-phone id (not hardware — just a label id)

export default {
  name: "ScanMobile",
  data() {
    return {
      paired: false,
      shopName: "",
      pairing: false,
      pairError: "",
      tillOpen: false,        // is a bill open on the till right now?
      sending: false,
      removing: false,
      sendError: "",
      channel: "none",        // none | cloud | offline (Phase 3 adds lan)
      // Phase 4 — standalone "Sell here" mode
      mode: "till",           // till (Phase 3) | sell (standalone cash sale)
      cart: [],               // [{ key, code, name, price, qty }]
      warehouseId: null,
      clientId: null,
      selling: false,
      sellError: "",
      lastSale: null,         // { ref, total } after a completed standalone sale
      // Add-product mode (capture products by scanning)
      prodRef: { categories: [], brands: [], units: [], default_category_id: null, default_unit_id: null },
      prodRefLoaded: false,
      prodForm: { open: false, code: "", name: "", price: "", cost: null, category_id: null, brand_id: null, unit_id: null },
      prodSaving: false,
      prodError: "",
      prodExisting: "",
      productsAdded: [],      // [{ key, name, code, price }]
      camOn: false,
      camError: "",
      manualCode: "",
      items: [],              // [{ key, code, qty }] newest first
      scanner: null,
      lastHit: { code: "", at: 0 },
      seq: 0,
    };
  },
  computed: {
    totalItems() { return this.items.reduce((n, it) => n + it.qty, 0); },
    cartCount() { return this.cart.reduce((n, it) => n + it.qty, 0); },
    cartTotal() { return this.cart.reduce((s, it) => s + it.price * it.qty, 0); },
    // When the add-product form is open we hide the camera/manual input and let the form fill the
    // screen + scroll, so the Cancel/Save buttons are always reachable (they were cut off before).
    productFormOpen() { return this.paired && this.mode === "product" && this.prodForm.open; },
    // Shrink the camera once there's a cart/log to review, so the list of products has room to show
    // (and you scroll to the Complete-sale button at the end) instead of being squeezed to one row.
    compactCam() {
      return this.paired && ((this.mode === "sell" && this.cart.length) || (this.mode === "till" && this.items.length));
    },
    channelLabel() {
      if (this.paired) return this.shopName || (this.channel === "offline" ? "Offline" : "Linked");
      return "Not paired";
    },
  },
  mounted() {
    // 1) Pairing token handed in via the QR URL (#p=TOKEN) → pair immediately.
    const fromUrl = this.readTokenFromHash();
    if (fromUrl) {
      // Strip the one-time token from the address bar so a refresh can't re-send a consumed code.
      try { history.replaceState(null, "", "/m"); } catch (e) {}
      this.pair(fromUrl);
    } else {
      // 2) Already paired on this device? Restore + verify.
      this.restoreSession();
    }
    this.startCamera();
  },
  beforeDestroy() {
    this.stopCamera();
    this.stopStatus();
  },
  methods: {
    // ---- pairing ----
    readTokenFromHash() {
      const hay = (window.location.hash || "") + "&" + (window.location.search || "");
      const m = hay.match(/[#&?]p=([^&]+)/);
      return m ? decodeURIComponent(m[1]) : "";
    },
    // A scanned pairing QR holds a URL like https://shop/m#p=TOKEN; accept that or a bare token.
    extractPairToken(text) {
      if (!text) return "";
      const m = String(text).match(/[#&?]p=([^&\s]+)/);
      if (m) return decodeURIComponent(m[1]);
      // Bare token fallback (our tokens are 40 upper-case alphanumerics).
      return /^[A-Z0-9]{20,}$/.test(String(text).trim()) ? String(text).trim() : "";
    },
    deviceId() {
      let id = "";
      try { id = localStorage.getItem(DEVICE_KEY) || ""; } catch (e) {}
      if (!id) {
        id = "d-" + Math.random().toString(36).slice(2) + Math.random().toString(36).slice(2);
        try { localStorage.setItem(DEVICE_KEY, id); } catch (e) {}
      }
      return id;
    },
    applyToken(token) {
      window.axios.defaults.headers.common["Authorization"] = "Bearer " + token;
    },
    restoreSession() {
      let saved = null;
      try { saved = JSON.parse(localStorage.getItem(STORE_KEY) || "null"); } catch (e) { saved = null; }
      if (!saved || !saved.token) return;
      this.applyToken(saved.token);
      this.paired = true;
      this.shopName = (saved.company && saved.company.name) || "";
      this.channel = "cloud";
      this.startStatus();
      // Verify + load defaults (and heartbeat). Revoked/expired → drop back to the pair screen.
      this.loadDefaults();
    },
    saveSession(token, company) {
      try { localStorage.setItem(STORE_KEY, JSON.stringify({ token, company })); } catch (e) {}
    },
    pair(token) {
      if (this.pairing) return;
      this.pairing = true;
      this.pairError = "";
      // Pairing must not carry a stale Authorization header.
      try { delete window.axios.defaults.headers.common["Authorization"]; } catch (e) {}
      window.axios
        .post("mobile/pair", {
          token: token,
          device_fingerprint: this.deviceId(),
          device_label: this.friendlyDeviceLabel(),
        })
        .then(({ data }) => {
          if (!data || !data.access_token) throw new Error("no token");
          this.applyToken(data.access_token);
          this.saveSession(data.access_token, data.company || null);
          this.paired = true;
          this.shopName = (data.company && data.company.name) || "";
          this.channel = "cloud";
          this.startStatus();
          this.loadDefaults();
          try { if (navigator.vibrate) navigator.vibrate([30, 40, 30]); } catch (e) {}
        })
        .catch((err) => {
          this.pairError = (err && err.response && err.response.data && err.response.data.message)
            || "Pairing failed. Generate a fresh QR and try again.";
        })
        .then(() => { this.pairing = false; });
    },
    unpair() {
      try { localStorage.removeItem(STORE_KEY); } catch (e) {}
      try { delete window.axios.defaults.headers.common["Authorization"]; } catch (e) {}
      this.stopStatus();
      this.paired = false;
      this.shopName = "";
      this.channel = "none";
      this.tillOpen = false;
      this.items = [];
      this.cart = [];
      this.lastSale = null;
      this.mode = "till";
    },
    friendlyDeviceLabel() {
      const ua = navigator.userAgent || "";
      if (/android/i.test(ua)) return "Android phone";
      if (/iphone|ipad|ipod/i.test(ua)) return "iPhone";
      return "Phone";
    },

    // ---- camera ----
    startCamera() {
      this.camError = "";
      const Lib = window.Html5Qrcode;
      if (!Lib) { this.camError = "Scanner library did not load. Refresh and try again."; return; }
      if (this.scanner && this.camOn) return;
      try {
        if (!this.scanner) this.scanner = new Lib("scan-reader");
        this.scanner
          .start(
            { facingMode: "environment" },
            { fps: 10, qrbox: { width: 250, height: 250 } },
            (decodedText) => this.onDecode(decodedText),
            () => {}
          )
          .then(() => { this.camOn = true; })
          .catch((err) => { this.camError = this.friendlyCamError(err); });
      } catch (err) {
        this.camError = this.friendlyCamError(err);
      }
    },
    stopCamera() {
      if (this.scanner && this.camOn) {
        this.scanner.stop().then(() => { try { this.scanner.clear(); } catch (e) {} }).catch(() => {});
      }
      this.camOn = false;
    },
    friendlyCamError(err) {
      const msg = (err && (err.message || err.name || err)) + "";
      if (/NotAllowed|Permission/i.test(msg)) return "Camera permission denied. Allow camera access in your browser settings.";
      if (/NotFound|Requested device/i.test(msg)) return "No camera found on this device.";
      if (/secure|https/i.test(msg)) return "Camera needs a secure (https) connection.";
      return "Could not start the camera. Tap to try again.";
    },
    onDecode(code) {
      const now = Date.now();
      if (code === this.lastHit.code && now - this.lastHit.at < 1500) return;  // debounce the camera's rapid repeats
      this.lastHit = { code, at: now };
      if (!this.paired) {
        const token = this.extractPairToken(code);
        if (token) this.pair(token);
        return;
      }
      if (this.mode === "product") { if (!this.prodForm.open) this.handleProductScan(code); return; }
      if (this.mode === "sell") this.resolveAndAdd(code);
      else this.pushScan(code);
    },

    // ---- manual entry ----
    onManual() {
      const v = this.manualCode.trim();
      if (!v) return;
      if (!this.paired) {
        const token = this.extractPairToken(v) || v;
        this.manualCode = "";
        this.pair(token);
        return;
      }
      if (this.mode === "product") { this.manualCode = ""; if (!this.prodForm.open) this.handleProductScan(v); return; }
      if (this.mode === "sell") this.resolveAndAdd(v);
      else this.pushScan(v);
      this.manualCode = "";
      this.$nextTick(() => { if (this.$refs.manual) this.$refs.manual.focus(); });
    },

    // ---- send to the till ----
    // Each scan sends +1 of this code to the open bill on the till. The list below is a truthful
    // SENT log — a row only appears/increments once the server has accepted the push. Quantity
    // corrections happen on the till's cart, not here.
    pushScan(code) {
      if (!code || this.sending) return;
      this.sending = true;
      window.axios
        .post("scan/push", { code: String(code), qty: 1 })
        .then(({ data }) => {
          if (data && data.ok) {
            // accepted → logged in the open bill on the till
            this.logSent(String(code), data.name);
            this.tillOpen = true;
            this.sendError = "";
            try { if (navigator.vibrate) navigator.vibrate(40); } catch (e) {}
          } else {
            // rejected with a reason (no bill open / not found / out of stock) → show it, don't log
            if (data && data.reason === "no_bill") this.tillOpen = false;
            this.sendError = (data && data.message) || "Couldn't send to the till.";
            try { if (navigator.vibrate) navigator.vibrate([70]); } catch (e) {}
          }
        })
        .catch((err) => {
          const status = err && err.response ? err.response.status : 0;
          if (status === 401) { this.unpair(); return; }  // pairing revoked/expired → re-pair
          const d = err && err.response && err.response.data;
          this.sendError = (d && d.message) || "Couldn't send to the till — check the connection and try again.";
        })
        .then(() => { this.sending = false; });
    },
    // Remove one of a sent item from BOTH the till's open bill (via a remove scan) and this log.
    removeFromTill(it) {
      if (this.removing) return;
      this.removing = true;
      window.axios
        .post("scan/push", { code: it.code, qty: 1, op: "remove" })
        .then(({ data }) => {
          if (data && data.ok) {
            it.qty -= 1;
            if (it.qty <= 0) this.items = this.items.filter((x) => x !== it);
            this.sendError = "";
            try { if (navigator.vibrate) navigator.vibrate(30); } catch (e) {}
          } else {
            if (data && data.reason === "no_bill") this.tillOpen = false;
            this.sendError = (data && data.message) || "Couldn't remove from the till.";
          }
        })
        .catch((err) => {
          const status = err && err.response ? err.response.status : 0;
          if (status === 401) { this.unpair(); return; }
          this.sendError = "Couldn't remove from the till — check the connection.";
        })
        .then(() => { this.removing = false; });
    },
    logSent(code, name) {
      const existing = this.items.find((it) => it.code === code);
      if (existing) {
        existing.qty += 1;
        if (name) existing.name = name;
        this.items = [existing, ...this.items.filter((it) => it !== existing)];
      } else {
        this.items.unshift({ key: "s" + ++this.seq, code, name: name || "", qty: 1 });
      }
    },
    clearAll() { this.items = []; },
    // Phone "Clear" in Send-to-till → empty the till's open bill too, then clear the phone log.
    clearTill() {
      if (this.removing) return;
      this.removing = true;
      this.items = [];
      window.axios
        .post("scan/push", { op: "clear", code: "*" })
        .then(({ data }) => {
          if (data && data.ok) { this.sendError = ""; }
          else { if (data && data.reason === "no_bill") this.tillOpen = false; this.sendError = (data && data.message) || ""; }
        })
        .catch((err) => {
          const status = err && err.response ? err.response.status : 0;
          if (status === 401) { this.unpair(); return; }
          this.sendError = "Cleared here, but couldn't reach the till.";
        })
        .then(() => { this.removing = false; });
    },

    // ---- till status (is a bill open on the till?) ----
    startStatus() {
      this.stopStatus();
      this.pollStatus();
      this._statusTimer = setInterval(() => this.pollStatus(), 5000);
    },
    stopStatus() {
      if (this._statusTimer) { clearInterval(this._statusTimer); this._statusTimer = null; }
    },
    pollStatus() {
      if (!this.paired) return;
      window.axios.get("scan/status")
        .then(({ data }) => { this.tillOpen = !!(data && data.till_open); })
        .catch(() => {});
    },

    // ---- standalone "Sell here" mode (plan Phase 4) ----
    setMode(m) {
      this.mode = m; this.sendError = ""; this.sellError = ""; this.prodError = ""; this.prodExisting = "";
      if (m === "product" && !this.prodRefLoaded) this.loadProdRef();
    },
    money(v) { return (parseFloat(v || 0)).toFixed(2); },

    // ---- add-product mode ----
    loadProdRef() {
      window.axios.get("mobile/product/refdata")
        .then(({ data }) => {
          this.prodRef = data || this.prodRef;
          this.prodRefLoaded = true;
        })
        .catch((err) => {
          const status = err && err.response ? err.response.status : 0;
          if (status === 401) this.unpair();
        });
    },
    handleProductScan(code) {
      code = String(code).trim();
      if (!code) return;
      this.prodExisting = "";
      window.axios.get("mobile/product/lookup", { params: { code } })
        .then(({ data }) => {
          if (data && data.exists) {
            this.prodExisting = (data.product && data.product.name) || code;
            try { if (navigator.vibrate) navigator.vibrate([20, 30, 20]); } catch (e) {}
            return;
          }
          this.openProdForm(code);
        })
        .catch((err) => {
          const status = err && err.response ? err.response.status : 0;
          if (status === 401) { this.unpair(); return; }
          this.openProdForm(code);   // lookup failed → still let them add it (create will re-check)
        });
    },
    openProdForm(code) {
      this.prodError = "";
      this.prodForm = {
        open: true, code: code, name: "", price: "", cost: null,
        category_id: this.prodRef.default_category_id || null,
        brand_id: null,
        unit_id: this.prodRef.default_unit_id || null,
      };
      try { if (navigator.vibrate) navigator.vibrate(40); } catch (e) {}
      this.$nextTick(() => { if (this.$refs.prodName) this.$refs.prodName.focus(); });
    },
    focusProdPrice() { this.$nextTick(() => { if (this.$refs.prodPrice) this.$refs.prodPrice.focus(); }); },
    cancelProduct() { this.prodForm.open = false; this.prodError = ""; },
    saveProduct() {
      const f = this.prodForm;
      if (this.prodSaving || !f.name || f.price === "" || f.price == null) return;
      this.prodSaving = true;
      this.prodError = "";
      window.axios
        .post("mobile/product/create", {
          name: f.name, price: f.price, barcode: f.code,
          cost: f.cost, category_id: f.category_id, brand_id: f.brand_id, unit_id: f.unit_id,
        })
        .then(() => {
          this.productsAdded.unshift({ key: "p" + ++this.seq, name: f.name, code: f.code, price: f.price });
          this.prodForm.open = false;
          try { if (navigator.vibrate) navigator.vibrate([30, 40, 30]); } catch (e) {}
        })
        .catch((err) => {
          const status = err && err.response ? err.response.status : 0;
          if (status === 401) { this.unpair(); return; }
          const d = err && err.response && err.response.data;
          // Laravel 422 validation → { errors: { code: [...] } } or { message }
          let msg = (d && d.message) || "Could not save the product.";
          if (d && d.errors) { const first = Object.values(d.errors)[0]; if (first && first[0]) msg = first[0]; }
          this.prodError = msg;
        })
        .then(() => { this.prodSaving = false; });
    },
    // Load the shop's default warehouse + client so the phone can ring up a sale without a picker.
    loadDefaults() {
      return window.axios.get("mobile/me")
        .then(({ data }) => {
          if (data && data.company) this.shopName = data.company.name || this.shopName;
          if (data && data.default_warehouse_id) this.warehouseId = data.default_warehouse_id;
          if (data && data.default_client_id) this.clientId = data.default_client_id;
        })
        .catch((err) => {
          const status = err && err.response ? err.response.status : 0;
          if (status === 401) this.unpair();   // revoked/expired → re-pair
          else this.channel = "offline";       // network error → keep paired, show offline
        });
    },
    resolveAndAdd(code) {
      window.axios.get("mobile/resolve", { params: { code: String(code) } })
        .then(({ data }) => {
          if (!data || !data.found) { this.sellError = "Not found: " + code; return; }
          this.sellError = "";
          const existing = this.cart.find((it) => it.code === data.code);
          if (existing) { existing.qty += 1; this.cart = [existing, ...this.cart.filter((it) => it !== existing)]; }
          else this.cart.unshift({ key: "c" + ++this.seq, code: data.code, name: data.name, price: data.price, qty: 1 });
          try { if (navigator.vibrate) navigator.vibrate(40); } catch (e) {}
        })
        .catch((err) => {
          const status = err && err.response ? err.response.status : 0;
          if (status === 401) { this.unpair(); return; }
          this.sellError = "Couldn't look up that code — check the connection.";
        });
    },
    cartBump(it, delta) {
      it.qty += delta;
      if (it.qty <= 0) this.cart = this.cart.filter((x) => x !== it);
    },
    completeSale() {
      if (this.selling || !this.cart.length) return;
      if (!this.warehouseId) { this.sellError = "No warehouse set — re-open the app from the link."; return; }
      this.selling = true;
      this.sellError = "";
      const items = this.cart.map((it) => ({ code: it.code, qty: it.qty }));
      window.axios
        .post("mobile/checkout", { warehouse_id: this.warehouseId, client_id: this.clientId, payment_method: "cash", items })
        .then(({ data }) => {
          if (data && data.ok) {
            this.lastSale = { ref: data.invoice_ref || ("#" + data.id), total: this.money(data.grand_total) };
            this.cart = [];
            try { if (navigator.vibrate) navigator.vibrate([30, 40, 30]); } catch (e) {}
          } else {
            this.sellError = (data && data.message) || "Sale failed.";
          }
        })
        .catch((err) => {
          const status = err && err.response ? err.response.status : 0;
          if (status === 401) { this.unpair(); return; }
          this.sellError = (err && err.response && err.response.data && err.response.data.message)
            || "Sale failed — check the connection and stock.";
        })
        .then(() => { this.selling = false; });
    },
  },
};
</script>

<style scoped>
.scan-wrap {
  position: fixed; inset: 0; display: flex; flex-direction: column;
  background: #14142b; color: #eef0ff; font-family: inherit; overflow: hidden;
}
.scan-top {
  display: flex; align-items: center; justify-content: space-between;
  padding: 12px 16px; background: #1c1c3a; flex: 0 0 auto;
}
.scan-brand { display: flex; align-items: center; gap: 8px; font-weight: 700; font-size: 15px; }
.scan-brand small { font-weight: 500; color: #9aa0c7; }
.scan-logo { width: 26px; height: 26px; border-radius: 6px; object-fit: contain; background: #fff; padding: 2px; }
.scan-badge { font-size: 11px; font-weight: 700; padding: 4px 10px; border-radius: 999px; background: #33344f; color: #c7c9e6; max-width: 45vw; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.scan-badge.is-cloud { background: #244a7a; color: #cfe3ff; }
.scan-badge.is-offline { background: #6b2b2b; color: #ffd6d6; }

.scan-note { margin: 10px 14px 0; padding: 10px 12px; border-radius: 10px; background: rgba(124, 77, 255, 0.14); color: #d8ccff; font-size: 12.5px; line-height: 1.45; }
.scan-note.is-ok { background: rgba(31, 95, 63, .18); color: #cdeedd; }
.scan-row1 { display: flex; align-items: center; justify-content: space-between; }
.mode-tabs { display: flex; gap: 6px; margin: 8px 0 6px; }
.mode-tabs button { flex: 1; height: 34px; border: 1px solid #2f5d47; background: transparent; color: #a9d8c0; border-radius: 9px; font-size: 13px; font-weight: 700; cursor: pointer; }
.mode-tabs button.on { background: #1f5f3f; color: #eafff3; border-color: #1f5f3f; }
.scan-hint { font-size: 12px; color: #a9d8c0; }
.scan-line-sub { display: block; color: #9aa0c7; font-weight: 500; font-size: 12px; margin-top: 2px; }
.scan-ok-banner { background: #1f5f3f; color: #eafff3; border-radius: 10px; padding: 10px 12px; margin-bottom: 10px; font-weight: 700; }
.scan-ok-banner a { color: #bff7d7; margin-left: 8px; cursor: pointer; text-decoration: underline; }
/* Flows at the END of the scrollable list (was sticky + hid the cart): scroll through all the
   products, then Total + Complete sale appear last. */
.sell-foot { margin-top: 10px; padding-top: 12px; border-top: 1px solid #2a2a4a; }
.sell-total { display: flex; align-items: center; justify-content: space-between; font-size: 16px; margin-bottom: 8px; }
.sell-total strong { font-size: 20px; }
.sell-complete { width: 100%; }

/* ---- add-product quick form ---- */
.prod-form { background: #1c1c3a; border: 1px solid #2a2a4a; border-radius: 12px; padding: 14px; }
.prod-form-head { font-weight: 700; font-size: 15px; margin-bottom: 10px; display: flex; align-items: center; justify-content: space-between; }
.prod-code { font-size: 12px; font-weight: 600; color: #9adbb6; background: #14142b; border-radius: 6px; padding: 3px 8px; }
.prod-lbl { display: block; font-size: 12px; color: #9aa0c7; margin: 10px 0 4px; }
.prod-lbl .req { color: #ff9c9c; }
.prod-form .scan-input { width: 100%; height: 46px; }
.prod-form select.scan-input { padding: 0 10px; }
.prod-more { margin-top: 10px; }
.prod-more summary { cursor: pointer; color: #9f86ff; font-size: 13px; font-weight: 600; }
.prod-form-actions { display: flex; gap: 10px; margin-top: 14px; }
.prod-form-actions .btn-lg { flex: 1; }
.scan-err { display: block; margin-top: 6px; color: #ff9c9c; font-weight: 600; }
.scan-unpair { float: right; color: #9f86ff; cursor: pointer; font-weight: 600; }

/* Camera is CAPPED (was flex:1 and ate the whole screen) so the list below always has room to
   scroll and its action buttons (Complete sale / Save) stay reachable with multiple items. */
.scan-cam { position: relative; margin: 12px 14px 0; flex: 0 0 34vh; min-height: 150px; }
/* Reviewing a cart → shrink the viewfinder so the product list + Complete button get the space. */
.scan-cam.compact { flex: 0 0 20vh; min-height: 120px; }
.scan-reader { width: 100%; height: 100%; border-radius: 14px; overflow: hidden; background: #0c0c1c; border: 1px solid #2a2a4a; }
.scan-reader >>> video { object-fit: cover; border-radius: 14px; }
.scan-cam-overlay { position: absolute; inset: 0; display: flex; align-items: center; justify-content: center; background: rgba(12,12,28,.6); border-radius: 14px; font-weight: 700; }
.scan-cam-error { position: absolute; inset: 0; display: flex; flex-direction: column; gap: 12px; align-items: center; justify-content: center; text-align: center; padding: 18px; background: rgba(12,12,28,.92); border-radius: 14px; font-size: 13px; color: #ffd6d6; }
.scan-cam-start { position: absolute; inset: 0; margin: auto; width: 70%; max-width: 260px; height: 52px; }

.scan-manual { display: flex; gap: 8px; padding: 12px 14px; flex: 0 0 auto; }
.scan-input { flex: 1 1 auto; height: 50px; border-radius: 12px; border: 1px solid #2a2a4a; background: #1c1c3a; color: #fff; padding: 0 14px; font-size: 17px; outline: none; }
.scan-input::placeholder { color: #7a7fa6; }

.btn-lg { height: 50px; border: 0; border-radius: 12px; font-size: 16px; font-weight: 700; color: #fff; background: #33344f; cursor: pointer; padding: 0 18px; }
.btn-primary { background: #7c4dff; }
.btn-primary:disabled { opacity: .4; }

.scan-list { flex: 1 1 auto; min-height: 0; overflow-y: auto; -webkit-overflow-scrolling: touch; padding: 0 14px 16px; }
/* When the add-product form is open it takes over the screen + scrolls, so Save/Cancel are reachable. */
.scan-list.is-form { flex: 1 1 auto; max-height: none; overflow-y: auto; -webkit-overflow-scrolling: touch; padding-bottom: 24px; }
.scan-list-head { display: flex; align-items: center; justify-content: space-between; margin: 4px 0 8px; font-size: 13px; color: #9aa0c7; }
.btn-link { background: none; border: 0; color: #9f86ff; font-size: 13px; cursor: pointer; }
.scan-empty { color: #7a7fa6; font-size: 13px; margin: 4px 2px; }
.scan-items { list-style: none; margin: 0; padding: 0; }
.scan-item { display: flex; align-items: center; justify-content: space-between; background: #1c1c3a; border: 1px solid #2a2a4a; border-radius: 12px; padding: 10px 12px; margin-bottom: 8px; }
.scan-item.is-new { border-color: #7c4dff; }
.scan-code { font-size: 15px; font-weight: 600; word-break: break-all; }
.scan-sent { flex: 0 0 auto; font-size: 13px; font-weight: 700; color: #9adbb6; }
.scan-rm { flex: 0 0 auto; margin-left: 10px; width: 32px; height: 32px; border: 0; border-radius: 9px; background: #6b2b2b; color: #ffd6d6; font-size: 20px; line-height: 1; cursor: pointer; }
.scan-rm:disabled { opacity: .5; }
.scan-qty { display: flex; align-items: center; gap: 10px; flex: 0 0 auto; }
.qty-btn { width: 36px; height: 36px; border-radius: 10px; border: 0; background: #33344f; color: #fff; font-size: 20px; line-height: 1; cursor: pointer; }
.qty-val { min-width: 22px; text-align: center; font-weight: 700; font-size: 16px; }
</style>
