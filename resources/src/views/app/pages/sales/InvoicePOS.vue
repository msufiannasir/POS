<template>
  <!-- SHARED invoice design — the single source of truth for the printed invoice, used
       BOTH online (detail_sale.vue) and offline (pending_sync.vue). Edit this once and
       both places change. Styling comes from the global /css/master.css + /css/pos_print.css
       (same stylesheets $htmlToPaper prints with), so no scoped styles are needed here. -->
  <div id="invoice-POS" :class="rootClass">
    <!-- Injects the @page size + thermal width/font for the chosen paper (A4 = default, no style). -->
    <div v-if="pageStyle" v-html="pageStyle" style="display:none;"></div>

    <!-- ===== A4 / full invoice (original design) ===== -->
    <template v-if="!isThermal">
    <div class="info">
      <div style="background:#fff; color:#000; border:2px solid #000; display:flex; align-items:center; padding:16px 24px;">
        <img v-if="company.logo && company.logo !== 'logo-default.png'" :src="'/images/'+company.logo" alt="logo" style="height:110px; width:110px; border-radius:50%; object-fit:cover; background:#fff; flex-shrink:0;">
        <div style="flex:1; padding-left:22px; color:#000;">
          <div style="font-size:2.3rem; font-weight:800; text-transform:uppercase; letter-spacing:1px; line-height:1.05;">{{ company.name }}</div>
          <div v-if="company.subtitle && company.subtitle !== company.name" style="font-size:0.95rem; letter-spacing:3px; text-transform:uppercase; color:#333; margin-top:6px;">{{ company.subtitle }}</div>
        </div>
      </div>
      <div v-if="(company.address && company.address !== '-') || (company.phone && company.phone !== '-')" style="background:#fff; color:#000; text-align:center; font-weight:bold; padding:10px 8px; font-size:1rem; border:2px solid #000; border-top:none;">
        <span v-if="company.address && company.address !== '-'">{{ company.address }}</span>
        <span v-if="company.address && company.address !== '-' && company.phone && company.phone !== '-'">&nbsp;&nbsp;|&nbsp;&nbsp;</span>
        <span v-if="company.phone && company.phone !== '-'">{{ company.phone }}</span>
      </div>

      <div style="display: flex; justify-content: center; padding: 10px; align-items: center; padding-left: 20px; padding-right: 20px;">
        <div style="flex:1">
          <strong>Date:</strong> <span style="text-decoration: underline !important; text-underline-offset: 4px !important;">{{ sale.date }}</span>
        </div>
        <div style="flex: 2 60%; max-width: 81%;">
          <h3 style="text-align: center; font-size: 1.42275rem !important;"> INVOICE </h3>
        </div>
        <div>
          <strong>No.</strong> <span style="text-decoration: underline !important; text-underline-offset: 4px !important;">{{ sale.Ref }}</span>
        </div>
      </div>
    </div>

    <!-- Customer fields flow inline (Name · Phone · Address on one line) and wrap to the next line
         when they don't fit. Each value's underline fits the text (not a fixed full-width line).
         Self-contained inline styles so the old master.css fixed-width rule no longer applies. -->
    <div style="margin:10px 0 26px; padding:0 20px; line-height:1.9;">
      <!-- Name · Phone · Address spread across the full width in three equal columns. -->
      <div style="display:flex; gap:24px; align-items:baseline;">
        <div v-if="sale.customer_name && sale.customer_name !== '-'" style="flex:1 1 0; min-width:0;">
          <strong>Customer Name:</strong> <span style="border-bottom:1px solid #000; padding:0 6px;">{{ sale.customer_name }}</span>
        </div>
        <div v-if="sale.customer_phone && sale.customer_phone !== '-'" style="flex:1 1 0; min-width:0;">
          <strong>Phone:</strong> <span style="border-bottom:1px solid #000; padding:0 6px;">{{ sale.customer_phone }}</span>
        </div>
        <div v-if="sale.customer_address && sale.customer_address !== '-'" style="flex:1 1 0; min-width:0;">
          <strong>Address:</strong> <span style="border-bottom:1px solid #000; padding:0 6px;">{{ sale.customer_address }}</span>
        </div>
      </div>
      <!-- Note on its own line below, full width. -->
      <div v-if="sale.note && sale.note !== '-'" style="margin-top:6px;">
        <strong>Note:</strong> <span style="border-bottom:1px solid #000; padding:0 6px;">{{ sale.note }}</span>
      </div>
    </div>

    <table id="invoice-td">
      <thead>
        <tr style="border-bottom: unset !important; color: #000;">
          <th style="width: 6%; border-right: 0.5px solid; border-left: 1px solid #000; text-align: center;">S.No</th>
          <th :style="{ width: showDiscountCol ? '26%' : '30%' }" style="text-align: center; border-right: 1px solid;">Description Of Work / Parts</th>
          <th :style="{ width: showDiscountCol ? '7%' : '8%' }" style="text-align: center; border-right: 1px solid;">Qty</th>
          <th :style="{ width: showDiscountCol ? '12%' : '15%' }" style="text-align: center; border-right: 1px solid;">Unit Price</th>
          <th :style="{ width: showDiscountCol ? '13%' : '16%' }" style="text-align: center; border-right: 1px solid;">Amount</th>
          <th v-if="showDiscountCol" style="width: 13%; text-align: center; border-right: 1px solid; white-space: nowrap;">Discount</th>
          <th :style="{ width: showDiscountCol ? '11%' : '12%' }" style="text-align: center; border-right: 1px solid;">Tax</th>
          <th :style="{ width: showDiscountCol ? '12%' : '13%' }" style="text-align: center;">Total</th>
        </tr>
      </thead>
      <tbody style="border-bottom: unset !important;">
        <tr v-for="(detail, index) in details" :key="index">
          <td style="text-align: center;">{{ index + 1 }}</td>
          <td>
            <span v-if="detail.name && detail.description_of_work">{{ detail.description_of_work }}</span>
            <span v-else-if="detail.name">{{ detail.name }}</span>
            <p v-show="detail.is_imei && detail.imei_number !== null"><strong>IMEI/SN:</strong> {{ detail.imei_number }}</p>
          </td>
          <td style="text-align: right;">
            <span v-if="detail.product_type === 'is_service'"></span>
            <span v-else>{{ formatNumber(detail.quantity, 3) }} {{ detail.unit_sale }}</span>
          </td>
          <td style="text-align: right;">{{ currency }} {{ formatNumber(detail.price, 2) }}</td>
          <td style="text-align: right;">{{ currency }} {{ formatNumber(detail.price * detail.quantity, 2) }}</td>
          <td v-if="showDiscountCol" style="text-align: right;">
            <span v-if="detail.discount > 0 && detail.discount_method != '2'">
              {{ formatNumber(detail.discount, 2) }}% ({{ currency }} {{ formatNumber(detail.DiscountNet * detail.quantity, 2) }})
            </span>
            <span v-else-if="detail.discount > 0">
              {{ currency }} {{ formatNumber(detail.DiscountNet, 2) }}/unit ({{ currency }} {{ formatNumber(detail.DiscountNet * detail.quantity, 2) }})
            </span>
            <span v-else>-</span>
          </td>
          <td style="text-align: right;">{{ currency }} {{ formatNumber(lineTax(detail), 2) }}</td>
          <td style="text-align: right;">{{ currency }} {{ formatNumber(detail.total, 2) }}</td>
        </tr>

        <tr v-for="i in Math.max(0, 17 - details.length)" :key="'empty-' + i">
          <td style="border: 1px solid black; padding: 5px; text-align: center;">{{ details.length + i }}</td>
          <td style="border: 1px solid black; padding: 5px;">&nbsp;</td>
          <td style="border: 1px solid black; padding: 5px;">&nbsp;</td>
          <td style="border: 1px solid black; padding: 5px;">&nbsp;</td>
          <td style="border: 1px solid black; padding: 5px;">&nbsp;</td>
          <td v-if="showDiscountCol" style="border: 1px solid black; padding: 5px;">&nbsp;</td>
          <td style="border: 1px solid black; padding: 5px;">&nbsp;</td>
          <td style="border: 1px solid black; padding: 5px;">&nbsp;</td>
        </tr>

        <tr style="font-weight: bold;">
          <td colspan="2" style="border: 1px solid black; padding: 5px; text-align: right;">Total</td>
          <td style="border: 1px solid black; padding: 5px; text-align: right;">{{ formatNumber(totalQuantity, 2) }}</td>
          <td style="border: 1px solid black; padding: 5px;">&nbsp;</td>
          <td style="border: 1px solid black; padding: 5px; text-align: right;">{{ currency }} {{ formatNumber(totalAmount, 2) }}</td>
          <td v-if="showDiscountCol" style="border: 1px solid black; padding: 5px; text-align: right;">{{ currency }} {{ formatNumber(totalDiscount, 2) }}</td>
          <td style="border: 1px solid black; padding: 5px; text-align: right;">{{ currency }} {{ formatNumber(totalTax, 2) }}</td>
          <td style="border: 1px solid black; padding: 5px; text-align: right;">{{ currency }} {{ formatNumber(subTotal, 2) }}</td>
        </tr>
      </tbody>
    </table>

    <div class="invoice-discount">
      <table v-if="hasOrderDiscount" style="margin-left:auto; border-collapse:collapse; font-size:14px; min-width:280px;">
        <tr>
          <td style="text-align:left; padding:2px 15px 2px 0;"><strong>Subtotal:</strong></td>
          <td style="text-align:right; padding:2px 0;">{{ currency }} {{ formatNumber(subTotal, 2) }}</td>
        </tr>
        <tr v-if="sale.discount_percentage > 0">
          <td style="text-align:left; padding:2px 15px 2px 0;"><strong>Discount ({{ formatNumber(sale.discount_percentage, 2) }}%):</strong></td>
          <td style="text-align:right; padding:2px 0;">- {{ currency }} {{ formatNumber(orderDiscountPercentAmount, 2) }}</td>
        </tr>
        <tr v-if="sale.discount > 0">
          <td style="text-align:left; padding:2px 15px 2px 0;"><strong>Discount:</strong></td>
          <td style="text-align:right; padding:2px 0;">- {{ currency }} {{ formatNumber(sale.discount, 2) }}</td>
        </tr>
        <tr v-if="sale.TaxNet > 0">
          <td style="text-align:left; padding:2px 15px 2px 0;"><strong>Order Tax<span v-if="sale.tax_rate > 0"> ({{ formatNumber(sale.tax_rate, 2) }}%)</span>:</strong></td>
          <td style="text-align:right; padding:2px 0;">{{ currency }} {{ formatNumber(sale.TaxNet, 2) }}</td>
        </tr>
        <tr v-if="sale.shipping > 0">
          <td style="text-align:left; padding:2px 15px 2px 0;"><strong>Shipping:</strong></td>
          <td style="text-align:right; padding:2px 0;">{{ currency }} {{ formatNumber(sale.shipping, 2) }}</td>
        </tr>
        <tr style="border-top:1px solid #000;">
          <td style="text-align:left; padding:4px 15px 2px 0;"><strong>Total:</strong></td>
          <td style="text-align:right; padding:4px 0;"><strong>{{ currency }} {{ formatNumber(sale.GrandTotal, 2) }}</strong></td>
        </tr>
      </table>
      <div v-if="sale.paid_amount > 0">
        <strong>{{ $t('Paying_Amount') }}:</strong> {{ currency }} {{ formatNumber(sale.paid_amount, 2) }}
      </div>
      <div v-if="sale.due > 0">
        <strong>{{ $t('Remaining Amount') }}:</strong> {{ currency }} {{ formatNumber(sale.due, 2) }}
      </div>
    </div>

    <!-- Payment-proof photos attached to this sale (non-cash payment screenshots etc.). -->
    <div v-if="proofs && proofs.length" style="margin:18px 10px 0; page-break-inside:avoid;">
      <strong>Payment Proof:</strong>
      <div style="margin-top:6px;">
        <img v-for="(pf, pi) in proofs" :key="'pf-'+pi" :src="pf" style="max-height:230px; max-width:47%; border:1px solid #ccc; padding:2px; margin:0 8px 8px 0; vertical-align:top;">
      </div>
    </div>

    <div style="margin-top: 30px; margin-bottom: 20px; margin-right: 26px !important; margin-left: 10px !important; font-size: 13px; font-weight: bold; padding-top: 100px; position: relative;">
      <div style="font-weight: normal; font-size: 13px; position: absolute; right: 0; bottom: 0;">
        <strong>Signature ---------------------</strong>
      </div>
    </div>
    <div style="text-align:center; margin-top:10px; font-size:12px; color:#777;">Powered by Techsols</div>
    </template>

    <!-- ===== 80mm / 58mm thermal receipt ===== -->
    <template v-else>
      <div style="text-align:center; margin-bottom:6px;">
        <img v-if="company.logo && company.logo !== 'logo-default.png'" :src="'/images/'+company.logo" alt="logo" style="max-height:56px; max-width:100%; filter:grayscale(100%);">
        <div style="font-weight:800; font-size:1.15em; text-transform:uppercase;">{{ company.name }}</div>
        <div v-if="company.subtitle && company.subtitle !== company.name" style="font-size:.85em;">{{ company.subtitle }}</div>
        <div v-if="company.address && company.address !== '-'" style="font-size:.8em;">{{ company.address }}</div>
        <div v-if="company.phone && company.phone !== '-'" style="font-size:.8em;">{{ company.phone }}</div>
      </div>

      <div style="border-top:1px dashed #000; padding-top:4px; font-size:.82em;">
        <div><strong>Date:</strong> {{ sale.date }}</div>
        <div><strong>Invoice:</strong> {{ sale.Ref }}</div>
        <div v-if="sale.customer_name && sale.customer_name !== '-'"><strong>Customer:</strong> {{ sale.customer_name }}</div>
      </div>

      <table style="width:100%; border-collapse:collapse; margin-top:4px; font-size:.82em;">
        <thead>
          <tr style="border-bottom:1px dashed #000;">
            <th style="text-align:left; padding:2px 0;">Item</th>
            <th style="text-align:right; padding:2px 0;">Total</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="(detail, index) in details" :key="index" style="vertical-align:top;">
            <td style="padding:2px 4px 2px 0;">
              <span v-if="detail.name && detail.description_of_work">{{ detail.description_of_work }}</span>
              <span v-else>{{ detail.name }}</span>
              <div v-if="detail.product_type !== 'is_service'" style="font-size:.92em;">
                {{ formatNumber(detail.quantity, 2) }} x {{ currency }} {{ formatNumber(detail.price, 2) }}<span v-if="detail.DiscountNet > 0"> (-{{ currency }} {{ formatNumber(detail.DiscountNet * detail.quantity, 2) }})</span>
              </div>
              <div v-if="detail.is_imei && detail.imei_number"><strong>IMEI/SN:</strong> {{ detail.imei_number }}</div>
            </td>
            <td style="text-align:right; padding:2px 0; white-space:nowrap;">{{ currency }} {{ formatNumber(detail.total, 2) }}</td>
          </tr>
        </tbody>
      </table>

      <div style="border-top:1px dashed #000; margin-top:4px; padding-top:4px; font-size:.82em;">
        <div style="display:flex; justify-content:space-between;"><span>Items / Qty</span><span>{{ details.length }} / {{ formatNumber(totalQuantity, 2) }}</span></div>
        <div style="display:flex; justify-content:space-between;"><span>Subtotal</span><span>{{ currency }} {{ formatNumber(subTotal, 2) }}</span></div>
        <div v-if="totalDiscount > 0" style="display:flex; justify-content:space-between;"><span>Line Discount</span><span>- {{ currency }} {{ formatNumber(totalDiscount, 2) }}</span></div>
        <div v-if="sale.discount > 0" style="display:flex; justify-content:space-between;"><span>Order Discount</span><span>- {{ currency }} {{ formatNumber(sale.discount, 2) }}</span></div>
        <div v-if="sale.discount_percentage > 0" style="display:flex; justify-content:space-between;"><span>Discount ({{ formatNumber(sale.discount_percentage, 2) }}%)</span><span>- {{ currency }} {{ formatNumber(orderDiscountPercentAmount, 2) }}</span></div>
        <div v-if="sale.TaxNet > 0" style="display:flex; justify-content:space-between;"><span>Order Tax</span><span>{{ currency }} {{ formatNumber(sale.TaxNet, 2) }}</span></div>
        <div v-if="sale.shipping > 0" style="display:flex; justify-content:space-between;"><span>Shipping</span><span>{{ currency }} {{ formatNumber(sale.shipping, 2) }}</span></div>
        <div style="display:flex; justify-content:space-between; font-weight:800; font-size:1.12em; border-top:1px solid #000; margin-top:3px; padding-top:3px;"><span>TOTAL</span><span>{{ currency }} {{ formatNumber(sale.GrandTotal, 2) }}</span></div>
        <div v-if="sale.paid_amount > 0" style="display:flex; justify-content:space-between;"><span>Paid</span><span>{{ currency }} {{ formatNumber(sale.paid_amount, 2) }}</span></div>
        <div v-if="sale.due > 0" style="display:flex; justify-content:space-between;"><span>Due</span><span>{{ currency }} {{ formatNumber(sale.due, 2) }}</span></div>
      </div>

      <div v-if="footerNote" style="text-align:center; border-top:1px dashed #000; margin-top:6px; padding-top:6px; font-size:.82em;">{{ footerNote }}</div>
    </template>
  </div>
</template>

<script>
// Shared invoice component. Kept logic-identical to the original inline #invoice-POS in
// detail_sale.vue so the online print is unchanged; the offline page feeds it the same
// prop shapes (see pending_sync.vue mapping).
import VueBarcode from "vue-barcode";

export default {
  name: "InvoicePOS",
  components: { barcode: VueBarcode },
  props: {
    sale: { type: Object, default: () => ({}) },
    details: { type: Array, default: () => [] },
    currency: { type: String, default: "" },
    // Per-tenant branding for the invoice header/footer (name/address/phone/logo).
    company: { type: Object, default: () => ({ name: "", address: "", phone: "", logo: "", subtitle: "" }) },
    // Invoice Paper Setting (from pos_settings): 'A4' (full invoice) | '80mm' | '58mm' (thermal).
    paper: { type: String, default: "A4" },
    // Receipt font size for thermal: 'small' | 'normal' | 'large'.
    fontSize: { type: String, default: "normal" },
    // Footer note on the thermal receipt (pos_settings.note_customer, e.g. "Thank you").
    note: { type: String, default: "" },
    // FBR Invoice block (DISPLAY only — see pos_settings.fbr_*). Not a live FBR integration.
    fbrEnabled: { type: Boolean, default: false },
    fbrReg: { type: String, default: "" },
    fbrVerifyText: { type: String, default: "" },
    fbrShowQr: { type: Boolean, default: true },
    fbrShowBarcode: { type: Boolean, default: true },
  },
  computed: {
    // FBR Invoice number = registration number + the bill's reference (unique per receipt).
    fbrNumber() {
      const ref = this.sale.Ref || this.sale.id || "";
      return this.fbrReg ? (this.fbrReg + "-" + ref) : String(ref);
    },
    // Barcode needs a safe value (letters/digits/dash); CODE128 handles the FBR number as-is.
    showFbr() { return !!(this.fbrEnabled && this.fbrNumber); },
    // What the QR encodes — a readable summary of the invoice (not a live FBR payload).
    fbrQrValue() {
      return [
        "FBR Invoice: " + this.fbrNumber,
        "Amount: " + this.currency + " " + this.formatNumber(this.sale.GrandTotal, 2),
        "Date: " + (this.sale.date || ""),
        this.fbrReg ? "Reg: " + this.fbrReg : "",
      ].filter(Boolean).join("\n");
    },
    // Thermal receipt when 80mm/58mm/55mm; A4 keeps the original full invoice.
    isThermal() { return this.paper === "80mm" || this.paper === "58mm" || this.paper === "55mm"; },
    rootClass() { return this.isThermal ? "receipt-thermal receipt--" + this.paper : ""; },
    footerNote() { return this.note || ""; },
    // A <style> block (injected via v-html) that sets the print @page size + the on-screen/print
    // receipt width and base font. A4 returns '' so the original invoice is untouched.
    pageStyle() {
      if (!this.isThermal) return "";
      const narrow = this.paper === "58mm" || this.paper === "55mm";   // 55/58mm share the narrow layout
      const w = this.paper === "55mm" ? "55mm" : (this.paper === "58mm" ? "58mm" : "80mm");
      const margin = narrow ? "2mm" : "3mm";
      const base = {
        small:  narrow ? "10px" : "11px",
        normal: narrow ? "11px" : "12px",
        large:  narrow ? "12px" : "14px",
      }[this.fontSize] || (narrow ? "11px" : "12px");
      return "<style>"
        + "@media print{@page{size:" + w + " auto; margin:" + margin + ";}}"
        + "#invoice-POS.receipt-thermal{width:" + w + "; margin:0 auto; color:#000;"
        + " font-family:'Segoe UI',Arial,sans-serif; font-size:" + base + "; line-height:1.3;}"
        + "#invoice-POS.receipt-thermal table{page-break-inside:auto;}"
        + "</style>";
    },
    totalQuantity() {
      return (this.details || []).reduce((sum, d) => sum + (parseFloat(d.quantity) || 0), 0);
    },
    totalAmount() {
      return (this.details || []).reduce((sum, d) => sum + (parseFloat(d.price) || 0) * (parseFloat(d.quantity) || 0), 0);
    },
    totalDiscount() {
      return (this.details || []).reduce((sum, d) => sum + (parseFloat(d.DiscountNet) || 0) * (parseFloat(d.quantity) || 0), 0);
    },
    // Show the Discount column only when at least one line actually has a discount — otherwise the
    // whole column (all "-"/0.00) is hidden so the table isn't cluttered with an empty wide column.
    showDiscountCol() {
      return (this.details || []).some(d => (parseFloat(d.discount) || 0) > 0);
    },
    subTotal() {
      return (this.details || []).reduce((sum, d) => sum + (parseFloat(d.total) || 0), 0);
    },
    // Sum of per-line tax = each line's Total − (Amount − Discount). This is the tax that was
    // baked into the line totals but previously never shown, leaving customers confused about
    // why the Total is higher than Amount.
    totalTax() {
      return (this.details || []).reduce((sum, d) => sum + this.lineTax(d), 0);
    },
    orderDiscountPercentAmount() {
      return this.subTotal * (parseFloat(this.sale.discount_percentage) || 0) / 100;
    },
    hasOrderDiscount() {
      return (parseFloat(this.sale.discount) || 0) > 0
        || (parseFloat(this.sale.discount_percentage) || 0) > 0
        || (parseFloat(this.sale.TaxNet) || 0) > 0
        || (parseFloat(this.sale.shipping) || 0) > 0;
    },
    // Payment-proof photo URLs for this sale (CreditAttachment, type='sale'); empty when none.
    proofs() {
      return Array.isArray(this.sale.proofs) ? this.sale.proofs : [];
    },
  },
  methods: {
    // Per-line tax amount = Total − (Amount − line discount). Derived from existing fields so
    // no new data is needed; equals qty × per-unit tax for the line.
    lineTax(detail) {
      const amount = (parseFloat(detail.price) || 0) * (parseFloat(detail.quantity) || 0);
      const disc = (parseFloat(detail.DiscountNet) || 0) * (parseFloat(detail.quantity) || 0);
      const total = parseFloat(detail.total) || 0;
      const t = total - (amount - disc);
      return t > 0.005 ? t : 0;   // clamp tiny float noise to 0
    },
    // Copied verbatim from detail_sale.vue so numbers render identically online.
    formatNumber(number, dec) {
      const value = (typeof number === "string" ? number : (number == null ? "0" : number.toString())).split(".");
      if (dec <= 0) return value[0];
      let formated = value[1] || "";
      if (formated.length > dec) return `${value[0]}.${formated.substr(0, dec)}`;
      while (formated.length < dec) formated += "0";
      return `${value[0]}.${formated}`;
    },
  },
};
</script>
