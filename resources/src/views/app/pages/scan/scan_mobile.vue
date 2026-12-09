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
        <button v-if="features.send_to_bill" type="button" :class="{ on: mode === 'till' }" @click="setMode('till')">Send to bill</button>
        <button v-if="features.sell_here" type="button" :class="{ on: mode === 'sell' }" @click="setMode('sell')">Sell here</button>
        <button v-if="features.add_product" type="button" :class="{ on: mode === 'product' }" @click="setMode('product')">Add product</button>
        <button v-if="paymentProofOn" type="button" :class="{ on: mode === 'proof' }" @click="setMode('proof')">Payment proof</button>
        <button v-if="features.scan_bill" type="button" :class="{ on: mode === 'bill' }" @click="setMode('bill')">Scan bill</button>
      </div>
      <div class="scan-hint">
        <template v-if="mode === 'till'">
          <template v-if="tillOpen">Items drop into this phone's own bill on the till.</template>
          <template v-else>Scanned items are saved — they'll appear on the till (a badge there shows "open till").</template>
        </template>
        <template v-else-if="mode === 'sell'">Ring up a quick cash sale on this phone.</template>
        <template v-else-if="mode === 'proof'">Snap the customer's payment proof — it attaches to the bill open on the till.</template>
        <template v-else-if="mode === 'bill'">Photograph a printed bill — the AI reads it, then you pick where it lands on the till.</template>
        <template v-else>Scan a product barcode to add it to the catalogue.</template>
      </div>
      <span v-if="sendError && mode === 'till'" class="scan-err">{{ sendError }}</span>
    </div>

    <!-- Camera viewfinder (shared: pairs when unpaired, scans products when paired) -->
    <section class="scan-cam" :class="{ compact: compactCam }" v-show="!productFormOpen && mode !== 'proof' && mode !== 'bill'">
      <div id="scan-reader" ref="reader" class="scan-reader"></div>
      <div v-if="pairing" class="scan-cam-overlay">Connecting…</div>
      <div v-else-if="camError" class="scan-cam-error">
        <p>{{ camError }}</p>
        <button class="btn-lg" @click="startCamera">Enable camera</button>
      </div>
      <button v-else-if="!camOn" class="scan-cam-start btn-lg" @click="startCamera">Start camera</button>
    </section>

    <!-- Manual entry: pairing code when unpaired, product code when paired -->
    <section class="scan-manual" v-show="!productFormOpen && mode !== 'proof' && mode !== 'bill'">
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

    <!-- Payment-proof mode: snap a photo that attaches to the bill open on the till -->
    <section v-if="paired && mode === 'proof'" class="scan-list proof-mode">
      <p class="scan-empty">Take a photo of the customer's payment screenshot or receipt. It attaches to the bill currently open on the till.</p>
      <label class="btn-lg btn-primary proof-take">
        <i class="i-Camera"></i> {{ proofSending ? 'Sending…' : 'Take payment proof' }}
        <input type="file" accept="image/*" capture="environment" hidden :disabled="proofSending" @change="onProofPick" />
      </label>
      <div v-if="proofSent" class="scan-ok-banner">&check; Proof sent to the till — it will attach to the open bill.</div>
      <span v-if="proofError" class="scan-err">{{ proofError }}</span>
    </section>

    <!-- Scan Bill mode: photograph a bill → AI reads it → pick a destination on the till -->
    <section v-if="paired && mode === 'bill'" class="scan-list bill-mode">
      <template v-if="!billItems.length">
        <p class="scan-empty">Photograph a printed bill. The AI reads its items, then you choose where to add them on the till — Quick Sale, Purchase, or Estimate.</p>
        <label class="btn-lg btn-primary proof-take" :class="{ 'is-busy': billScanning }">
          <i class="i-Camera"></i> {{ billScanning ? 'Reading the bill…' : 'Scan a bill' }}
          <input type="file" accept="image/*" capture="environment" hidden :disabled="billScanning" @change="onBillPick" />
        </label>
        <span v-if="billError" class="scan-err">{{ billError }}</span>
      </template>
      <template v-else>
        <div class="scan-list-head">
          <span>Read {{ billItems.length }} item<span v-if="billItems.length !== 1">s</span></span>
          <button class="btn-link" @click="resetBill">Scan another</button>
        </div>
        <ul class="scan-items">
          <li v-for="(it, i) in billItems" :key="'b' + i" class="scan-item">
            <span class="scan-code">
              <strong>{{ it.name }}</strong>
              <small class="scan-line-sub">&times;{{ it.qty }} @ {{ money(it.unit_price) }}</small>
            </span>
          </li>
        </ul>
        <div v-if="billPushed" class="scan-ok-banner">&check; Sent to the till ({{ billPushedTarget }}) — open it there to review &amp; confirm.</div>
        <div v-else class="bill-targets">
          <p class="bill-targets-lbl">Add these to…</p>
          <button class="btn-lg btn-primary" :disabled="billPushing" @click="pushBill('quick_sale')">Quick Sale</button>
          <button class="btn-lg btn-primary" :disabled="billPushing" @click="pushBill('purchase')">Purchase</button>
          <button class="btn-lg btn-primary" :disabled="billPushing" @click="pushBill('estimate')">Estimate</button>
        </div>
        <span v-if="billError" class="scan-err">{{ billError }}</span>
      </template>
    </section>

    <!-- Till mode: sent log -->
    <section v-if="paired && mode === 'till'" class="scan-list">
      <div class="scan-list-head">
        <span>Bill #{{ billSeq }} · sent ({{ totalItems }})</span>
        <span class="scan-head-actions">
          <button class="btn-link" @click="billPanel = !billPanel" title="Your bills — reopen a previous one to add more items">Bills ({{ savedBills.length }})</button>
          <button class="btn-link" @click="newBill" title="Start a fresh bill for the next customer (the previous one stays open on the till)">＋ New bill</button>
          <button v-if="items.length" class="btn-link" :disabled="removing" @click="clearTill">Clear</button>
        </span>
      </div>

      <!-- Your bills: reopen a previous (still-open) bill to add more. If the till already completed
           it, scanning again simply starts a new sale for that bill number. -->
      <ul v-if="billPanel" class="bill-switch">
        <li v-for="b in savedBills" :key="b.seq" :class="{ on: b.current }" @click="openBill(b.seq)">
          <span>Bill #{{ b.seq }}</span>
          <small>{{ b.count }} item(s)</small>
          <span v-if="b.current" class="bill-cur">• open</span>
        </li>
      </ul>
      <p v-if="!items.length" class="scan-empty">Point the camera at a barcode, or type a code above.</p>
      <ul v-else class="scan-items">
        <li v-for="(it, i) in items" :key="it.key" class="scan-item" :class="{ 'is-new': i === 0 }">
          <span class="scan-code">
            <strong>{{ it.name || it.code }}</strong>
            <small v-if="it.name" class="scan-line-sub">{{ it.code }}</small>
          </span>
          <span class="scan-qty">
            <button class="qty-btn" :disabled="removing" @click="removeFromTill(it, 1)" title="Send one less to the till">&minus;</button>
            <input class="qty-val qty-input" type="number" inputmode="numeric" min="0" :value="it.qty"
              @focus="$event.target.select()" @change="setSentQty(it, $event.target.value)" title="Tap to type a quantity" />
            <button class="qty-btn" :disabled="sending" @click="pushScan(it.code, 1)" title="Send one more to the till">+</button>
          </span>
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
        <!-- Optional product photo: take a picture with the phone camera (or pick from gallery). -->
        <label class="prod-lbl">Photo</label>
        <div class="prod-photo">
          <label class="prod-photo-btn">
            <i class="i-Camera"></i> {{ prodForm.image ? 'Change photo' : 'Add photo' }}
            <input type="file" accept="image/*" capture="environment" hidden @change="onProdImagePick" />
          </label>
          <img v-if="prodForm.image" :src="prodForm.image" class="prod-photo-thumb" alt="product" />
          <button v-if="prodForm.image" type="button" class="prod-photo-rm" @click="prodForm.image = ''">remove</button>
        </div>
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
      <!-- Blocked-scan alert at the TOP (out of stock / not found) so it's seen right away. -->
      <div v-if="sellError" class="sell-alert"><i class="i-Close-Window"></i> {{ sellError }}</div>
      <div v-if="lastSale" class="scan-ok-banner" :class="{ 'is-wait': lastSale.pending, 'is-rej': lastSale.rejected }">
        <template v-if="lastSale.pending">&#8987; Sent to cashier for approval — {{ lastSale.total }}. Waiting…</template>
        <template v-else-if="lastSale.approved">&check; Approved — Sale {{ lastSale.ref }} ({{ lastSale.total }}).</template>
        <template v-else-if="lastSale.rejected">&times; Rejected by cashier<span v-if="lastSale.reason">: {{ lastSale.reason }}</span>.</template>
        <template v-else>&check; Sale {{ lastSale.ref }} — {{ lastSale.total }} completed.</template>
        <a @click="clearLastSale">New sale</a>
      </div>
      <div class="scan-list-head">
        <span>Bill #{{ sellSeq }} · Cart ({{ cartCount }})</span>
        <span class="scan-head-actions">
          <button class="btn-link" @click="sellPanel = !sellPanel" title="Your open sell bills — switch between customers">Bills ({{ savedSellBills.length }})</button>
          <button class="btn-link" @click="newSellBill" title="Start a fresh bill for the next customer (this cart is kept)">＋ New bill</button>
          <button v-if="cart.length" class="btn-link" @click="cart = []; sellDiscount = ''">Clear</button>
        </span>
      </div>

      <!-- Your sell bills: switch to another customer's paused cart to keep ringing it up. -->
      <ul v-if="sellPanel" class="bill-switch">
        <li v-for="b in savedSellBills" :key="b.seq" :class="{ on: b.current }" @click="openSellBill(b.seq)">
          <span>Bill #{{ b.seq }}</span>
          <small>{{ b.count }} item(s)</small>
          <span v-if="b.current" class="bill-cur">• open</span>
        </li>
      </ul>
      <p v-if="!cart.length" class="scan-empty">Scan or type a product code to add it.</p>
      <ul v-else class="scan-items">
        <li v-for="(it, i) in cart" :key="it.key" class="scan-item" :class="{ 'is-new': i === 0 }">
          <span class="scan-code">
            <strong>{{ it.name || it.code }}</strong>
            <small class="scan-line-sub">{{ money(it.price) }} &times; {{ it.qty }} = {{ money(it.price * it.qty) }}</small>
          </span>
          <span class="scan-qty">
            <button class="qty-btn" @click="cartBump(it, -1)">&minus;</button>
            <input class="qty-val qty-input" type="number" inputmode="numeric" min="1" :value="it.qty"
              @focus="$event.target.select()" @change="setCartQty(it, $event.target.value)" />
            <button class="qty-btn" @click="cartBump(it, 1)">+</button>
          </span>
        </li>
      </ul>
      <div v-if="cart.length" class="sell-foot">
        <div class="sell-row"><span>Subtotal</span><span>{{ money(cartTotal) }}</span></div>
        <div class="sell-disc">
          <label>Discount</label>
          <div class="sell-disc-ctrl">
            <div class="sell-disc-toggle">
              <button type="button" :class="{ on: sellDiscountMode === 'rs' }" @click="sellDiscountMode = 'rs'">Rs</button>
              <button type="button" :class="{ on: sellDiscountMode === 'pct' }" @click="sellDiscountMode = 'pct'">%</button>
            </div>
            <input type="text" inputmode="decimal" v-model="sellDiscount" @input="sanitizeDiscount" placeholder="0" />
          </div>
        </div>
        <div v-if="sellDiscountAmt > 0" class="sell-row"><span>Discount</span><span>&minus; {{ money(sellDiscountAmt) }}</span></div>

        <!-- Payment method (cash + online methods the shop uses) -->
        <div class="sell-pay">
          <label>Payment method</label>
          <div class="sell-pay-methods">
            <button v-for="m in payMethods" :key="m" type="button"
              :class="{ on: sellMethod === m }" @click="selectMethod(m)">{{ methodLabel(m) }}</button>
          </div>
        </div>

        <!-- Optional payment-proof photo (online methods only; cash never needs one) -->
        <div v-if="sellMethod !== 'cash' && paymentProofOn" class="sell-proof">
          <label class="sell-proof-btn" :class="{ has: !!sellProof }">
            <i class="i-Camera"></i>
            {{ sellProof ? 'Proof added ✓ — retake' : 'Add payment proof (optional)' }}
            <input type="file" accept="image/*" capture="environment" hidden @change="onSellProofPick" />
          </label>
          <button v-if="sellProof" type="button" class="sell-proof-clear" @click="sellProof = null">remove</button>
        </div>

        <div class="sell-total"><span>Total</span><strong>{{ money(cartGrand) }}</strong></div>
        <button class="btn-lg btn-primary sell-complete" :disabled="selling" @click="completeSale">
          {{ selling ? 'Completing…' : ('Complete sale (' + methodLabel(sellMethod) + ')') }}
        </button>
      </div>
    </section>

    <!-- AI Voice Assistant (read-only) on the phone — gated by the shop's feature flag. -->
    <voice-assistant v-if="paired && features.voice_assistant" embed />
  </div>
</template>

<script>
// Camera scanning uses the html5-qrcode library already loaded globally from
// /assets_setup/js/qrcode.js (window.Html5Qrcode). We drive the lower-level API so scanning is
// CONTINUOUS and one camera serves both roles: it reads the shop PAIRING QR when unpaired, and
// product BARCODES once paired.
import VoiceAssistant from "../../../../components/VoiceAssistant.vue";

const STORE_KEY = "elite_mobile";          // { token, company:{id,name} }
const DEVICE_KEY = "elite_mobile_device";  // stable per-phone id (not hardware — just a label id)

export default {
  name: "ScanMobile",
  components: { VoiceAssistant },
  data() {
    return {
      paired: false,
      shopName: "",
      pairing: false,
      pairError: "",
      tillOpen: false,        // is a bill open on the till right now?
      billSeq: 1,             // which of this phone's bills items are sent to ("＋ New bill" increments)
      phoneBills: {},         // seq -> sent-items snapshot for this phone's OTHER (not-current) bills
      billPanel: false,       // the "your bills" reopen list is showing
      sending: false,
      removing: false,
      sendError: "",
      channel: "none",        // none | cloud | offline (Phase 3 adds lan)
      // Phase 4 — standalone "Sell here" mode
      mode: "till",           // till (Phase 3) | sell (standalone cash sale)
      cart: [],               // [{ key, code, name, price, qty }]
      // Multiple "Sell here" bills — serve several customers at once, just like Send-to-bill.
      sellSeq: 1,             // which sell bill the current cart is ("＋ New bill" increments)
      sellCarts: {},          // seq -> snapshot of this phone's OTHER (not-current) sell bills
      sellPanel: false,       // the "your sell bills" switch list is showing
      warehouseId: null,
      clientId: null,
      selling: false,
      sellError: "",
      sellDiscount: "",       // overall (bill-level) discount value for the on-phone sale
      sellDiscountMode: "rs", // 'rs' = flat amount | 'pct' = percentage
      payMethods: ["cash"],   // payment methods the "Sell here" screen offers (loaded from mobile/me)
      paymentProofOn: false,  // shop allows a payment-proof photo (payment_proof feature)
      // Which scanner modes the shop shows (super-admin Feature Control; default ON until mobile/me loads).
      features: { send_to_bill: true, sell_here: true, add_product: true, scan_bill: true, voice_assistant: false },
      sellMethod: "cash",     // chosen payment method for the on-phone sale
      sellProof: null,        // optional payment-proof photo (base64 data-URL) for this sale
      // Payment-proof mode (snap a proof photo → the open till pulls + attaches it)
      proofSending: false,
      proofSent: false,
      proofError: "",
      // Scan Bill mode (photograph a bill → AI reads it → push to the till for a chosen destination)
      billScanning: false,
      billPushing: false,
      billItems: [],         // [{ name, qty, unit_price, discount, line_total }]
      billScanId: null,      // kept-bill proof id (returned by bill-scan) → rides to the till
      billError: "",
      billPushed: false,
      billPushedTarget: "",
      lastSale: null,         // { ref, total } after a completed standalone sale
      // Add-product mode (capture products by scanning)
      prodRef: { categories: [], brands: [], units: [], default_category_id: null, default_unit_id: null },
      prodRefLoaded: false,
      prodForm: { open: false, code: "", name: "", price: "", cost: null, category_id: null, brand_id: null, unit_id: null, image: "" },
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
    // This phone's bills (the current one + any saved), for the reopen list.
    savedBills() {
      const map = Object.assign({}, this.phoneBills);
      map[this.billSeq] = this.items;   // include the current bill
      return Object.keys(map).map((s) => ({
        seq: +s,
        count: (map[s] || []).reduce((n, it) => n + it.qty, 0),
        current: +s === this.billSeq,
      })).sort((a, b) => a.seq - b.seq);
    },
    cartCount() { return this.cart.reduce((n, it) => n + it.qty, 0); },
    // This phone's sell bills (the current cart + any paused ones), for the switch list.
    savedSellBills() {
      const seqs = new Set(Object.keys(this.sellCarts).map(Number));
      seqs.add(this.sellSeq);
      return Array.from(seqs).sort((a, b) => a - b).map((s) => {
        const cur = s === this.sellSeq;
        const cart = cur ? this.cart : ((this.sellCarts[s] && this.sellCarts[s].cart) || []);
        return { seq: s, count: cart.reduce((n, it) => n + it.qty, 0), current: cur };
      });
    },
    cartTotal() { return this.cart.reduce((s, it) => s + it.price * it.qty, 0); },
    // Overall discount (flat Rs OR % of the subtotal), clamped to the cart total.
    sellDiscountAmt() {
      let v = parseFloat(this.sellDiscount) || 0;
      if (v < 0) v = 0;
      let amt = this.sellDiscountMode === "pct" ? (this.cartTotal * v / 100) : v;
      amt = Math.round(amt * 100) / 100;
      return Math.min(amt, this.cartTotal);
    },
    cartGrand() { return Math.max(0, this.cartTotal - this.sellDiscountAmt); },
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

    // Warn before a refresh / tab close if there's local work to lose — the Sell-here cart or the
    // on-phone bill list (items already SENT to the till are safe server-side; this guards the rest).
    // Best-effort: Android Chrome shows the native prompt; iOS Safari may ignore it (browser policy).
    this._beforeUnload = (e) => {
      const dirty = (this.cart && this.cart.length) || (this.items && this.items.length) ||
        (this.phoneBills && Object.keys(this.phoneBills).length) ||
        (this.sellCarts && Object.keys(this.sellCarts).length);
      if (this.paired && dirty) { e.preventDefault(); e.returnValue = ""; return ""; }
    };
    window.addEventListener("beforeunload", this._beforeUnload);
  },
  beforeDestroy() {
    this.stopCamera();
    this.stopStatus();
    if (this._approvalTimer) clearInterval(this._approvalTimer);
    if (this._beforeUnload) window.removeEventListener("beforeunload", this._beforeUnload);
    try { if (this._audio) { this._audio.close(); this._audio = null; } } catch (e) {}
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
      this.sellCarts = {};
      this.sellSeq = 1;
      this.sellPanel = false;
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
      this.ensureAudio();   // unlock audio on this tap so each scan can beep (mobile autoplay rules)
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

    // ---- scan feedback (audible beep) ----
    // Lazily create / resume a WebAudio context on the user's first gesture (camera start or
    // typing). Mobile browsers block audio until a gesture, so this must run from a tap/keypress.
    ensureAudio() {
      try {
        const AC = window.AudioContext || window.webkitAudioContext;
        if (!AC) return;
        if (!this._audio) this._audio = new AC();
        if (this._audio.state === "suspended") this._audio.resume();
      } catch (e) {}
    },
    // One short oscillator burst at `freq`, starting `at` seconds from now for `dur` seconds.
    tone(freq, at, dur) {
      const ctx = this._audio;
      const o = ctx.createOscillator();
      const g = ctx.createGain();
      o.type = "square";
      o.frequency.value = freq;
      const t = ctx.currentTime + at;
      g.gain.setValueAtTime(0.0001, t);
      g.gain.exponentialRampToValueAtTime(0.35, t + 0.008);
      g.gain.exponentialRampToValueAtTime(0.0001, t + dur);
      o.connect(g); g.connect(ctx.destination);
      o.start(t);
      o.stop(t + dur + 0.01);
    },
    // Scan feedback: accepted = one crisp high beep; rejected = two low error pulses (clearly
    // different so the cashier hears a bad scan without looking at the screen).
    beep(ok = true) {
      try {
        const ctx = this._audio;
        if (!ctx) return;
        if (ctx.state === "suspended") ctx.resume();
        if (ok) {
          this.tone(880, 0, 0.12);
        } else {
          this.tone(200, 0, 0.14);
          this.tone(160, 0.17, 0.20);
        }
      } catch (e) {}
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
      // Audio feedback is played per RESULT (accepted = confirmation beep, rejected = error tone)
      // inside the handlers below, so a failed scan sounds clearly different from a good one.
      if (this.mode === "product") { if (!this.prodForm.open) this.handleProductScan(code); return; }
      if (this.mode === "sell") this.resolveAndAdd(code);
      else this.pushScan(code);
    },

    // ---- manual entry ----
    onManual() {
      const v = this.manualCode.trim();
      if (!v) return;
      this.ensureAudio();   // typing is a gesture → unlock audio if the camera was never started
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
    pushScan(code, qty) {
      if (!code || this.sending) return;
      const q = Math.max(1, parseInt(qty, 10) || 1);
      this.sending = true;
      window.axios
        .post("scan/push", { code: String(code), qty: q, bill_seq: this.billSeq })
        .then(({ data }) => {
          if (data && data.ok) {
            // accepted + SAVED (whether or not the till is open right now — it lands in this phone's
            // bill as soon as Quick Sale opens). Reflect the real till state for the on-screen hint.
            this.logSent(String(code), data.name, q);
            this.tillOpen = !!data.till_open;
            this.sendError = "";
            this.beep(true);
            try { if (navigator.vibrate) navigator.vibrate(40); } catch (e) {}
          } else {
            // rejected with a reason (no bill open / not found / out of stock) → show it, don't log
            if (data && data.reason === "no_bill") this.tillOpen = false;
            this.sendError = (data && data.message) || "Couldn't send to the till.";
            this.beep(false);
            try { if (navigator.vibrate) navigator.vibrate([70]); } catch (e) {}
          }
        })
        .catch((err) => {
          const status = err && err.response ? err.response.status : 0;
          if (status === 401) { this.unpair(); return; }  // pairing revoked/expired → re-pair
          const d = err && err.response && err.response.data;
          this.sendError = (d && d.message) || "Couldn't send to the till — check the connection and try again.";
          this.beep(false);
        })
        .then(() => { this.sending = false; });
    },
    // Remove one of a sent item from BOTH the till's open bill (via a remove scan) and this log.
    removeFromTill(it, qty) {
      if (this.removing) return;
      const q = Math.max(1, Math.min(it.qty, parseInt(qty, 10) || 1));
      this.removing = true;
      window.axios
        .post("scan/push", { code: it.code, qty: q, op: "remove", bill_seq: this.billSeq })
        .then(({ data }) => {
          if (data && data.ok) {
            it.qty -= q;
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
    logSent(code, name, qty) {
      const add = Math.max(1, parseInt(qty, 10) || 1);
      const existing = this.items.find((it) => it.code === code);
      if (existing) {
        existing.qty += add;
        if (name) existing.name = name;
        this.items = [existing, ...this.items.filter((it) => it !== existing)];
      } else {
        this.items.unshift({ key: "s" + ++this.seq, code, name: name || "", qty: add });
      }
    },
    clearAll() { this.items = []; },
    // Start a fresh bill for the NEXT customer. The current bill is SAVED (so it can be reopened
    // here) and stays open on the till as its own tab; new scans go to a new bill tab there.
    newBill() {
      this.$set(this.phoneBills, this.billSeq, this.items.slice());
      const seqs = Object.keys(this.phoneBills).map(Number);
      this.billSeq = (seqs.length ? Math.max.apply(null, seqs) : this.billSeq) + 1;
      this.items = [];
      this.sendError = "";
      this.billPanel = false;
      try { if (navigator.vibrate) navigator.vibrate([20, 40, 20]); } catch (e) {}
    },
    // Reopen one of this phone's bills to keep adding items to it. If the till already completed it,
    // scanning again just starts a new sale under that bill number (the till makes a fresh tab).
    openBill(seq) {
      if (seq === this.billSeq) { this.billPanel = false; return; }
      this.$set(this.phoneBills, this.billSeq, this.items.slice());   // save current
      this.billSeq = seq;
      this.items = this.phoneBills[seq] ? this.phoneBills[seq].slice() : [];
      this.$delete(this.phoneBills, seq);   // it's the current bill now, not a saved one
      this.billPanel = false;
      this.sendError = "";
    },
    // ---- multiple "Sell here" bills ----
    // A sell bill carries its own cart + discount + payment choice, so switching between customers
    // keeps each one exactly as it was.
    _snapshotSell() {
      return {
        cart: this.cart.slice(),
        sellDiscount: this.sellDiscount,
        sellDiscountMode: this.sellDiscountMode,
        sellMethod: this.sellMethod,
        sellProof: this.sellProof,
        lastSale: this.lastSale,
      };
    },
    _applySell(s) {
      this.cart = (s && s.cart) ? s.cart.slice() : [];
      this.sellDiscount = (s && s.sellDiscount) || "";
      this.sellDiscountMode = (s && s.sellDiscountMode) || "rs";
      this.sellMethod = (s && s.sellMethod) || "cash";
      this.sellProof = (s && s.sellProof) || null;
      this.lastSale = (s && s.lastSale) || null;
    },
    // Start a fresh sell bill for the NEXT customer (the current cart is paused + kept in the list).
    newSellBill() {
      if (this._approvalTimer) { clearInterval(this._approvalTimer); this._approvalTimer = null; }
      this.$set(this.sellCarts, this.sellSeq, this._snapshotSell());
      const seqs = Object.keys(this.sellCarts).map(Number);
      this.sellSeq = (seqs.length ? Math.max.apply(null, seqs) : this.sellSeq) + 1;
      this._applySell(null);
      this.sellError = "";
      this.sellPanel = false;
      try { if (navigator.vibrate) navigator.vibrate([20, 40, 20]); } catch (e) {}
    },
    // Switch back to a paused sell bill to keep ringing it up.
    openSellBill(seq) {
      if (seq === this.sellSeq) { this.sellPanel = false; return; }
      if (this._approvalTimer) { clearInterval(this._approvalTimer); this._approvalTimer = null; }
      this.$set(this.sellCarts, this.sellSeq, this._snapshotSell());   // save current
      const target = this.sellCarts[seq];
      this.sellSeq = seq;
      this._applySell(target);
      this.$delete(this.sellCarts, seq);   // it's the current cart now, not a paused one
      this.sellPanel = false;
      this.sellError = "";
    },
    // Sell-here cart: type a quantity directly (the number pad opens on tap).
    setCartQty(it, v) {
      let q = parseInt(v, 10); if (isNaN(q) || q < 1) q = 1;
      it.qty = q;
    },
    // Send-to-bill sent log: set a line's quantity by typing — sends the difference to the till in
    // one go (no rescanning), or removes the difference.
    setSentQty(it, v) {
      let t = parseInt(v, 10); if (isNaN(t) || t < 0) t = 0;
      const delta = t - it.qty;
      if (delta > 0) this.pushScan(it.code, delta);
      else if (delta < 0) this.removeFromTill(it, -delta);
    },
    // Phone "Clear" in Send-to-till → empty the till's open bill too, then clear the phone log.
    clearTill() {
      if (this.removing) return;
      this.removing = true;
      this.items = [];
      window.axios
        .post("scan/push", { op: "clear", code: "*", bill_seq: this.billSeq })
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
      this._statusTimer = setInterval(() => this.pollStatus(), 12000);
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
      this.proofSent = false; this.proofError = "";
      this.billError = ""; this.billPushed = false;
      if (m === "product" && !this.prodRefLoaded) this.loadProdRef();
    },
    // Snap/attach a payment-proof photo → ONE simple POST → saved in the DB, the till picks it up
    // and attaches it to the open bill. The phone camera returns a several-MB photo, so we DOWNSCALE
    // in-browser first to a small JPEG.
    onProofPick(e) {
      const f = (e.target.files || [])[0];
      e.target.value = "";
      if (!f) return;
      if (f.type && f.type.indexOf("image/") !== 0) { this.proofError = "That file isn't a photo. Please pick an image."; return; }
      this.proofSent = false; this.proofError = ""; this.proofSending = true;
      this.downscaleImage(f, 900, 0.6)
        .then((dataUrl) => {
          if (!dataUrl || dataUrl.length < 100) { throw { _local: "read" }; }
          return window.axios.post("mobile/proof", { image: dataUrl, bill_seq: this.billSeq }, { timeout: 60000 });
        })
        .then(({ data }) => {
          if (!(data && data.ok)) throw { _bad: true };
          this.proofSent = true;
          try { if (navigator.vibrate) navigator.vibrate(30); } catch (e2) {}
        })
        .catch((err) => {
          if (err && err._local === "read") { this.proofError = "Couldn't read that photo — try taking it again."; return; }
          if (err && err.response) {
            const status = err.response.status;
            if (status === 401) { this.unpair(); return; }
            const smsg = err.response.data && err.response.data.message;
            if (status === 413) this.proofError = "Photo is too large — try again.";
            else this.proofError = smsg || "Upload failed — please check the connection and try again.";
          } else {
            this.proofError = "Upload failed — please check the connection and try again.";
          }
        })
        .then(() => { this.proofSending = false; });
    },
    // ---- Scan Bill mode ----
    // Photograph a printed bill → downscale → send to the AI reader (mobile/bill-scan). It returns
    // the line items; the cashier then picks a destination and we push them to the till (bill-push).
    onBillPick(e) {
      const f = (e.target.files || [])[0];
      e.target.value = "";
      if (!f) return;
      if (f.type && f.type.indexOf("image/") !== 0) { this.billError = "That file isn't a photo. Please pick an image."; return; }
      this.billError = ""; this.billPushed = false; this.billItems = []; this.billScanning = true;
      this.downscaleImage(f, 1600, 0.75)
        .then((dataUrl) => {
          if (!dataUrl || dataUrl.length < 100) throw { _local: "read" };
          return window.axios.post("mobile/bill-scan", { image: dataUrl }, { timeout: 90000 });
        })
        .then(({ data }) => {
          if (!(data && data.ok)) throw { _msg: (data && data.message) };
          this.billItems = (data.items || []).filter((it) => it && it.name);
          this.billScanId = data.scan_id || null;   // kept bill → attaches to the sale as a proof
          if (!this.billItems.length) this.billError = "No items were found on that photo — try a sharper, well-lit shot.";
          else { try { if (navigator.vibrate) navigator.vibrate(30); } catch (e2) {} }
        })
        .catch((err) => {
          if (err && err._local === "read") { this.billError = "Couldn't read that photo — try taking it again."; return; }
          if (err && err.response) {
            const status = err.response.status;
            if (status === 401) { this.unpair(); return; }
            this.billError = (err.response.data && err.response.data.message) || "Couldn't read the bill — check the connection and try again.";
          } else {
            this.billError = (err && err._msg) || "Couldn't read the bill — check the connection and try again.";
          }
        })
        .then(() => { this.billScanning = false; });
    },
    pushBill(target) {
      if (this.billPushing || !this.billItems.length) return;
      this.billPushing = true; this.billError = "";
      window.axios
        .post("mobile/bill-push", { target: target, items: this.billItems, bill_scan_id: this.billScanId })
        .then(({ data }) => {
          if (!(data && data.ok)) throw { _msg: (data && data.message) };
          this.billPushed = true;
          this.billPushedTarget = this.billTargetLabel(target);
          try { if (navigator.vibrate) navigator.vibrate([30, 40, 30]); } catch (e2) {}
        })
        .catch((err) => {
          const status = err && err.response ? err.response.status : 0;
          if (status === 401) { this.unpair(); return; }
          this.billError = (err && err.response && err.response.data && err.response.data.message)
            || (err && err._msg) || "Couldn't send to the till — try again.";
        })
        .then(() => { this.billPushing = false; });
    },
    billTargetLabel(t) { return t === "quick_sale" ? "Quick Sale" : (t === "purchase" ? "Purchase" : "Estimate"); },
    resetBill() { this.billItems = []; this.billScanId = null; this.billError = ""; this.billPushed = false; this.billPushedTarget = ""; },

    // Resize a picked image to maxEdge (long side) and re-encode as a small JPEG — returns a
    // base64 data-URL string (sent as JSON).
    downscaleImage(file, maxEdge, quality) {
      return new Promise((resolve, reject) => {
        const url = URL.createObjectURL(file);
        const img = new Image();
        img.onload = () => {
          try {
            let w = img.naturalWidth || img.width, h = img.naturalHeight || img.height;
            const scale = Math.min(1, maxEdge / Math.max(w, h || 1));
            w = Math.max(1, Math.round(w * scale)); h = Math.max(1, Math.round(h * scale));
            const c = document.createElement("canvas"); c.width = w; c.height = h;
            c.getContext("2d").drawImage(img, 0, 0, w, h);
            URL.revokeObjectURL(url);
            resolve(c.toDataURL("image/jpeg", quality));   // "data:image/jpeg;base64,...."
          } catch (e) { URL.revokeObjectURL(url); reject(e); }
        };
        img.onerror = () => { URL.revokeObjectURL(url); reject(new Error("load failed")); };
        img.src = url;
      });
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
            this.beep(false);   // already in catalogue → can't add again → error tone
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
        image: "",
      };
      this.beep(true);   // new barcode → add form opened → confirmation beep
      try { if (navigator.vibrate) navigator.vibrate(40); } catch (e) {}
      this.$nextTick(() => { if (this.$refs.prodName) this.$refs.prodName.focus(); });
    },
    focusProdPrice() { this.$nextTick(() => { if (this.$refs.prodPrice) this.$refs.prodPrice.focus(); }); },
    cancelProduct() { this.prodForm.open = false; this.prodError = ""; },
    // Take/pick a product photo → downscale to a small JPEG data-URL kept on the form until save.
    onProdImagePick(e) {
      const f = e.target.files && e.target.files[0];
      e.target.value = "";
      if (!f) return;
      if (f.type && f.type.indexOf("image/") !== 0) { this.prodError = "That file isn't a photo. Please pick an image."; return; }
      this.prodError = "";
      this.downscaleImage(f, 800, 0.7)
        .then((dataUrl) => {
          if (dataUrl && dataUrl.length > 100) { this.prodForm.image = dataUrl; try { if (navigator.vibrate) navigator.vibrate(20); } catch (e2) {} }
        })
        .catch(() => { this.prodError = "Couldn't read that photo — try again."; });
    },
    saveProduct() {
      const f = this.prodForm;
      if (this.prodSaving || !f.name || f.price === "" || f.price == null) return;
      this.prodSaving = true;
      this.prodError = "";
      window.axios
        .post("mobile/product/create", {
          name: f.name, price: f.price, barcode: f.code,
          cost: f.cost, category_id: f.category_id, brand_id: f.brand_id, unit_id: f.unit_id,
          image: f.image || "",
        })
        .then(() => {
          this.productsAdded.unshift({ key: "p" + ++this.seq, name: f.name, code: f.code, price: f.price });
          this.prodForm.open = false;
          try { if (navigator.vibrate) navigator.vibrate([30, 40, 30]); } catch (e) {}
        })
        .catch((err) => {
          const status = err && err.response ? err.response.status : 0;
          if (status === 401) { this.unpair(); return; }
          // Be robust to either shape: the raw axios error (err.response.data) OR the already-unwrapped
          // response body (the app's axios interceptor rejects with response.data).
          const d = (err && err.response && err.response.data) ? err.response.data : (err || {});
          // Laravel 422 → { errors: { code: [...] } } or our duplicate guard → { message }.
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
          if (data && Array.isArray(data.pay_methods) && data.pay_methods.length) this.payMethods = data.pay_methods;
          if (data) {
            this.paymentProofOn = !!data.payment_proof;
            // Super-admin can hide scanner modes per shop (default ON when the flag is absent).
            this.features.send_to_bill = data.mobile_send_to_bill !== false;
            this.features.sell_here    = data.mobile_sell_here    !== false;
            this.features.add_product  = data.mobile_add_product  !== false;
            this.features.scan_bill    = data.mobile_scan_bill    !== false;
            this.features.voice_assistant = !!data.voice_assistant;   // AI Voice Assistant on the phone
            // If the current mode was just hidden, switch to the FIRST mode still available.
            const allowed = { till: this.features.send_to_bill, sell: this.features.sell_here, product: this.features.add_product, proof: this.paymentProofOn, bill: this.features.scan_bill };
            if (!allowed[this.mode]) {
              const first = ["till", "sell", "product", "proof", "bill"].find(m => allowed[m]);
              if (first) this.setMode(first);
            }
          }
        })
        .catch((err) => {
          const status = err && err.response ? err.response.status : 0;
          if (status === 401) this.unpair();   // revoked/expired → re-pair
          else this.channel = "offline";       // network error → keep paired, show offline
        });
    },
    resolveAndAdd(code) {
      window.axios.get("mobile/resolve", { params: { code: String(code), warehouse_id: this.warehouseId || "" } })
        .then(({ data }) => {
          if (!data || !data.found) { this.sellError = "Not found: " + code; this.beep(false); return; }
          // OUT OF STOCK → never add to the bill; show an error + error tone.
          if (data.out_of_stock) {
            this.sellError = (data.name || code) + " is out of stock.";
            this.beep(false);
            try { if (navigator.vibrate) navigator.vibrate([70]); } catch (e) {}
            return;
          }
          const existing = this.cart.find((it) => it.code === data.code);
          const haveQty = existing ? existing.qty : 0;
          // Don't let the bill exceed available stock (stock-tracked products only).
          if (data.stock != null && haveQty + 1 > data.stock) {
            this.sellError = "Only " + data.stock + " of " + (data.name || code) + " in stock.";
            this.beep(false);
            try { if (navigator.vibrate) navigator.vibrate([70]); } catch (e) {}
            return;
          }
          this.sellError = "";
          if (existing) { existing.qty += 1; existing.stock = data.stock; this.cart = [existing, ...this.cart.filter((it) => it !== existing)]; }
          else this.cart.unshift({ key: "c" + ++this.seq, code: data.code, name: data.name, price: data.price, qty: 1, stock: data.stock });
          this.beep(true);
          try { if (navigator.vibrate) navigator.vibrate(40); } catch (e) {}
        })
        .catch((err) => {
          const status = err && err.response ? err.response.status : 0;
          if (status === 401) { this.unpair(); return; }
          this.sellError = "Couldn't look up that code — check the connection.";
          this.beep(false);
        });
    },
    cartBump(it, delta) {
      // Don't let the + button push a stock-tracked line above what's available.
      if (delta > 0 && it.stock != null && it.qty + delta > it.stock) {
        this.sellError = "Only " + it.stock + " of " + (it.name || it.code) + " in stock.";
        this.beep(false);
        return;
      }
      this.sellError = "";
      it.qty += delta;
      if (it.qty <= 0) this.cart = this.cart.filter((x) => x !== it);
    },
    // Keep the discount field numeric (digits + one dot) — robust across mobile keyboards.
    sanitizeDiscount() {
      let v = String(this.sellDiscount || "").replace(/[^0-9.]/g, "");
      const i = v.indexOf(".");
      if (i !== -1) v = v.slice(0, i + 1) + v.slice(i + 1).replace(/\./g, "");
      this.sellDiscount = v;
    },
    // Payment method label (cash → "Cash", easypaisa → "Easypaisa", …).
    methodLabel(m) {
      return ({ cash: "Cash", easypaisa: "Easypaisa", jazzcash: "JazzCash", bank: "Bank", raast: "Raast" })[m]
        || (m ? m.charAt(0).toUpperCase() + m.slice(1) : "Cash");
    },
    selectMethod(m) {
      this.sellMethod = m;
      if (m === "cash") this.sellProof = null;   // cash never carries a proof
    },
    // Optional payment-proof photo for a non-cash "Sell here" sale → downscaled base64 sent with checkout.
    onSellProofPick(e) {
      const f = (e.target.files || [])[0];
      e.target.value = "";
      if (!f) return;
      if (f.type && f.type.indexOf("image/") !== 0) { this.sellError = "That file isn't a photo."; return; }
      this.downscaleImage(f, 1400, 0.7)
        .then((dataUrl) => {
          if (dataUrl && dataUrl.length > 100) { this.sellProof = dataUrl; this.sellError = ""; try { if (navigator.vibrate) navigator.vibrate(20); } catch (e2) {} }
          else this.sellError = "Couldn't read that photo — try again.";
        })
        .catch(() => { this.sellError = "Couldn't read that photo — try again."; });
    },
    completeSale() {
      if (this.selling || !this.cart.length) return;
      if (!this.warehouseId) { this.sellError = "No warehouse set — re-open the app from the link."; return; }
      this.selling = true;
      this.sellError = "";
      const items = this.cart.map((it) => ({ code: it.code, qty: it.qty }));
      const payload = { warehouse_id: this.warehouseId, client_id: this.clientId, payment_method: this.sellMethod, discount: this.sellDiscountAmt, items };
      // Attach the optional payment-proof photo (non-cash only).
      if (this.sellMethod !== "cash" && this.sellProof) payload.proof = this.sellProof;
      window.axios
        .post("mobile/checkout", payload, { timeout: 60000 })
        .then(({ data }) => {
          if (data && data.ok) {
            // Feature on → the sale is queued for the cashier to approve (not completed here); poll
            // the outcome so the phone shows Approved/Rejected when the cashier acts.
            if (data.status === "pending_approval") {
              this.lastSale = { pending: true, total: this.money(data.grand_total) };
              this.pollApproval(data.request_id);
            } else {
              this.lastSale = { ref: data.invoice_ref || ("#" + data.id), total: this.money(data.grand_total) };
            }
            this.cart = [];
            this.sellDiscount = "";
            this.sellMethod = "cash";
            this.sellProof = null;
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
    // Poll the cashier's decision on a pending "Sell here" request; update the banner on approve/reject.
    pollApproval(id) {
      if (!id) return;
      if (this._approvalTimer) clearInterval(this._approvalTimer);
      let tries = 0;
      this._approvalTimer = setInterval(() => {
        tries++;
        if (tries > 40 || !this.lastSale || !this.lastSale.pending) { clearInterval(this._approvalTimer); return; }
        window.axios.get("mobile/sale-status/" + id).then(({ data }) => {
          if (!data || !data.ok) return;
          if (data.status === "approved") {
            clearInterval(this._approvalTimer);
            this.lastSale = { approved: true, ref: data.ref || "", total: this.money(data.grand_total) };
            try { if (navigator.vibrate) navigator.vibrate([30, 40, 30]); } catch (e) {}
          } else if (data.status === "rejected") {
            clearInterval(this._approvalTimer);
            this.lastSale = { rejected: true, reason: data.reason || "", total: this.money(data.grand_total) };
            try { if (navigator.vibrate) navigator.vibrate([80, 40, 80]); } catch (e) {}
          }
        }).catch(() => {});
      }, 4500);
    },
    clearLastSale() {
      if (this._approvalTimer) { clearInterval(this._approvalTimer); this._approvalTimer = null; }
      this.lastSale = null;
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
.mode-tabs { display: flex; flex-wrap: wrap; gap: 6px; margin: 8px 0 6px; }
.mode-tabs button { flex: 1 1 calc(50% - 6px); height: 34px; border: 1px solid #2f5d47; background: transparent; color: #a9d8c0; border-radius: 9px; font-size: 13px; font-weight: 700; cursor: pointer; }
.mode-tabs button.on { background: #1f5f3f; color: #eafff3; border-color: #1f5f3f; }
.proof-mode { display: flex; flex-direction: column; align-items: stretch; gap: 12px; padding: 8px 0; }
.proof-take { width: 100%; display: inline-flex; align-items: center; justify-content: center; gap: 8px; cursor: pointer; }
.proof-take.is-busy { opacity: .7; }
.bill-mode { display: flex; flex-direction: column; }
.bill-targets { margin-top: 12px; padding-top: 12px; border-top: 1px solid #2a2a4a; display: flex; flex-direction: column; gap: 8px; }
.bill-targets-lbl { margin: 0 0 2px; font-size: 13px; color: #9aa0c7; }
.bill-targets .btn-lg { width: 100%; }
.scan-hint { font-size: 12px; color: #a9d8c0; }
.scan-line-sub { display: block; color: #9aa0c7; font-weight: 500; font-size: 12px; margin-top: 2px; }
.scan-ok-banner { background: #1f5f3f; color: #eafff3; border-radius: 10px; padding: 10px 12px; margin-bottom: 10px; font-weight: 700; }
.scan-ok-banner.is-wait { background: #6a5412; color: #ffeec2; }
.scan-ok-banner.is-rej { background: #6b2b2b; color: #ffd6d6; }
.scan-ok-banner a { color: #bff7d7; margin-left: 8px; cursor: pointer; text-decoration: underline; }
/* Flows at the END of the scrollable list (was sticky + hid the cart): scroll through all the
   products, then Total + Complete sale appear last. */
.sell-foot { margin-top: 10px; padding-top: 12px; border-top: 1px solid #2a2a4a; }
.sell-row { display: flex; align-items: center; justify-content: space-between; font-size: 14px; color: #9aa0b4; margin-bottom: 6px; }
.sell-disc { display: flex; align-items: center; justify-content: space-between; gap: 10px; margin-bottom: 8px; }
.sell-disc label { font-size: 14px; color: #9aa0b4; margin: 0; }
.sell-disc-ctrl { display: flex; align-items: center; gap: 8px; }
.sell-disc-toggle { display: flex; border: 1px solid #2a2a4a; border-radius: 8px; overflow: hidden; }
.sell-disc-toggle button { border: none; background: #1a1a33; color: #9aa0b4; height: 38px; padding: 0 14px; font-weight: 700; font-size: 15px; cursor: pointer; }
.sell-disc-toggle button.on { background: #7c4dff; color: #fff; }
.sell-disc input { width: 110px; text-align: right; height: 38px; border: 1px solid #2a2a4a; background: #1a1a33; color: #fff; border-radius: 8px; padding: 0 12px; font-size: 16px; }
.sell-disc input:focus { outline: none; border-color: #7c4dff; }
.sell-total { display: flex; align-items: center; justify-content: space-between; font-size: 16px; margin-bottom: 8px; }
.sell-total strong { font-size: 20px; }
.sell-complete { width: 100%; }

/* Payment method chooser + optional proof photo */
.sell-pay { margin: 10px 0 8px; }
.sell-pay > label { display: block; font-size: 13px; color: #9aa0b4; margin: 0 0 6px; }
.sell-pay-methods { display: flex; flex-wrap: wrap; gap: 6px; }
.sell-pay-methods button { flex: 1 1 calc(33% - 6px); min-width: 72px; height: 38px; border: 1px solid #2a2a4a; background: #1a1a33; color: #c7c9e6; border-radius: 9px; font-size: 13px; font-weight: 700; cursor: pointer; }
.sell-pay-methods button.on { background: #7c4dff; color: #fff; border-color: #7c4dff; }
.sell-proof { display: flex; align-items: center; gap: 10px; margin-bottom: 10px; }
.sell-proof-btn { flex: 1 1 auto; display: inline-flex; align-items: center; justify-content: center; gap: 8px; height: 44px; margin: 0; border: 1px dashed #5a4db3; background: rgba(124,77,255,.08); color: #b9a6ff; border-radius: 10px; font-size: 14px; font-weight: 600; cursor: pointer; }
.sell-proof-btn.has { border-style: solid; border-color: #1f5f3f; background: rgba(31,95,63,.18); color: #9adbb6; }
.sell-proof-clear { flex: 0 0 auto; background: none; border: 0; color: #ff9c9c; font-size: 13px; cursor: pointer; }

/* ---- add-product quick form ---- */
.prod-form { background: #1c1c3a; border: 1px solid #2a2a4a; border-radius: 12px; padding: 14px; }
.prod-form-head { font-weight: 700; font-size: 15px; margin-bottom: 10px; display: flex; align-items: center; justify-content: space-between; }
.prod-code { font-size: 12px; font-weight: 600; color: #9adbb6; background: #14142b; border-radius: 6px; padding: 3px 8px; }
.prod-lbl { display: block; font-size: 12px; color: #9aa0c7; margin: 10px 0 4px; }
.prod-lbl .req { color: #ff9c9c; }
.prod-form .scan-input { width: 100%; height: 46px; }
.prod-form select.scan-input { padding: 0 10px; }
.prod-photo { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
.prod-photo-btn { display: inline-flex; align-items: center; gap: 8px; height: 46px; padding: 0 16px; margin: 0; border: 1px dashed #5a4db3; background: rgba(124,77,255,.10); color: #b9a6ff; border-radius: 10px; font-size: 14px; font-weight: 600; cursor: pointer; }
.prod-photo-thumb { width: 46px; height: 46px; object-fit: cover; border-radius: 8px; border: 1px solid #3a3a5a; }
.prod-photo-rm { background: none; border: 0; color: #ff9c9c; font-size: 13px; cursor: pointer; }
.prod-more { margin-top: 10px; }
.prod-more summary { cursor: pointer; color: #9f86ff; font-size: 13px; font-weight: 600; }
.prod-form-actions { display: flex; gap: 10px; margin-top: 14px; }
.prod-form-actions .btn-lg { flex: 1; }
.scan-err { display: block; margin-top: 6px; color: #ff9c9c; font-weight: 600; }
.sell-alert { display: flex; align-items: center; gap: 8px; background: rgba(220,53,69,.18); border: 1px solid #d9534f; color: #ffb3b3; border-radius: 10px; padding: 11px 14px; margin-bottom: 10px; font-weight: 700; font-size: 14px; }
.sell-alert i { font-size: 16px; }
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
.scan-head-actions { display: inline-flex; gap: 14px; align-items: center; }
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
.qty-input { width: 48px; height: 36px; background: #1d1e33; border: 1px solid #3a3b57; border-radius: 10px; color: #fff; -moz-appearance: textfield; }
.qty-input::-webkit-outer-spin-button, .qty-input::-webkit-inner-spin-button { -webkit-appearance: none; margin: 0; }
/* Your-bills reopen list */
.bill-switch { list-style: none; margin: 0 0 10px; padding: 6px; background: #16172b; border: 1px solid #2c2d45; border-radius: 10px; }
.bill-switch li { display: flex; align-items: center; gap: 10px; padding: 9px 10px; border-radius: 8px; cursor: pointer; font-size: 14px; }
.bill-switch li:hover { background: #22233c; }
.bill-switch li.on { background: #2a1f45; }
.bill-switch li small { color: #9aa0c7; }
.bill-cur { margin-left: auto; color: #4caf87; font-weight: 700; }
</style>
