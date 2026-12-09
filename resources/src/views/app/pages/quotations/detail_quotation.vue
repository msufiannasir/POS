<template>
  <div class="main-content">
    <!-- <breadcumb :page="$t('DetailQuote')" :folder="$t('ListQuotations')"/> -->
    <breadcumb :page="$t('Detail Estimate')" :folder="$t('All Estimates')" /> <!--Extreme Performance-->
    <div v-if="isLoading" class="loading_page spinner spinner-primary mr-3"></div>

    <b-card v-if="!isLoading">
      <b-row>
        <b-col md="12" class="mb-5">
          <router-link v-if="currentUserPermissions && currentUserPermissions.includes('Quotations_edit')" title="Edit"
            class="btn-sm btn btn-success ripple btn-icon m-1"
            :to="{ name: 'edit_quotation', params: { id: $route.params.id } }">
            <i class="i-Edit"></i>
            <!-- <span>{{$t('EditQuote')}}</span> -->
            <span>{{ $t('Edit Estimate') }}</span> <!--Extreme Performance-->
          </router-link>
          <router-link
            v-if="quote.statut && currentUserPermissions && currentUserPermissions.includes('Quotations_edit')"
            title="Create" class="btn-sm btn btn-primary ripple btn-icon m-1"
            :to="{ name: 'change_to_sale', params: { id: $route.params.id } }">
            <i class="i-Add"></i>
            <span>{{ $t('CreateSale') }}</span>
          </router-link>
          <button @click="SendEmail()" class="btn-sm btn btn-info ripple btn-icon m-1">
            <i class="i-Envelope-2"></i>
            {{ $t('Email') }}
          </button>
          <button @click="Quote_SMS()" class="btn btn-secondary btn-icon ripple btn-sm">
            <i class="i-Speach-Bubble"></i>
            SMS
          </button>
          <!--Extreme performance hide button PDF-->
          <!-- <button @click="Quote_PDF()" class="btn-sm btn btn-light ripple btn-icon m-1">
            <i class="i-File-TXT"></i> PDF
          </button> -->
          <!--Extreme performance hide button PDF-->
          <button @click="print()" class="btn-sm btn btn-warning ripple btn-icon m-1">
            <i class="i-Billing"></i>
            {{ $t('print') }}
          </button>
          <button v-if="currentUserPermissions && currentUserPermissions.includes('Quotations_delete')"
            @click="Remove_Quote()" class="btn btn-danger btn-icon icon-left btn-sm m-1">
            <i class="i-Close-Window"></i>
            {{ $t('Del') }}
          </button>
        </b-col>
      </b-row>
      <div class="invoice" id="print_Invoice">
        <div class="invoice-print">
          <b-row class="justify-content-md-center">
            <!-- <h4 class="font-weight-bold">{{$t('DetailQuote')}} : {{quote.Ref}}</h4> -->
            <h4 class="font-weight-bold" style="text-align: center !important;">{{ $t('Detail Estimate') }} : {{
              quote.Ref }}</h4> <!--Extreme Performance-->
          </b-row>
          <hr>

          <!--Extreme Performance-->
          <div id="invoice-POS">
            <div class="info">
              <!-- Logo Section -->
              <!-- <div style="display: flex; justify-content: center; gap:35px; padding: 15px; align-items: center; background: #FF291E !important;
             print-color-adjust: exact; -webkit-print-color-adjust: exact;">
             <div class="invoice-logo"> -->
              <div style="background:linear-gradient(105deg,#0b1c3f 0%,#1b1b52 55%,#6a2c91 100%); -webkit-print-color-adjust:exact; print-color-adjust:exact; display:flex; align-items:center; padding:16px 24px;">
                <img v-if="currentUser.logo && currentUser.logo !== 'logo-default.png'" :src="'/images/'+currentUser.logo" alt="logo" style="height:110px; width:110px; border-radius:50%; object-fit:cover; background:#000; flex-shrink:0;">
                <div style="flex:1; padding-left:22px; color:#fff;">
                  <div style="font-size:2.3rem; font-weight:800; text-transform:uppercase; letter-spacing:1px; line-height:1.05;">{{ currentUser.company_name }}</div>
                  <div v-if="currentUser.footer && currentUser.footer !== currentUser.company_name" style="font-size:0.95rem; letter-spacing:3px; text-transform:uppercase; color:#c9d2e3; margin-top:6px;">{{ currentUser.footer }}</div>
                </div>
              </div>
              <div v-if="(currentUser.company_address && currentUser.company_address !== '-') || (currentUser.company_phone && currentUser.company_phone !== '-')" style="background:#000; color:#fff; text-align:center; font-weight:bold; padding:10px 8px; font-size:1rem; -webkit-print-color-adjust:exact; print-color-adjust:exact;">
                <span v-if="currentUser.company_address && currentUser.company_address !== '-'">{{ currentUser.company_address }}</span>
                <span v-if="currentUser.company_address && currentUser.company_address !== '-' && currentUser.company_phone && currentUser.company_phone !== '-'">&nbsp;&nbsp;|&nbsp;&nbsp;</span>
                <span v-if="currentUser.company_phone && currentUser.company_phone !== '-'">{{ currentUser.company_phone }}</span>
              </div>

              <!-- Invoice Details -->
              <div style="display: flex; justify-content: center; padding: 10px; align-items: center; padding-left: 20px;
    padding-right: 20px;">
                <div style="flex:1">
                  <strong>Date:</strong> <span style="text-decoration: underline !important;
    text-underline-offset: 4px !important;">{{ quote.date }}</span>
                </div>
                <div style="flex: 2 60%; max-width: 77%;">
                  <h3 style="text-align: center; font-size: 1.42275rem !important;"> Estimate </h3>
                </div>
                <div>
                  <strong>No.</strong> <span style="text-decoration: underline !important;
    text-underline-offset: 4px !important;">{{ quote.Ref }}</span>
                </div>
              </div>
            </div>
            <div class="invoice-fields">
              <div class="c-name q-name">
                <strong style="width:120px !important">Customer Name:</strong> <span>{{ quote.customer_name }}</span>
              </div>
              <div class="invoice-multi-fields">
                <div class="c-address">
                  <strong>Address:</strong> <span>{{ quote.customer_address }}</span>
                </div>
                <div class="c-phone">
                  <strong>Phone:</strong> <span style="margin-left: 4px;">{{ quote.customer_phone }}</span>
                </div>
              </div>

              <div class="invoice-multi-fields" style="margin-bottom:20px;">
                <div class="c-note">
                  <strong>Note:</strong> <span>{{ quote.note }}</span>
                </div>
              </div>
            </div>

            <table id="invoice-td">
              <thead>
                <tr style="border-bottom:unset !important; color: white;">
                  <th style="border-right: 0.5px solid; border-left: 1px solid #000; text-align: center;">S.No</th>
                  <th style="width: 30%; text-align: center; border-right: 1px solid;">Description Of Estimate</th>
                  <th style="width: 6%; text-align: center; border-right: 1px solid;">Qty</th>
                  <th style="width: 13%; text-align: center; border-right: 1px solid;">Unit Price</th>
                  <th style="width: 15%; text-align: center; border-right: 1px solid;">Amount</th>
                  <th style="width: 17%; text-align: center; border-right: 1px solid;">Discount</th>
                  <th style="width: 15%; text-align: center;">Total</th>
                </tr>
              </thead>
              <tbody style="border-bottom:unset !important">
                <tr v-for="(detail, index) in details" :key="index">
                  <td style="text-align: center;">{{ index + 1 }}</td>
                  <td>
                    <span v-if="detail.name && detail.description_of_estimate">
                      {{ detail.description_of_estimate }}
                    </span>
                    <span v-else-if="detail.name">
                      {{ detail.name }}
                    </span>
                  </td>
                  <td style="text-align: right;">
                    <span v-if="detail.product_type !== 'is_service'">
                      {{ formatNumber(detail.quantity, 2) }}
                    </span>
                    <span v-else></span>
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
                <!-- Empty Rows to keep the estimate form layout on a single page.
                     Leave room for the discount breakdown when one is shown. -->
                <tr v-for="i in Math.max(0, (hasOrderDiscount ? 14 : 18) - details.length)" :key="'empty-' + i">
                  <td style="text-align: center;">{{ details.length + i }}</td>
                  <td>&nbsp;</td>
                  <td>&nbsp;</td>
                  <td>&nbsp;</td>
                  <td>&nbsp;</td>
                  <td>&nbsp;</td>
                  <td>&nbsp;</td>
                </tr>
                <!-- Totals Row -->
                <tr style="font-weight: bold;">
                  <td colspan="2" style="text-align: right;">Total</td>
                  <td style="text-align: right;">{{ formatNumber(totalQuantity, 2) }}</td>
                  <td>&nbsp;</td>
                  <td style="text-align: right;">{{ currentUser.currency }} {{ formatNumber(totalAmount, 2) }}</td>
                  <td style="text-align: right;">{{ currentUser.currency }} {{ formatNumber(totalDiscount, 2) }}</td>
                  <td style="text-align: right;">{{ currentUser.currency }} {{ formatNumber(subTotal, 2) }}</td>
                </tr>

              </tbody>
            </table>

            <!-- Order-level discount breakdown: Subtotal -> Discount -> Total -->
            <div class="invoice-discount" v-if="hasOrderDiscount">
              <table style="margin-left:auto; border-collapse:collapse; font-size:14px; min-width:280px;">
                <tr>
                  <td style="text-align:left; padding:2px 15px 2px 0;"><strong>Subtotal:</strong></td>
                  <td style="text-align:right; padding:2px 0;">{{ currentUser.currency }} {{ formatNumber(subTotal, 2) }}</td>
                </tr>
                <tr v-if="quote.discount_percentage > 0">
                  <td style="text-align:left; padding:2px 15px 2px 0;"><strong>Discount ({{ formatNumber(quote.discount_percentage, 2) }}%):</strong></td>
                  <td style="text-align:right; padding:2px 0;">- {{ currentUser.currency }} {{ formatNumber(orderDiscountPercentAmount, 2) }}</td>
                </tr>
                <tr v-if="quote.discount > 0">
                  <td style="text-align:left; padding:2px 15px 2px 0;"><strong>Discount:</strong></td>
                  <td style="text-align:right; padding:2px 0;">- {{ currentUser.currency }} {{ formatNumber(quote.discount, 2) }}</td>
                </tr>
                <tr v-if="quote.TaxNet > 0">
                  <td style="text-align:left; padding:2px 15px 2px 0;"><strong>Order Tax ({{ formatNumber(quote.tax_rate, 2) }}%):</strong></td>
                  <td style="text-align:right; padding:2px 0;">{{ currentUser.currency }} {{ formatNumber(quote.TaxNet, 2) }}</td>
                </tr>
                <tr v-if="quote.shipping > 0">
                  <td style="text-align:left; padding:2px 15px 2px 0;"><strong>Shipping:</strong></td>
                  <td style="text-align:right; padding:2px 0;">{{ currentUser.currency }} {{ formatNumber(quote.shipping, 2) }}</td>
                </tr>
                <tr v-if="(parseFloat(quote.carriage_fee) || 0) > 0">
                  <td style="text-align:left; padding:2px 15px 2px 0;"><strong>Carriage Fee:</strong></td>
                  <td style="text-align:right; padding:2px 0;">{{ currentUser.currency }} {{ formatNumber(quote.carriage_fee, 2) }}</td>
                </tr>
                <tr style="border-top:1px solid #000;">
                  <td style="text-align:left; padding:4px 15px 2px 0;"><strong>Total:</strong></td>
                  <td style="text-align:right; padding:4px 0;"><strong>{{ currentUser.currency }} {{ formatNumber(quote.GrandTotal, 2) }}</strong></td>
                </tr>
              </table>
            </div>
            <div style="clear:both;"></div>

            <!-- WORKSHOP ADDRESS / CONTACT INFO -->
            <div style="
        margin-top: 15px;
        margin-bottom: 20px;
        margin-right: 26px !important;
        margin-left: 10px !important;
        font-size: 13px;
        font-weight: bold;
        position: relative;
      ">
              <span v-if="currentUser.company_address && currentUser.company_address !== '-'">{{ currentUser.company_address }}<br /></span>
              <span v-if="currentUser.company_phone && currentUser.company_phone !== '-'">{{ currentUser.company_phone }}</span>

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

          </div>
          <!--Extreme Performance-->

          <!-- <b-row class="mt-5">
            <b-col md="4" class="mb-4">
              <h5 class="font-weight-bold">{{$t('Customer_Info')}}</h5>
              <div>{{quote.client_name}}</div>
              <div>{{quote.client_email}}</div>
              <div>{{quote.client_phone}}</div>
              <div>{{quote.client_adr}}</div>
            </b-col>
            <b-col md="4" class="mb-4">
              <h5 class="font-weight-bold">{{$t('Company_Info')}}</h5>
              <div>{{company.CompanyName}}</div>
              <div>{{company.email}}</div>
              <div>{{company.CompanyPhone}}</div>
              <div>{{company.CompanyAdress}}</div>
            </b-col>
            <b-col md="4" class="mb-4">
              <h5 class="font-weight-bold">{{$t('Quote_Info')}}</h5>
              <div>{{$t('Reference')}} : {{quote.Ref}}</div>
              <div>
                {{$t('Status')}} :
                <span
                  v-if="quote.statut == 'sent'"
                  class="badge badge-outline-success"
                >{{$t('Sent')}}</span>
                <span v-else class="badge badge-outline-warning">{{$t('Pending')}}</span>
              </div>
              <div>{{$t('date')}} : {{quote.date}}</div>
              <div>{{$t('warehouse')}} : {{quote.warehouse}}</div>
            </b-col>
          </b-row> -->
          <!-- <b-row class="mt-3">
            <b-col md="12">
              <h5 class="font-weight-bold">{{$t('Order_Summary')}}</h5>
              <div class="table-responsive">
                <table class="table table-hover table-md">
                  <thead class="bg-gray-300">
                    <tr>
                      <th scope="col">{{$t('ProductName')}}</th>
                      <th scope="col">{{$t('Net_Unit_Price')}}</th>
                      <th scope="col">{{$t('Quantity')}}</th>
                      <th scope="col">{{$t('UnitPrice')}}</th>
                      <th scope="col">{{$t('Discount')}}</th>
                      <th scope="col">{{$t('Tax')}}</th>
                      <th scope="col">{{$t('SubTotal')}}</th>
                    </tr>
                  </thead>
                  <tbody>
                    <tr v-for="detail in details">
                      <td><span>{{detail.code}} ({{detail.name}})</span>
                        <p v-show="detail.is_imei && detail.imei_number !==null ">{{$t('IMEI_SN')}} : {{detail.imei_number}}</p>
                      </td>
                      <td>{{currentUser.currency}} {{formatNumber(detail.Net_price,3)}}</td>
                      <td>
                        <span v-if="detail.product_type !== 'is_service'">
                          {{formatNumber(detail.quantity,2)}} {{detail.unit_sale}}
                        </span>
                        <span v-else>-</span>
                      </td>
                      <td>{{currentUser.currency}} {{formatNumber(detail.price,2)}}</td>
                      <td>{{currentUser.currency}} {{formatNumber(detail.DiscountNet,2)}}</td>
                      <td>{{currentUser.currency}} {{formatNumber(detail.taxe,2)}}</td>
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
                    <td class="bold">{{$t('OrderTax')}}</td>
                    <td>
                      <span>{{currentUser.currency}} {{quote.TaxNet.toFixed(2)}} ({{formatNumber(quote.tax_rate ,2)}} %)</span>
                    </td>
                  </tr>
                  <tr>
                    <td class="bold">{{$t('Discount')}}</td>
                    <td>{{currentUser.currency}} {{quote.discount.toFixed(2)}}</td>
                  </tr>
                  <tr>
                    <td class="bold">{{$t('Shipping')}}</td>
                    <td>{{currentUser.currency}} {{quote.shipping.toFixed(2)}}</td>
                  </tr>
                  <tr>
                    <td class="bold">Carriage Fee</td>
                    <td>{{currentUser.currency}} {{(parseFloat(quote.carriage_fee) || 0).toFixed(2)}}</td>
                  </tr>
                  <tr>
                    <td>
                      <span class="font-weight-bold">{{$t('Total')}}</span>
                    </td>
                    <td>
                      <span
                        class="font-weight-bold"
                      >{{currentUser.currency}} {{quote.GrandTotal}}</span>
                    </td>
                  </tr>
                </tbody>
              </table>
            </div>
          </b-row> -->
          <!-- <hr v-show="quote.note">
          <b-row class="mt-4">
           <b-col md="12">
             <p>{{quote.note}}</p>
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

export default {
  // computed: mapGetters(["currentUserPermissions", "currentUser"]),
  computed: {
    ...mapGetters(["currentUserPermissions", "currentUser"]), // Existing getters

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
    // Amount of the order-level percentage discount (estimates normally use a fixed amount)
    orderDiscountPercentAmount() {
      return this.subTotal * (parseFloat(this.quote.discount_percentage) || 0) / 100;
    },
    // Whether any order-level adjustment (discount / tax / shipping) applies,
    // in which case the Grand Total is shown in the breakdown below the table.
    hasOrderDiscount() {
      return (parseFloat(this.quote.discount) || 0) > 0
        || (parseFloat(this.quote.discount_percentage) || 0) > 0
        || (parseFloat(this.quote.TaxNet) || 0) > 0
        || (parseFloat(this.quote.shipping) || 0) > 0
        || (parseFloat(this.quote.carriage_fee) || 0) > 0;
    }
  },

  metaInfo: {
    // title: "Detail Quotation"
    title: "Detail Estimate"
  },

  data() {
    return {
      isLoading: true,
      quote: {},
      details: [],
      variants: [],
      company: {},
      email: {
        to: "",
        subject: "",
        message: "",
        client_name: "",
        Quote_Ref: ""
      }
    };
  },



  methods: {
    //------------------------------ Print -------------------------\\

    // Extreme Performance

    print() {
      // Print only the estimate body (#invoice-POS) so the on-screen
      // heading / breadcrumb doesn't add blank space at the top of the print.
      const element = document.getElementById("invoice-POS");
      if (!element) {
        return;
      }

      const win = window.open("", "_blank", "width=1000,height=800,scrollbars=yes");
      if (!win) {
        this.makeToast("danger", "Please allow pop-ups to print the estimate.", "Print blocked");
        return;
      }

      const stylesheet = window.location.origin + "/css/master.css";
      win.document.open();
      win.document.write(
        '<html><head>' +
          '<title>' + (this.quote.Ref || document.title) + '</title>' +
          '<link rel="stylesheet" type="text/css" href="' + stylesheet + '">' +
          '<style>' +
          '@page { size: A4; margin: 8mm; }' +
          'html, body { margin: 0; padding: 0; -webkit-print-color-adjust: exact; print-color-adjust: exact; }' +
          '#invoice-POS { max-width: 100% !important; width: 100%; }' +
          'table#invoice-td { page-break-inside: auto; }' +
          'table#invoice-td tr { page-break-inside: avoid; }' +
          '</style>' +
          '</head><body>' +
          '<div id="invoice-POS">' + element.innerHTML + '</div>' +
          '</body></html>'
      );
      win.document.close();

      // Wait for the header image (and any others) to finish loading, then print.
      // Closing on afterprint avoids the print window being killed before the
      // print dialog appears (the previous auto-close behaviour).
      const triggerPrint = () => {
        win.focus();
        win.print();
      };
      win.onafterprint = () => win.close();

      const images = win.document.images;
      if (!images || images.length === 0) {
        setTimeout(triggerPrint, 300);
      } else {
        let remaining = images.length;
        const done = () => {
          if (--remaining <= 0) {
            setTimeout(triggerPrint, 200);
          }
        };
        for (let i = 0; i < images.length; i++) {
          if (images[i].complete) {
            done();
          } else {
            images[i].onload = done;
            images[i].onerror = done;
          }
        }
      }
    },

    // Extreme Performance

    //----------------------------------- Print Quotation -------------------------\\
    Quote_PDF() {
      // Start the progress bar.
      NProgress.start();
      NProgress.set(0.1);
      let id = this.$route.params.id;

      axios
        .get(`quote_pdf/${id}`, {
          responseType: "blob", // important
          headers: {
            "Content-Type": "application/json"
          }
        })
        .then(response => {
          const url = window.URL.createObjectURL(new Blob([response.data]));
          const link = document.createElement("a");
          link.href = url;
          link.setAttribute("download", "Quotation_" + this.quote.Ref + ".pdf");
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

    //----------------------------------- Get Details Product ------------------------------\\
    Get_Details() {
      let id = this.$route.params.id;
      axios
        .get(`quotations/${id}`)
        .then(response => {
          this.quote = response.data.quote;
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

    //------ Toast
    makeToast(variant, msg, title) {
      this.$root.$bvToast.toast(msg, {
        title: title,
        variant: variant,
        solid: true
      });
    },

    SendEmail() {
      // Start the progress bar.
      NProgress.start();
      NProgress.set(0.1);
      let id = this.$route.params.id;
      axios
        .post("quotations_send_email", {
          id: id,
          to: this.email.to,
          client_name: this.email.client_name,
          Ref: this.email.Quote_Ref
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

    Quote_SMS() {
      // Start the progress bar.
      NProgress.start();
      NProgress.set(0.1);
      let id = this.$route.params.id;
      axios
        .post("quotations_send_sms", {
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

    //-------------------------------------------- Delete Quotation -------------------------\\
    Remove_Quote() {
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
            .delete("quotations/" + id)
            .then(() => {
              this.$swal(
                this.$t("Delete.Deleted"),
                this.$t("Delete.QuoteDeleted"),
                "success"
              );
              this.$router.push({ name: "index_quotation" });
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
  }
};
</script>