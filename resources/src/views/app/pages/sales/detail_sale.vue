<template>
  <div class="main-content">
    <breadcumb :page="$t('SaleDetail')" :folder="$t('Sales')" />
    <div v-if="isLoading" class="loading_page spinner spinner-primary mr-3"></div>

    <b-card v-if="!isLoading">
      <b-row>
        <b-col md="12" class="mb-5">

          <router-link
            v-if="currentUserPermissions && currentUserPermissions.includes('Sales_edit') && sale.sale_has_return == 'no'"
            title="Edit" class="btn btn-success btn-icon ripple btn-sm"
            :to="{ name: 'edit_sale', params: { id: $route.params.id } }">
            <i class="i-Edit"></i>
            <span>{{ $t('EditSale') }}</span>
          </router-link>

          <!-- <button @click="Send_Email()" class="btn btn-info btn-icon ripple btn-sm">
            <i class="i-Envelope-2"></i>
            {{ $t('Email') }}
          </button>
          <button @click="Sale_SMS()" class="btn btn-secondary btn-icon ripple btn-sm">
            <i class="i-Speach-Bubble"></i>
            SMS
          </button> -->
          <!--Extreme performance hide button PDF-->
          <!-- <button @click="Sale_PDF()" class="btn btn-primary btn-icon ripple btn-sm">
            <i class="i-File-TXT"></i>
            PDF
          </button> -->
          <!--Extreme performance hide button PDF-->
          <button @click="print()" class="btn btn-warning btn-icon ripple btn-sm">
            <i class="i-Billing"></i>
            {{ $t('print') }}
          </button>
          <button
            v-if="currentUserPermissions && currentUserPermissions.includes('Sales_delete') && sale.sale_has_return == 'no'"
            @click="Delete_Sale()" class="btn btn-danger btn-icon ripple btn-sm">
            <i class="i-Close-Window"></i>
            {{ $t('Del') }}
          </button>
        </b-col>
      </b-row>

      <!-- Payment-proof photos captured at checkout (Easypaisa / JazzCash / bank screenshots,
           receipts, signed slips). Kept OUTSIDE the printable #print_Invoice block so it never
           prints. Add / view / delete more here; attachments are 30-day auto-purged. -->
      <b-row class="mb-4">
        <b-col md="12">
          <div class="qs-proof-card">
            <div class="qs-proof-title"><i class="i-Camera"></i> Payment Proof</div>
            <credit-proofs type="sale" :ref-id="$route.params.id" :attachments="proofs"
              :show-invoice="false" @changed="proofs = $event" />
          </div>
        </b-col>
      </b-row>

      <!-- Original scanned bill kept for record-keeping (AI Bill Scanner). View/download only;
           never printed, never deleted when the sale is edited. -->
      <b-row v-if="billAttachments.length" class="mb-4">
        <b-col md="12">
          <div class="qs-proof-card">
            <div class="qs-proof-title"><i class="i-File-Clipboard-File--Text"></i> Original Scanned Bill</div>
            <div v-for="a in billAttachments" :key="a.id" class="qs-bill-row">
              <i class="i-File" style="font-size:18px; color:#7a5cff;"></i>
              <span class="qs-bill-name ml-2">{{ a.original_name || ('Bill #' + a.id) }}</span>
              <small class="text-muted ml-2">{{ a.scanned_at }}</small>
              <span class="qs-bill-actions">
                <button type="button" class="btn btn-sm btn-outline-primary mr-2" :disabled="a._busy" @click="viewBill(a)"><i class="i-Eye-Visible"></i> View</button>
                <button type="button" class="btn btn-sm btn-outline-secondary" :disabled="a._busy" @click="downloadBill(a)"><i class="i-Download"></i> Download</button>
              </span>
            </div>
          </div>
        </b-col>
      </b-row>

      <!-- Who sold it — set when a phone "Sell here" sale was completed on the till. Not printed. -->
      <b-row v-if="sale.sold_by_label" class="mb-3">
        <b-col md="12">
          <span class="badge badge-pill" style="background:#f3f0ff; color:#4b2fd6; font-size:13px; padding:7px 14px;">
            Sold by: {{ sale.sold_by_label }}
          </span>
        </b-col>
      </b-row>

      <div class="invoice" id="print_Invoice">
        <div class="invoice-print">
          <b-row class="justify-content-md-center">
            <h4 class="font-weight-bold">{{ $t('SaleDetail') }} : {{ sale.Ref }}</h4>
          </b-row>
          <hr>

          <!-- Extreme Performance -->


          <!-- Shared invoice component (single source of truth for online + offline) -->
          <invoice-pos :sale="saleForInvoice" :details="details" :currency="currentUser.currency"
            :paper="posPaper" :fontSize="posFont" :note="posNote"
            :fbr-enabled="posFbrEnabled" :fbr-reg="posFbrReg" :fbr-verify-text="posFbrVerify"
            :fbr-show-qr="posFbrQr" :fbr-show-barcode="posFbrBarcode"
            :company="{ name: currentUser.company_name, address: currentUser.company_address, phone: currentUser.company_phone, logo: currentUser.logo, subtitle: currentUser.footer }" />
          <!-- Original inline markup kept but disabled (v-if=false) so the design lives
               only in InvoicePOS.vue now; safe to remove entirely once confirmed. -->
          <div id="invoice-POS" v-if="false">
            <div class="info">
              <!-- Logo Section -->
              <!-- <div style="display: flex; justify-content: center; gap:35px; padding: 15px; align-items: center; background: #FF291E !important;
             print-color-adjust: exact; -webkit-print-color-adjust: exact;">
                <div class="invoice-logo"> -->
                  <div>
                    <div>
                    <img :src="'/images/extreme-performance/Extreme-header.png'" alt="Extreme-Header" style="width:99%; object-fit:fill;">
                  <!-- <img :src="'/images/extreme-performance/Mercedes-Logo.svg.png'" alt="Mercedes Logo" width="50"
                    height="50">
                  <img :src="'/images/extreme-performance/bmw-1596080_1280.webp'" alt="BMW Logo" width="50" height="50">
                  <img :src="'/images/extreme-performance/up-landrover.png'" alt="Land Rover Logo" width="60"
                    height="30">
                  <img :src="'/images/extreme-performance/up-audi-logo.png'" alt="Audi Logo" width="70" height="50">
                  <img :src="'/images/extreme-performance/car-logo.png'" alt="Repair Logo" width="100" height="50"> -->
                </div>
                <div class="invoice-ls-heading">
                  <h2 style="color:#ffffff; margin-bottom: unset !important; line-height: 30px; font-size: 1.626rem;">
                    ELITE HARDWARE & ELECTRIC STORE</h2>
                  <h3> Electrical • Hardware • Sanitary • Tools
                  </h3>
                </div>
              </div>
              <!-- Logo Section -->

              <!-- Invoice Details/Date and Ref -->
              <div style="display: flex; justify-content: center; padding: 10px; align-items: center; padding-left: 20px;
    padding-right: 20px;">
                <div style="flex:1">
                  <strong>Date:</strong> <span style="text-decoration: underline !important;
    text-underline-offset: 4px !important;">{{ sale.date }}</span>
                </div>
                <div style="flex: 2 60%; max-width: 81%;">
                  <h3 style="text-align: center; font-size: 1.42275rem !important;"> INVOICE </h3>
                </div>
                <div>
                  <strong>No.</strong> <span style="text-decoration: underline !important;
    text-underline-offset: 4px !important;">{{ sale.Ref }}</span>
                </div>
              </div>
            </div>
            <!-- Invoice Details/Date and Ref -->

            <!-- Invoice Details/Customer Info -->
            <div class="invoice-fields">
              <div class="c-name">
                <strong>Customer Name:</strong> <span>{{ sale.customer_name }}</span>
              </div>
              <div class="invoice-multi-fields">
                <div class="c-address">
                  <strong>Address:</strong> <span>{{ sale.customer_address }}</span>
                </div>
                <div class="c-phone">
                  <strong>Phone:</strong> <span style="margin-left: 4px;">{{ sale.customer_phone }}</span>
                </div>
              </div>

              <div class="invoice-multi-fields" style="margin-bottom:20px;">
                <div class="c-note">
                  <strong>Note:</strong> <span>{{ sale.note }}</span>
                </div>
              </div>
            </div>
            <!-- Invoice Details/Customer Info -->

            <table id="invoice-td">
              <thead>
                <tr style="border-bottom: unset !important; color: white;">
                  <th style="border-right: 0.5px solid; border-left: 1px solid #000; text-align: center;">S.No</th>
                  <th style="width: 30%; text-align: center; border-right: 1px solid;">Description Of Work / Parts</th>
                  <th style="width: 6%; text-align: center; border-right: 1px solid;">Qty</th>
                  <th style="width: 13%; text-align: center; border-right: 1px solid;">Unit Price</th>
                  <th style="width: 15%; text-align: center; border-right: 1px solid;">Amount</th>
                  <th style="width: 17%; text-align: center; border-right: 1px solid;">Discount</th>
                  <th style="width: 15%; text-align: center;">Total</th>
                </tr>
              </thead>
              <tbody style="border-bottom: unset !important;">
                <tr v-for="(detail, index) in details" :key="index">
                  <td style="text-align: center;">{{ index + 1 }}</td>
                  <td>
                    <span v-if="detail.name && detail.description_of_work">
                      {{ detail.description_of_work }}
                    </span>
                    <span v-else-if="detail.name">
                      {{ detail.name }}
                    </span>
                    <p v-show="detail.is_imei && detail.imei_number !== null">
                      <strong>IMEI/SN:</strong> {{ detail.imei_number }}
                    </p>
                  </td>
                  <td style="text-align: right;">
                    <span v-if="detail.product_type === 'is_service'"></span>
                    <span v-else>{{ formatNumber(detail.quantity, 3) }} {{ detail.unit_sale }}</span>
                  </td>
                  <td style="text-align: right;">
                    {{ currentUser.currency }} {{ formatNumber(detail.price, 2) }}
                  </td>
                  <td style="text-align: right;">
                    {{ currentUser.currency }} {{ formatNumber(detail.price * detail.quantity, 2) }}
                  </td>
                  <td style="text-align: right;">
                    <span v-if="detail.discount > 0 && detail.discount_method != '2'">
                      {{ formatNumber(detail.discount, 2) }}% ({{ currentUser.currency }} {{ formatNumber(detail.DiscountNet * detail.quantity, 2) }})
                    </span>
                    <span v-else-if="detail.discount > 0">
                      {{ currentUser.currency }} {{ formatNumber(detail.DiscountNet, 2) }}/unit ({{ currentUser.currency }} {{ formatNumber(detail.DiscountNet * detail.quantity, 2) }})
                    </span>
                    <span v-else>-</span>
                  </td>
                  <td style="text-align: right;">
                    {{ currentUser.currency }} {{ formatNumber(detail.total, 2) }}
                  </td>
                </tr>
                <!-- Empty Rows for Table Structure -->
                <tr v-for="i in Math.max(0, 17 - details.length)" :key="'empty-' + i">
                  <td style="border: 1px solid black; padding: 5px; text-align: center;">
                    {{ details.length + i }}
                  </td>
                  <td style="border: 1px solid black; padding: 5px;">&nbsp;</td>
                  <td style="border: 1px solid black; padding: 5px;">&nbsp;</td>
                  <td style="border: 1px solid black; padding: 5px;">&nbsp;</td>
                  <td style="border: 1px solid black; padding: 5px;">&nbsp;</td>
                  <td style="border: 1px solid black; padding: 5px;">&nbsp;</td>
                  <td style="border: 1px solid black; padding: 5px;">&nbsp;</td>
                </tr>
                <!-- Totals Row -->
                <tr style="font-weight: bold;">
                  <td colspan="2" style="border: 1px solid black; padding: 5px; text-align: right;">Total</td>
                  <td style="border: 1px solid black; padding: 5px; text-align: right;">{{ formatNumber(totalQuantity, 2) }}</td>
                  <td style="border: 1px solid black; padding: 5px;">&nbsp;</td>
                  <td style="border: 1px solid black; padding: 5px; text-align: right;">{{ currentUser.currency }} {{ formatNumber(totalAmount, 2) }}</td>
                  <td style="border: 1px solid black; padding: 5px; text-align: right;">{{ currentUser.currency }} {{ formatNumber(totalDiscount, 2) }}</td>
                  <td style="border: 1px solid black; padding: 5px; text-align: right;">{{ currentUser.currency }} {{ formatNumber(subTotal, 2) }}</td>
                </tr>
              </tbody>
            </table>

            <!--Discount/ paying Field-->
            <div class="invoice-discount">
              <!-- Order-level discount breakdown: Subtotal -> Discount -> Total -->
              <table v-if="hasOrderDiscount"
                style="margin-left:auto; border-collapse:collapse; font-size:14px; min-width:280px;">
                <tr>
                  <td style="text-align:left; padding:2px 15px 2px 0;"><strong>Subtotal:</strong></td>
                  <td style="text-align:right; padding:2px 0;">{{ currentUser.currency }} {{ formatNumber(subTotal, 2) }}</td>
                </tr>
                <tr v-if="sale.discount_percentage > 0">
                  <td style="text-align:left; padding:2px 15px 2px 0;"><strong>Discount ({{ formatNumber(sale.discount_percentage, 2) }}%):</strong></td>
                  <td style="text-align:right; padding:2px 0;">- {{ currentUser.currency }} {{ formatNumber(orderDiscountPercentAmount, 2) }}</td>
                </tr>
                <tr v-if="sale.discount > 0">
                  <td style="text-align:left; padding:2px 15px 2px 0;"><strong>Discount:</strong></td>
                  <td style="text-align:right; padding:2px 0;">- {{ currentUser.currency }} {{ formatNumber(sale.discount, 2) }}</td>
                </tr>
                <tr v-if="sale.TaxNet > 0">
                  <td style="text-align:left; padding:2px 15px 2px 0;"><strong>Order Tax ({{ formatNumber(sale.tax_rate, 2) }}%):</strong></td>
                  <td style="text-align:right; padding:2px 0;">{{ currentUser.currency }} {{ formatNumber(sale.TaxNet, 2) }}</td>
                </tr>
                <tr v-if="sale.shipping > 0">
                  <td style="text-align:left; padding:2px 15px 2px 0;"><strong>Shipping:</strong></td>
                  <td style="text-align:right; padding:2px 0;">{{ currentUser.currency }} {{ formatNumber(sale.shipping, 2) }}</td>
                </tr>
                <tr style="border-top:1px solid #000;">
                  <td style="text-align:left; padding:4px 15px 2px 0;"><strong>Total:</strong></td>
                  <td style="text-align:right; padding:4px 0;"><strong>{{ currentUser.currency }} {{ formatNumber(sale.GrandTotal, 2) }}</strong></td>
                </tr>
              </table>
              <div v-if="sale.paid_amount > 0">
                <strong>{{ $t('Paying_Amount') }}:</strong>
                {{ currentUser.currency }} {{ formatNumber(sale.paid_amount, 2) }}
              </div>
              <div v-if="sale.due > 0">
                <strong>{{ $t('Remaining Amount') }}:</strong>
                {{ currentUser.currency }} {{ formatNumber(sale.due, 2) }}
              </div>
            </div>

                        <!-- WORKSHOP ADDRESS / CONTACT INFO -->
            <div style="
        margin-top: 30px;
        margin-bottom: 20px;
        margin-right: 26px !important;
        margin-left: 10px !important;
        font-size: 13px;
        font-weight: bold;
        padding-top: 100px;
        position: relative;
      ">
              Bedian Road, Lidher Stop, Next to PSO Petrol Pump, Lahore<br />
              +92 322-5327997, +92 304-5367655

              <div style="
        font-weight: normal;
        font-size: 13px;
        position: absolute;
        right: 0;
        bottom: 0;
      "><strong>
                  Signature ---------------------
                </strong>
              </div>
            </div>
               <!-- WORKSHOP ADDRESS / CONTACT INFO -->
          </div>

          <!-- Extreme Performance -->

          <!-- <b-row class="mt-5">
            <b-col lg="4" md="4" sm="12" class="mb-4">
              <h5 class="font-weight-bold">{{$t('Customer_Info')}}</h5>
              <div>{{sale.client_name}}</div>
              <div>{{sale.client_email}}</div>
              <div>{{sale.client_phone}}</div>
              <div>{{sale.client_adr}}</div>
            </b-col>
            <b-col lg="4" md="4" sm="12" class="mb-4">
              <h5 class="font-weight-bold">{{$t('Company_Info')}}</h5>
              <div>{{company.CompanyName}}</div>
              <div>{{company.email}}</div>
              <div>{{company.CompanyPhone}}</div>
              <div>{{company.CompanyAdress}}</div>
            </b-col>
            <b-col lg="4" md="4" sm="12" class="mb-4">
              <h5 class="font-weight-bold">{{$t('Invoice_Info')}}</h5>
              <div>{{$t('Reference')}} : {{sale.Ref}}</div>
              <div>
                {{$t('PaymentStatus')}} :
                <span
                  v-if="sale.payment_status == 'paid'"
                  class="badge badge-outline-success"
                >{{$t('Paid')}}</span>
                <span
                  v-else-if="sale.payment_status == 'partial'"
                  class="badge badge-outline-primary"
                >{{$t('partial')}}</span>
                <span v-else class="badge badge-outline-warning">{{$t('Unpaid')}}</span>
              </div>
              <div>{{$t('warehouse')}} : {{sale.warehouse}}</div>
              <div>
                {{$t('Status')}} :
                <span
                  v-if="sale.statut == 'completed'"
                  class="badge badge-outline-success"
                >{{$t('complete')}}</span>
                <span
                  v-else-if="sale.statut == 'pending'"
                  class="badge badge-outline-info"
                >{{$t('Pending')}}</span>
                <span v-else class="badge badge-outline-warning">{{$t('Ordered')}}</span>
              </div>
            </b-col>
          </b-row>
          <b-row class="mt-3">
            <b-col md="12">
              <h5 class="font-weight-bold">{{$t('Order_Summary')}}</h5>
              <div class="table-responsive">
                <table class="table table-hover table-md">
                  <thead class="bg-gray-300">
                    <tr>
                      <th scope="col">{{$t('ProductName')}}</th>
                      <th scope="col">{{$t('UnitPrice')}}</th>
                      <th scope="col">{{$t('Quantity')}}</th>
                      <th scope="col">{{$t('Amount')}}</th>
                      <th scope="col">{{$t('Discount')}}</th>
                      <th scope="col">{{$t('Tax')}}</th>
                      <th scope="col">{{$t('Line_Total')}}</th>
                    </tr>
                  </thead>
                  <tbody>
                    <tr v-for="detail in details">
                      <td><span>{{detail.code}} ({{detail.name}})</span>
                        <p v-show="detail.is_imei && detail.imei_number !==null ">{{$t('IMEI_SN')}} : {{detail.imei_number}}</p>
                      </td>
                      <td>{{currentUser.currency}} {{formatNumber(detail.price,2)}}</td>
                      <td>{{formatNumber(detail.quantity,3)}} {{detail.unit_sale}}</td>
                      <td>{{currentUser.currency}} {{formatNumber(detail.price * detail.quantity,2)}}</td>
                      <td>
                        <span v-if="detail.discount > 0 && detail.discount_method != '2'">
                          {{formatNumber(detail.discount,2)}}% ({{currentUser.currency}} {{formatNumber(detail.DiscountNet * detail.quantity,2)}})
                        </span>
                        <span v-else-if="detail.discount > 0">
                          {{currentUser.currency}} {{formatNumber(detail.DiscountNet,2)}}/unit ({{currentUser.currency}} {{formatNumber(detail.DiscountNet * detail.quantity,2)}})
                        </span>
                        <span v-else>{{currentUser.currency}} {{formatNumber(detail.DiscountNet * detail.quantity,2)}}</span>
                      </td>
                      <td>{{currentUser.currency}} {{formatNumber(detail.taxe * detail.quantity,2)}}</td>
                      <td>{{currentUser.currency}} {{detail.total.toFixed(2)}}</td>
                    </tr>
                  </tbody>
                </table>
              </div>
            </b-col>
            <div class="offset-md-9 col-md-3 mt-4">
              <table class="table table-striped table-sm">
                <tbody>
                  <tr>
                    <td>{{$t('OrderTax')}}</td>
                    <td>
                      <span>{{currentUser.currency}} {{sale.TaxNet.toFixed(2)}} ({{formatNumber(sale.tax_rate,2)}} %)</span>
                    </td>
                  </tr>
                  <tr>
                    <td>{{$t('Discount')}}</td>
                    <td>{{currentUser.currency}} {{sale.discount.toFixed(2)}}</td>
                  </tr>
                  <tr>
                    <td>{{$t('Shipping')}}</td>
                    <td>{{currentUser.currency}} {{sale.shipping.toFixed(2)}}</td>
                  </tr>
                  <tr>
                    <td>
                      <span class="font-weight-bold">{{$t('Total')}}</span>
                    </td>
                    <td>
                      <span
                        class="font-weight-bold"
                      >{{currentUser.currency}} {{sale.GrandTotal}}</span>
                    </td>
                  </tr>
                  <tr>
                    <td>
                      <span class="font-weight-bold">{{$t('Paid')}}</span>
                    </td>
                    <td>
                      <span
                        class="font-weight-bold"
                      >{{currentUser.currency}} {{sale.paid_amount}}</span>
                    </td>
                  </tr>
                  <tr>
                    <td>
                      <span class="font-weight-bold">{{$t('Due')}}</span>
                    </td>
                    <td>
                      <span
                        class="font-weight-bold"
                      >{{currentUser.currency}} {{sale.due}}</span>
                    </td>
                  </tr>
                </tbody>
              </table>
            </div>
          </b-row>
          <hr v-show="sale.note">
          <b-row class="mt-4">
           <b-col md="12">
             <p>{{$t('sale_note')}} : {{sale.note}}</p>
           </b-col>
        </b-row> -->
        </div>
      </div>
    </b-card>
  </div>
</template>

<script>

import { mapActions, mapGetters } from "vuex";
import NProgress from "nprogress";
import InvoicePos from "./InvoicePOS.vue";
import CreditProofs from "../credit/CreditProofs.vue";

export default {
  components: { InvoicePos, CreditProofs },
  computed: {
    ...mapGetters(["currentUserPermissions", "currentUser"]),
    
    grandTotalInWords() {
      if (!this.sale || !this.sale.GrandTotal) {
        return "Zero Rupees Only";
      }
      return this.convertNumberToWords(this.sale.GrandTotal) + " Rupees Only";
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
    // Subtotal = sum of line totals (after line-level discounts / tax)
    subTotal() {
      return (this.details || []).reduce((sum, d) => sum + (parseFloat(d.total) || 0), 0);
    },
    // Amount of the order-level percentage discount
    orderDiscountPercentAmount() {
      return this.subTotal * (parseFloat(this.sale.discount_percentage) || 0) / 100;
    },
    // Whether any order-level adjustment (discount / tax / shipping) applies,
    // in which case the Grand Total is shown in the breakdown below the table.
    hasOrderDiscount() {
      return (parseFloat(this.sale.discount) || 0) > 0
        || (parseFloat(this.sale.discount_percentage) || 0) > 0
        || (parseFloat(this.sale.TaxNet) || 0) > 0
        || (parseFloat(this.sale.shipping) || 0) > 0;
    },
    // Feed the printed invoice the sale plus its payment-proof photo URLs (image proofs only,
    // PDFs skipped) so the proof images render on the A4 invoice / print.
    saleForInvoice() {
      const urls = (this.proofs || [])
        .filter(a => String(a.url || a.name || "").toLowerCase().indexOf(".pdf") === -1)
        .map(a => a.url)
        .filter(Boolean);
      return Object.assign({}, this.sale, { proofs: urls });
    }
  },
  metaInfo: {
    title: "Detail Sale"
  },

  data() {
    return {
      isLoading: true,
      sale: {},
      details: [],
      variants: [],
      company: {},
      // Payment-proof photos captured at checkout (Easypaisa/JazzCash/bank screenshots,
      // receipts, etc.) — loaded from the credit_attachments store for this sale.
      proofs: [],
      billAttachments: [],   // original scanned bills kept against this sale
      // Invoice Paper Setting (from pos_settings) → controls the printed receipt format.
      posPaper: "A4",
      posFont: "normal",
      posNote: "",
      // FBR Invoice block (display only — from pos_settings.fbr_*)
      posFbrEnabled: false,
      posFbrReg: "",
      posFbrVerify: "",
      posFbrQr: true,
      posFbrBarcode: true,
      email: {
        to: "",
        subject: "",
        message: "",
        client_name: "",
        Sale_Ref: ""
      }
    };
  },

  methods: {

    // Convert number to words
    convertNumberToWords(num) {
      const ones = ['', 'One', 'Two', 'Three', 'Four', 'Five', 'Six', 'Seven', 'Eight', 'Nine', 'Ten',
        'Eleven', 'Twelve', 'Thirteen', 'Fourteen', 'Fifteen', 'Sixteen', 'Seventeen', 'Eighteen', 'Nineteen'];
      
      const tens = ['', '', 'Twenty', 'Thirty', 'Forty', 'Fifty', 'Sixty', 'Seventy', 'Eighty', 'Ninety'];
      
      const scales = ['', 'Thousand', 'Lakh', 'Crore'];

      if (num === 0) return 'Zero';

      // Handle decimal part
      const integerPart = Math.floor(num);
      const decimalPart = Math.round((num - integerPart) * 100);

      let result = this.convertToIndianWords(integerPart, ones, tens, scales);
      
      if (decimalPart > 0) {
        result += ' and ' + this.convertToIndianWords(decimalPart, ones, tens, scales) + ' Paise';
      }

      return result;
    },

    convertToIndianWords(num, ones, tens, scales) {
      if (num === 0) return '';

      // Convert to string and pad with zeros
      let str = num.toString().padStart(9, '0');
      
      // Split into groups: Crores, Lakhs, Thousands, Hundreds
      const crore = parseInt(str.substr(0, 2));
      const lakh = parseInt(str.substr(2, 2));
      const thousand = parseInt(str.substr(4, 2));
      const hundred = parseInt(str.substr(6, 3));

      let result = '';

      if (crore > 0) {
        result += this.convertHundreds(crore, ones, tens) + ' Crore ';
      }

      if (lakh > 0) {
        result += this.convertHundreds(lakh, ones, tens) + ' Lakh ';
      }

      if (thousand > 0) {
        result += this.convertHundreds(thousand, ones, tens) + ' Thousand ';
      }

      if (hundred > 0) {
        result += this.convertHundreds(hundred, ones, tens);
      }

      return result.trim();
    },

    convertHundreds(num, ones, tens) {
      let result = '';

      const hundred = Math.floor(num / 100);
      const remainder = num % 100;

      if (hundred > 0) {
        result += ones[hundred] + ' Hundred ';
      }

      if (remainder > 0) {
        if (remainder < 20) {
          result += ones[remainder];
        } else {
          const ten = Math.floor(remainder / 10);
          const one = remainder % 10;
          result += tens[ten];
          if (one > 0) {
            result += ' ' + ones[one];
          }
        }
      }

      return result.trim();
    },

    //----------------------------------- Invoice Sale PDF  -------------------------\\
    Sale_PDF() {
      // Start the progress bar.
      NProgress.start();
      NProgress.set(0.1);
      let id = this.$route.params.id;

      axios
        .get(`sale_pdf/${id}`, {
          responseType: "blob", // important
          headers: {
            "Content-Type": "application/json"
          }
        })
        .then(response => {
          const url = window.URL.createObjectURL(new Blob([response.data]));
          const link = document.createElement("a");
          link.href = url;
          link.setAttribute("download", "Sale_" + this.sale.Ref + ".pdf");
          document.body.appendChild(link);
          link.click();
          // Complete the animation of the  progress bar.
          setTimeout(() => NProgress.done(), 500);
        })
        .catch(() => {
          // Complete the animation of the  progress bar.
          setTimeout(() => NProgress.done(), 500);
        });
    },

    //------ Toast
    makeToast(variant, msg, title) {
      this.$root.$bvToast.toast(msg, {
        title: title,
        variant: variant,
        solid: true
      });
    },

    //------------------------------Formetted Numbers -------------------------\\
    formatNumber(number, dec) {
      const value = (typeof number === "string"
        ? number
        : number.toString()
      ).split(".");
      if (dec <= 0) return value[0];
      let formated = value[1] || "";
      if (formated.length > dec)
        return `${value[0]}.${formated.substr(0, dec)}`;
      while (formated.length < dec) formated += "0";
      return `${value[0]}.${formated}`;
    },

    //------------------------------ Print -------------------------\\
    // print() {
    //   this.$htmlToPaper('print_Invoice');
    // },
    print() {
  this.$htmlToPaper('print_Invoice', {
    styles: [
      '/css/pos_print.css',
      '/css/master.css'
    ],
    autoClose: false
  });
},


    Send_Email() {
      // Start the progress bar.
      NProgress.start();
      NProgress.set(0.1);
      let id = this.$route.params.id;
      axios
        .post("sales_send_email", {
          id: id,
        })
        .then(response => {
          // Complete the animation of the  progress bar.
          setTimeout(() => NProgress.done(), 500);
          this.makeToast(
            "success",
            this.$t("Send.TitleEmail"),
            this.$t("Success")
          );
        })
        .catch(error => {
          // Complete the animation of the  progress bar.
          setTimeout(() => NProgress.done(), 500);
          this.makeToast("danger", this.$t("SMTPIncorrect"), this.$t("Failed"));
        });
    },

    //---------SMS notification
    Sale_SMS() {
      // Start the progress bar.
      NProgress.start();
      NProgress.set(0.1);
      let id = this.$route.params.id;
      axios
        .post("sales_send_sms", {
          id: id,
        })
        .then(response => {
          // Complete the animation of the  progress bar.
          setTimeout(() => NProgress.done(), 500);
          this.makeToast(
            "success",
            this.$t("Send_SMS"),
            this.$t("Success")
          );
        })
        .catch(error => {
          // Complete the animation of the  progress bar.
          setTimeout(() => NProgress.done(), 500);
          this.makeToast("danger", this.$t("sms_config_invalid"), this.$t("Failed"));
        });
    },

    //----------------------------------- Get Details Sale ------------------------------\\
    Get_Details() {
      let id = this.$route.params.id;
      axios
        .get(`sales/${id}`)
        .then(response => {
          this.sale = response.data.sale;
          this.details = response.data.details;
          this.company = response.data.company;
          this.isLoading = false;
        })
        .catch(response => {
          setTimeout(() => {
            this.isLoading = false;
          }, 500);
        });
    },

    //--------------- Load payment-proof photos saved against this sale -----------------\\
    loadProofs() {
      axios
        .get("credit/attachments/sale/" + this.$route.params.id)
        .then(r => {
          this.proofs = (r.data && r.data.attachments) || [];
        })
        .catch(() => {});
    },

    //--------------- Load the original scanned bill(s) kept against this sale -----------------\\
    loadBills() {
      axios
        .get("bill_scanner/for/sale/" + this.$route.params.id)
        .then(r => { this.billAttachments = ((r.data && r.data.attachments) || []).map(a => ({ ...a, _busy: false })); })
        .catch(() => {});
    },
    // The kept bill is private (auth-only) — fetch it as a blob (carries the token) then open/download.
    fetchBillBlob(a) {
      a._busy = true;
      return axios.get(a.path, { responseType: "blob" }).finally(() => { a._busy = false; });
    },
    viewBill(a) {
      this.fetchBillBlob(a).then(res => {
        const url = window.URL.createObjectURL(res.data);
        window.open(url, "_blank");
        setTimeout(() => window.URL.revokeObjectURL(url), 60000);
      }).catch(() => this.makeToast && this.makeToast("danger", "Could not open the bill.", "Bill"));
    },
    downloadBill(a) {
      this.fetchBillBlob(a).then(res => {
        const url = window.URL.createObjectURL(res.data);
        const link = document.createElement("a");
        link.href = url; link.download = a.original_name || ("bill_" + a.id);
        document.body.appendChild(link); link.click(); document.body.removeChild(link);
        setTimeout(() => window.URL.revokeObjectURL(url), 60000);
      }).catch(() => {});
    },

    //------------------------------------------ DELETE Sale ------------------------------\\
    Delete_Sale() {
      let id = this.$route.params.id;
      this.$swal({
        title: this.$t("Delete.Title"),
        text: this.$t("Delete.Text"),
        type: "warning",
        showCancelButton: true,
        confirmButtonColor: "#3085d6",
        cancelButtonColor: "#d33",
        cancelButtonText: this.$t("Delete.cancelButtonText"),
        confirmButtonText: this.$t("Delete.confirmButtonText")
      }).then(result => {
        if (result.value) {
          axios
            .delete("sales/" + id)
            .then(() => {
              this.$swal(
                this.$t("Delete.Deleted"),
                this.$t("Delete.SaleDeleted"),
                "success"
              );
              this.$router.push({ name: "index_sales" });
            })
            .catch(() => {
              this.$swal(
                this.$t("Delete.Failed"),
                this.$t("Delete.Therewassomethingwronge"),
                "warning"
              );
            });
        }
      });
    }
  }, //end Methods

  //----------------------------- Created function-------------------

  created: function () {
    this.Get_Details();
    this.loadProofs();
    this.loadBills();
    // Load the shop's Invoice Paper Setting so the receipt prints in the chosen format.
    axios.get("get_pos_Settings").then(res => {
      const p = res.data.pos_settings || {};
      this.posPaper = p.invoice_paper_size || "A4";
      this.posFont = p.print_font_size || "normal";
      this.posNote = p.note_customer || "";
      this.posFbrEnabled = !!p.fbr_enabled;
      this.posFbrReg = p.fbr_reg_number || "";
      this.posFbrVerify = p.fbr_verify_text || "";
      this.posFbrQr = !!p.fbr_show_qr;
      this.posFbrBarcode = !!p.fbr_show_barcode;
    }).catch(() => {});
  }
};
</script>

<style scoped>
/* Payment-proof card on the sale detail page. Never prints (it sits outside #print_Invoice,
   and this rule hides it even if a global print style reaches it). */
.qs-proof-card {
  border: 1px solid #e7e3f5;
  border-radius: 10px;
  padding: 14px 16px;
  background: #faf9ff;
}
.qs-proof-title {
  font-weight: 700;
  font-size: 14px;
  color: #5a4bd1;
  margin-bottom: 10px;
  display: flex;
  align-items: center;
  gap: 6px;
}
@media print {
  .qs-proof-card { display: none !important; }
}
</style>