<template>
  <!-- Customer self-scan price-check ("see your bill"). PUBLIC + chromeless: a shopper scans the
       shop's QR, this opens on their phone, and they scan products to see prices + a running bill
       built locally on this device. Price-check only — no login, no checkout. -->
  <div class="pc-wrap">
    <header class="pc-top">
      <div class="pc-brand">
        <img src="/images/logo.png" alt="" class="pc-logo" />
        <span>{{ shopName || 'Price check' }}</span>
      </div>
      <span class="pc-badge">Prices</span>
    </header>

    <!-- Invalid / disabled QR -->
    <div v-if="!loading && !ok" class="pc-blocked">
      <div class="pc-blocked-box">
        <h2>This code isn’t active</h2>
        <p>Please ask the shop for a current QR code to check prices.</p>
      </div>
    </div>

    <template v-else>
      <div class="pc-note">
        Scan a product’s barcode to see its price and build your bill. This only shows prices —
        nothing is bought here.
      </div>

      <!-- Camera -->
      <section class="pc-cam" :class="{ compact: cart.length }">
        <div id="cp-reader" ref="reader" class="pc-reader"></div>
        <div v-if="camError" class="pc-cam-error">
          <p>{{ camError }}</p>
          <button class="btn-lg" @click="startCamera">Enable camera</button>
        </div>
        <button v-else-if="!camOn" class="pc-cam-start btn-lg" @click="startCamera">Start camera</button>
      </section>

      <!-- Manual entry -->
      <section class="pc-manual">
        <input
          ref="manual"
          v-model="manualCode"
          class="pc-input"
          type="text"
          inputmode="numeric"
          autocomplete="off"
          placeholder="Type or scan a barcode"
          @keydown.enter.prevent="onManual"
        />
        <button class="btn-lg btn-primary" :disabled="!manualCode.trim() || busy" @click="onManual">Check</button>
      </section>

      <!-- Last-scan feedback -->
      <div v-if="flash" class="pc-flash" :class="'is-' + flash.kind">{{ flash.text }}</div>

      <!-- Cart -->
      <section class="pc-list">
        <div class="pc-list-head">
          <span>My items ({{ count }})</span>
          <button v-if="cart.length" class="btn-link" @click="clearCart">Clear</button>
        </div>
        <p v-if="!cart.length" class="pc-empty">Point the camera at a barcode, or type it above.</p>
        <ul v-else class="pc-items">
          <li v-for="(it, i) in cart" :key="it.key" class="pc-item" :class="{ 'is-new': i === 0 }">
            <span class="pc-code">
              <strong>{{ it.name }}</strong>
              <small class="pc-sub">
                {{ money(it.price) }} &times; {{ it.qty }} = {{ money(it.price * it.qty) }}
                <em v-if="!it.in_stock" class="pc-oos">out of stock</em>
              </small>
            </span>
            <span class="pc-qty">
              <button class="qty-btn" @click="bump(it, -1)">&minus;</button>
              <span class="qty-val">{{ it.qty }}</span>
              <button class="qty-btn" @click="bump(it, 1)">+</button>
            </span>
          </li>
        </ul>
      </section>

      <!-- Running total -->
      <footer v-if="cart.length" class="pc-foot">
        <span>Your bill</span>
        <strong>{{ money(total) }}</strong>
      </footer>
    </template>
  </div>
</template>

<script>
// Camera scanning reuses the globally-loaded html5-qrcode (window.Html5Qrcode), same as /m.
export default {
  name: "PriceCheck",
  data() {
    return {
      token: "",
      sid: "",
      loading: true,
      ok: false,
      shopName: "",
      currency: "",
      camOn: false,
      camError: "",
      manualCode: "",
      busy: false,
      cart: [],          // [{ key, code, name, price, qty, in_stock }]
      scanner: null,
      lastHit: { code: "", at: 0 },
      flash: null,
      seq: 0,
      _flashTimer: null,
    };
  },
  computed: {
    count() { return this.cart.reduce((n, it) => n + it.qty, 0); },
    total() { return this.cart.reduce((s, it) => s + it.price * it.qty, 0); },
  },
  mounted() {
    this.token = this.readToken();
    this.sid = this.deviceSid();
    // Strip the token from the address bar (cosmetic — it stays in memory for the API calls).
    try { history.replaceState(null, "", "/cp"); } catch (e) {}
    this.loadSession();
  },
  beforeDestroy() {
    this.stopCamera();
    if (this._flashTimer) clearTimeout(this._flashTimer);
  },
  methods: {
    readToken() {
      const hay = (window.location.hash || "") + "&" + (window.location.search || "");
      const m = hay.match(/[#&?]t=([^&]+)/);
      return m ? decodeURIComponent(m[1]) : "";
    },
    // Anonymous per-device id so one customer's checks group into a "basket" (no personal data).
    deviceSid() {
      let id = "";
      try { id = localStorage.getItem("cp_sid") || ""; } catch (e) {}
      if (!id) {
        id = "cp-" + Math.random().toString(36).slice(2) + Math.random().toString(36).slice(2);
        try { localStorage.setItem("cp_sid", id); } catch (e) {}
      }
      return id;
    },
    loadSession() {
      this.loading = true;
      window.axios.get("shop/price-session", { params: { t: this.token } })
        .then(({ data }) => {
          if (data && data.ok) {
            this.ok = true;
            this.shopName = data.shop_name || "";
            this.currency = data.currency || "";
            this.$nextTick(() => this.startCamera());
          } else {
            this.ok = false;
          }
        })
        .catch(() => { this.ok = false; })
        .then(() => { this.loading = false; });
    },
    money(v) {
      const n = (parseFloat(v || 0)).toFixed(2);
      return this.currency ? this.currency + " " + n : n;
    },

    // ---- camera ----
    startCamera() {
      this.camError = "";
      const Lib = window.Html5Qrcode;
      if (!Lib) { this.camError = "Scanner didn’t load. Refresh and try again."; return; }
      if (this.scanner && this.camOn) return;
      try {
        if (!this.scanner) this.scanner = new Lib("cp-reader");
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
      if (/NotAllowed|Permission/i.test(msg)) return "Camera permission denied. Allow camera access and tap to retry.";
      if (/NotFound|Requested device/i.test(msg)) return "No camera found on this device.";
      if (/secure|https/i.test(msg)) return "Camera needs a secure (https) connection.";
      return "Could not start the camera. Tap to try again.";
    },
    onDecode(code) {
      const now = Date.now();
      if (code === this.lastHit.code && now - this.lastHit.at < 1500) return;  // debounce rapid repeats
      this.lastHit = { code, at: now };
      this.lookup(code);
    },
    onManual() {
      const v = this.manualCode.trim();
      if (!v) return;
      this.manualCode = "";
      this.lookup(v);
      this.$nextTick(() => { if (this.$refs.manual) this.$refs.manual.focus(); });
    },

    // ---- price lookup ----
    lookup(code) {
      code = String(code).trim();
      if (!code || this.busy) return;
      this.busy = true;
      window.axios.get("shop/price", { params: { t: this.token, code, sid: this.sid } })
        .then(({ data }) => {
          if (!data || !data.ok) { this.setFlash("err", "This code isn’t active."); return; }
          if (!data.found) { this.setFlash("err", "Not found: " + code); return; }
          this.addToCart(data);
          this.setFlash("ok", data.name + " — " + this.money(data.price));
          try { if (navigator.vibrate) navigator.vibrate(40); } catch (e) {}
        })
        .catch(() => { this.setFlash("err", "Couldn’t check that code — check your connection."); })
        .then(() => { this.busy = false; });
    },
    addToCart(data) {
      const existing = this.cart.find((it) => it.code === data.code);
      if (existing) {
        existing.qty += 1;
        existing.price = data.price;          // keep price fresh
        existing.in_stock = !!data.in_stock;
        this.cart = [existing, ...this.cart.filter((it) => it !== existing)];
      } else {
        this.cart.unshift({ key: "c" + ++this.seq, code: data.code, name: data.name, price: data.price, qty: 1, in_stock: !!data.in_stock });
      }
    },
    bump(it, delta) {
      it.qty += delta;
      if (it.qty <= 0) this.cart = this.cart.filter((x) => x !== it);
    },
    clearCart() { this.cart = []; this.flash = null; },
    setFlash(kind, text) {
      this.flash = { kind, text };
      if (this._flashTimer) clearTimeout(this._flashTimer);
      this._flashTimer = setTimeout(() => { this.flash = null; }, 2600);
    },
  },
};
</script>

<style scoped>
.pc-wrap {
  position: fixed; inset: 0; display: flex; flex-direction: column;
  background: #14142b; color: #eef0ff; font-family: inherit; overflow: hidden;
}
.pc-top { display: flex; align-items: center; justify-content: space-between; padding: 12px 16px; background: #1c1c3a; flex: 0 0 auto; }
.pc-brand { display: flex; align-items: center; gap: 8px; font-weight: 700; font-size: 15px; overflow: hidden; }
.pc-brand span { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.pc-logo { width: 26px; height: 26px; border-radius: 6px; object-fit: contain; background: #fff; padding: 2px; flex: 0 0 auto; }
.pc-badge { font-size: 11px; font-weight: 700; padding: 4px 10px; border-radius: 999px; background: #244a7a; color: #cfe3ff; flex: 0 0 auto; }

.pc-note { margin: 10px 14px 0; padding: 10px 12px; border-radius: 10px; background: rgba(124,77,255,.14); color: #d8ccff; font-size: 12.5px; line-height: 1.45; flex: 0 0 auto; }

.pc-cam { position: relative; margin: 12px 14px 0; flex: 0 0 34vh; min-height: 150px; }
.pc-cam.compact { flex: 0 0 22vh; min-height: 120px; }
.pc-reader { width: 100%; height: 100%; border-radius: 14px; overflow: hidden; background: #0c0c1c; border: 1px solid #2a2a4a; }
.pc-reader >>> video { object-fit: cover; border-radius: 14px; }
.pc-cam-error { position: absolute; inset: 0; display: flex; flex-direction: column; gap: 12px; align-items: center; justify-content: center; text-align: center; padding: 18px; background: rgba(12,12,28,.92); border-radius: 14px; font-size: 13px; color: #ffd6d6; }
.pc-cam-start { position: absolute; inset: 0; margin: auto; width: 70%; max-width: 260px; height: 52px; }

.pc-manual { display: flex; gap: 8px; padding: 12px 14px; flex: 0 0 auto; }
.pc-input { flex: 1 1 auto; height: 50px; border-radius: 12px; border: 1px solid #2a2a4a; background: #1c1c3a; color: #fff; padding: 0 14px; font-size: 17px; outline: none; }
.pc-input::placeholder { color: #7a7fa6; }
.btn-lg { height: 50px; border: 0; border-radius: 12px; font-size: 16px; font-weight: 700; color: #fff; background: #33344f; cursor: pointer; padding: 0 18px; }
.btn-primary { background: #7c4dff; }
.btn-primary:disabled { opacity: .4; }

.pc-flash { margin: 0 14px 4px; padding: 8px 12px; border-radius: 10px; font-size: 13px; font-weight: 600; flex: 0 0 auto; }
.pc-flash.is-ok { background: #1f5f3f; color: #eafff3; }
.pc-flash.is-err { background: #6b2b2b; color: #ffd6d6; }

.pc-list { flex: 1 1 auto; min-height: 0; overflow-y: auto; -webkit-overflow-scrolling: touch; padding: 4px 14px 14px; }
.pc-list-head { display: flex; align-items: center; justify-content: space-between; margin: 4px 0 8px; font-size: 13px; color: #9aa0c7; }
.btn-link { background: none; border: 0; color: #9f86ff; font-size: 13px; cursor: pointer; }
.pc-empty { color: #7a7fa6; font-size: 13px; margin: 4px 2px; }
.pc-items { list-style: none; margin: 0; padding: 0; }
.pc-item { display: flex; align-items: center; justify-content: space-between; background: #1c1c3a; border: 1px solid #2a2a4a; border-radius: 12px; padding: 10px 12px; margin-bottom: 8px; }
.pc-item.is-new { border-color: #7c4dff; }
.pc-code { font-size: 15px; font-weight: 600; min-width: 0; word-break: break-word; }
.pc-sub { display: block; color: #9aa0c7; font-weight: 500; font-size: 12px; margin-top: 2px; }
.pc-oos { color: #ffb4b4; font-style: normal; font-weight: 700; margin-left: 6px; }
.pc-qty { display: flex; align-items: center; gap: 10px; flex: 0 0 auto; }
.qty-btn { width: 36px; height: 36px; border-radius: 10px; border: 0; background: #33344f; color: #fff; font-size: 20px; line-height: 1; cursor: pointer; }
.qty-val { min-width: 22px; text-align: center; font-weight: 700; font-size: 16px; }

.pc-foot { flex: 0 0 auto; display: flex; align-items: center; justify-content: space-between; padding: 14px 18px; background: #1c1c3a; border-top: 1px solid #2a2a4a; font-size: 16px; }
.pc-foot strong { font-size: 22px; color: #9adbb6; }

.pc-blocked { flex: 1 1 auto; display: flex; align-items: center; justify-content: center; padding: 24px; }
.pc-blocked-box { text-align: center; color: #c7c9e6; }
.pc-blocked-box h2 { font-size: 20px; margin-bottom: 8px; }
.pc-blocked-box p { color: #9aa0c7; font-size: 14px; }
</style>
